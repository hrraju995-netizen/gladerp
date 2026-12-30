<?php

declare(strict_types=1);

namespace App;

use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/** Runs under the original return, fulfilment and product locks. */
final class SalesReturnReversal
{
    public const STOCK = 'sales_return_reversal';

    public function __construct(private Connection $connection, private FinancialPostingAuthorization $policy) {}

    /** @return array{cogs_reversal_id:int,credit_note_reversal_id:?int,replayed:bool} */
    public function post(TradeReturnDocument $return, int $actor, string $key, string $reason): array
    {
        if ($this->connection->transactionLevel() < 1 || $return->orderKind !== TradeOrderKind::Sales
            || $return->workflow->state !== OrderApprovalState::Approved) {
            throw new DomainException('An approved sales return transaction is required.');
        }
        $audit = $this->connection->table('trade_return_postings')->useWritePdo()
            ->where('return_key', $return->returnKey)->where('order_kind', 'sales')
            ->where('fulfilment_key', $return->fulfilmentKey)->where('order_key', $return->orderKey)
            ->where('warehouse_id', $return->warehouseId)->lockForUpdate()->first();
        if (! $audit || (int) $audit->return_version !== $return->workflow->version
            || ! hash_equals($return->workflow->contentHash, $audit->return_hash)) {
            throw new DomainException('Sales return posting mismatch.');
        }
        $originals = $this->connection->table('journal_entries')->useWritePdo()
            ->where('source_id', $return->returnKey)->where('kind', 'posting')
            ->whereIn('source_type', [SalesDeliveryCogs::RETURN_SOURCE, CustomerCreditNote::SOURCE])
            ->orderBy('id')->lockForUpdate()->get();
        $journals = [];
        $existing = [];
        foreach ($originals as $row) {
            if (isset($journals[$row->source_type]) || (int) $row->posted_by !== (int) $audit->actor_id
                || $row->posting_date !== $return->returnDate) {
                throw new DomainException('Invalid return journal scope.');
            }
            $journals[$row->source_type] = $this->original($row);
            $undo = $this->connection->table('journal_entries')->useWritePdo()
                ->where('reverses_entry_id', $row->id)->lockForUpdate()->first();
            if ($undo) {
                if ($undo->reversal_reason !== $reason || (int) $undo->posted_by !== $actor
                    || ($row->source_type === SalesDeliveryCogs::RETURN_SOURCE && $undo->entry_key !== $key)
                    || ! hash_equals($journals[$row->source_type]->reverse((int) $undo->id, $undo->entry_key, $undo->posting_date, $actor, $reason)->fingerprint(), $undo->request_hash)) {
                    throw new DomainException('Conflicting sales return reversal.');
                }
                $existing[$row->source_type] = (int) $undo->id;
            }
        }
        $cost = $journals[SalesDeliveryCogs::RETURN_SOURCE] ?? null;
        $note = $journals[CustomerCreditNote::SOURCE] ?? null;
        if (! $cost || count($cost->lines) !== 2 || $cost->lines[0]['side'] !== 'debit'
            || ($existing && count($existing) !== count($journals))) {
            throw new DomainException('Incomplete sales return journals.');
        }
        $stock = $this->stock($return, (int) $audit->actor_id, $actor, $existing !== []);
        if ($existing) {
            return ['cogs_reversal_id' => $existing[SalesDeliveryCogs::RETURN_SOURCE],
                'credit_note_reversal_id' => $existing[CustomerCreditNote::SOURCE] ?? null, 'replayed' => true];
        }

        // Partial returns share cumulative rounding and invoice allocations.
        if ($this->connection->table('trade_return_postings as later')->useWritePdo()
            ->join('journal_entries as cost', fn ($join) => $join->whereRaw('later.return_key::text = cost.source_id'))
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'cost.id')
            ->where('later.fulfilment_key', $return->fulfilmentKey)->where('later.order_kind', 'sales')
            ->where('cost.source_type', SalesDeliveryCogs::RETURN_SOURCE)->where('cost.kind', 'posting')
            ->where('cost.id', '>', $cost->entryId)->whereNull('undo.id')->first(['cost.id'])) {
            throw new DomainException('Reverse later returns first.');
        }
        if ($note) {
            $this->lockUnusedNote($return, $note);
        }
        $date = now('Asia/Dhaka')->format('Y-m-d');
        foreach ($journals as $journal) {
            $this->policy->authorizeJournalReversal($this->connection, $journal->entryId, $actor, $date, $reason);
        }
        $now = now('UTC');
        foreach ($stock as $movement) {
            if ($this->connection->table('stock_ledger_entries')->insertGetId([...$movement, 'recorded_at' => $now]) < 1) {
                throw new RuntimeException('Sales return stock reversal failed.');
            }
        }
        $writer = new SalesJournalWriter($this->connection);
        $costId = $writer->insert($cost->reverse($cost->entryId + 1, $key, $date, $actor, $reason), $now);
        $noteId = $note ? $writer->insert($note->reverse($note->entryId + 1, (string) Str::uuid(), $date, $actor, $reason), $now) : null;

