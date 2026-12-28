<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\StockLedgerReport;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for StockLedgerReport warehouse on-hand summary and in-transit conservation. */
class StockLedgerReportTest extends TestCase
{
    private const TRANSFER_1 = '11111111-1111-4111-8111-111111111111';

    private const TRANSFER_2 = '22222222-2222-4222-8222-222222222222';

    private const RECEIPT_1 = '33333333-3333-4333-8333-333333333333';

    private const RECEIPT_2 = '44444444-4444-4444-8444-444444444444';

    public function test_warehouse_stock_summary_computes_totals_and_rejects_broken_continuity(): void
    {
        $products = [
            10 => ['code' => 'PRD-001', 'name' => 'Refined Rice', 'unit' => 'kg'],
            11 => ['code' => 'PRD-002', 'name' => 'Palm Oil', 'unit' => 'ltr'],
        ];

        $entries = [
            (object) [
                'id' => 1, 'source_type' => 'opening_stock', 'source_id' => 'OPN-1', 'source_line' => 'L1',
                'kind' => 'opening', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '25.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '25.000000',
                'recorded_at' => '2026-12-10T04:00:00Z',
            ],
            (object) [
                'id' => 2, 'source_type' => 'goods_receipt', 'source_id' => 'GR-1', 'source_line' => 'L1',
                'kind' => 'receipt', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '5.500000', 'on_hand_before' => '25.000000', 'on_hand_after' => '30.500000',
                'recorded_at' => '2026-12-10T06:00:00Z',
            ],
            (object) [
                'id' => 3, 'source_type' => 'stock_transfer_dispatch', 'source_id' => self::TRANSFER_1, 'source_line' => 'L1',
                'kind' => 'transfer_dispatch', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => 2, 'dispatch_id' => null,
                'quantity' => '10.000000', 'on_hand_before' => '30.500000', 'on_hand_after' => '20.500000',
                'recorded_at' => '2026-12-11T05:00:00Z',
            ],
            (object) [
                'id' => 4, 'source_type' => 'delivery', 'source_id' => 'DEL-1', 'source_line' => 'L1',
                'kind' => 'issue', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => null,
                'quantity' => '4.250000', 'on_hand_before' => '20.500000', 'on_hand_after' => '16.250000',
                'recorded_at' => '2026-12-11T08:00:00Z',
            ],
            (object) [
                'id' => 5, 'source_type' => 'stock_transfer_receipt', 'source_id' => self::RECEIPT_1, 'source_line' => 'L1',
                'kind' => 'transfer_receipt', 'product_id' => 11, 'warehouse_id' => 1,
                'destination_warehouse_id' => null, 'dispatch_id' => 90,
                'quantity' => '12.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '12.000000',
                'recorded_at' => '2026-12-11T09:00:00Z',
            ],
        ];

        $summary = StockLedgerReport::warehouseStockSummary(1, $products, $entries);
        $this->assertSame(1, $summary['warehouse_id']);
        $this->assertCount(2, $summary['products']);
        $this->assertSame('30.500000', $summary['products'][0]['total_in']);
        $this->assertSame('14.250000', $summary['products'][0]['total_out']);
        $this->assertSame('16.250000', $summary['products'][0]['on_hand']);
        $this->assertSame('12.000000', $summary['products'][1]['on_hand']);
        $this->assertCount(5, $summary['movements']);

        $broken = $entries;
        $broken[1] = (object) [...get_object_vars($entries[1]), 'on_hand_before' => '24.000000', 'on_hand_after' => '29.500000'];
        try {
            StockLedgerReport::warehouseStockSummary(1, $products, $broken);
            $this->fail('Broken running balance continuity was accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $wrongWarehouse = [(object) [...get_object_vars($entries[0]), 'warehouse_id' => 2]];
        try {
            StockLedgerReport::warehouseStockSummary(1, $products, $wrongWarehouse);
            $this->fail('Cross-warehouse entry was accepted in warehouse summary.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_in_transit_report_tracks_open_partial_full_and_rejects_over_receipt(): void
    {
        $warehouses = [
            1 => ['code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            2 => ['code' => 'WH-CTG', 'name' => 'Chattogram Depot'],
            3 => ['code' => 'WH-SYL', 'name' => 'Sylhet Hub'],
        ];
        $products = [
            10 => ['code' => 'PRD-001', 'name' => 'Refined Rice', 'unit' => 'kg'],
        ];

        $entries = [
            (object) [
                'id' => 501, 'source_type' => 'stock_transfer_dispatch', 'source_id' => self::TRANSFER_1, 'source_line' => 'L1',
                'kind' => 'transfer_dispatch', 'product_id' => 10, 'warehouse_id' => 1,
                'destination_warehouse_id' => 2, 'dispatch_id' => null,
                'quantity' => '10.000000', 'on_hand_before' => '30.000000', 'on_hand_after' => '20.000000',
                'recorded_at' => '2026-12-11T05:00:00Z',
            ],
            (object) [
                'id' => 502, 'source_type' => 'stock_transfer_dispatch', 'source_id' => self::TRANSFER_2, 'source_line' => 'L1',
                'kind' => 'transfer_dispatch', 'product_id' => 10, 'warehouse_id' => 2,
                'destination_warehouse_id' => 3, 'dispatch_id' => null,
                'quantity' => '5.000000', 'on_hand_before' => '5.000000', 'on_hand_after' => '0.000000',
                'recorded_at' => '2026-12-11T06:00:00Z',
            ],
            (object) [
                'id' => 503, 'source_type' => 'stock_transfer_receipt', 'source_id' => self::RECEIPT_1, 'source_line' => 'L1',
                'kind' => 'transfer_receipt', 'product_id' => 10, 'warehouse_id' => 2,
                'destination_warehouse_id' => null, 'dispatch_id' => 501,
                'quantity' => '6.250000', 'on_hand_before' => '0.000000', 'on_hand_after' => '6.250000',
                'recorded_at' => '2026-12-11T07:00:00Z',
            ],
            (object) [
                'id' => 504, 'source_type' => 'stock_transfer_receipt', 'source_id' => self::RECEIPT_2, 'source_line' => 'L1',
                'kind' => 'transfer_receipt', 'product_id' => 10, 'warehouse_id' => 3,
                'destination_warehouse_id' => null, 'dispatch_id' => 502,
                'quantity' => '5.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '5.000000',
                'recorded_at' => '2026-12-11T08:00:00Z',
            ],
        ];

        $all = StockLedgerReport::inTransitReport($warehouses, $products, $entries);
        $this->assertSame(2, $all['total_dispatches']);
        $this->assertSame(0, $all['open_in_transit_count']);
        $this->assertSame(1, $all['partially_received_count']);
        $this->assertSame(1, $all['fully_received_count']);
        $this->assertSame('3.750000', $all['transfers'][0]['in_transit_quantity']);
        $this->assertSame('partially_received', $all['transfers'][0]['status']);
        $this->assertSame('0.000000', $all['transfers'][1]['in_transit_quantity']);
        $this->assertSame('fully_received', $all['transfers'][1]['status']);

        $filtered = StockLedgerReport::inTransitReport($warehouses, $products, $entries, 1);
        $this->assertSame(1, $filtered['total_dispatches']);
        $this->assertSame(501, $filtered['transfers'][0]['dispatch_entry_id']);

        $overReceipt = [
            ...$entries,
            (object) [
                'id' => 505, 'source_type' => 'stock_transfer_receipt', 'source_id' => self::RECEIPT_2, 'source_line' => 'L2',
                'kind' => 'transfer_receipt', 'product_id' => 10, 'warehouse_id' => 2,
                'destination_warehouse_id' => null, 'dispatch_id' => 501,
                'quantity' => '4.000000', 'on_hand_before' => '6.250000', 'on_hand_after' => '10.250000',
                'recorded_at' => '2026-12-11T09:00:00Z',
            ],
        ];
        try {
            StockLedgerReport::inTransitReport($warehouses, $products, $overReceipt);
            $this->fail('Over-receipt in ledger was accepted by in-transit report.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
