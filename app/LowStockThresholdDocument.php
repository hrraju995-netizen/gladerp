<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;
use InvalidArgumentException;

/**
 * Immutable per-warehouse minimum stock threshold definition with exact 6-decimal
 * precision and optimistic versioning.
 */
final readonly class LowStockThresholdDocument
{
    public const int QUANTITY_INTEGER_DIGITS = 18;

    private function __construct(
        public int $warehouseId,
        public int $productId,
        public string $minimumQuantity,
        public ?string $reorderTargetQuantity,
        public ?string $note,
        public bool $isActive,
        public int $version,
    ) {}

    public static function create(
        int $warehouseId,
        int $productId,
        string $minimumQuantity,
        ?string $reorderTargetQuantity = null,
        ?string $note = null,
    ): self {
        $normalized = self::normalizePayload(
            warehouseId: $warehouseId,
            productId: $productId,
            minimumQuantity: $minimumQuantity,
            reorderTargetQuantity: $reorderTargetQuantity,
            note: $note,
            isActive: true,
            version: 1,
        );

        return new self(
            warehouseId: $normalized['warehouse_id'],
            productId: $normalized['product_id'],
            minimumQuantity: $normalized['minimum_quantity'],
            reorderTargetQuantity: $normalized['reorder_target_quantity'],
            note: $normalized['note'],
            isActive: $normalized['is_active'],
            version: $normalized['version'],
        );
    }

    public function revise(
        int $expectedVersion,
        string $minimumQuantity,
        ?string $reorderTargetQuantity,
        ?string $note,
        bool $isActive,
    ): self {
        if ($expectedVersion < 1 || $expectedVersion !== $this->version) {
            throw new InvalidArgumentException('Low-stock threshold version conflict.');
        }

        if ($this->version >= 2147483647) {
            throw new InvalidArgumentException('Low-stock threshold version limit reached.');
        }

        $normalized = self::normalizePayload(
            warehouseId: $this->warehouseId,
            productId: $this->productId,
            minimumQuantity: $minimumQuantity,
            reorderTargetQuantity: $reorderTargetQuantity,
            note: $note,
            isActive: $isActive,
            version: $this->version + 1,
        );

        return new self(
            warehouseId: $normalized['warehouse_id'],
            productId: $normalized['product_id'],
            minimumQuantity: $normalized['minimum_quantity'],
            reorderTargetQuantity: $normalized['reorder_target_quantity'],
            note: $normalized['note'],
            isActive: $normalized['is_active'],
            version: $normalized['version'],
        );
    }

    /**
     * @param  array{
     *     warehouse_id?: mixed,
     *     product_id?: mixed,
     *     minimum_quantity?: mixed,
     *     reorder_target_quantity?: mixed,
     *     note?: mixed,
     *     is_active?: mixed,
     *     version?: mixed,
     * }  $data
     */
    public static function restore(array $data): self
    {
        if (
            ! isset($data['warehouse_id'])
            || ! is_int($data['warehouse_id'])
            || ! isset($data['product_id'])
            || ! is_int($data['product_id'])
            || ! isset($data['minimum_quantity'])
            || ! is_string($data['minimum_quantity'])
            || ! isset($data['is_active'])
            || ! is_bool($data['is_active'])
            || ! isset($data['version'])
            || ! is_int($data['version'])
        ) {
            throw new InvalidArgumentException('Stored low-stock threshold record is incomplete.');
        }

        $reorderTarget = null;
        if (array_key_exists('reorder_target_quantity', $data) && $data['reorder_target_quantity'] !== null) {
            if (! is_string($data['reorder_target_quantity'])) {
                throw new InvalidArgumentException('Stored reorder_target_quantity must be a decimal string or null.');
            }
            $reorderTarget = $data['reorder_target_quantity'];
        }

        $note = null;
        if (array_key_exists('note', $data) && $data['note'] !== null) {
            if (! is_string($data['note'])) {
                throw new InvalidArgumentException('Stored threshold note must be a string or null.');
            }
            $note = $data['note'];
        }

        $normalized = self::normalizePayload(
            warehouseId: $data['warehouse_id'],
            productId: $data['product_id'],
            minimumQuantity: $data['minimum_quantity'],
            reorderTargetQuantity: $reorderTarget,
            note: $note,
            isActive: $data['is_active'],
            version: $data['version'],
        );

        return new self(
            warehouseId: $normalized['warehouse_id'],
            productId: $normalized['product_id'],
            minimumQuantity: $normalized['minimum_quantity'],
            reorderTargetQuantity: $normalized['reorder_target_quantity'],
            note: $normalized['note'],
            isActive: $normalized['is_active'],
            version: $normalized['version'],
        );
    }

    /**
     * @return array{
     *     warehouse_id: int,
     *     product_id: int,
     *     minimum_quantity: string,
     *     reorder_target_quantity: ?string,
     *     note: ?string,
     *     is_active: bool,
     *     version: int,
     * }
     */
    public function snapshot(): array
    {
        return [
            'warehouse_id' => $this->warehouseId,
            'product_id' => $this->productId,
            'minimum_quantity' => $this->minimumQuantity,
            'reorder_target_quantity' => $this->reorderTargetQuantity,
            'note' => $this->note,
            'is_active' => $this->isActive,
            'version' => $this->version,
        ];
    }

    /**
     * @return array{
     *     warehouse_id: int,
     *     product_id: int,
     *     minimum_quantity: string,
     *     reorder_target_quantity: ?string,
     *     note: ?string,
     *     is_active: bool,
     *     version: int,
     * }
     */
    private static function normalizePayload(
        int $warehouseId,
        int $productId,
        string $minimumQuantity,
        ?string $reorderTargetQuantity,
        ?string $note,
        bool $isActive,
        int $version,
    ): array {
        if ($warehouseId < 1 || $productId < 1) {
            throw new InvalidArgumentException('Warehouse and product IDs must be positive integers.');
        }

        if ($version < 1 || $version > 2147483647) {
            throw new InvalidArgumentException('Low-stock threshold version must be a positive 32-bit integer.');
        }

        try {
            $minQty = StockQuantity::from($minimumQuantity, self::QUANTITY_INTEGER_DIGITS);
        } catch (DomainException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        if ($minQty->isZero()) {
            throw new InvalidArgumentException('Minimum low-stock threshold quantity must be greater than zero.');
        }

        $normalizedTarget = null;
        if ($reorderTargetQuantity !== null) {
            try {
                $targetQty = StockQuantity::from($reorderTargetQuantity, self::QUANTITY_INTEGER_DIGITS);
            } catch (DomainException $exception) {
                throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
            }

            if (BigDecimal::of($targetQty->decimal())->compareTo($minQty->decimal()) < 0) {
                throw new InvalidArgumentException('Reorder target quantity cannot be below minimum threshold quantity.');
            }
            $normalizedTarget = $targetQty->decimal();
        }

        $normalizedNote = null;
        if ($note !== null) {
            if (! TradeReturnDocument::validConditionNote($note)) {
                throw new InvalidArgumentException('Low-stock threshold note must be 1 to 250 visible non-control characters.');
            }
            $normalizedNote = $note;
        }

        return [
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
            'minimum_quantity' => $minQty->decimal(),
            'reorder_target_quantity' => $normalizedTarget,
            'note' => $normalizedNote,
            'is_active' => $isActive,
            'version' => $version,
        ];
    }
}