        return ['cogs_reversal_id' => $costId, 'credit_note_reversal_id' => $noteId, 'replayed' => false];
    }

    private function original(object $row): PostedJournalEntry
    {
        $lines = [];
        foreach ($this->connection->table('journal_entry_lines')->useWritePdo()
            ->where('journal_entry_id', $row->id)->orderBy('line_number')->sharedLock()->get() as $line) {
            if ((int) $line->line_number !== count($lines) + 1) {
                throw new DomainException('Invalid journal sequence.');
            }
            $lines[] = (array) $line;
        }
        $journal = PostedJournalEntry::posting((int) $row->id, $row->entry_key, $row->source_type, $row->source_id,
            $row->posting_date, (int) $row->posted_by, $lines);
        if ($row->balanced_total_bdt !== $journal->balancedTotalBdt || ! hash_equals($row->request_hash, $journal->fingerprint())) {
            throw new DomainException('Return journal requires reconciliation.');
        }

        return $journal;
    }

    private function lockUnusedNote(TradeReturnDocument $return, PostedJournalEntry $note): void
    {
        $allocations = [];
        foreach ($note->lines as $line) {
            if ($line['customer_id'] !== null) {
                if ($line['customer_id'] !== $return->partyId || $line['side'] !== 'credit' || ! $line['invoice_key']) {
                    throw new DomainException('Invalid credit allocation.');
                }
                $allocations[$line['invoice_key']] = $line['account_id'];
            }
        }
        if (! $allocations) {
            throw new DomainException('Missing credit allocation.');
        }
        ksort($allocations, SORT_STRING);
        foreach ($allocations as $invoice => $account) {
            if (! $this->connection->table('sales_invoice_postings as p')->useWritePdo()
                ->join('sales_invoice_drafts as d', 'd.invoice_key', '=', 'p.invoice_key')
                ->where('p.invoice_key', $invoice)->where('p.customer_id', $return->partyId)
                ->where('p.warehouse_id', $return->warehouseId)->where('p.receivable_account_id', $account)
                ->where('d.delivery_key', $return->fulfilmentKey)->where('d.order_key', $return->orderKey)
                ->lockForUpdate()->first(['p.invoice_key'])) {
                throw new DomainException('Credit invoice scope mismatch.');
            }
        }
        if ($this->connection->table('journal_entries as used')->useWritePdo()
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'used.id')
            ->whereIn('used.source_type', [CustomerCreditApplication::SOURCE, CustomerCreditRefund::SOURCE])
            ->where('used.kind', 'posting')->where('used.source_id', 'like', $note->entryKey.':%')
            ->whereNull('undo.id')->first(['used.id'])) {
            throw new DomainException('Reverse active credit applications or refunds first.');
        }
    }

    /** @return list<array<string,mixed>> */
    private function stock(TradeReturnDocument $return, int $postedBy, int $actor, bool $replay): array
    {
        $rows = $this->connection->table('stock_ledger_entries')->useWritePdo()
            ->where('source_id', $return->returnKey)->whereIn('source_type', ['sales_return', self::STOCK])
            ->orderBy('id')->lockForUpdate()->get()->groupBy('source_type');
        $receipts = collect($rows->get('sales_return'))->keyBy('source_line');
        $issues = collect($rows->get(self::STOCK))->keyBy('source_line');
        if ($receipts->count() !== count($return->lines) || $issues->count() !== ($replay ? count($return->lines) : 0)) {
            throw new DomainException('Incomplete return stock history.');
        }
        $movements = $balances = [];
        foreach ($return->lines as $line) {
            $product = $line['product_id'];
            $reference = $line['order_line_key'];
            $receipt = new StockPostingRequest(StockMovementKind::Receipt, $postedBy, $product, $return->warehouseId,
                'sales_return', $return->returnKey, $reference, $line['quantity']);
            $issue = new StockPostingRequest(StockMovementKind::Issue, $actor, $product, $return->warehouseId,
                self::STOCK, $return->returnKey, $reference, $line['quantity']);
            $original = $receipts[$reference] ?? null;
            foreach ($replay ? [[$original, $receipt], [$issues[$reference] ?? null, $issue]] : [[$original, $receipt]] as [$row, $intent]) {
                if (! $row || $row->kind !== $intent->kind->value || (int) $row->warehouse_id !== $return->warehouseId
                    || (int) $row->product_id !== $product || (int) $row->actor_id !== $intent->actorId
                    || $row->quantity !== $intent->quantity->decimal() || ! hash_equals($intent->fingerprint(), $row->request_hash)) {
                    throw new DomainException('Stock journal scope mismatch.');
                }
            }
            if ($replay) {
                continue;
            }
            $history = $this->connection->table('stock_ledger_entries')->useWritePdo()
                ->where('warehouse_id', $return->warehouseId)->where('product_id', $product);
            if ((clone $history)->where('id', '>', $original->id)->whereIn('kind', ['issue', 'transfer_dispatch'])
                ->where('source_type', '<>', self::STOCK)->first(['id'])) {
                throw new DomainException('Subsequent stock consumption requires reconciliation.');
            }
            $before = $balances[$product] ?? StockQuantity::from($history->orderByDesc('id')->value('on_hand_after'), 18);
            $after = $balances[$product] = $before->minus($issue->quantity);
            $movements[] = [...$issue->identity(), 'actor_id' => $actor, 'product_id' => $product,
                'warehouse_id' => $return->warehouseId, 'destination_warehouse_id' => null, 'dispatch_id' => null,
                'request_hash' => $issue->fingerprint(), 'quantity' => $issue->quantity->decimal(),
                'on_hand_before' => $before->decimal(), 'on_hand_after' => $after->decimal()];
        }

        return $movements;
    }
}
