<?php

declare(strict_types=1);

namespace App;

use DomainException;

/** An untrusted intent, never evidence of document approval or permission. */
final readonly class StockPostingRequest
{
    public StockQuantity $quantity;

    public function __construct(
        public StockMovementKind $kind,
        public int $actorId,
        public int $productId,
        public int $warehouseId,
        public string $sourceType,
        public string $sourceId,
        public string $sourceLine,
        string $quantity,
        public ?int $destinationWarehouseId = null,
        public ?int $dispatchId = null,
    ) {
        if ($actorId < 1 || $productId < 1 || $warehouseId < 1) {
            throw new DomainException('Invalid stock posting identity.');
        }
        foreach ([$sourceType, $sourceId, $sourceLine] as $reference) {
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}\z/', $reference) !== 1) {
                throw new DomainException('Invalid stock source reference.');
            }
        }
        $this->quantity = StockQuantity::from($quantity, 18);
        if ($this->quantity->isZero()) {
            throw new DomainException('Stock movement must be positive.');
        }
        if ($kind === StockMovementKind::TransferDispatch) {
            if ($destinationWarehouseId === null || $destinationWarehouseId < 1 || $destinationWarehouseId === $warehouseId || $dispatchId !== null) {
                throw new DomainException('Invalid transfer dispatch.');
            }
        } elseif ($kind === StockMovementKind::TransferReceipt) {
            if ($dispatchId === null || $dispatchId < 1 || $destinationWarehouseId !== null) {
                throw new DomainException('Invalid transfer receipt.');
            }
        } elseif ($destinationWarehouseId !== null || $dispatchId !== null) {
            throw new DomainException('Unexpected transfer reference.');
        }
    }

    /** Stable source identity must be independently verified against the approved document. @return array<string, string> */
    public function identity(): array
    {
        return ['source_type' => $this->sourceType, 'source_id' => $this->sourceId, 'source_line' => $this->sourceLine, 'kind' => $this->kind->value];
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            ...$this->identity(), 'actor_id' => $this->actorId, 'product_id' => $this->productId,
            'warehouse_id' => $this->warehouseId, 'quantity' => $this->quantity->decimal(),
            'destination_warehouse_id' => $this->destinationWarehouseId, 'dispatch_id' => $this->dispatchId,
        ], JSON_THROW_ON_ERROR));
    }
}
