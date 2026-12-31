<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use stdClass;

/**
 * Exact-decimal Inventory Costing & Stock Valuation Engine supporting Weighted Average Cost
 * (WAC) and First-In, First-Out (FIFO) across warehouses, two-stage in-transit transfers,
 * deliveries (COGS), sales returns, purchase returns, and stock adjustments.
 */
final class StockValuationEngine
{
    /**
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @param  iterable<array<string, mixed>|stdClass>  $ledgerEntries
     * @param  array<int, string>  $inboundUnitCostsByEntryId  BDT unit cost per inbound ledger entry ID
     * @param  array<int, int>  $salesReturnIssueEntryLinks  Optional map of sales_return entry_id => original delivery issue entry_id
     * @return array<string, mixed>
     */
    public static function evaluate(
        array $productsById,
        iterable $ledgerEntries,
        array $inboundUnitCostsByEntryId,
        InventoryCostingMethod $method,
        ?int $filterWarehouseId = null,
        array $salesReturnIssueEntryLinks = [],
        bool $strictCosting = true,
    ): array {
        if ($filterWarehouseId !== null && $filterWarehouseId < 1) {
            throw new DomainException('Invalid warehouse filter for stock valuation.');
        }

        $ordered = self::normalizeAndSortEntries($ledgerEntries);
        $zeroQty = StockQuantity::from('0', 18);
        $zeroMoney = BigDecimal::of('0.00');

        /**
         * @var array<int, array<int, array{
         *     qty: StockQuantity,
         *     pool_value: BigDecimal,
         *     layers: list<array{source_entry_id: int, remaining_qty: StockQuantity, unit_cost_bdt: string, remaining_value: BigDecimal}>
         * }>> $pools
         */
        $pools = [];

        /**
         * @var array<int, array{
         *     dispatch_entry_id: int,
         *     transfer_key: string,
         *     line_key: string,
         *     product_id: int,
         *     source_warehouse_id: int,
         *     destination_warehouse_id: int,
         *     dispatched_qty: StockQuantity,
         *     remaining_qty: StockQuantity,
         *     dispatched_value: BigDecimal,
         *     remaining_value: BigDecimal
         * }> $inTransit
         */
        $inTransit = [];

        /** @var array<int, array{qty: StockQuantity, value: BigDecimal, unit_cost: string, returned: StockQuantity, reversed: BigDecimal}> $valuedDeliveryIssues */
        $valuedDeliveryIssues = [];
        $returnLayers = [];
        $restore = $receiptLayers = $pendingReceiptCosts = [];
        foreach ($ordered as $movement) {
            if ($movement['source_type'] === GoodsReceiptReversal::STOCK) {
                $receiptLayers[$movement['source_id']][$movement['source_line']] = true;
            }
            if (in_array($movement['source_type'], [SalesDeliveryReversal::STOCK, PurchaseReturnReversal::STOCK], true)) {
                $source = $movement['source_type'] === PurchaseReturnReversal::STOCK ? 'purchase_return' : 'delivery';
                $restore[$source][$movement['source_id']][$movement['source_line']] = true;
            }
        }

        /** @var list<int> $uncostedEntryIds */
        $uncostedEntryIds = [];
        /** @var array<int, array<int, bool>> $incompleteBuckets */
        $incompleteBuckets = [];

        $grossCogs = $zeroMoney;
        $salesReturnReversal = $zeroMoney;
        $adjustmentLoss = $zeroMoney;
        $purchaseReturnOutflow = $zeroMoney;
        $valuedMovements = [];

        foreach ($ordered as $entry) {
            $id = $entry['id'];
            $productId = $entry['product_id'];
            $warehouseId = $entry['warehouse_id'];
            $product = self::requireProduct($productsById, $productId);
            $kind = StockMovementKind::from($entry['kind']);
            $qty = StockQuantity::from($entry['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Stock ledger entry quantity must be positive.');
            }

            if (! isset($pools[$warehouseId][$productId])) {
                $pools[$warehouseId][$productId] = [
                    'qty' => $zeroQty,
                    'pool_value' => $zeroMoney,
                    'layers' => [],
                ];
            }

            $bucket = &$pools[$warehouseId][$productId];
            $movementCost = null;
            $effectiveUnitCost = null;
            $isScopeWarehouse = $filterWarehouseId === null || $filterWarehouseId === $warehouseId;

            $saveReceipt = $entry['source_type'] === 'goods_receipt' && isset($receiptLayers[$entry['source_id']][$entry['source_line']]);
            if ($saveReceipt) {
                $receiptLayers[$entry['source_id']][$entry['source_line']] = [
                    'id' => $id, 'warehouse' => $warehouseId, 'product' => $productId, 'qty' => $qty->decimal(), 'cost' => null,
                ];
            }
            if ($entry['source_type'] === GoodsReceiptReversal::STOCK) {
                $saved = $receiptLayers[$entry['source_id']][$entry['source_line']] ?? null;
                if (! is_array($saved) || $kind !== StockMovementKind::Issue || $saved['warehouse'] !== $warehouseId
                    || $saved['product'] !== $productId || $saved['qty'] !== $qty->decimal()) {
                    throw new DomainException('Receipt correction does not match the original stock.');
                }
                $bucket['qty'] = $bucket['qty']->minus($qty);
                $movementCost = $saved['cost'];
                if ($movementCost !== null) {
                    $index = array_search($saved['id'], array_column($bucket['layers'], 'source_entry_id'), true);
                    if ($index === false || $bucket['layers'][$index]['remaining_qty']->decimal() !== $qty->decimal()
                        || $bucket['pool_value']->compareTo($movementCost) < 0) {
                        throw new DomainException('Receipt cost layer has been consumed.');
                    }
                    array_splice($bucket['layers'], $index, 1);
                    $bucket['pool_value'] = $bucket['pool_value']->minus($movementCost);
                    $effectiveUnitCost = self::divideMoneyPerUnit($movementCost, $qty);
                } else {
                    unset($pendingReceiptCosts[$warehouseId][$productId][$saved['id']]);
                }
                unset($receiptLayers[$entry['source_id']][$entry['source_line']]);
            } elseif (in_array($entry['source_type'], [SalesDeliveryReversal::STOCK, PurchaseReturnReversal::STOCK], true)) {
                $purchase = $entry['source_type'] === PurchaseReturnReversal::STOCK;
                $source = $purchase ? 'purchase_return' : 'delivery';
                $saved = $restore[$source][$entry['source_id']][$entry['source_line']] ?? null;
                if (! is_array($saved) || $kind !== StockMovementKind::Receipt || $saved['warehouse'] !== $warehouseId
                    || $saved['product'] !== $productId || $saved['qty'] !== $qty->decimal()
                    || $saved['pool']['qty']->decimal() !== $bucket['qty']->plus($qty)->decimal()) {
                    throw new DomainException('Stock reversal does not match the original issue.');
                }
                $bucket = $saved['pool'];
                $movementCost = $saved['cost'];
                if ($movementCost !== null) {
                    $effectiveUnitCost = self::divideMoneyPerUnit($movementCost, $qty);
                    if ($isScopeWarehouse) {
                        if ($purchase) {
                            $purchaseReturnOutflow = $purchaseReturnOutflow->minus($movementCost);
                        } else {
                            $grossCogs = $grossCogs->minus($movementCost);
                        }
                    }
                }
                unset($restore[$source][$entry['source_id']][$entry['source_line']], $valuedDeliveryIssues[$saved['id']]);
            } elseif ($kind === StockMovementKind::Opening || $kind === StockMovementKind::Receipt) {
                $unitCost = self::resolveInboundUnitCost(
                    $entry,
                    $inboundUnitCostsByEntryId,
                    $salesReturnIssueEntryLinks,
                    $valuedDeliveryIssues,
                );

                if ($unitCost === null) {
                    if ($strictCosting && ! $saveReceipt) {
                        throw new DomainException("Missing unit cost baseline for inbound stock ledger entry #{$id}.");
                    }
                    if (! $saveReceipt) {
                        $uncostedEntryIds[] = $id;
                        $incompleteBuckets[$warehouseId][$productId] = true;
                    } else {
                        $pendingReceiptCosts[$warehouseId][$productId][$id] = true;
                    }
                    $bucket['qty'] = $bucket['qty']->plus($qty);
                } else {
                    $movementCost = BigDecimal::of($qty->decimal())
                        ->multipliedBy($unitCost)
                        ->toScale(2, RoundingMode::HalfUp);
                    $issueId = $salesReturnIssueEntryLinks[$id] ?? null;
                    if ($entry['source_type'] === 'sales_return' && isset($valuedDeliveryIssues[$issueId])) {
                        $issue = $valuedDeliveryIssues[$issueId];
                        $returned = $issue['returned']->plus($qty);
                        $issue['qty']->minus($returned);
                        // Round the cumulative entitlement so the last return clears every paisa.
                        $cumulative = $issue['value']->multipliedBy($returned->decimal())
                            ->dividedBy($issue['qty']->decimal(), 2, RoundingMode::HalfUp);
                        $movementCost = $cumulative->minus($issue['reversed']);
                        $valuedDeliveryIssues[$issueId]['returned'] = $returned;
                        $valuedDeliveryIssues[$issueId]['reversed'] = $cumulative;
                        $returnLayers[$entry['source_id']][$entry['source_line']] = [$id, $issueId, $movementCost, $qty, $warehouseId, $productId];
                    }
                    $effectiveUnitCost = $unitCost;
                    if ($saveReceipt) {
                        $receiptLayers[$entry['source_id']][$entry['source_line']]['cost'] = $movementCost;
                    }

                    $bucket['qty'] = $bucket['qty']->plus($qty);
                    $bucket['pool_value'] = $bucket['pool_value']->plus($movementCost);
                    $bucket['layers'][] = [
                        'source_entry_id' => $id,
                        'remaining_qty' => $qty,
                        'unit_cost_bdt' => $unitCost,
                        'remaining_value' => $movementCost,
                    ];

                    if ($entry['source_type'] === 'sales_return' && $isScopeWarehouse) {
                        $salesReturnReversal = $salesReturnReversal->plus($movementCost);
                    }
                }
            } elseif ($entry['source_type'] === SalesReturnReversal::STOCK) {
                $reference = $returnLayers[$entry['source_id']][$entry['source_line']] ?? null;
                $bucket['qty'] = $bucket['qty']->minus($qty);
                if ($reference === null && isset($incompleteBuckets[$warehouseId][$productId])) {
                    $uncostedEntryIds[] = $id;
                } else {
                    if (! $reference || $kind !== StockMovementKind::Issue || $reference[3]->decimal() !== $qty->decimal()
                        || $reference[4] !== $warehouseId || $reference[5] !== $productId) {
                        throw new DomainException('Return reversal does not match the original receipt.');
                    }
                    [$receiptId, $issueId, $movementCost] = $reference;
                    $index = array_search($receiptId, array_column($bucket['layers'], 'source_entry_id'), true);
                    if ($index === false || $bucket['layers'][$index]['remaining_qty']->decimal() !== $qty->decimal()) {
                        throw new DomainException('Returned stock has already been consumed.');
                    }
                    array_splice($bucket['layers'], $index, 1);
                    unset($returnLayers[$entry['source_id']][$entry['source_line']]);
                    $bucket['pool_value'] = $bucket['pool_value']->minus($movementCost);
                    $effectiveUnitCost = self::divideMoneyPerUnit($movementCost, $qty);
                    $valuedDeliveryIssues[$issueId]['returned'] = $valuedDeliveryIssues[$issueId]['returned']->minus($qty);
                    $valuedDeliveryIssues[$issueId]['reversed'] = $valuedDeliveryIssues[$issueId]['reversed']->minus($movementCost);
                    if ($isScopeWarehouse) {
                        $salesReturnReversal = $salesReturnReversal->minus($movementCost);
                    }
                }
            } elseif ($kind === StockMovementKind::TransferReceipt) {
                $dispatchId = $entry['dispatch_id'];
                if ($dispatchId === null || ! isset($inTransit[$dispatchId])) {
                    throw new DomainException("Transfer receipt entry #{$id} references missing dispatch valuation.");
                }

                $transit = &$inTransit[$dispatchId];
                if ($transit['product_id'] !== $productId || $transit['destination_warehouse_id'] !== $warehouseId) {
                    throw new DomainException("Transfer receipt entry #{$id} destination or product mismatch.");
                }

                if (isset($incompleteBuckets[$transit['source_warehouse_id']][$productId])) {
                    $incompleteBuckets[$warehouseId][$productId] = true;
                }

                $remainingTransitQty = $transit['remaining_qty'];
                if ($qty->decimal() === $remainingTransitQty->decimal()) {
                    $movementCost = $transit['remaining_value'];
                    $transit['remaining_qty'] = $zeroQty;
                    $transit['remaining_value'] = $zeroMoney;
                } else {
                    $afterTransitQty = $remainingTransitQty->minus($qty);
                    $movementCost = $transit['remaining_value']
                        ->multipliedBy($qty->decimal())
                        ->dividedBy($remainingTransitQty->decimal(), 12, RoundingMode::HalfUp)
                        ->toScale(2, RoundingMode::HalfUp);
                    $movementCost = self::clampMoney($movementCost, $zeroMoney, $transit['remaining_value']);
                    $transit['remaining_qty'] = $afterTransitQty;
                    $transit['remaining_value'] = $transit['remaining_value']->minus($movementCost);
                }
                unset($transit);

                $effectiveUnitCost = self::divideMoneyPerUnit($movementCost, $qty);
                $bucket['qty'] = $bucket['qty']->plus($qty);
                $bucket['pool_value'] = $bucket['pool_value']->plus($movementCost);
                $bucket['layers'][] = [
                    'source_entry_id' => $id,
                    'remaining_qty' => $qty,
                    'unit_cost_bdt' => $effectiveUnitCost,
                    'remaining_value' => $movementCost,
                ];
            } else {
                $saveIssue = in_array($entry['source_type'], ['delivery', 'purchase_return'], true) && isset($restore[$entry['source_type']][$entry['source_id']][$entry['source_line']]);
                if ($saveIssue) {
                    $restore[$entry['source_type']][$entry['source_id']][$entry['source_line']] = ['pool' => $bucket, 'warehouse' => $warehouseId,
                        'product' => $productId, 'qty' => $qty->decimal(), 'id' => $id, 'cost' => null];
                }
                // Outbound movement: issue or transfer_dispatch
                $remainingAfter = $bucket['qty']->minus($qty);
                if (isset($incompleteBuckets[$warehouseId][$productId])) {
                    $bucket['qty'] = $remainingAfter;
                    if (! $strictCosting) {
                        $uncostedEntryIds[] = $id;
                    }
                } else {
                    $movementCost = self::consumeOutboundCost($bucket, $qty, $remainingAfter, $method);
                    $effectiveUnitCost = self::divideMoneyPerUnit($movementCost, $qty);

                    if ($kind === StockMovementKind::TransferDispatch) {
                        $destinationId = $entry['destination_warehouse_id'];
                        if ($destinationId === null || $destinationId === $warehouseId) {
                            throw new DomainException("Invalid destination warehouse on transfer dispatch #{$id}.");
                        }
                        $inTransit[$id] = [
                            'dispatch_entry_id' => $id,
                            'transfer_key' => $entry['source_id'],
                            'line_key' => $entry['source_line'],
                            'product_id' => $productId,
                            'source_warehouse_id' => $warehouseId,
                            'destination_warehouse_id' => $destinationId,
                            'dispatched_qty' => $qty,
                            'remaining_qty' => $qty,
                            'dispatched_value' => $movementCost,
                            'remaining_value' => $movementCost,
                        ];
                    } elseif ($entry['source_type'] === 'delivery') {
                        if ($saveIssue) {
                            $restore[$entry['source_type']][$entry['source_id']][$entry['source_line']]['cost'] = $movementCost;
                        }
                        $valuedDeliveryIssues[$id] = [
                            'returned' => $zeroQty,
                            'reversed' => $zeroMoney,
                            'qty' => $qty,
                            'value' => $movementCost,
                            'unit_cost' => $effectiveUnitCost,
                        ];
                        if ($isScopeWarehouse) {
                            $grossCogs = $grossCogs->plus($movementCost);
                        }
                    } elseif ($entry['source_type'] === 'purchase_return') {
                        if ($saveIssue) {
                            $restore[$entry['source_type']][$entry['source_id']][$entry['source_line']]['cost'] = $movementCost;
                        }
                        if ($isScopeWarehouse) {
                            $purchaseReturnOutflow = $purchaseReturnOutflow->plus($movementCost);
                        }
                    } elseif (in_array($entry['source_type'], ['stock_damage', 'stock_adjustment_out'], true) && $isScopeWarehouse) {
                        $adjustmentLoss = $adjustmentLoss->plus($movementCost);
                    }
                }
            }

            $valuationComplete = ! isset($incompleteBuckets[$warehouseId][$productId]) && empty($pendingReceiptCosts[$warehouseId][$productId]);
            $closingValue = $valuationComplete ? (string) $bucket['pool_value']->toScale(2) : null;

            if ($isScopeWarehouse) {
                $valuedMovements[] = [
                    'entry_id' => $id,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'product_code' => $product['code'],
                    'product_name' => $product['name'],
                    'unit' => $product['unit'],
                    'kind' => $kind->value,
                    'direction' => $kind->increasesOnHand() ? 'in' : 'out',
                    'source_type' => $entry['source_type'],
                    'source_id' => $entry['source_id'],
                    'source_line' => $entry['source_line'],
                    'quantity' => $qty->decimal(),
                    'unit_cost_bdt' => $effectiveUnitCost,
                    'movement_value_bdt' => $movementCost === null ? null : (string) $movementCost->toScale(2),
                    'closing_on_hand_quantity' => $bucket['qty']->decimal(),
                    'closing_on_hand_value_bdt' => $closingValue,
                    'recorded_at' => $entry['recorded_at'],
                ];
            }

            unset($bucket);
        }

        $productRows = [];
        $closingOnHandValue = $zeroMoney;
        foreach ($pools as $warehouseId => $byProduct) {
            if ($filterWarehouseId !== null && $warehouseId !== $filterWarehouseId) {
                continue;
            }
            foreach ($byProduct as $productId => $bucket) {
                $product = $productsById[$productId];
                $complete = ! isset($incompleteBuckets[$warehouseId][$productId]);
                $poolValueStr = $complete ? (string) $bucket['pool_value']->toScale(2) : null;
                $unitCostStr = null;
                if ($complete && ! $bucket['qty']->isZero()) {
                    $unitCostStr = self::divideMoneyPerUnit($bucket['pool_value'], $bucket['qty']);
                }
                if ($complete) {
                    $closingOnHandValue = $closingOnHandValue->plus($bucket['pool_value']);
                }

                $productRows[] = [
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'product_code' => $product['code'],
                    'product_name' => $product['name'],
                    'unit' => $product['unit'],
                    'on_hand_quantity' => $bucket['qty']->decimal(),
                    'unit_cost_bdt' => $unitCostStr,
                    'total_value_bdt' => $poolValueStr,
                    'is_valuation_complete' => $complete,
                ];
            }
        }

        usort(
            $productRows,
            static fn (array $left, array $right): int => [$left['warehouse_id'], $left['product_code'], $left['product_id']]
                <=> [$right['warehouse_id'], $right['product_code'], $right['product_id']],
        );

        $inTransitRows = [];
        $openInTransitValue = $zeroMoney;
        foreach ($inTransit as $transit) {
            if ($transit['remaining_qty']->isZero()) {
                continue;
            }
            if ($filterWarehouseId !== null
                && $transit['source_warehouse_id'] !== $filterWarehouseId
                && $transit['destination_warehouse_id'] !== $filterWarehouseId) {
                continue;
            }

            $openInTransitValue = $openInTransitValue->plus($transit['remaining_value']);
            $inTransitRows[] = [
                'dispatch_entry_id' => $transit['dispatch_entry_id'],
                'transfer_key' => $transit['transfer_key'],
                'line_key' => $transit['line_key'],
                'product_id' => $transit['product_id'],
                'source_warehouse_id' => $transit['source_warehouse_id'],
                'destination_warehouse_id' => $transit['destination_warehouse_id'],
                'in_transit_quantity' => $transit['remaining_qty']->decimal(),
                'in_transit_value_bdt' => (string) $transit['remaining_value']->toScale(2),
            ];
        }

        $netCogs = $grossCogs->minus($salesReturnReversal);
        $totalAsset = $closingOnHandValue->plus($openInTransitValue);
        $uncostedUnique = array_values(array_unique($uncostedEntryIds));
        sort($uncostedUnique, SORT_NUMERIC);

        return [
            'method' => $method->value,
            'filter_warehouse_id' => $filterWarehouseId,
            'is_valuation_complete' => $uncostedUnique === [],
            'uncosted_entry_ids' => $uncostedUnique,
            'closing_on_hand_value_bdt' => (string) $closingOnHandValue->toScale(2),
            'open_in_transit_value_bdt' => (string) $openInTransitValue->toScale(2),
            'total_inventory_asset_bdt' => (string) $totalAsset->toScale(2),
            'gross_delivery_cogs_bdt' => (string) $grossCogs->toScale(2),
            'sales_return_cost_reversal_bdt' => (string) $salesReturnReversal->toScale(2),
            'net_cogs_bdt' => (string) $netCogs->toScale(2),
            'adjustment_loss_bdt' => (string) $adjustmentLoss->toScale(2),
            'purchase_return_outflow_bdt' => (string) $purchaseReturnOutflow->toScale(2),
            'products' => $productRows,
            'in_transit_layers' => $inTransitRows,
            'valued_movements' => $valuedMovements,
        ];
    }

