<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class StockAdjustmentPresentationTest extends TestCase
{
    public function test_stock_adjustment_routes_remain_inactive_and_register_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'inventory.adjustments.register',
            'inventory.adjustments.store',
            'inventory.adjustments.update',
            'inventory.adjustments.review',
            'inventory.adjustments.post',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $adjustmentKey = '11111111-1111-4111-8111-111111111111';
        $lineKey = '22222222-2222-4222-8222-222222222222';

        $html = view('preview.stock-adjustment-register', [
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'warehouse_id' => 1,
            'total_entries' => 1,
            'damage_entries_count' => 1,
            'outbound_adjustment_count' => 0,
            'inbound_adjustment_count' => 0,
            'products' => [[
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'total_damage_out' => '1.250000',
                'total_other_out' => '0.000000',
                'total_in' => '0.000000',
                'net_direction' => 'out',
                'net_quantity' => '1.250000',
            ]],
            'entries' => [[
                'entry_id' => 801,
                'adjustment_key' => $adjustmentKey,
                'line_key' => $lineKey,
                'adjustment_kind' => 'damage',
                'adjustment_date' => '2026-12-11',
                'reason' => 'Rainwater damage in rack B',
                'evidence_reference' => 'DMG-RPT-01',
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'direction' => 'out',
                'quantity' => '1.250000',
                'on_hand_before' => '10.000000',
                'on_hand_after' => '8.750000',
                'recorded_at' => '2026-12-11T09:00:00Z',
            ]],
        ])->render();

        $this->assertStringContainsString('WH-DHAKA — Dhaka Central', $html);
        $this->assertStringContainsString('PRD-001 — Refined Rice', $html);
        $this->assertStringContainsString('DMG-RPT-01', $html);
        $this->assertStringContainsString('1.250000', $html);
        $this->assertStringContainsString('8.750000', $html);
        $this->assertStringContainsString('Q19/Q20/Q28 accounting policy approval', $html);
    }
}
