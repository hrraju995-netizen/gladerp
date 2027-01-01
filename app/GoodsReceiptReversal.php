<?php

declare(strict_types=1);

namespace App;

use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/** Runs inside the locked order and fulfilment transaction. */
final class GoodsReceiptReversal
{
    public const STOCK = 'goods_receipt_reversal';

    public function __construct(private Connection $connection, private StockPostingAuthorization $stock, private FinancialPostingAuthorization $finance, private Gate $gate, private Closure $candidates, private ?array $correction = null) {}

    /** @return array{journal_ids:array<string,int>,detached_bill_keys:list<string>,review_orders:array<string,string>,replayed:bool} */
    public function post(TradeOrderDocument $order, TradeFulfilmentDraft $draft, int $actor, string $key, string $reason, ?string $replacement = null): array
    {
        if ($this->connection->transactionLevel() < 1 || $order->kind !== TradeOrderKind::Purchase
            || $draft->state !== OrderApprovalState::Approved || ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('An approved receipt and a reason are required.');
        }
        $receipt = $draft->request->requestKey;
        $audit = $this->connection->table('goods_receipt_postings')->useWritePdo()
            ->where('receipt_key', $receipt)->where('order_key', $order->orderKey)->lockForUpdate()->first();
        if (! $audit || (int) $audit->receipt_version !== $draft->version || ! hash_equals($audit->receipt_hash, $draft->request->fingerprint())) {
            throw new DomainException('Receipt posting mismatch.');
        }
        $prior = $this->connection->table('goods_receipt_reversals')->useWritePdo()
            ->where('receipt_key', $receipt)->lockForUpdate()->first();
        if ($prior && ($prior->reversal_key !== $key || $prior->reversal_reason !== $reason || (int) $prior->actor_id !== $actor)) {
            throw new DomainException('Conflicting receipt reversal.');
        }
        $movements = $this->movements($order, $draft, (int) $audit->actor_id, $actor, $prior !== null);
        if ($prior) {
            $ids = json_decode($prior->journal_ids, true, 512, JSON_THROW_ON_ERROR);
            foreach ($ids as $bill => $id) {
                if (! $this->connection->table('journal_entries')->useWritePdo()->where('id', $id)
                    ->where('posted_by', $actor)->where('posting_date', $prior->posting_date)
                    ->where(fn ($q) => $q->where(fn ($full) => $full->where('kind', 'reversal')->where('source_type', 'supplier_bill')->where('source_id', $bill)->where('reversal_reason', $reason))
                        ->orWhere(fn ($part) => $part->where('kind', 'posting')->where('source_type', SupplierDebitNote::RECEIPT_ADJUSTMENT)->where('source_id', $bill.':'.$receipt)))
                    ->first(['id'])) {
                    throw new DomainException('Missing bill correction.');
                }
            }

            $detached = json_decode($prior->detached_drafts ?? '[]', true, 512, JSON_THROW_ON_ERROR);

            $previous = array_values($detached)[0] ?? [];
            $saved = $previous['correction'] ?? null;
            $requested = $this->correction;
            if ($saved !== null && $requested !== null) {
                ksort($saved['charges']);
                ksort($requested['charges']);
                ksort($saved);
                ksort($requested);
            }
            if (($previous['replacement_allocation_key'] ?? null) !== $replacement || $saved !== $requested) {
                throw new DomainException('Conflicting replacement allocation.');
            }

            return ['journal_ids' => $ids, 'detached_bill_keys' => array_keys($detached), 'review_orders' => $this->reviewOrders($detached), 'replayed' => true];
        }
        $date = now('Asia/Dhaka')->format('Y-m-d');
        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($date, $locks);
        if ($this->connection->table('trade_return_postings as t')->useWritePdo()
            ->leftJoin('purchase_return_reversals as undo', 'undo.return_key', '=', 't.return_key')
            ->where('t.fulfilment_key', $receipt)->where('t.order_kind', 'purchase')->whereNull('undo.return_key')->first(['t.return_key'])) {
            throw new DomainException('Reverse purchase returns first.');
        }
        $writer = new SalesJournalWriter($this->connection);
        [$journals,$detached] = $this->correctBills($order, $receipt, $writer, $actor, $date, $reason, $replacement);
        $now = now('UTC');
        foreach ($movements as $movement) {
            if (! $this->connection->table('stock_ledger_entries')->insert([...$movement, 'recorded_at' => $now])) {
                throw new RuntimeException('Receipt stock correction failed.');
            }
        }
        $ids = [];
        foreach ($journals as $bill => $journal) {
            $ids[$bill] = $writer->insert($journal, $now);
        }
        if (! $this->connection->table('goods_receipt_reversals')->insert([
            'receipt_key' => $receipt, 'reversal_key' => $key, 'actor_id' => $actor, 'posting_date' => $date,
            'detached_drafts' => json_encode($detached, JSON_THROW_ON_ERROR),
            'reversal_reason' => $reason, 'journal_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'recorded_at' => $now,
        ])) {
            throw new RuntimeException('Receipt reversal audit failed.');
        }

        return ['journal_ids' => $ids, 'detached_bill_keys' => array_keys($detached), 'review_orders' => $this->reviewOrders($detached), 'replayed' => false];
    }

