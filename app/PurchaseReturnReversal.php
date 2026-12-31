<?php

declare(strict_types=1);

namespace App;

use DomainException;
use Illuminate\Database\Connection;
use RuntimeException;

/** Called inside the return, receipt and product locks. */
final class PurchaseReturnReversal
{
    public const STOCK = 'purchase_return_reversal';

    public function __construct(private Connection $connection, private FinancialPostingAuthorization $policy) {}

    /** @return array{debit_note_reversal_id:?int,replayed:bool} */
    public function post(TradeReturnDocument $return, int $actor, string $key, string $reason): array
    {
        if ($this->connection->transactionLevel() < 1 || $return->orderKind !== TradeOrderKind::Purchase
            || $return->workflow->state !== OrderApprovalState::Approved) {
            throw new DomainException('An approved purchase return transaction is required.');
        }
        $audit = $this->connection->table('trade_return_postings')->useWritePdo()
            ->where('return_key', $return->returnKey)->where('order_kind', 'purchase')
            ->where('fulfilment_key', $return->fulfilmentKey)->where('order_key', $return->orderKey)
            ->where('warehouse_id', $return->warehouseId)->lockForUpdate()->first();
        if (! $audit || (int) $audit->return_version !== $return->workflow->version
            || ! hash_equals($return->workflow->contentHash, $audit->return_hash)) {
            throw new DomainException('Purchase return posting mismatch.');
        }
        $prior = $this->connection->table('purchase_return_reversals')->useWritePdo()
            ->where('return_key', $return->returnKey)->lockForUpdate()->first();
        $rows = $this->connection->table('journal_entries')->useWritePdo()
            ->where('source_id', $return->returnKey)->where('source_type', SupplierDebitNote::SOURCE)
            ->where('kind', 'posting')->lockForUpdate()->get();
        $row = $rows->first();
        if ($rows->count() > 1 || ($row && ((int) $row->posted_by !== (int) $audit->actor_id || $row->posting_date !== $return->returnDate))) {
            throw new DomainException('Invalid supplier debit note scope.');
        }
        $writer = new SalesJournalWriter($this->connection);
        $note = $row ? $writer->original($row) : null;
        $undo = $note ? $this->connection->table('journal_entries')->useWritePdo()
            ->where('reverses_entry_id', $note->entryId)->lockForUpdate()->first() : null;
        if ($prior && ($prior->reversal_key !== $key || $prior->reversal_reason !== $reason || (int) $prior->actor_id !== $actor)) {
            throw new DomainException('Conflicting purchase return reversal.');
        }
        if (($prior && $note) !== ($undo !== null) || (int) ($prior->journal_entry_id ?? 0) !== (int) ($undo->id ?? 0)) {
            throw new DomainException('Incomplete purchase return reversal.');
        }
        if ($undo) {
            $expected = $note->reverse((int) $undo->id, $key, $prior->posting_date, $actor, $reason);
            if ($undo->entry_key !== $key || (int) $undo->posted_by !== $actor || $undo->posting_date !== $prior->posting_date
                || $undo->reversal_reason !== $reason || ! hash_equals($expected->fingerprint(), $undo->request_hash)) {
                throw new DomainException('Invalid debit note reversal journal.');
            }
        }
        $stock = $this->stock($return, (int) $audit->actor_id, $actor, $prior !== null);
        if ($prior) {
            return ['debit_note_reversal_id' => $undo ? (int) $undo->id : null, 'replayed' => true];
        }
        $date = now('Asia/Dhaka')->format('Y-m-d');
        if ($date < $return->returnDate) {
            throw new DomainException('Cannot reverse a future return.');
        }
        if ($note) {
            $this->lockUnusedNote($return, $note);
            $this->policy->authorizeJournalReversal($this->connection, $note->entryId, $actor, $date, $reason);
        } else {
            $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->get(['start_date', 'end_date']);
            FiscalPeriod::assertOpen($date, $locks);
            if ($this->connection->table('supplier_bill_postings as bill')->useWritePdo()
                ->join('supplier_bill_draft_receipts as link', 'link.bill_key', '=', 'bill.bill_key')
                ->join('journal_entries as original', 'original.id', '=', 'bill.journal_entry_id')
                ->where('link.receipt_key', $return->fulfilmentKey)->where('original.posted_at', '<=', $audit->recorded_at)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as rev')->whereColumn('rev.reverses_entry_id', 'original.id')
                    ->where('rev.posted_at', '<=', $audit->recorded_at))->lockForUpdate()->first(['bill.bill_key'])) {
                throw new DomainException('Missing supplier debit note.');
            }
        }
        $now = now('UTC');
        foreach ($stock as $movement) {
            if ($this->connection->table('stock_ledger_entries')->insertGetId([...$movement, 'recorded_at' => $now]) < 1) {
                throw new RuntimeException('Purchase return stock reversal failed.');
            }
        }
        $journal = $note ? $writer->insert($note->reverse($note->entryId + 1, $key, $date, $actor, $reason), $now) : null;
        if (! $this->connection->table('purchase_return_reversals')->insert([
            'return_key' => $return->returnKey, 'reversal_key' => $key, 'actor_id' => $actor,
            'posting_date' => $date, 'journal_entry_id' => $journal, 'reversal_reason' => $reason, 'recorded_at' => $now,
        ])) {
            throw new RuntimeException('Purchase return audit failed.');
        }

