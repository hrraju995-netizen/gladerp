<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class TradeReturnPresentationTest extends TestCase
{
    public function test_trade_return_routes_remain_inactive_and_summary_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'purchase.returns.report',
            'purchase.returns.store',
            'purchase.returns.update',
            'purchase.returns.review',
            'purchase.returns.post',
            'sales.returns.report',
            'sales.returns.store',
            'sales.returns.update',
            'sales.returns.review',
            'sales.returns.post',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $orderKey = '11111111-1111-4111-8111-111111111111';
        $lineKey = '22222222-2222-4222-8222-222222222222';
        $fulfilmentKey = '33333333-3333-4333-8333-333333333333';
        $returnKey = '44444444-4444-4444-8444-444444444444';

        $purchaseHtml = view('preview.trade-return-summary', [
            'order_kind' => 'purchase',
            'order_key' => $orderKey,
            'fulfilment_key' => $fulfilmentKey,
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'party' => (object) ['id' => 5, 'code' => 'SUP-001', 'name' => 'Shapla Traders'],
            'total_lines' => 1,
            'returned_lines_count' => 1,
            'fully_returned_lines_count' => 0,
            'total_return_entries' => 1,
            'lines' => [[
                'order_line_key' => $lineKey,
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'fulfilled_quantity' => '10.000000',
                'returned_quantity' => '2.500000',
                'net_quantity' => '7.500000',
                'status' => 'partially_returned',
                'return_entries' => [[
                    'entry_id' => 701,
                    'return_key' => $returnKey,
                    'quantity' => '2.500000',
                    'recorded_at' => '2026-12-11T10:00:00Z',
                ]],
            ]],
        ])->render();

        $this->assertStringContainsString('Purchase Return Summary · WH-DHAKA — Dhaka Central', $purchaseHtml);
        $this->assertStringContainsString('SUP-001 — Shapla Traders', $purchaseHtml);
        $this->assertStringContainsString('7.500000', $purchaseHtml);
        $this->assertStringContainsString('partially_returned', $purchaseHtml);
        $this->assertStringContainsString('deferred until Q21 accounting rules are explicitly approved', $purchaseHtml);

        $salesHtml = view('preview.trade-return-summary', [
            'order_kind' => 'sales',
            'order_key' => $orderKey,
            'fulfilment_key' => $fulfilmentKey,
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'party' => (object) ['id' => 15, 'code' => 'CUS-001', 'name' => 'Padma Store'],
            'total_lines' => 1,
            'returned_lines_count' => 1,
            'fully_returned_lines_count' => 1,
            'total_return_entries' => 1,
            'lines' => [[
                'order_line_key' => $lineKey,
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'fulfilled_quantity' => '6.000000',
                'returned_quantity' => '6.000000',
                'net_quantity' => '0.000000',
                'status' => 'fully_returned',
                'return_entries' => [[
                    'entry_id' => 702,
                    'return_key' => $returnKey,
                    'quantity' => '6.000000',
                    'recorded_at' => '2026-12-12T10:00:00Z',
                ]],
            ]],
        ])->render();

        $this->assertStringContainsString('Sales Return Summary · WH-DHAKA — Dhaka Central', $salesHtml);
        $this->assertStringContainsString('CUS-001 — Padma Store', $salesHtml);
        $this->assertStringContainsString('0.000000', $salesHtml);
        $this->assertStringContainsString('fully_returned', $salesHtml);
    }
}
