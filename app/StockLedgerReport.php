<?php

declare(strict_types=1);

namespace App;

use DomainException;
use stdClass;

/**
 * Exact-decimal Warehouse Stock Ledger summary and Two-Stage In-Transit Transfer
 * conservation report derived directly from posted stock_ledger_entries rows.
 */
final class StockLedgerReport
{
    /**
     * Derive per-product opening/in/out/on-hand summary and ordered movements for a single
     * warehouse while verifying strict per-product running balance continuity.
     *
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @param  iterable<array<string, mixed>|stdClass>  $ledgerEntries
     * @return array{
     *     warehouse_id: int,
     *     products: list<array{
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         total_in: string,
     *         total_out: string,
     *         on_hand: string
     *     }>,
     *     movements: list<array{
     *         entry_id: int,
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         kind: string,
     *         direction: string,
     *         source_type: string,
     *         source_id: string,
     *         source_line: string,
     *         destination_warehouse_id: ?int,
     *         dispatch_id: ?int,
     *         quantity: string,
     *         on_hand_before: string,
     *         on_hand_after: string,
     *         recorded_at: string
     *     }>
     * }
     */
    public static function warehouseStockSummary(int $warehouseId, array $productsById, iterable $ledgerEntries): array
    {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for stock summary.');
        }

        $ordered = self::sortedEntries($ledgerEntries);
        $zero = StockQuantity::from('0', 18);
        /** @var array<int, array{in: StockQuantity, out: StockQuantity, on_hand: StockQuantity}> $balances */
        $balances = [];
        $movements = [];

        foreach ($ordered as $row) {
            if ($row['warehouse_id'] !== $warehouseId) {
                throw new DomainException('Stock ledger entry belongs to another warehouse.');
            }
            $productId = $row['product_id'];
            $product = self::requireProduct($productsById, $productId);
            $kind = StockMovementKind::from($row['kind']);

            $qty = StockQuantity::from($row['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Stock ledger entry quantity must be positive.');
            }
            $before = StockQuantity::from($row['on_hand_before'], 18);
            $after = StockQuantity::from($row['on_hand_after'], 18);

            $prior = $balances[$productId]['on_hand'] ?? $zero;
            if ($before->decimal() !== $prior->decimal()) {
                throw new DomainException('Stock ledger running balance before discontinuity detected.');
            }
            $expectedAfter = $kind->increasesOnHand() ? $before->plus($qty) : $before->minus($qty);
            if ($after->decimal() !== $expectedAfter->decimal()) {
                throw new DomainException('Stock ledger running balance after mismatch detected.');
            }

            if (! isset($balances[$productId])) {
                $balances[$productId] = ['in' => $zero, 'out' => $zero, 'on_hand' => $zero];
            }
            if ($kind->increasesOnHand()) {
                $balances[$productId]['in'] = $balances[$productId]['in']->plus($qty);
            } else {
                $balances[$productId]['out'] = $balances[$productId]['out']->plus($qty);
            }
            $balances[$productId]['on_hand'] = $after;

            $movements[] = [
                'entry_id' => $row['id'],
                'product_id' => $productId,
                'product_code' => $product['code'],
                'product_name' => $product['name'],
                'unit' => $product['unit'],
                'kind' => $kind->value,
                'direction' => $kind->increasesOnHand() ? 'in' : 'out',
                'source_type' => $row['source_type'],
                'source_id' => $row['source_id'],
                'source_line' => $row['source_line'],
                'destination_warehouse_id' => $row['destination_warehouse_id'],
                'dispatch_id' => $row['dispatch_id'],
                'quantity' => $qty->decimal(),
                'on_hand_before' => $before->decimal(),
                'on_hand_after' => $after->decimal(),
                'recorded_at' => $row['recorded_at'],
            ];
        }

        $products = [];
        foreach ($balances as $productId => $totals) {
            $product = $productsById[$productId];
            $products[] = [
                'product_id' => $productId,
                'product_code' => $product['code'],
                'product_name' => $product['name'],
                'unit' => $product['unit'],
                'total_in' => $totals['in']->decimal(),
                'total_out' => $totals['out']->decimal(),
                'on_hand' => $totals['on_hand']->decimal(),
            ];
        }

        usort(
            $products,
            static fn (array $left, array $right): int => [$left['product_code'], $left['product_id']]
                <=> [$right['product_code'], $right['product_id']],
        );