        return ['debit_note_reversal_id' => $journal, 'replayed' => false];
    }

    private function lockUnusedNote(TradeReturnDocument $return, PostedJournalEntry $note): void
    {
        $bills = [];
        foreach ($note->lines as $line) {
            if ($line['supplier_id'] !== null) {
                if ($line['supplier_id'] !== $return->partyId || $line['side'] !== 'debit' || ! $line['bill_key'] || isset($bills[$line['bill_key']])) {
                    throw new DomainException('Invalid supplier allocation.');
                }
                $bills[$line['bill_key']] = $line['account_id'];
            }
        }
        if (! $bills) {
            throw new DomainException('Missing supplier allocation.');
        }
        ksort($bills, SORT_STRING);
        foreach ($bills as $bill => $account) {
            if (! $this->connection->table('supplier_bill_postings as p')->useWritePdo()
                ->join('supplier_bill_draft_receipts as link', 'link.bill_key', '=', 'p.bill_key')
                ->where('link.receipt_key', $return->fulfilmentKey)->where('p.bill_key', $bill)
                ->where('p.supplier_id', $return->partyId)->where('p.warehouse_id', $return->warehouseId)
                ->where('p.payable_account_id', $account)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as rev')->whereColumn('rev.reverses_entry_id', 'p.journal_entry_id'))
                ->lockForUpdate()->first(['p.bill_key'])) {
                throw new DomainException('Supplier bill scope mismatch.');
            }
        }
        if ($this->connection->table('journal_entries as used')->useWritePdo()
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'used.id')
            ->whereIn('used.source_type', [SupplierCredit::REFUND, SupplierCredit::APPLICATION])
            ->where('used.kind', 'posting')->where('used.source_id', 'like', $note->entryKey.':%')->whereNull('undo.id')->first(['used.id'])) {
            throw new DomainException('Reverse supplier refunds and applications first.');
        }
        if ($this->connection->table('journal_entry_lines as balance')->useWritePdo()
            ->join('journal_entries as posted', 'posted.id', '=', 'balance.journal_entry_id')
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'posted.id')
            ->whereIn('balance.bill_key', array_keys($bills))->where('posted.kind', 'posting')->whereNull('undo.id')
            ->where('posted.id', '<>', $note->entryId)->groupBy('balance.bill_key')
            ->havingRaw("SUM(CASE WHEN balance.side = 'credit' THEN balance.amount_bdt ELSE -balance.amount_bdt END) > 0")
            ->havingRaw("COUNT(*) FILTER (WHERE balance.side = 'credit' AND posted.source_type IN (?, ?) AND posted.id > ?) > 0",
                [SupplierCredit::REFUND, SupplierCredit::APPLICATION, $note->entryId])->first(['balance.bill_key'])) {
            throw new DomainException('Reconcile subsequent supplier credit usage on this bill first.');
        }
        if ($this->connection->table('journal_entries as later')->useWritePdo()
            ->join('journal_entry_lines as ap', 'ap.journal_entry_id', '=', 'later.id')
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'later.id')
            ->where('later.source_type', SupplierDebitNote::SOURCE)->where('later.kind', 'posting')
            ->where('later.id', '>', $note->entryId)->whereIn('ap.bill_key', array_keys($bills))->whereNull('undo.id')->first(['later.id'])) {
            throw new DomainException('Reverse later debit notes on these bills first.');
        }
    }

    /** @return list<array<string,mixed>> */
    private function stock(TradeReturnDocument $return, int $postedBy, int $actor, bool $replay): array
    {
        $rows = $this->connection->table('stock_ledger_entries')->useWritePdo()
            ->where('source_id', $return->returnKey)->whereIn('source_type', ['purchase_return', self::STOCK])
            ->orderByDesc('id')->lockForUpdate()->get();
        $issues = $rows->where('source_type', 'purchase_return');
        $receipts = $rows->where('source_type', self::STOCK)->keyBy('source_line');
        $lines = array_column($return->lines, null, 'order_line_key');
        if ($rows->count() !== count($lines) * ($replay ? 2 : 1) || $issues->count() !== count($lines)
            || $receipts->count() !== ($replay ? count($lines) : 0)) {
            throw new DomainException('Incomplete purchase return movements.');
        }
        $balances = $movements = [];
        foreach ($issues as $original) {
            $reference = $original->source_line;
            $line = $lines[$reference] ?? throw new DomainException('Unexpected purchase return line.');
            unset($lines[$reference]);
            $product = $line['product_id'];
            $issue = new StockPostingRequest(StockMovementKind::Issue, $postedBy, $product, $return->warehouseId, 'purchase_return', $return->returnKey, $reference, $line['quantity']);
            $receipt = new StockPostingRequest(StockMovementKind::Receipt, $actor, $product, $return->warehouseId, self::STOCK, $return->returnKey, $reference, $line['quantity']);
            foreach ($replay ? [[$original, $issue], [$receipts[$reference] ?? null, $receipt]] : [[$original, $issue]] as [$row,$intent]) {
                if (! $row || $row->kind !== $intent->kind->value || (int) $row->warehouse_id !== $return->warehouseId
                    || (int) $row->product_id !== $product || (int) $row->actor_id !== $intent->actorId
                    || $row->quantity !== $intent->quantity->decimal() || ! hash_equals($intent->fingerprint(), $row->request_hash)) {
                    throw new DomainException('Purchase return stock mismatch.');
                }
            }
            if ($replay) {
                continue;
            }
            $history = $this->connection->table('stock_ledger_entries')->useWritePdo()
                ->where('warehouse_id', $return->warehouseId)->where('product_id', $product);
            if ((clone $history)->where('id', '>', $original->id)
                ->whereNot(fn ($q) => $q->where('source_type', 'purchase_return')->where('source_id', $return->returnKey))
                ->whereNot(fn ($q) => $q->whereIn('source_type', ['purchase_return', self::STOCK])
                    ->whereIn('source_id', $this->connection->table('purchase_return_reversals')->selectRaw('return_key::text')))
                ->first(['id'])) {
                throw new DomainException('Later stock movements require reconciliation.');
            }
            $before = $balances[$product] ?? StockQuantity::from($history->orderByDesc('id')->value('on_hand_after'), 18);
            $after = $balances[$product] = $before->plus($receipt->quantity);
            if ($before->decimal() !== $original->on_hand_after || $after->decimal() !== $original->on_hand_before) {
                throw new DomainException('Stock balances do not match the original issue.');
            }
            $movements[] = [...$receipt->identity(), 'actor_id' => $actor, 'product_id' => $product, 'warehouse_id' => $return->warehouseId,
                'destination_warehouse_id' => null, 'dispatch_id' => null, 'request_hash' => $receipt->fingerprint(), 'quantity' => $receipt->quantity->decimal(),
                'on_hand_before' => $before->decimal(), 'on_hand_after' => $after->decimal()];
        }

        return $movements;
    }
}
