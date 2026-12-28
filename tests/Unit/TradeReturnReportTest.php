<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\TradeOrderKind;
use App\TradeReturnReport;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for TradeReturnReport fulfilment reconciliation. */
class TradeReturnReportTest extends TestCase
{
    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const LINE_2 = '33333333-3333-4333-8333-333333333333';

    private const RETURN_1 = '44444444-4444-4444-8444-444444444444';

    private const RETURN_2 = '55555555-5555-4555-8555-555555555555';

    public function test_fulfilment_return_summary_computes_partial_full_none_and_rejects_anomalies(): void
    {
        $products = [
            10 => ['code' => 'PRD-001', 'name' => 'Refined Rice', 'unit' => 'kg'],
            11 => ['code' => 'PRD-002', 'name' => 'Palm Oil', 'unit' => 'ltr'],
        ];
        $fulfilled = [
            ['order_line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000'],
            ['order_line_key' => self::LINE_2, 'product_id' => 11, 'quantity' => '5.000000'],
        ];

        $purchaseEntries = [
            (object) [
                'id' => 701, 'source_type' => 'purchase_return', 'source_id' => self::RETURN_1,
                'source_line' => self::LINE_1, 'kind' => 'issue', 'product_id' => 10,
                'warehouse_id' => 1, 'quantity' => '2.500000', 'recorded_at' => '2026-12-11T10:00:00Z',
            ],
            (object) [
                'id' => 702, 'source_type' => 'purchase_return', 'source_id' => self::RETURN_2,
                'source_line' => self::LINE_2, 'kind' => 'issue', 'product_id' => 11,
                'warehouse_id' => 1, 'quantity' => '5.000000', 'recorded_at' => '2026-12-11T11:00:00Z',
            ],
        ];

        $summary = TradeReturnReport::fulfilmentReturnSummary(
            TradeOrderKind::Purchase,
            $products,
            $fulfilled,
            $purchaseEntries,
        );

        $this->assertSame('purchase', $summary['order_kind']);
        $this->assertSame(2, $summary['total_lines']);
        $this->assertSame(2, $summary['returned_lines_count']);
        $this->assertSame(1, $summary['fully_returned_lines_count']);
        $this->assertSame(2, $summary['total_return_entries']);
        $this->assertSame('2.500000', $summary['lines'][0]['returned_quantity']);
        $this->assertSame('7.500000', $summary['lines'][0]['net_quantity']);
        $this->assertSame('partially_returned', $summary['lines'][0]['status']);
        $this->assertSame('0.000000', $summary['lines'][1]['net_quantity']);
        $this->assertSame('fully_returned', $summary['lines'][1]['status']);

        $salesNone = TradeReturnReport::fulfilmentReturnSummary(TradeOrderKind::Sales, $products, $fulfilled, []);
        $this->assertSame(0, $salesNone['returned_lines_count']);
        $this->assertSame('none', $salesNone['lines'][0]['status']);

        try {
            TradeReturnReport::fulfilmentReturnSummary(TradeOrderKind::Sales, $products, $fulfilled, $purchaseEntries);
            $this->fail('Purchase return ledger rows were accepted for Sales return report.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $overReturn = [
            ...$purchaseEntries,
            (object) [
                'id' => 703, 'source_type' => 'purchase_return', 'source_id' => self::RETURN_2,
                'source_line' => self::LINE_1, 'kind' => 'issue', 'product_id' => 10,
                'warehouse_id' => 1, 'quantity' => '8.000000', 'recorded_at' => '2026-12-11T12:00:00Z',
            ],
        ];
        try {
            TradeReturnReport::fulfilmentReturnSummary(TradeOrderKind::Purchase, $products, $fulfilled, $overReturn);
            $this->fail('Over-return ledger entries were accepted by report.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
