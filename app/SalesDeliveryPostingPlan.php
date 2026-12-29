<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Quantity projection for Sales Delivery stock-issue posting. A posting adapter must
 * authorize (including Q35 eligibility and costing checks) and lock the order, delivery
 * and stock ledger before deriving these inputs, and commit plan and audit atomically.
 */
final readonly class SalesDeliveryPostingPlan
{
    /**
     * @param  list<StockPostingRequest>  $entries
     * @param  array<string, string>  $remainingByOrderLine
     */
    private function __construct(
        public array $entries,
        public array $remainingByOrderLine,
        public bool $replayed,
        public ?int $journalEntryId = null,
        public ?string $cogsBdt = null,
    ) {}

    public function withJournal(int $entryId, string $amount): self
    {
        return new self($this->entries, $this->remainingByOrderLine, $this->replayed, $entryId, $amount);
    }

    /**
     * @param  array<string, string>  $deliveredByOrderLine  Effective totals, including any prior posting of this delivery.
     * @param  array<string, string>  $postedHashes  Complete line-key/fingerprint map for this delivery's ledger identity.
     */
    public static function prepare(
        TradeOrderDocument $order,
        TradeFulfilmentDraft $delivery,
        int $expectedVersion,
        int $actorId,
        array $deliveredByOrderLine,
        array $postedHashes,
    ): self {
        $request = $delivery->request;
        if ($request->orderKind !== TradeOrderKind::Sales
            || $delivery->state !== OrderApprovalState::Approved
            || $delivery->version !== $expectedVersion) {
            throw new DomainException('Posting requires the current approved Sales Delivery.');
        }
        $replayed = $postedHashes !== [];
        if ($replayed && count($postedHashes) !== count($request->lines)) {
            throw new DomainException('Incomplete delivery posting requires reconciliation.');
        }

        $entries = [];
        foreach ($request->lines as $line) {
            $key = $line['order_line_key'];
            $entry = new StockPostingRequest(
                StockMovementKind::Issue,
                $actorId,
                $line['product_id'],
                $request->warehouseId,
                'delivery',
                $request->requestKey,
                $key,
                $line['quantity'],
            );
            if ($replayed) {
                if (! is_string($postedHashes[$key] ?? null) || ! hash_equals($entry->fingerprint(), $postedHashes[$key])) {
                    throw new DomainException('Conflicting delivery posting requires reconciliation.');
                }
                $deliveredByOrderLine[$key] = StockQuantity::from($deliveredByOrderLine[$key] ?? null, 18)
                    ->minus($entry->quantity)->decimal();
            } else {
                $entries[] = $entry;
            }
        }

        return new self($entries, $request->remainingAfter($order, $deliveredByOrderLine), $replayed);
    }
}