        return [
            'warehouse_id' => $warehouseId,
            'products' => $products,
            'movements' => $movements,
        ];
    }

    /**
     * Derive two-stage transfer conservation report (dispatched, received, in-transit) from
     * posted transfer_dispatch and transfer_receipt stock ledger rows.
     *
     * @param  array<int, array{code: string, name: string}>  $warehousesById
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @param  iterable<array<string, mixed>|stdClass>  $ledgerEntries
     * @return array{
     *     filter_warehouse_id: ?int,
     *     total_dispatches: int,
     *     open_in_transit_count: int,
     *     partially_received_count: int,
     *     fully_received_count: int,
     *     transfers: list<array{
     *         dispatch_entry_id: int,
     *         transfer_key: string,
     *         line_key: string,
     *         source_warehouse_id: int,
     *         source_warehouse_code: string,
     *         source_warehouse_name: string,
     *         destination_warehouse_id: int,
     *         destination_warehouse_code: string,
     *         destination_warehouse_name: string,
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         dispatched_quantity: string,
     *         received_quantity: string,
     *         in_transit_quantity: string,
     *         status: string,
     *         dispatched_at: string,
     *         receipt_entries: list<array{
     *             entry_id: int,
     *             receipt_key: string,
     *             quantity: string,
     *             recorded_at: string
     *         }>
     *     }>
     * }
     */
    public static function inTransitReport(
        array $warehousesById,
        array $productsById,
        iterable $ledgerEntries,
        ?int $filterWarehouseId = null,
    ): array {
        if ($filterWarehouseId !== null && $filterWarehouseId < 1) {
            throw new DomainException('Invalid warehouse filter for in-transit report.');
        }

        $ordered = self::sortedEntries($ledgerEntries);
        $zero = StockQuantity::from('0', 18);

        /**
         * @var array<int, array{
         *     dispatch_entry_id: int,
         *     transfer_key: string,
         *     line_key: string,
         *     source_warehouse_id: int,
         *     source_warehouse_code: string,
         *     source_warehouse_name: string,
         *     destination_warehouse_id: int,
         *     destination_warehouse_code: string,
         *     destination_warehouse_name: string,
         *     product_id: int,
         *     product_code: string,
         *     product_name: string,
         *     unit: string,
         *     dispatched: StockQuantity,
         *     received: StockQuantity,
         *     dispatched_at: string,
         *     receipt_entries: list<array{entry_id: int, receipt_key: string, quantity: string, recorded_at: string}>
         * }> $dispatches
         */
        $dispatches = [];

        foreach ($ordered as $row) {
            $kind = StockMovementKind::from($row['kind']);
            if ($kind !== StockMovementKind::TransferDispatch && $kind !== StockMovementKind::TransferReceipt) {
                continue;
            }

            $qty = StockQuantity::from($row['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Transfer ledger entry quantity must be positive.');
            }

            if ($kind === StockMovementKind::TransferDispatch) {
                $sourceId = $row['warehouse_id'];
                $destinationId = $row['destination_warehouse_id'];
                if ($destinationId === null || $destinationId === $sourceId || $row['dispatch_id'] !== null) {
                    throw new DomainException('Malformed transfer dispatch ledger entry.');
                }
                $sourceWarehouse = self::requireWarehouse($warehousesById, $sourceId);
                $destinationWarehouse = self::requireWarehouse($warehousesById, $destinationId);
                $product = self::requireProduct($productsById, $row['product_id']);

                $dispatches[$row['id']] = [
                    'dispatch_entry_id' => $row['id'],
                    'transfer_key' => $row['source_id'],
                    'line_key' => $row['source_line'],
                    'source_warehouse_id' => $sourceId,
                    'source_warehouse_code' => $sourceWarehouse['code'],
                    'source_warehouse_name' => $sourceWarehouse['name'],
                    'destination_warehouse_id' => $destinationId,
                    'destination_warehouse_code' => $destinationWarehouse['code'],
                    'destination_warehouse_name' => $destinationWarehouse['name'],
                    'product_id' => $row['product_id'],
                    'product_code' => $product['code'],
                    'product_name' => $product['name'],
                    'unit' => $product['unit'],
                    'dispatched' => $qty,
                    'received' => $zero,
                    'dispatched_at' => $row['recorded_at'],
                    'receipt_entries' => [],
                ];

                continue;
            }

            $dispatchId = $row['dispatch_id'];
            if ($dispatchId === null || $row['destination_warehouse_id'] !== null || ! isset($dispatches[$dispatchId])) {
                throw new DomainException('Transfer receipt references a missing dispatch entry.');
            }

            $dispatch = $dispatches[$dispatchId];
            if ($row['product_id'] !== $dispatch['product_id']
                || $row['warehouse_id'] !== $dispatch['destination_warehouse_id']) {
                throw new DomainException('Transfer receipt product or destination warehouse mismatch.');
            }

            $nextReceived = $dispatch['received']->plus($qty);
            $dispatch['dispatched']->minus($nextReceived);

            $dispatches[$dispatchId]['received'] = $nextReceived;
            $dispatches[$dispatchId]['receipt_entries'][] = [
                'entry_id' => $row['id'],
                'receipt_key' => $row['source_id'],
                'quantity' => $qty->decimal(),
                'recorded_at' => $row['recorded_at'],
            ];
        }

        $transfers = [];
        $openCount = 0;
        $partialCount = 0;
        $fullCount = 0;

        foreach ($dispatches as $dispatch) {
            if ($filterWarehouseId !== null
                && $dispatch['source_warehouse_id'] !== $filterWarehouseId
                && $dispatch['destination_warehouse_id'] !== $filterWarehouseId) {
                continue;
            }

            $inTransit = $dispatch['dispatched']->minus($dispatch['received']);
            if ($inTransit->isZero()) {
                $status = 'fully_received';
                $fullCount++;
            } elseif ($dispatch['received']->isZero()) {
                $status = 'in_transit';
                $openCount++;
            } else {
                $status = 'partially_received';
                $partialCount++;
            }

            $transfers[] = [
                'dispatch_entry_id' => $dispatch['dispatch_entry_id'],
                'transfer_key' => $dispatch['transfer_key'],
                'line_key' => $dispatch['line_key'],
                'source_warehouse_id' => $dispatch['source_warehouse_id'],
                'source_warehouse_code' => $dispatch['source_warehouse_code'],
                'source_warehouse_name' => $dispatch['source_warehouse_name'],
                'destination_warehouse_id' => $dispatch['destination_warehouse_id'],
                'destination_warehouse_code' => $dispatch['destination_warehouse_code'],
                'destination_warehouse_name' => $dispatch['destination_warehouse_name'],
                'product_id' => $dispatch['product_id'],
                'product_code' => $dispatch['product_code'],
                'product_name' => $dispatch['product_name'],
                'unit' => $dispatch['unit'],
                'dispatched_quantity' => $dispatch['dispatched']->decimal(),
                'received_quantity' => $dispatch['received']->decimal(),
                'in_transit_quantity' => $inTransit->decimal(),
                'status' => $status,
                'dispatched_at' => $dispatch['dispatched_at'],
                'receipt_entries' => $dispatch['receipt_entries'],
            ];
        }

        return [
            'filter_warehouse_id' => $filterWarehouseId,
            'total_dispatches' => count($transfers),
            'open_in_transit_count' => $openCount,
            'partially_received_count' => $partialCount,
            'fully_received_count' => $fullCount,
            'transfers' => $transfers,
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
     *     destination_warehouse_id: ?int,
     *     dispatch_id: ?int,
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
            $id = self::positiveInt($row['id'] ?? null, 'Invalid stock ledger entry identity.');
            if (isset($seenIds[$id])) {
                throw new DomainException('Duplicate stock ledger entry identity.');
            }
            $seenIds[$id] = true;

            $kind = $row['kind'] ?? null;
            if (! is_string($kind) || StockMovementKind::tryFrom($kind) === null) {
                throw new DomainException('Unknown stock movement kind.');
            }

            $sourceType = $row['source_type'] ?? null;
            $sourceId = $row['source_id'] ?? null;
            $sourceLine = $row['source_line'] ?? null;
            if (! is_string($sourceType) || $sourceType === ''
                || ! is_string($sourceId) || $sourceId === ''
                || ! is_string($sourceLine) || $sourceLine === '') {
                throw new DomainException('Invalid stock ledger source reference.');
            }

            $destinationRaw = $row['destination_warehouse_id'] ?? null;
            $dispatchRaw = $row['dispatch_id'] ?? null;
            $recordedAt = $row['recorded_at'] ?? null;

            $normalized[] = [
                'id' => $id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_line' => $sourceLine,
                'kind' => $kind,
                'product_id' => self::positiveInt($row['product_id'] ?? null, 'Invalid stock ledger product identity.'),
                'warehouse_id' => self::positiveInt($row['warehouse_id'] ?? null, 'Invalid stock ledger warehouse identity.'),
                'destination_warehouse_id' => $destinationRaw === null ? null : self::positiveInt($destinationRaw, 'Invalid destination warehouse identity.'),
                'dispatch_id' => $dispatchRaw === null ? null : self::positiveInt($dispatchRaw, 'Invalid transfer dispatch reference.'),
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
            throw new DomainException('Stock ledger quantity must be a decimal string.');
        }

        return $value;
    }

    /**
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @return array{code: string, name: string, unit: string}
     */
    private static function requireProduct(array $productsById, int $productId): array
    {
        if (! isset($productsById[$productId])) {
            throw new DomainException('Missing product metadata for stock ledger entry.');
        }

        return $productsById[$productId];
    }

    /**
     * @param  array<int, array{code: string, name: string}>  $warehousesById
     * @return array{code: string, name: string}
     */
    private static function requireWarehouse(array $warehousesById, int $warehouseId): array
    {
        if (! isset($warehousesById[$warehouseId])) {
            throw new DomainException('Missing warehouse metadata for transfer report.');
        }

        return $warehousesById[$warehouseId];
    }
}
