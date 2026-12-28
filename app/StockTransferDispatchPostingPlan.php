<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Quantity and ledger projection for Stage 1 Stock Transfer Dispatch.
 * A posting adapter must authorize via StockPostingAuthorization, lock warehouses,
 * products, transfer header and stock ledger, and commit entries and audit atomically.
 */
final readonly class StockTransferDispatchPostingPlan
{
    /**
     * @param  list<StockPostingRequest>  $entries
     */
    private function __construct(
        public array $entries,
        public bool $replayed,
    ) {}

    /**
     * @param  array<string, string>  $postedHashes  Complete line-key/fingerprint map for this dispatch's ledger identity.
     */
    public static function prepare(
        StockTransferDocument $transfer,
        int $expectedVersion,
        int $actorId,
        array $postedHashes,
    ): self {
        if ($actorId < 1
            || $transfer->workflow->state !== OrderApprovalState::Approved
            || $transfer->workflow->version !== $expectedVersion) {
            throw new DomainException('Posting requires the current approved Stock Transfer.');
        }

        $replayed = $postedHashes !== [];
        if ($replayed && count($postedHashes) !== count($transfer->lines)) {
            throw new DomainException('Incomplete stock transfer dispatch posting requires reconciliation.');
        }

        $entries = [];
        foreach ($transfer->lines as $line) {
            $key = $line['line_key'];
            $entry = new StockPostingRequest(
                StockMovementKind::TransferDispatch,
                $actorId,
                $line['product_id'],
                $transfer->sourceWarehouseId,
                'stock_transfer_dispatch',
                $transfer->transferKey,
                $key,
                $line['quantity'],
                $transfer->destinationWarehouseId,
                null,
            );
            if ($replayed) {
                if (! is_string($postedHashes[$key] ?? null) || ! hash_equals($entry->fingerprint(), $postedHashes[$key])) {
                    throw new DomainException('Conflicting stock transfer dispatch posting requires reconciliation.');
                }
            } else {
                $entries[] = $entry;
            }
        }

        return new self($entries, $replayed);
    }
}
