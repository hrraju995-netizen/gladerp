<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class LowStockAlertPresentationTest extends TestCase
{
    public function test_low_stock_alert_routes_remain_inactive_and_register_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'inventory.alerts.register',
            'inventory.alerts.thresholds.save',
            'inventory.alerts.acknowledge',
            'inventory.alerts.dispatch',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $html = view('preview.low-stock-alerts', [
            'warehouse_id' => 5,
            'warehouse_code' => 'WH-MAIN',
            'warehouse_name' => 'Main Dhaka Warehouse',
            'basis' => 'on_hand',
            'configured_thresholds' => 3,
            'triggered_alerts' => 2,
            'out_of_stock_count' => 1,
            'below_minimum_count' => 1,
            'at_minimum_count' => 0,
            'acknowledged_alerts' => 1,
            'unacknowledged_alerts' => 1,
            'alerts' => [
                [
                    'threshold_id' => 40,
                    'product_id' => 201,
                    'product_code' => 'SKU-01',
                    'product_name' => 'Barcode Scanner',
                    'unit' => 'pcs',
                    'severity' => 'out_of_stock',
                    'on_hand_quantity' => '0.000000',
                    'minimum_quantity' => '10.000000',
                    'shortfall_quantity' => '10.000000',
                    'reorder_target_quantity' => null,
                    'suggested_replenishment_quantity' => '10.000000',
                    'is_acknowledged' => false,
                    'acknowledged_at' => null,
                    'acknowledged_by' => null,
                    'acknowledgment_note' => null,
                ],
                [
                    'threshold_id' => 41,
                    'product_id' => 202,
                    'product_code' => 'SKU-02',
                    'product_name' => 'Thermal Paper Roll',
                    'unit' => 'box',
                    'severity' => 'below_minimum',
                    'on_hand_quantity' => '4.500000',
                    'minimum_quantity' => '10.000000',
                    'shortfall_quantity' => '5.500000',
                    'reorder_target_quantity' => '25.000000',
                    'suggested_replenishment_quantity' => '20.500000',
                    'is_acknowledged' => true,
                    'acknowledged_at' => '2026-12-12 00:05:00+00',
                    'acknowledged_by' => 9,
                    'acknowledgment_note' => 'PO raised #PO-109',
                ],
            ],
        ])->render();

        $this->assertStringContainsString('WH-MAIN — Main Dhaka Warehouse', $html);
        $this->assertStringContainsString('Evaluation Basis: <strong>on_hand</strong>', $html);
        $this->assertStringContainsString('SKU-01 — Barcode Scanner', $html);
        $this->assertStringContainsString('SKU-02 — Thermal Paper Roll', $html);
        $this->assertStringContainsString('5.500000', $html);
        $this->assertStringContainsString('20.500000', $html);
        $this->assertStringContainsString('Q36', $html);
    }
}
