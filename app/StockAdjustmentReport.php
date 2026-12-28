<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;
use stdClass;

/**
 * Exact-decimal Warehouse Stock Adjustment & Damage Register derived from posted
 * stock_ledger_entries and their verified stock_adjustment_drafts metadata.
 */
final class StockAdjustmentReport
{
    /**
     * Derive per-product adjustment/damage totals and ordered ledger movements for a single warehouse.
     *
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @param  array<string, array{adjustment_kind: string, adjustment_date: string, reason: string, evidence_reference: string}>  $adjustmentsByKey
     * @param  iterable<array<string, mixed>|stdClass>  $ledgerEntries
     * @return array{
     *     warehouse_id: int,
     *     total_entries: int,
     *     damage_entries_count: int,
     *     outbound_adjustment_count: int,
     *     inbound_adjustment_count: int,
     *     products: list<array{
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         total_damage_out: string,
     *         total_other_out: string,
     *         total_in: string,
     *         net_direction: string,
     *         net_quantity: string
     *     }>,
     *     entries: list<array{
     *         entry_id: int,
     *         adjustment_key: string,
     *         line_key: string,
     *         adjustment_kind: string,
     *         adjustment_date: string,
     *         reason: string,
     *         evidence_reference: string,
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         direction: string,
     *         quantity: string,
     *         on_hand_before: string,
     *         on_hand_after: string,
     *         recorded_at: string
     *     }>
     * }
     */
    public static function warehouseAdjustmentRegister(
        int $warehouseId,
        array $productsById,
        array $adjustmentsByKey,
        iterable $ledgerEntries,
    ): array {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for adjustment register.');
        }

        $ordered = self::sortedEntries($ledgerEntries);
        $zero = StockQuantity::from('0', 18);

        /** @var array<int, array{damage_out: StockQuantity, other_out: StockQuantity, in: StockQuantity}> $totalsByProduct */
        $totalsByProduct = [];
        $entries = [];
        $damageCount = 0;
        $outboundCount = 0;
        $inboundCount = 0;

        foreach ($ordered as $row) {
            if ($row['warehouse_id'] !== $warehouseId) {
                throw new DomainException('Adjustment ledger entry belongs to another warehouse.');
            }
            $productId = $row['product_id'];
            if (! isset($productsById[$productId])) {
                throw new DomainException('Missing product metadata for stock adjustment entry.');
            }
            $product = $productsById[$productId];

            $adjustmentKey = $row['source_id'];
            if (! isset($adjustmentsByKey[$adjustmentKey])) {
                throw new DomainException('Missing stock adjustment metadata for ledger entry.');
            }
            $meta = $adjustmentsByKey[$adjustmentKey];
            $adjustmentKind = StockAdjustmentKind::from($meta['adjustment_kind']);

            if ($row['source_type'] !== $adjustmentKind->sourceType()
                || $row['kind'] !== $adjustmentKind->movementKind()->value) {
                throw new DomainException('Stock ledger entry source type or movement kind mismatch.');
            }

            $qty = StockQuantity::from($row['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Stock adjustment ledger quantity must be positive.');
            }
            $before = StockQuantity::from($row['on_hand_before'], 18);
            $after = StockQuantity::from($row['on_hand_after'], 18);
            $expectedAfter = $adjustmentKind->increasesOnHand() ? $before->plus($qty) : $before->minus($qty);
            if ($after->decimal() !== $expectedAfter->decimal()) {
                throw new DomainException('Stock adjustment running balance mismatch.');
            }

            if (! isset($totalsByProduct[$productId])) {
                $totalsByProduct[$productId] = ['damage_out' => $zero, 'other_out' => $zero, 'in' => $zero];
            }

            if ($adjustmentKind === StockAdjustmentKind::Damage) {
                $totalsByProduct[$productId]['damage_out'] = $totalsByProduct[$productId]['damage_out']->plus($qty);
                $damageCount++;
            } elseif (! $adjustmentKind->increasesOnHand()) {
                $totalsByProduct[$productId]['other_out'] = $totalsByProduct[$productId]['other_out']->plus($qty);
                $outboundCount++;
            } else {
                $totalsByProduct[$productId]['in'] = $totalsByProduct[$productId]['in']->plus($qty);
                $inboundCount++;
            }

            $entries[] = [
                'entry_id' => $row['id'],
                'adjustment_key' => $adjustmentKey,
                'line_key' => $row['source_line'],
                'adjustment_kind' => $adjustmentKind->value,
                'adjustment_date' => $meta['adjustment_date'],
                'reason' => $meta['reason'],
                'evidence_reference' => $meta['evidence_reference'],
                'product_id' => $productId,
                'product_code' => $product['code'],
                'product_name' => $product['name'],
                'unit' => $product['unit'],
                'direction' => $adjustmentKind->increasesOnHand() ? 'in' : 'out',
                'quantity' => $qty->decimal(),
                'on_hand_before' => $before->decimal(),
                'on_hand_after' => $after->decimal(),
                'recorded_at' => $row['recorded_at'],
            ];
        }

