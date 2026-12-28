<?php

declare(strict_types=1);

namespace App;

use DomainException;

/** Pure immutable calculation, not a posting, authorization or persistence service. */
final readonly class StockTransferBalance
{
    private function __construct(
        public int $productId,
        public int $sourceWarehouseId,
        public int $destinationWarehouseId,
        public StockQuantity $dispatched,
        public StockQuantity $received,
        public StockQuantity $sourceAfterDispatch,
    ) {}

    public static function dispatch(
        int $productId,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        StockQuantity $sourceOnHand,
        StockQuantity $quantity,
    ): self {
        if ($productId < 1 || $sourceWarehouseId < 1 || $destinationWarehouseId < 1
            || $sourceWarehouseId === $destinationWarehouseId || $quantity->isZero()) {
            throw new DomainException('Invalid transfer identity or dispatch quantity.');
        }

        return new self(
            $productId, $sourceWarehouseId, $destinationWarehouseId,
            $quantity, StockQuantity::from('0', $quantity->integerDigits), $sourceOnHand->minus($quantity),
        );
    }

    public function inTransit(): StockQuantity
    {
        return $this->dispatched->minus($this->received);
    }

    /** @return array{transfer: self, destination_on_hand: StockQuantity} */
    public function receive(int $productId, int $warehouseId, StockQuantity $quantity, StockQuantity $destinationOnHand): array
    {
        if ($productId !== $this->productId || $warehouseId !== $this->destinationWarehouseId || $quantity->isZero()) {
            throw new DomainException('Invalid receipt identity or quantity.');
        }
        $this->inTransit()->minus($quantity);
        $destination = $destinationOnHand->plus($quantity);
        $next = new self(
            $this->productId, $this->sourceWarehouseId, $this->destinationWarehouseId,
            $this->dispatched, $this->received->plus($quantity), $this->sourceAfterDispatch,
        );

        return ['transfer' => $next, 'destination_on_hand' => $destination];
    }
}
