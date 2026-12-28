<?php

declare(strict_types=1);

namespace App;

use DomainException;
use stdClass;

/**
 * Exact-decimal Purchase Return & Sales Return reconciliation report for a posted
 * Goods Receipt or Sales Delivery, derived from posted stock_ledger_entries rows.
 */
final class TradeReturnReport
{
    /**
     * Summarize fulfilled, returned, and net quantities per fulfilment line for a posted
     * Goods Receipt (Purchase Return) or Sales Delivery (Sales Return).
     *
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  iterable<array<string, mixed>|stdClass>  $returnLedgerEntries
     * @return array{
     *     order_kind: string,
     *     total_lines: int,
     *     returned_lines_count: int,
     *     fully_returned_lines_count: int,
     *     total_return_entries: int,
     *     lines: list<array{
     *         order_line_key: string,
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         fulfilled_quantity: string,
     *         returned_quantity: string,
     *         net_quantity: string,
     *         status: string,
     *         return_entries: list<array{
     *             entry_id: int,
     *             return_key: string,
     *             quantity: string,
     *             recorded_at: string
     *         }>
     *     }>
     * }
     */
    public static function fulfilmentReturnSummary(
        TradeOrderKind $orderKind,
        array $productsById,
        array $fulfilledLines,
        iterable $returnLedgerEntries,
    ): array {
        if (! array_is_list($fulfilledLines) || $fulfilledLines === []) {
            throw new DomainException('Posted fulfilment lines are required for return summary.');
        }

        $zero = StockQuantity::from('0', 18);
        $expectedKind = TradeReturnPostingPlan::movementKindFor($orderKind)->value;
        $expectedSourceType = TradeReturnPostingPlan::sourceTypeFor($orderKind);

        /**
         * @var array<string, array{
         *     order_line_key: string,
         *     product_id: int,
         *     product_code: string,
         *     product_name: string,
         *     unit: string,
         *     fulfilled: StockQuantity,
         *     returned: StockQuantity,
         *     return_entries: list<array{entry_id: int, return_key: string, quantity: string, recorded_at: string}>
         * }> $byLine
         */
        $byLine = [];
        foreach ($fulfilledLines as $line) {
            if (! is_array($line)
                || ! is_string($line['order_line_key'] ?? null)
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['order_line_key']) !== 1
                || ! is_int($line['product_id'] ?? null) || $line['product_id'] < 1
                || isset($byLine[$line['order_line_key']])) {
                throw new DomainException('Invalid fulfilment line in return summary.');
            }
            $productId = $line['product_id'];
            if (! isset($productsById[$productId])) {
                throw new DomainException('Missing product metadata for fulfilment line.');
            }
            $fulfilled = StockQuantity::from($line['quantity'] ?? null, 18);
            if ($fulfilled->isZero()) {
                throw new DomainException('Fulfilled quantity must be positive.');
            }
            $product = $productsById[$productId];
            $byLine[$line['order_line_key']] = [
                'order_line_key' => $line['order_line_key'],
                'product_id' => $productId,
                'product_code' => $product['code'],
                'product_name' => $product['name'],
                'unit' => $product['unit'],
                'fulfilled' => $fulfilled,
                'returned' => $zero,
                'return_entries' => [],
            ];
        }

        $ordered = self::sortedEntries($returnLedgerEntries);
        $totalEntries = 0;

        foreach ($ordered as $row) {
            if ($row['kind'] !== $expectedKind || $row['source_type'] !== $expectedSourceType) {
                throw new DomainException('Stock ledger entry does not match trade return kind.');
            }
            $lineKey = $row['source_line'];
            if (! isset($byLine[$lineKey])) {
                throw new DomainException('Return ledger entry references an unknown fulfilment line.');
            }
            if ($row['product_id'] !== $byLine[$lineKey]['product_id']) {
                throw new DomainException('Return ledger entry product does not match fulfilment line.');
            }
            $qty = StockQuantity::from($row['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Return ledger entry quantity must be positive.');
            }
            $nextReturned = $byLine[$lineKey]['returned']->plus($qty);
            $byLine[$lineKey]['fulfilled']->minus($nextReturned);

            $byLine[$lineKey]['returned'] = $nextReturned;
            $byLine[$lineKey]['return_entries'][] = [
                'entry_id' => $row['id'],
                'return_key' => $row['source_id'],
                'quantity' => $qty->decimal(),
                'recorded_at' => $row['recorded_at'],
            ];
            $totalEntries++;
        }

        $lines = [];
        $returnedLinesCount = 0;
        $fullyReturnedLinesCount = 0;

        foreach ($byLine as $line) {
            $net = $line['fulfilled']->minus($line['returned']);
            if ($line['returned']->isZero()) {
                $status = 'none';
            } elseif ($net->isZero()) {
                $status = 'fully_returned';
                $returnedLinesCount++;
                $fullyReturnedLinesCount++;
            } else {
                $status = 'partially_returned';
                $returnedLinesCount++;
            }

            $lines[] = [
                'order_line_key' => $line['order_line_key'],
                'product_id' => $line['product_id'],
                'product_code' => $line['product_code'],
                'product_name' => $line['product_name'],
                'unit' => $line['unit'],
                'fulfilled_quantity' => $line['fulfilled']->decimal(),
                'returned_quantity' => $line['returned']->decimal(),
                'net_quantity' => $net->decimal(),
                'status' => $status,
                'return_entries' => $line['return_entries'],
            ];
        }

        return [
            'order_kind' => $orderKind->value,
            'total_lines' => count($lines),
            'returned_lines_count' => $returnedLinesCount,
            'fully_returned_lines_count' => $fullyReturnedLinesCount,
            'total_return_entries' => $totalEntries,
            'lines' => $lines,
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
     *     recorded_at: string
     * }>
     */
    private static function sortedEntries(iterable $ledgerEntries): array
    {
        $normalized = [];
        $seenIds = [];

        foreach ($ledgerEntries as $entry) {
            $row = is_array($entry) ? $entry : get_object_vars($entry);
            $id = self::positiveInt($row['id'] ?? null, 'Invalid return ledger entry identity.');
            if (isset($seenIds[$id])) {
                throw new DomainException('Duplicate return ledger entry identity.');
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
                throw new DomainException('Invalid return ledger source reference.');
            }

            $quantity = $row['quantity'] ?? null;
            if (is_int($quantity)) {
                $quantity = (string) $quantity;
            }
            if (! is_string($quantity)) {
                throw new DomainException('Return ledger quantity must be a decimal string.');
            }

            $recordedAt = $row['recorded_at'] ?? null;

            $normalized[] = [
                'id' => $id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_line' => $sourceLine,
                'kind' => $kind,
                'product_id' => self::positiveInt($row['product_id'] ?? null, 'Invalid return ledger product identity.'),
                'warehouse_id' => self::positiveInt($row['warehouse_id'] ?? null, 'Invalid return ledger warehouse identity.'),
                'quantity' => $quantity,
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
}
