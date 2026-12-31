<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\InventoryCostingMethod;
use App\StockValuationEngine;
use DomainException;
use PHPUnit\Framework\TestCase;

class StockValuationEngineTest extends TestCase
{
    public function test_removing_an_earlier_receipt_keeps_the_later_cost_layer(): void
    {
        $products = [10 => ['code' => 'A', 'name' => 'A', 'unit' => 'kg']];
        $entries = [];
        foreach (['goods_receipt', 'goods_receipt', 'goods_receipt_reversal', 'delivery'] as $index => $source) {
            $entries[] = ['id' => $index + 1, 'source_type' => $source, 'source_id' => $index === 2 ? 'R0' : 'R'.$index, 'source_line' => 'L1', 'kind' => $index < 2 ? 'receipt' : 'issue',
                'product_id' => 10, 'warehouse_id' => 1, 'quantity' => '1.000000', 'recorded_at' => '2026-12-01'];
        }
        foreach (InventoryCostingMethod::cases() as $method) {
            $result = StockValuationEngine::evaluate($products, $entries, [1 => '10.00', 2 => '30.00'], $method);
            $this->assertSame('10.00', $result['valued_movements'][2]['movement_value_bdt']);
            $this->assertSame('30.00', $result['net_cogs_bdt']);
            $this->assertSame('0.00', $result['closing_on_hand_value_bdt']);
        }
    }

    public function test_receipt_reversal_removes_the_original_layer_even_without_a_bill(): void
    {
        $products = [10 => ['code' => 'A', 'name' => 'A', 'unit' => 'kg']];
        $entries = [];
        foreach (['opening_stock', 'goods_receipt', 'goods_receipt_reversal', 'delivery'] as $i => $source) {
            $entries[] = ['id' => $i + 1, 'source_type' => $source, 'source_id' => $i === 2 ? 'D1' : 'D'.$i, 'source_line' => 'L1',
                'kind' => match ($i) {
                    0 => 'opening',1 => 'receipt',default => 'issue'
                }, 'product_id' => 10, 'warehouse_id' => 1, 'quantity' => '1.000000', 'recorded_at' => '2026-12-01'];
        }
        foreach (InventoryCostingMethod::cases() as $method) {
            foreach ([[1 => '10.00', 2 => '30.00'], [1 => '10.00']] as $costs) {
                $result = StockValuationEngine::evaluate($products, $entries, $costs, $method);
                $this->assertTrue($result['is_valuation_complete']);
                $this->assertSame('10.00', $result['net_cogs_bdt']);
                $this->assertSame('0.00', $result['closing_on_hand_value_bdt']);
                $this->assertSame($costs[2] ?? null, $result['valued_movements'][2]['movement_value_bdt']);
            }
        }
    }

    public function test_delivery_reversal_restores_cost_layers_before_replacement_delivery(): void
    {
        $products = [10 => ['code' => 'A', 'name' => 'A', 'unit' => 'kg']];
        $entries = [];
        foreach (['opening_stock', 'goods_receipt', 'delivery', 'delivery_reversal', 'delivery'] as $i => $source) {
            $entries[] = ['id' => $i + 1, 'source_type' => $source, 'source_id' => $i === 3 ? 'D2' : 'D'.$i, 'source_line' => 'L1',
                'kind' => $i === 0 ? 'opening' : ($source === 'delivery' ? 'issue' : 'receipt'),
                'product_id' => 10, 'warehouse_id' => 1, 'quantity' => '1.000000', 'recorded_at' => '2026-12-01'];
        }
        foreach (InventoryCostingMethod::cases() as $method) {
            $before = StockValuationEngine::evaluate($products, array_slice($entries, 0, 4), [1 => '10.00', 2 => '30.00'], $method);
            $this->assertSame('0.00', $before['net_cogs_bdt']);
            $this->assertSame('40.00', $before['closing_on_hand_value_bdt']);
            $purchase = $entries;
            $purchase[2]['source_type'] = 'purchase_return';
            $purchase[3]['source_type'] = 'purchase_return_reversal';
            $corrected = StockValuationEngine::evaluate($products, $purchase, [1 => '10.00', 2 => '30.00'], $method);
            $this->assertSame('0.00', $corrected['purchase_return_outflow_bdt']);
            $this->assertSame($method === InventoryCostingMethod::WeightedAverage ? '20.00' : '10.00', $corrected['net_cogs_bdt']);
            $after = StockValuationEngine::evaluate($products, $entries, [1 => '10.00', 2 => '30.00'], $method);
            $this->assertSame($method === InventoryCostingMethod::WeightedAverage ? '20.00' : '10.00', $after['net_cogs_bdt']);
        }
    }