    /** @return array<string,string> */
    private function reviewOrders(array $detached): array
    {
        $orders = [];
        foreach ($detached as $bill => $audit) {
            if (isset($audit['review_order_key'])) {
                $orders[$bill] = $audit['review_order_key'];
            }
        }

        return $orders;
    }

    /** @return array{array<string,PostedJournalEntry>,array<string,array<string,mixed>>} */
    private function correctBills(TradeOrderDocument $order, string $receipt, SalesJournalWriter $writer, int $actor, string $date, string $reason, ?string $replacement): array
    {
        $this->connection->table('supplier_bill_allocations')->useWritePdo()
            ->where('receipt_key', $receipt)->orderBy('allocation_key')->lockForUpdate()->get(['allocation_key']);
        $links = $this->connection->table('supplier_bill_draft_receipts as link')->useWritePdo()
            ->join('supplier_bill_drafts as d', 'd.bill_key', '=', 'link.bill_key')
            ->where('link.receipt_key', $receipt)->orderBy('d.bill_key')->lockForUpdate()->get(['d.bill_key', 'd.supplier_id', 'd.warehouse_id', 'd.actor_id', 'd.state', 'd.submitted_at', 'd.submitted_by', 'd.submitted_hash', 'd.approved_by', 'd.approved_at', 'd.correction_charges', 'link.allocation_key']);
        if ($replacement !== null && ($links->count() !== 1 || $links->first()->state !== 'approved')) {
            throw new DomainException('Replacement requires one approved unposted bill.');
        }
        if ($this->correction !== null && ($replacement === null || $links->first()->bill_key !== $this->correction['bill_key'])) {
            throw new DomainException('Charge correction requires the selected bill and replacement.');
        }
        $journals = $detached = [];
        foreach ($links as $link) {
            $bill = $link->bill_key;
            if ((int) $link->supplier_id !== $order->partyId || (int) $link->warehouse_id !== $order->warehouseId) {
                throw new DomainException('Supplier bill scope mismatch.');
            }
            $posting = $this->connection->table('supplier_bill_postings')->useWritePdo()->where('bill_key', $bill)->lockForUpdate()->first();
            if ($posting && $replacement !== null) {
                throw new DomainException('Posted bill allocations cannot be replaced.');
            }
            if ($posting && $this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $posting->journal_entry_id)->first(['id'])) {
                continue;
            }
            $remaining = $this->connection->table('supplier_bill_draft_receipts as other')->useWritePdo()
                ->leftJoin('goods_receipt_postings as original', 'original.receipt_key', '=', 'other.receipt_key')
                ->where('other.bill_key', $bill)->where('other.receipt_key', '<>', $receipt)
                ->orderBy('other.receipt_key')->first(['other.receipt_key', 'original.order_key']);
            $shared = $remaining !== null;
            if (! $posting) {
                if ($link->state !== 'approved' && isset($link->correction_charges)) {
                    throw new DomainException('Complete the pending charge review before another reversal.');
                }
                if (! $shared && $link->state === 'approved' && $replacement === null) {
                    throw new DomainException('The only receipt requires a replacement allocation.');
                }
                if ($shared || $replacement !== null) {
                    $detached[$bill] = $this->detachDraft($link, $receipt, $actor, $replacement);
                    if ($link->state === 'approved') {
                        $detached[$bill]['review_order_key'] = $replacement !== null ? $order->orderKey : $remaining->order_key;
                    }
                }

                continue;
            }
            $row = $this->connection->table('journal_entries')->useWritePdo()->where('id', $posting->journal_entry_id)
                ->where('kind', 'posting')->where('source_type', 'supplier_bill')->where('source_id', $bill)->lockForUpdate()->first();
            if (! $row || (int) $posting->supplier_id !== $order->partyId || (int) $posting->warehouse_id !== $order->warehouseId
                || $posting->posting_date !== $row->posting_date || (int) $posting->posted_by !== (int) $row->posted_by) {
                throw new DomainException('Original bill journal mismatch.');
            }
            $journal = $writer->original($row);
            $ap = $journal->lines[array_key_last($journal->lines)];
            if ($ap['side'] !== 'credit' || $ap['supplier_id'] !== $order->partyId || $ap['bill_key'] !== $bill
                || $ap['account_id'] !== (int) $posting->payable_account_id || $ap['amount_bdt'] !== $posting->payable_bdt
                || $journal->lines[0]['account_id'] !== (int) $posting->debit_account_id || $journal->lines[0]['side'] !== 'debit') {
                throw new DomainException('Supplier bill accounts mismatch.');
            }
            if ($this->connection->table('journal_entry_lines as ap')->useWritePdo()
                ->join('journal_entries as j', 'j.id', '=', 'ap.journal_entry_id')
                ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'j.id')
                ->where('ap.bill_key', $bill)->where('j.kind', 'posting')->where('j.id', '<>', $journal->entryId)
                ->where('j.source_type', '<>', SupplierDebitNote::RECEIPT_ADJUSTMENT)
                ->whereNull('undo.id')->first(['j.id'])) {
                throw new DomainException('Reverse active supplier settlements first.');
            }
            $this->finance->authorizeJournalReversal($this->connection, $journal->entryId, $actor, $date, $reason);
            $journals[$bill] = $shared
                ? (new SupplierDebitNote($this->connection))->receiptAdjustment($posting, $journal, $receipt, $date, $actor)
                : $journal->reverse($journal->entryId + 1, (string) Str::uuid(), $date, $actor, $reason);
        }

        return [$journals, $detached];
    }

    /** @return array<string,mixed> */
    private function detachDraft(object $link, string $receipt, int $actor, ?string $replacement): array
    {
        $approved = $link->state === 'approved';
        if (! in_array($link->state, ['draft', 'submitted', 'approved'], true) || (int) $link->actor_id !== $actor
            || ($link->state !== 'draft' && (int) $link->submitted_by !== $actor)
            || ($approved && (empty($link->approved_at) || empty($link->approved_by) || (int) $link->approved_by === $actor
                || empty($link->submitted_at) || ! preg_match('/\A[a-f0-9]{64}\z/', $link->submitted_hash ?? '')))) {
            throw new DomainException('Invalid bill ownership or approval history.');
        }
        $this->gate->authorize('purchase.fulfilments.allocate_bill');
        $payables = $this->connection->table('supplier_bill_payables')->useWritePdo()->where('bill_key', $link->bill_key);
        $payable = (clone $payables)->lockForUpdate()->first();
        if ($payable && ! $approved) {
            throw new DomainException('A finalized bill cannot be edited.');
        }
        if ($link->state !== 'draft') {
            $this->gate->authorize('purchase.fulfilments.submit_bill');
            if ($approved) {
                $this->gate->authorize('purchase.fulfilments.return_bill');
                if ($replacement !== null) {
                    $source = ($this->candidates)($link->bill_key)->where('a.allocation_key', $replacement)
                        ->lock('for update of a')->first(['a.receipt_key', 'a.allocation_key']);
                    if (! $source) {
                        throw new DomainException('Replacement allocation is unavailable.');
                    }
                }
                if ($payable) {
                    $this->gate->authorize('purchase.fulfilments.determine_bill_payable');
                    if ((int) $payable->supplier_id !== (int) $link->supplier_id || (int) $payable->warehouse_id !== (int) $link->warehouse_id
                        || ! hash_equals($link->submitted_hash, $payable->approved_bill_hash)
                        || $this->connection->table('journal_entry_lines')->useWritePdo()->where('bill_key', $link->bill_key)->first(['bill_key'])
                        || $payables->where('approved_bill_hash', $link->submitted_hash)->delete() !== 1) {
                        throw new DomainException('Cannot invalidate this payable.');
                    }
                }
            }
            if ($this->connection->table('supplier_bill_drafts')->where('bill_key', $link->bill_key)
                ->where('state', $link->state)->where('actor_id', $actor)->where('submitted_by', $actor)
                ->where('submitted_hash', $link->submitted_hash)
                ->update(['state' => 'draft', 'approved_by' => null, 'approved_at' => null, 'submitted_by' => null, 'submitted_at' => null, 'submitted_hash' => null,
                    'correction_charges' => $this->correction === null ? null : json_encode($this->correction['charges'], JSON_THROW_ON_ERROR)]) !== 1) {
                throw new RuntimeException('Bill review changed during correction.');
            }
        }
        if ($this->connection->table('supplier_bill_draft_receipts')->where('bill_key', $link->bill_key)
            ->where('receipt_key', $receipt)->where('allocation_key', $link->allocation_key)->delete() !== 1) {
            throw new RuntimeException('Bill receipt link changed during correction.');
        }

        if (isset($source) && ! $this->connection->table('supplier_bill_draft_receipts')->insert([
            'bill_key' => $link->bill_key, 'receipt_key' => $source->receipt_key, 'allocation_key' => $source->allocation_key,
        ])) {
            throw new RuntimeException('Replacement receipt was not stored.');
        }

        return ['allocation_key' => $link->allocation_key, 'state' => $link->state,
            'approved_by' => $link->approved_by ?? null, 'approved_at' => $link->approved_at ?? null, 'prior_payable' => $payable,
            'correction' => $this->correction, 'prior_correction_charges' => $link->correction_charges ?? null,
            'replacement_allocation_key' => $replacement, 'replacement_receipt_key' => $source->receipt_key ?? null,
            'submitted_by' => $link->submitted_by === null ? null : (int) $link->submitted_by,
            'submitted_at' => $link->submitted_at, 'submitted_hash' => $link->submitted_hash];
    }

    /** @return list<array<string,mixed>> */
    private function movements(TradeOrderDocument $order, TradeFulfilmentDraft $draft, int $postedBy, int $actor, bool $replay): array
    {
        $receipt = $draft->request->requestKey;
        $lines = array_column($draft->request->lines, null, 'order_line_key');
        $products = array_unique(array_column($lines, 'product_id'));
        sort($products, SORT_NUMERIC);
        foreach ($products as $product) {
            if (! $this->connection->table('products')->useWritePdo()->where('id', $product)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Receipt product unavailable.');
            }
        }
        $ledger = $this->connection->table('stock_ledger_entries')->useWritePdo();
        $rows = (clone $ledger)->where('source_id', $receipt)->whereIn('source_type', ['goods_receipt', self::STOCK])->orderByDesc('id')->lockForUpdate()->get();
        $originals = $rows->where('source_type', 'goods_receipt');
        $issues = $rows->where('source_type', self::STOCK)->keyBy('source_line');
        if ($originals->count() !== count($lines) || $issues->count() !== ($replay ? count($lines) : 0) || $rows->count() !== $originals->count() + $issues->count()) {
            throw new DomainException('Incomplete receipt ledger.');
        }
        $balances = $movements = [];
        foreach ($originals as $row) {
            $reference = $row->source_line;
            $line = $lines[$reference] ?? throw new DomainException('Unexpected receipt line.');
            unset($lines[$reference]);
            $product = $line['product_id'];
            $original = new StockPostingRequest(StockMovementKind::Receipt, $postedBy, $product, $order->warehouseId, 'goods_receipt', $receipt, $reference, $line['quantity']);
            $issue = new StockPostingRequest(StockMovementKind::Issue, $actor, $product, $order->warehouseId, self::STOCK, $receipt, $reference, $line['quantity']);
            $this->stock->authorize($this->connection, $issue);
            foreach ($replay ? [[$row, $original], [$issues[$reference] ?? null, $issue]] : [[$row, $original]] as [$stored,$intent]) {
                if (! $stored || $stored->kind !== $intent->kind->value || (int) $stored->warehouse_id !== $order->warehouseId
                    || (int) $stored->product_id !== $product || (int) $stored->actor_id !== $intent->actorId
                    || $stored->quantity !== $intent->quantity->decimal() || ! hash_equals($intent->fingerprint(), $stored->request_hash)) {
                    throw new DomainException('Receipt stock mismatch.');
                }
            }
            if ($replay) {
                continue;
            }
            $history = (clone $ledger)->where('warehouse_id', $order->warehouseId)->where('product_id', $product);
            if ((clone $history)->where('id', '>', $row->id)
                ->whereNot(fn ($q) => $q->where('source_type', 'goods_receipt')->where('kind', 'receipt'))
                ->whereNot(fn ($q) => $q->whereIn('source_type', ['purchase_return', PurchaseReturnReversal::STOCK])
                    ->whereIn('source_id', $this->connection->table('purchase_return_reversals')->selectRaw('return_key::text')))
                ->whereNot(fn ($q) => $q->whereIn('source_type', ['goods_receipt', self::STOCK])
                    ->whereIn('source_id', $this->connection->table('goods_receipt_reversals')->selectRaw('receipt_key::text')))
                ->first(['id'])) {
                throw new DomainException('Later stock movements require reconciliation.');
            }
            $before = $balances[$product] ?? StockQuantity::from($history->orderByDesc('id')->value('on_hand_after'), 18);
            $after = $balances[$product] = $before->minus($issue->quantity);
            if (StockQuantity::from($row->on_hand_before, 18)->plus($issue->quantity)->decimal() !== $row->on_hand_after) {
                throw new DomainException('Receipt balance mismatch.');
            }
            $movements[] = [...$issue->identity(), 'actor_id' => $actor, 'product_id' => $product, 'warehouse_id' => $order->warehouseId,
                'quantity' => $issue->quantity->decimal(), 'request_hash' => $issue->fingerprint(), 'on_hand_before' => $before->decimal(), 'on_hand_after' => $after->decimal()];
        }

        return $movements;
    }
}