    /**
     * @param  array{
     *     id: int,
     *     source_type: string
     * }  $entry
     * @param  array<int, string>  $inboundUnitCostsByEntryId
     * @param  array<int, int>  $salesReturnIssueEntryLinks
     * @param  array<int, array{qty: StockQuantity, value: BigDecimal, unit_cost: string, returned: StockQuantity, reversed: BigDecimal}>  $valuedDeliveryIssues
     */
    private static function resolveInboundUnitCost(
        array $entry,
        array $inboundUnitCostsByEntryId,
        array $salesReturnIssueEntryLinks,
        array $valuedDeliveryIssues,
    ): ?string {
        $id = $entry['id'];
        if (isset($inboundUnitCostsByEntryId[$id])) {
            return SupplierBillUnitPrice::decimal($inboundUnitCostsByEntryId[$id]);
        }

        if ($entry['source_type'] === 'sales_return' && isset($salesReturnIssueEntryLinks[$id])) {
            $issueEntryId = $salesReturnIssueEntryLinks[$id];
            if (isset($valuedDeliveryIssues[$issueEntryId])) {
                return $valuedDeliveryIssues[$issueEntryId]['unit_cost'];
            }
        }

        return null;
    }

    /**
     * @param  array{
     *     qty: StockQuantity,
     *     pool_value: BigDecimal,
     *     layers: list<array{source_entry_id: int, remaining_qty: StockQuantity, unit_cost_bdt: string, remaining_value: BigDecimal}>
     * }  $bucket
     */
    private static function consumeOutboundCost(
        array &$bucket,
        StockQuantity $qty,
        StockQuantity $remainingAfter,
        InventoryCostingMethod $method,
    ): BigDecimal {
        $zeroMoney = BigDecimal::of('0.00');
        $qtyBefore = $bucket['qty'];

        if ($method === InventoryCostingMethod::WeightedAverage) {
            if ($remainingAfter->isZero()) {
                $cost = $bucket['pool_value'];
                $bucket['qty'] = $remainingAfter;
                $bucket['pool_value'] = $zeroMoney;
                $bucket['layers'] = [];

                return $cost;
            }

            $cost = $bucket['pool_value']
                ->multipliedBy($qty->decimal())
                ->dividedBy($qtyBefore->decimal(), 12, RoundingMode::HalfUp)
                ->toScale(2, RoundingMode::HalfUp);
            $cost = self::clampMoney($cost, $zeroMoney, $bucket['pool_value']);
            $bucket['qty'] = $remainingAfter;
            $bucket['pool_value'] = $bucket['pool_value']->minus($cost);

            return $cost;
        }

        $remainingToIssue = $qty;
        $totalIssueCost = $zeroMoney;
        $updatedLayers = [];

        foreach ($bucket['layers'] as $layer) {
            if ($remainingToIssue->isZero()) {
                $updatedLayers[] = $layer;

                continue;
            }

            $layerQty = $layer['remaining_qty'];
            $compare = BigDecimal::of($layerQty->decimal())->compareTo($remainingToIssue->decimal());
            if ($compare <= 0) {
                $totalIssueCost = $totalIssueCost->plus($layer['remaining_value']);
                $remainingToIssue = $remainingToIssue->minus($layerQty);

                continue;
            }

            $partialValue = $layer['remaining_value']
                ->multipliedBy($remainingToIssue->decimal())
                ->dividedBy($layerQty->decimal(), 12, RoundingMode::HalfUp)
                ->toScale(2, RoundingMode::HalfUp);
            $partialValue = self::clampMoney($partialValue, $zeroMoney, $layer['remaining_value']);
            $totalIssueCost = $totalIssueCost->plus($partialValue);

            $updatedLayers[] = [
                'source_entry_id' => $layer['source_entry_id'],
                'remaining_qty' => $layerQty->minus($remainingToIssue),
                'unit_cost_bdt' => $layer['unit_cost_bdt'],
                'remaining_value' => $layer['remaining_value']->minus($partialValue),
            ];
            $remainingToIssue = StockQuantity::from('0', 18);
        }

        if (! $remainingToIssue->isZero()) {
            throw new DomainException('Insufficient FIFO cost layers to cover stock outflow.');
        }

        $bucket['qty'] = $remainingAfter;
        $bucket['pool_value'] = $bucket['pool_value']->minus($totalIssueCost);
        $bucket['layers'] = $updatedLayers;

        return $totalIssueCost;
    }