    public function test_partial_returns_clear_the_original_issue_value_without_rounding_drift(): void
    {
        $products = [10 => ['code' => 'A', 'name' => 'A', 'unit' => 'kg']];
        $entries = [];
        foreach (['opening_stock', 'delivery', 'sales_return', 'sales_return', 'sales_return'] as $index => $source) {
            $entries[] = [
                'id' => $index + 1, 'source_type' => $source, 'source_id' => 'S-'.$index, 'source_line' => 'L1',
                'kind' => match ($index) {
                    0 => 'opening',
                    1 => 'issue',
                    default => 'receipt',
                },
                'product_id' => 10, 'warehouse_id' => 1, 'quantity' => $index < 2 ? '3.000000' : '1.000000',
                'recorded_at' => '2026-12-01',
            ];
        }
        foreach (InventoryCostingMethod::cases() as $method) {
            $report = StockValuationEngine::evaluate($products, $entries, [1 => '0.333333'], $method, 1, [3 => 2, 4 => 2, 5 => 2]);
            $this->assertSame(['1.00', '1.00', '0.33', '0.34', '0.33'], array_column($report['valued_movements'], 'movement_value_bdt'));
            $this->assertSame('1.00', $report['sales_return_cost_reversal_bdt']);
            $undo = ['id' => 6, 'source_type' => 'sales_return_reversal', 'kind' => 'issue'] + $entries[4];
            $corrected = StockValuationEngine::evaluate($products, [...$entries, $undo], [1 => '0.333333'], $method, 1, [3 => 2, 4 => 2, 5 => 2]);
            $this->assertSame('0.67', $corrected['closing_on_hand_value_bdt']);
            $this->assertSame('0.33', $corrected['net_cogs_bdt']);
            $replacement = ['id' => 7, 'source_id' => 'replacement'] + $entries[4];
            $again = StockValuationEngine::evaluate($products, [...$entries, $undo, $replacement], [1 => '0.333333'], $method, 1, [3 => 2, 4 => 2, 5 => 2, 7 => 2]);
            $this->assertSame('1.00', $again['closing_on_hand_value_bdt']);
            $this->assertSame('0.00', $again['net_cogs_bdt']);
        }
    }

    public function test_weighted_average_conserves_transfer_values_handles_returns_and_clears_pool_on_depletion(): void
    {
        $products = [
            10 => ['code' => 'PRD-010', 'name' => 'Basmati Rice', 'unit' => 'kg'],
        ];

        $entries = [
            [
                'id' => 1, 'source_type' => 'opening_stock', 'source_id' => 'OPN-1', 'source_line' => 'L1',
                'kind' => 'opening', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '10.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '10.000000',
                'recorded_at' => '2026-12-01T06:00:00Z',
            ],
            [
                'id' => 2, 'source_type' => 'goods_receipt', 'source_id' => 'GRN-1', 'source_line' => 'L1',
                'kind' => 'receipt', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '5.000000', 'on_hand_before' => '10.000000', 'on_hand_after' => '15.000000',
                'recorded_at' => '2026-12-02T06:00:00Z',
            ],
            [
                'id' => 3, 'source_type' => 'delivery', 'source_id' => 'DEL-1', 'source_line' => 'L1',
                'kind' => 'issue', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '6.000000', 'on_hand_before' => '15.000000', 'on_hand_after' => '9.000000',
                'recorded_at' => '2026-12-03T06:00:00Z',
            ],
            [
                'id' => 4, 'source_type' => 'stock_transfer_dispatch', 'source_id' => 'TRF-1', 'source_line' => 'L1',
                'kind' => 'transfer_dispatch', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => 2, 'dispatch_id' => null,
                'quantity' => '4.000000', 'on_hand_before' => '9.000000', 'on_hand_after' => '5.000000',
                'recorded_at' => '2026-12-04T06:00:00Z',
            ],
            [
                'id' => 5, 'source_type' => 'stock_transfer_receipt', 'source_id' => 'RCP-T1', 'source_line' => 'L1',
                'kind' => 'transfer_receipt', 'product_id' => 10, 'warehouse_id' => 2,
                'destination_warehouse_id' => null, 'dispatch_id' => 4,
                'quantity' => '2.500000', 'on_hand_before' => '0.000000', 'on_hand_after' => '2.500000',
                'recorded_at' => '2026-12-05T06:00:00Z',
            ],
            [
                'id' => 6, 'source_type' => 'sales_return', 'source_id' => 'SRT-1', 'source_line' => 'L1',
                'kind' => 'receipt', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '2.000000', 'on_hand_before' => '5.000000', 'on_hand_after' => '7.000000',
                'recorded_at' => '2026-12-06T06:00:00Z',
            ],
        ];

        $inboundCosts = [
            1 => '100.000000',
            2 => '130.000000',
        ];
        $returnLinks = [6 => 3];

        // Pool on WH1 after id=1 (10@100=1000) & id=2 (5@130=650): 15 units = 1650.00 BDT (avg 110.00)
        // id=3 delivery 6 units => COGS = 660.00, remaining 9 units = 990.00
        // id=4 dispatch 4 units => transit = 440.00, WH1 remaining 5 units = 550.00
        // id=5 partial receipt 2.5 units => WH2 received = 275.00, remaining in transit = 1.5 units = 165.00
        // id=6 sales return 2 units @ id=3 unit cost 110.00 => reversal = 220.00, WH1 = 7 units = 770.00
        $companyReport = StockValuationEngine::evaluate(
            $products,
            $entries,
            $inboundCosts,
            InventoryCostingMethod::WeightedAverage,
            null,
            $returnLinks,
            true,
        );

        $this->assertTrue($companyReport['is_valuation_complete']);
        $this->assertSame('1045.00', $companyReport['closing_on_hand_value_bdt']);
        $this->assertSame('165.00', $companyReport['open_in_transit_value_bdt']);
        $this->assertSame('1210.00', $companyReport['total_inventory_asset_bdt']);
        $this->assertSame('660.00', $companyReport['gross_delivery_cogs_bdt']);
        $this->assertSame('220.00', $companyReport['sales_return_cost_reversal_bdt']);
        $this->assertSame('440.00', $companyReport['net_cogs_bdt']);

        // Deplete WH1 completely with final delivery of 7 units => pool must reach 0.00 exactly
        $entries[] = [
            'id' => 7, 'source_type' => 'delivery', 'source_id' => 'DEL-2', 'source_line' => 'L1',
            'kind' => 'issue', 'product_id' => 10, 'warehouse_id' => 1,
            'destination_warehouse_id' => null, 'dispatch_id' => null,
            'quantity' => '7.000000', 'on_hand_before' => '7.000000', 'on_hand_after' => '0.000000',
            'recorded_at' => '2026-12-07T06:00:00Z',
        ];
        $wh1Report = StockValuationEngine::evaluate(
            $products,
            $entries,
            $inboundCosts,
            InventoryCostingMethod::WeightedAverage,
            1,
            $returnLinks,
            true,
        );

        $this->assertSame('0.000000', $wh1Report['products'][0]['on_hand_quantity']);
        $this->assertSame('0.00', $wh1Report['products'][0]['total_value_bdt']);
        $this->assertSame('1430.00', $wh1Report['gross_delivery_cogs_bdt']);
        $this->assertSame('1210.00', $wh1Report['net_cogs_bdt']);
    }

