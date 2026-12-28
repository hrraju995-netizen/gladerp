<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

/**
 * Pure warehouse low-stock evaluator computing exact 6-decimal shortfalls and
 * replenishment targets from authoritative ledger on-hand balances.
 */
final class LowStockAlertReport
{
    /**
     * @param  list<array{
     *     threshold_id: int,
     *     product_id: int,
     *     minimum_quantity: string,
     *     reorder_target_quantity: ?string,
     *     is_active: bool,
     * }>  $thresholds
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @param  array<int, string>  $onHandByProductId
     * @param  array<int, array{acknowledged_at: string, acknowledged_by: int, note: string}>  $latestAcknowledgmentsByThresholdId
     * @return array{
     *     warehouse_id: int,
     *     warehouse_code: string,
     *     warehouse_name: string,
     *     basis: string,
     *     configured_thresholds: int,
     *     triggered_alerts: int,
     *     out_of_stock_count: int,
     *     below_minimum_count: int,
     *     at_minimum_count: int,
     *     acknowledged_alerts: int,
     *     unacknowledged_alerts: int,
     *     alerts: list<array{
     *         threshold_id: int,
     *         product_id: int,
     *         product_code: string,
     *         product_name: string,
     *         unit: string,
     *         severity: string,
     *         on_hand_quantity: string,
     *         minimum_quantity: string,
     *         shortfall_quantity: string,
     *         reorder_target_quantity: ?string,
     *         suggested_replenishment_quantity: string,
     *         is_acknowledged: bool,
     *         acknowledged_at: ?string,
     *         acknowledged_by: ?int,
     *         acknowledgment_note: ?string,
     *     }>,
     * }
     */
    public static function evaluate(
        int $warehouseId,
        string $warehouseCode,
        string $warehouseName,
        array $thresholds,
        array $productsById,
        array $onHandByProductId,
        array $latestAcknowledgmentsByThresholdId = [],
    ): array {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for low-stock evaluation.');
        }

        $zero = BigDecimal::zero();
        $activeCount = 0;
        $outOfStockCount = 0;
        $belowMinCount = 0;
        $atMinCount = 0;
        $acknowledgedCount = 0;
        $unacknowledgedCount = 0;
        $sortable = [];

        foreach ($thresholds as $threshold) {
            if (! ($threshold['is_active'] ?? false)) {
                continue;
            }
            $activeCount++;

            $thresholdId = $threshold['threshold_id'];
            $productId = $threshold['product_id'];
            if (! isset($productsById[$productId])) {
                throw new DomainException('Missing product metadata for configured low-stock threshold.');
            }
            $product = $productsById[$productId];

            $minQty = StockQuantity::from($threshold['minimum_quantity'], LowStockThresholdDocument::QUANTITY_INTEGER_DIGITS);
            $minDec = BigDecimal::of($minQty->decimal());
            if ($minDec->compareTo($zero) <= 0) {
                throw new DomainException('Configured low-stock threshold must be positive.');
            }

            $onHandRaw = $onHandByProductId[$productId] ?? '0.000000';
            $onHandQty = StockQuantity::from($onHandRaw, LowStockThresholdDocument::QUANTITY_INTEGER_DIGITS);
            $onHandDec = BigDecimal::of($onHandQty->decimal());

            if ($onHandDec->compareTo($minDec) > 0) {
                continue;
            }

            if ($onHandDec->compareTo($zero) === 0) {
                $severity = 'out_of_stock';
                $rank = 1;
                $outOfStockCount++;
            } elseif ($onHandDec->compareTo($minDec) < 0) {
                $severity = 'below_minimum';
                $rank = 2;
                $belowMinCount++;
            } else {
                $severity = 'at_minimum';
                $rank = 3;
                $atMinCount++;
            }

            $shortfall = $minDec->minus($onHandDec);
            if ($shortfall->compareTo($zero) < 0) {
                $shortfall = $zero;
            }

            $targetDec = $minDec;
            $targetFormatted = null;
            if (($threshold['reorder_target_quantity'] ?? null) !== null) {
                $targetQty = StockQuantity::from(
                    $threshold['reorder_target_quantity'],
                    LowStockThresholdDocument::QUANTITY_INTEGER_DIGITS,
                );
                $targetDec = BigDecimal::of($targetQty->decimal());
                $targetFormatted = $targetQty->decimal();
            }

            $replenishment = $targetDec->minus($onHandDec);
            if ($replenishment->compareTo($zero) < 0) {
                $replenishment = $zero;
            }

            $ack = $latestAcknowledgmentsByThresholdId[$thresholdId] ?? null;
            $isAcknowledged = $ack !== null;
            if ($isAcknowledged) {
                $acknowledgedCount++;
            } else {
                $unacknowledgedCount++;
            }

            $sortable[] = [
                'rank' => $rank,
                'alert' => [
                    'threshold_id' => $thresholdId,
                    'product_id' => $productId,
                    'product_code' => $product['code'],
                    'product_name' => $product['name'],
                    'unit' => $product['unit'],
                    'severity' => $severity,
                    'on_hand_quantity' => $onHandQty->decimal(),
                    'minimum_quantity' => $minQty->decimal(),
                    'shortfall_quantity' => $shortfall->toScale(6, RoundingMode::Unnecessary)->__toString(),
                    'reorder_target_quantity' => $targetFormatted,
                    'suggested_replenishment_quantity' => $replenishment->toScale(6, RoundingMode::Unnecessary)->__toString(),
                    'is_acknowledged' => $isAcknowledged,
                    'acknowledged_at' => $ack['acknowledged_at'] ?? null,
                    'acknowledged_by' => $ack['acknowledged_by'] ?? null,
                    'acknowledgment_note' => $ack['note'] ?? null,
                ],
            ];
        }

        usort($sortable, static function (array $left, array $right): int {
            if ($left['rank'] !== $right['rank']) {
                return $left['rank'] <=> $right['rank'];
            }

            return strcmp($left['alert']['product_code'], $right['alert']['product_code']);
        });

        $alerts = [];
        foreach ($sortable as $item) {
            $alerts[] = $item['alert'];
        }

        return [
            'warehouse_id' => $warehouseId,
            'warehouse_code' => $warehouseCode,
            'warehouse_name' => $warehouseName,
            'basis' => 'on_hand',
            'configured_thresholds' => $activeCount,
            'triggered_alerts' => count($alerts),
            'out_of_stock_count' => $outOfStockCount,
            'below_minimum_count' => $belowMinCount,
            'at_minimum_count' => $atMinCount,
            'acknowledged_alerts' => $acknowledgedCount,
            'unacknowledged_alerts' => $unacknowledgedCount,
            'alerts' => $alerts,
        ];
    }
}
