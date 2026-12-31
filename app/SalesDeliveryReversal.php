<?php

declare(strict_types=1);

namespace App;

use DomainException;
use Illuminate\Database\Connection;
use RuntimeException;

/** Called with the order and delivery locked by TradeFulfilmentDraftService. */
final class SalesDeliveryReversal
{
    public const STOCK = 'delivery_reversal';

    public function __construct(private Connection $connection, private StockPostingAuthorization $stock, private FinancialPostingAuthorization $finance) {}

    /** @return array{journal_entry_id:int,replayed:bool} */
    public function post(TradeOrderDocument $order, TradeFulfilmentDraft $draft, int $actor, string $key, string $reason): array
    {
        $delivery = $draft->request->requestKey;
        if ($this->connection->transactionLevel() < 1 || $order->kind !== TradeOrderKind::Sales
            || $draft->state !== OrderApprovalState::Approved || ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Approved sales delivery and correction reason required.');
        }
        $audit = $this->connection->table('sales_delivery_postings')->useWritePdo()
            ->where('delivery_key', $delivery)->where('order_key', $order->orderKey)->lockForUpdate()->first();
        if (! $audit || (int) $audit->delivery_version !== $draft->version || ! hash_equals($audit->delivery_hash, $draft->request->fingerprint())) {
            throw new DomainException('Delivery audit mismatch.');
        }
        $products = array_unique(array_column($draft->request->lines, 'product_id'));
        sort($products, SORT_NUMERIC);
        foreach ($products as $product) {
            if (! $this->connection->table('products')->useWritePdo()->where('id', $product)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Delivery product unavailable.');
            }
        }
        $row = $this->connection->table('journal_entries')->useWritePdo()
            ->where('source_type', SalesDeliveryCogs::SOURCE)->where('source_id', $delivery)->where('kind', 'posting')->lockForUpdate()->first();
        if (! $row || (int) $row->posted_by !== (int) $audit->actor_id) {
            throw new DomainException('Original COGS posting required.');
        }
        $writer = new SalesJournalWriter($this->connection);
        $original = $writer->original($row);
        $existing = $this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $row->id)->lockForUpdate()->first();
        $date = $existing->posting_date ?? now('Asia/Dhaka')->format('Y-m-d');
        $journal = $original->reverse((int) ($existing->id ?? ($original->entryId + 1)), $key, $date, $actor, $reason);
        if ($existing && ((int) $existing->posted_by !== $actor || ! hash_equals($existing->request_hash, $journal->fingerprint()))) {
            throw new DomainException('Conflicting delivery correction.');
        }

        $ledger = $this->connection->table('stock_ledger_entries')->useWritePdo();
        $history = (clone $ledger)->where('source_id', $delivery)->whereIn('source_type', ['delivery', self::STOCK])
            ->orderByDesc('id')->lockForUpdate()->get()->groupBy('source_type');
        $issues = collect($history->get('delivery'));
        $receipts = collect($history->get(self::STOCK))->keyBy('source_line');
        $lines = array_column($draft->request->lines, null, 'order_line_key');
        if ($issues->count() !== count($lines) || $receipts->count() !== ($existing ? count($lines) : 0)) {
            throw new DomainException('Incomplete delivery ledger.');
        }
        $movements = [];
        foreach ($issues as $issue) {
            $line = $lines[$issue->source_line] ?? throw new DomainException('Unexpected delivery line.');
            unset($lines[$issue->source_line]);
            $product = $line['product_id'];
            $issued = new StockPostingRequest(StockMovementKind::Issue, (int) $audit->actor_id, $product, $order->warehouseId,
                'delivery', $delivery, $issue->source_line, $line['quantity']);
            $receipt = new StockPostingRequest(StockMovementKind::Receipt, $actor, $product, $order->warehouseId,
                self::STOCK, $delivery, $issue->source_line, $line['quantity']);
            $this->stock->authorize($this->connection, $receipt);
            foreach ($existing ? [[$issue, $issued], [$receipts[$issue->source_line] ?? null, $receipt]] : [[$issue, $issued]] as [$stored, $intent]) {
                if (! $stored || $stored->kind !== $intent->kind->value || (int) $stored->warehouse_id !== $order->warehouseId
                    || (int) $stored->product_id !== $product || (int) $stored->actor_id !== $intent->actorId
                    || $stored->quantity !== $intent->quantity->decimal() || ! hash_equals($intent->fingerprint(), $stored->request_hash)) {
                    throw new DomainException('Delivery movement mismatch.');
                }
            }
            $movements[] = [...$receipt->identity(), 'warehouse_id' => $order->warehouseId, 'actor_id' => $actor,
                'product_id' => $product, 'request_hash' => $receipt->fingerprint(), 'quantity' => $receipt->quantity->decimal(),
                'on_hand_before' => $issue->on_hand_after, 'on_hand_after' => $issue->on_hand_before];
        }
        if ($existing) {
            return ['journal_entry_id' => (int) $existing->id, 'replayed' => true];
        }
        $this->assertIndependent($delivery, $order->warehouseId, $products, (int) $issues->last()->id);
        $this->finance->authorizeJournalReversal($this->connection, $original->entryId, $actor, $date, $reason);
        $now = now('UTC');
        foreach ($movements as $movement) {
            if (! (clone $ledger)->insert([...$movement, 'recorded_at' => $now])) {
                throw new RuntimeException('Failed to restore delivery stock.');
            }
        }

        return ['journal_entry_id' => $writer->insert($journal, $now), 'replayed' => false];
    }

    /** @param list<int> $products */
    private function assertIndependent(string $delivery, int $warehouse, array $products, int $firstIssue): void
    {
        $invoice = $this->connection->table('sales_invoice_drafts as d')->useWritePdo()
            ->leftJoin('sales_invoice_postings as p', 'p.invoice_key', '=', 'd.invoice_key')
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'p.journal_entry_id')
            ->where('d.delivery_key', $delivery)->whereNull('undo.id')->first(['d.invoice_key']);
        $returns = $this->connection->table('trade_return_drafts as r')->useWritePdo()
            ->where('r.fulfilment_key', $delivery)->where('r.order_kind', 'sales')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('stock_ledger_entries as undo')
                ->where('undo.source_type', SalesReturnReversal::STOCK)->whereRaw('undo.source_id = r.return_key::text'))
            ->first(['r.return_key']);
        if ($invoice || $returns) {
            throw new DomainException('Resolve linked invoices and returns first.');
        }
        $later = $this->connection->table('stock_ledger_entries')->useWritePdo()->where('warehouse_id', $warehouse)
            ->whereIn('product_id', $products)->where('id', '>', $firstIssue)
            ->whereNot(fn ($q) => $q->where('source_type', 'delivery')->where('source_id', $delivery))
            ->whereNot(fn ($q) => $q->whereIn('source_type', ['sales_return', SalesReturnReversal::STOCK])
                ->whereIn('source_id', $this->connection->table('trade_return_postings')->selectRaw('return_key::text')
                    ->where('fulfilment_key', $delivery)->where('order_kind', 'sales')))
            ->first(['id']);
        if ($later) {
            throw new DomainException('Later movements require stock reconciliation.');
        }
    }
}