    public function test_fifo_consumes_oldest_cost_layers_first_and_flags_uncosted_entries(): void
    {
        $products = [
            20 => ['code' => 'PRD-020', 'name' => 'Mustard Oil', 'unit' => 'ltr'],
        ];
        $entries = [
            [
                'id' => 10, 'source_type' => 'opening_stock', 'source_id' => 'OPN-2', 'source_line' => 'L1',
                'kind' => 'opening', 'product_id' => 20, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '4.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '4.000000',
                'recorded_at' => '2026-12-01T06:00:00Z',
            ],
            [
                'id' => 11, 'source_type' => 'goods_receipt', 'source_id' => 'GRN-2', 'source_line' => 'L1',
                'kind' => 'receipt', 'product_id' => 20, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '6.000000', 'on_hand_before' => '4.000000', 'on_hand_after' => '10.000000',
                'recorded_at' => '2026-12-02T06:00:00Z',
            ],
            [
                'id' => 12, 'source_type' => 'delivery', 'source_id' => 'DEL-10', 'source_line' => 'L1',
                'kind' => 'issue', 'product_id' => 20, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '5.000000', 'on_hand_before' => '10.000000', 'on_hand_after' => '5.000000',
                'recorded_at' => '2026-12-03T06:00:00Z',
            ],
        ];

        // Layer 1: 4 * 200 = 800; Layer 2: 6 * 250 = 1500
        // Issue 5: consumes 4 * 200 (800) + 1 * 250 (250) = 1050.00 COGS; closing 5 * 250 = 1250.00
        $fifo = StockValuationEngine::evaluate(
            $products,
            $entries,
            [10 => '200.000000', 11 => '250.000000'],
            InventoryCostingMethod::Fifo,
            1,
            [],
            true,
        );

        $this->assertSame('1050.00', $fifo['gross_delivery_cogs_bdt']);
        $this->assertSame('1250.00', $fifo['closing_on_hand_value_bdt']);
        $this->assertSame('250.000000', $fifo['products'][0]['unit_cost_bdt']);

        // Missing inbound cost rejects in strict mode and marks incomplete in lenient mode
        $nonStrict = StockValuationEngine::evaluate(
            $products,
            $entries,
            [10 => '200.000000'],
            InventoryCostingMethod::Fifo,
            1,
            [],
            false,
        );
        $this->assertFalse($nonStrict['is_valuation_complete']);
        $this->assertSame([11, 12], $nonStrict['uncosted_entry_ids']);

        $this->expectException(DomainException::class);
        StockValuationEngine::evaluate(
            $products,
            $entries,
            [10 => '200.000000'],
            InventoryCostingMethod::Fifo,
            1,
            [],
            true,
        );
    }
}
