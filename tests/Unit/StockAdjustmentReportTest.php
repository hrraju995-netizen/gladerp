<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\StockAdjustmentReport;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for StockAdjustmentReport warehouse adjustment and damage register. */
class StockAdjustmentReportTest extends TestCase
{
    private const ADJ_1 = '11111111-1111-4111-8111-111111111111';

    private const ADJ_2 = '22222222-2222-4222-8222-222222222222';

    private const ADJ_3 = '33333333-3333-4333-8333-333333333333';

    public function test_warehouse_adjustment_register_computes_net_and_rejects_mismatches(): void
    {
        $products = [
            10 => ['code' => 'PRD-001', 'name' => 'Refined Rice', 'unit' => 'kg'],
            11 => ['code' => 'PRD-002', 'name' => 'Palm Oil', 'unit' => 'ltr'],
        ];
        $adjustments = [
            self::ADJ_1 => [
                'adjustment_kind' => 'damage',
                'adjustment_date' => '2026-12-11',
                'reason' => 'Rainwater damage',
                'evidence_reference' => 'DMG-01',
            ],
            self::ADJ_2 => [
                'adjustment_kind' => 'surplus',
                'adjustment_date' => '2026-12-11',
                'reason' => 'Cycle count surplus',
                'evidence_reference' => 'CNT-01',
            ],
            self::ADJ_3 => [
                'adjustment_kind' => 'shortage',
                'adjustment_date' => '2026-12-12',
                'reason' => 'Cycle count shortage',
                'evidence_reference' => 'CNT-02',
            ],
        ];

        $entries = [
            (object) [
                'id' => 801, 'source_type' => 'stock_damage', 'source_id' => self::ADJ_1,
                'source_line' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'kind' => 'issue',
                'product_id' => 10, 'warehouse_id' => 1, 'quantity' => '1.250000',
                'on_hand_before' => '10.000000', 'on_hand_after' => '8.750000',
                'recorded_at' => '2026-12-11T09:00:00Z',
            ],
            (object) [
                'id' => 802, 'source_type' => 'stock_adjustment_in', 'source_id' => self::ADJ_2,
                'source_line' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'kind' => 'receipt',
                'product_id' => 10, 'warehouse_id' => 1, 'quantity' => '0.500000',
                'on_hand_before' => '8.750000', 'on_hand_after' => '9.250000',
                'recorded_at' => '2026-12-11T10:00:00Z',
            ],
            (object) [
                'id' => 803, 'source_type' => 'stock_adjustment_out', 'source_id' => self::ADJ_3,
                'source_line' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'kind' => 'issue',
                'product_id' => 11, 'warehouse_id' => 1, 'quantity' => '2.000000',
                'on_hand_before' => '12.000000', 'on_hand_after' => '10.000000',
                'recorded_at' => '2026-12-12T10:00:00Z',
            ],
        ];

        $register = StockAdjustmentReport::warehouseAdjustmentRegister(1, $products, $adjustments, $entries);
        $this->assertSame(3, $register['total_entries']);
        $this->assertSame(1, $register['damage_entries_count']);
        $this->assertSame(1, $register['outbound_adjustment_count']);
        $this->assertSame(1, $register['inbound_adjustment_count']);
        $this->assertSame('1.250000', $register['products'][0]['total_damage_out']);
        $this->assertSame('0.500000', $register['products'][0]['total_in']);
        $this->assertSame('out', $register['products'][0]['net_direction']);
        $this->assertSame('0.750000', $register['products'][0]['net_quantity']);
        $this->assertSame('2.000000', $register['products'][1]['total_other_out']);

        $badSource = [(object) [...get_object_vars($entries[0]), 'source_type' => 'stock_adjustment_in']];
        try {
            StockAdjustmentReport::warehouseAdjustmentRegister(1, $products, $adjustments, $badSource);
            $this->fail('Mismatched source type was accepted by adjustment register.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $wrongWarehouse = [(object) [...get_object_vars($entries[0]), 'warehouse_id' => 2]];
        try {
            StockAdjustmentReport::warehouseAdjustmentRegister(1, $products, $adjustments, $wrongWarehouse);
            $this->fail('Cross-warehouse entry was accepted by adjustment register.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
