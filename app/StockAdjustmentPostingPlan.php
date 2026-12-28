<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Quantity and stock-ledger projection for approved Stock Adjustments & Damages.
 * Enforces exact replay verification without double-counting ledger adjustments.
 */
final readonly class StockAdjustmentPostingPlan
{
    /**
     * @param  list<StockPostingRequest>  $entries
     */
    private function __construct(
        public array $entries,
        public bool $replayed,
    ) {}

    /**
     * @param  array<string, string>  $postedHashes  Complete line-key/fingerprint map for this adjustment's ledger identity.
     */
    public static function prepare(
        StockAdjustmentDocument $adjustment,
        int $expectedVersion,
        int $actorId,
        array $postedHashes,
    ): self {
        if ($actorId < 1
            || $adjustment->workflow->state !== OrderApprovalState::Approved
            || $adjustment->workflow->version !== $expectedVersion) {
            throw new DomainException('Posting requires the current approved Stock Adjustment.');
        }

        $replayed = $postedHashes !== [];
        if ($replayed && count($postedHashes) !== count($adjustment->lines)) {
            throw new DomainException('Incomplete stock adjustment posting requires reconciliation.');
        }

        $movementKind = $adjustment->adjustmentKind->movementKind();
        $sourceType = $adjustment->adjustmentKind->sourceType();
        $entries = [];

        foreach ($adjustment->lines as $line) {
            $key = $line['line_key'];
            $entry = new StockPostingRequest(
                $movementKind,
                $actorId,
                $line['product_id'],
                $adjustment->warehouseId,
                $sourceType,
                $adjustment->adjustmentKey,
                $key,
                $line['quantity'],
                null,
                null,
            );
            if ($replayed) {
                if (! is_string($postedHashes[$key] ?? null) || ! hash_equals($entry->fingerprint(), $postedHashes[$key])) {
                    throw new DomainException('Conflicting stock adjustment posting requires reconciliation.');
                }
            } else {
                $entries[] = $entry;
            }
        }

        return new self($entries, $replayed);
    }
}