        $products = [];
        foreach ($totalsByProduct as $productId => $totals) {
            $product = $productsById[$productId];
            $totalOut = $totals['damage_out']->plus($totals['other_out']);
            $net = BigDecimal::of($totals['in']->decimal())->minus($totalOut->decimal())->toScale(6);
            if ($net->isZero()) {
                $netDirection = 'flat';
                $netQuantity = '0.000000';
            } elseif ($net->isPositive()) {
                $netDirection = 'in';
                $netQuantity = (string) $net;
            } else {
                $netDirection = 'out';
                $netQuantity = (string) $net->abs();
            }

            $products[] = [
                'product_id' => $productId,
                'product_code' => $product['code'],
                'product_name' => $product['name'],
                'unit' => $product['unit'],
                'total_damage_out' => $totals['damage_out']->decimal(),
                'total_other_out' => $totals['other_out']->decimal(),
                'total_in' => $totals['in']->decimal(),
                'net_direction' => $netDirection,
                'net_quantity' => $netQuantity,
            ];
        }

        usort(
            $products,
            static fn (array $left, array $right): int => [$left['product_code'], $left['product_id']]
                <=> [$right['product_code'], $right['product_id']],
        );

        return [
            'warehouse_id' => $warehouseId,
            'total_entries' => count($entries),
            'damage_entries_count' => $damageCount,
            'outbound_adjustment_count' => $outboundCount,
            'inbound_adjustment_count' => $inboundCount,
            'products' => $products,
            'entries' => $entries,
        ];
    }

    /**
     * @param  iterable<array<string, mixed>|stdClass>  $ledgerEntries
     * @return list<array{
     *     id: int,
     *     source_type: string,
     *     source_id: string,
     *     source_line: string,
     *     kind: string,
     *     product_id: int,
     *     warehouse_id: int,
     *     quantity: string,
     *     on_hand_before: string,
     *     on_hand_after: string,
     *     recorded_at: string
     * }>
     */
    private static function sortedEntries(iterable $ledgerEntries): array
    {
        $normalized = [];
        $seenIds = [];

        foreach ($ledgerEntries as $entry) {
            $row = is_array($entry) ? $entry : get_object_vars($entry);
            $id = self::positiveInt($row['id'] ?? null, 'Invalid adjustment ledger entry identity.');
            if (isset($seenIds[$id])) {
                throw new DomainException('Duplicate adjustment ledger entry identity.');
            }
            $seenIds[$id] = true;

            $kind = $row['kind'] ?? null;
            $sourceType = $row['source_type'] ?? null;
            $sourceId = $row['source_id'] ?? null;
            $sourceLine = $row['source_line'] ?? null;
            if (! is_string($kind) || StockMovementKind::tryFrom($kind) === null
                || ! is_string($sourceType) || $sourceType === ''
                || ! is_string($sourceId) || $sourceId === ''
                || ! is_string($sourceLine) || $sourceLine === '') {
                throw new DomainException('Invalid adjustment ledger source reference.');
            }

            $recordedAt = $row['recorded_at'] ?? null;

            $normalized[] = [
                'id' => $id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_line' => $sourceLine,
                'kind' => $kind,
                'product_id' => self::positiveInt($row['product_id'] ?? null, 'Invalid adjustment product identity.'),
                'warehouse_id' => self::positiveInt($row['warehouse_id'] ?? null, 'Invalid adjustment warehouse identity.'),
                'quantity' => self::decimalString($row['quantity'] ?? null),
                'on_hand_before' => self::decimalString($row['on_hand_before'] ?? null),
                'on_hand_after' => self::decimalString($row['on_hand_after'] ?? null),
                'recorded_at' => is_string($recordedAt) && $recordedAt !== '' ? $recordedAt : '1970-01-01T00:00:00Z',
            ];
        }

        usort($normalized, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $normalized;
    }

    private static function positiveInt(mixed $value, string $message): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException($message);
        }

        return $id;
    }

    private static function decimalString(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (! is_string($value)) {
            throw new DomainException('Stock adjustment quantity must be a decimal string.');
        }

        return $value;
    }
}