    private static function divideMoneyPerUnit(BigDecimal $money, StockQuantity $qty): string
    {
        return (string) $money
            ->dividedBy($qty->decimal(), 12, RoundingMode::HalfUp)
            ->toScale(6, RoundingMode::HalfUp);
    }

    private static function clampMoney(BigDecimal $value, BigDecimal $min, BigDecimal $max): BigDecimal
    {
        if ($value->compareTo($min) < 0) {
            return $min;
        }
        if ($value->compareTo($max) > 0) {
            return $max;
        }

        return $value;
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
    private static function normalizeAndSortEntries(iterable $ledgerEntries): array
    {
        $rows = [];
        $seenIds = [];
        foreach ($ledgerEntries as $item) {
            $raw = $item instanceof stdClass ? get_object_vars($item) : $item;
            if (! is_array($raw)) {
                throw new DomainException('Invalid stock ledger entry record.');
            }
            $id = self::positiveInt($raw['id'] ?? null, 'stock ledger entry id');
            if (isset($seenIds[$id])) {
                throw new DomainException('Duplicate stock ledger entry id.');
            }
            $seenIds[$id] = true;

            $rows[] = [
                'id' => $id,
                'source_type' => self::nonEmptyString($raw['source_type'] ?? null, 'source_type'),
                'source_id' => self::nonEmptyString($raw['source_id'] ?? null, 'source_id'),
                'source_line' => self::nonEmptyString($raw['source_line'] ?? null, 'source_line'),
                'kind' => self::nonEmptyString($raw['kind'] ?? null, 'kind'),
                'product_id' => self::positiveInt($raw['product_id'] ?? null, 'product_id'),
                'warehouse_id' => self::positiveInt($raw['warehouse_id'] ?? null, 'warehouse_id'),
                'destination_warehouse_id' => ($raw['destination_warehouse_id'] ?? null) === null
                    ? null
                    : self::positiveInt($raw['destination_warehouse_id'], 'destination_warehouse_id'),
                'dispatch_id' => ($raw['dispatch_id'] ?? null) === null
                    ? null
                    : self::positiveInt($raw['dispatch_id'], 'dispatch_id'),
                'quantity' => (string) ($raw['quantity'] ?? ''),
                'on_hand_before' => (string) ($raw['on_hand_before'] ?? ''),
                'on_hand_after' => (string) ($raw['on_hand_after'] ?? ''),
                'recorded_at' => self::nonEmptyString($raw['recorded_at'] ?? null, 'recorded_at'),
            ];
        }

        usort($rows, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $rows;
    }

    /**
     * @param  array<int, array{code: string, name: string, unit: string}>  $productsById
     * @return array{code: string, name: string, unit: string}
     */
    private static function requireProduct(array $productsById, int $productId): array
    {
        if (! isset($productsById[$productId])) {
            throw new DomainException("Missing product metadata for product #{$productId}.");
        }

        return $productsById[$productId];
    }

    private static function positiveInt(mixed $value, string $field): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException("Invalid {$field} in stock valuation.");
        }

        return $int;
    }

    private static function nonEmptyString(mixed $value, string $field): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new DomainException("Invalid {$field} in stock valuation.");
        }

        return $value;
    }
}
