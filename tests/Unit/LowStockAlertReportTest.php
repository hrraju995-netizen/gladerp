<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\LowStockAlertReport;
use App\LowStockThresholdDocument;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LowStockAlertReportTest extends TestCase
{
    public function test_threshold_document_lifecycle_and_validation_guards(): void
    {
        $doc = LowStockThresholdDocument::create(
            warehouseId: 5,
            productId: 202,
            minimumQuantity: '10',
            reorderTargetQuantity: '25.5',
            note: 'Seasonal safety stock',
        );

        $this->assertSame('10.000000', $doc->minimumQuantity);
        $this->assertSame('25.500000', $doc->reorderTargetQuantity);
        $this->assertTrue($doc->isActive);
        $this->assertSame(1, $doc->version);

        $revised = $doc->revise(
            expectedVersion: 1,
            minimumQuantity: '12.250000',
            reorderTargetQuantity: '30.000000',
            note: 'Raised minimum',
            isActive: false,
        );
        $this->assertSame(2, $revised->version);
        $this->assertFalse($revised->isActive);

        $restored = LowStockThresholdDocument::restore($revised->snapshot());
        $this->assertSame($revised->snapshot(), $restored->snapshot());

        try {
            LowStockThresholdDocument::create(5, 202, '0', null, null);
            $this->fail('Accepted zero minimum threshold.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            LowStockThresholdDocument::create(5, 202, '10.000000', '9.999999', null);
            $this->fail('Accepted reorder target below minimum threshold.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            LowStockThresholdDocument::create(5, 202, '10.1234567', null, null);
            $this->fail('Accepted quantity with more than 6 decimals.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_evaluates_exact_shortfalls_severities_and_replenishment_from_ledger_on_hand(): void
    {
        $report = LowStockAlertReport::evaluate(
            warehouseId: 5,
            warehouseCode: 'WH-MAIN',
            warehouseName: 'Main Dhaka Warehouse',
            thresholds: [
                ['threshold_id' => 40, 'product_id' => 201, 'minimum_quantity' => '10.000000', 'reorder_target_quantity' => null, 'is_active' => true],
                ['threshold_id' => 41, 'product_id' => 202, 'minimum_quantity' => '10.000000', 'reorder_target_quantity' => '25.000000', 'is_active' => true],
                ['threshold_id' => 42, 'product_id' => 203, 'minimum_quantity' => '10.000000', 'reorder_target_quantity' => '20.000000', 'is_active' => true],
                ['threshold_id' => 43, 'product_id' => 204, 'minimum_quantity' => '5.000000', 'reorder_target_quantity' => '15.000000', 'is_active' => true],
                ['threshold_id' => 44, 'product_id' => 205, 'minimum_quantity' => '100.000000', 'reorder_target_quantity' => null, 'is_active' => false],
            ],
            productsById: [
                201 => ['code' => 'SKU-01', 'name' => 'Barcode Scanner', 'unit' => 'pcs'],
                202 => ['code' => 'SKU-02', 'name' => 'Thermal Paper Roll', 'unit' => 'box'],
                203 => ['code' => 'SKU-03', 'name' => 'POS Printer', 'unit' => 'pcs'],
                204 => ['code' => 'SKU-04', 'name' => 'Receipt Ribbon', 'unit' => 'pcs'],
                205 => ['code' => 'SKU-05', 'name' => 'Disabled Threshold Item', 'unit' => 'pcs'],
            ],
            onHandByProductId: [
                202 => '4.500000',
                203 => '50.000000',
                204 => '5.000000',
            ],
            latestAcknowledgmentsByThresholdId: [
                41 => [
                    'acknowledged_at' => '2026-12-12 00:05:00+00',
                    'acknowledged_by' => 9,
                    'note' => 'PO raised #PO-109',
                ],
            ],
        );

        $this->assertSame('on_hand', $report['basis']);
        $this->assertSame(4, $report['configured_thresholds']);
        $this->assertSame(3, $report['triggered_alerts']);
        $this->assertSame(1, $report['out_of_stock_count']);
        $this->assertSame(1, $report['below_minimum_count']);
        $this->assertSame(1, $report['at_minimum_count']);
        $this->assertSame(1, $report['acknowledged_alerts']);
        $this->assertSame(2, $report['unacknowledged_alerts']);

        $this->assertSame('SKU-01', $report['alerts'][0]['product_code']);
        $this->assertSame('out_of_stock', $report['alerts'][0]['severity']);
        $this->assertSame('10.000000', $report['alerts'][0]['shortfall_quantity']);
        $this->assertSame('10.000000', $report['alerts'][0]['suggested_replenishment_quantity']);

        $this->assertSame('SKU-02', $report['alerts'][1]['product_code']);
        $this->assertSame('below_minimum', $report['alerts'][1]['severity']);
        $this->assertSame('5.500000', $report['alerts'][1]['shortfall_quantity']);
        $this->assertSame('20.500000', $report['alerts'][1]['suggested_replenishment_quantity']);
        $this->assertTrue($report['alerts'][1]['is_acknowledged']);
        $this->assertSame('PO raised #PO-109', $report['alerts'][1]['acknowledgment_note']);

        $this->assertSame('SKU-04', $report['alerts'][2]['product_code']);
        $this->assertSame('at_minimum', $report['alerts'][2]['severity']);
        $this->assertSame('0.000000', $report['alerts'][2]['shortfall_quantity']);
        $this->assertSame('10.000000', $report['alerts'][2]['suggested_replenishment_quantity']);
    }
}
