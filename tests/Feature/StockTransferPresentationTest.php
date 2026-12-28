<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class StockTransferPresentationTest extends TestCase
{
    public function test_stock_transfer_routes_remain_inactive_and_reports_render(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'inventory.stock-ledger.show',
            'inventory.transfers.in-transit',
            'inventory.transfers.store',
            'inventory.transfers.update',
            'inventory.transfers.review',
            'inventory.transfers.dispatch-post',
            'inventory.transfers.receipts.store',
            'inventory.transfers.receipts.update',
            'inventory.transfers.receipts.review',
            'inventory.transfers.receipts.post',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $transferKey = '11111111-1111-4111-8111-111111111111';
        $receiptKey = '33333333-3333-4333-8333-333333333333';

        $ledgerHtml = view('preview.warehouse-stock-ledger', [
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'warehouse_id' => 1,
            'products' => [[
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'total_in' => '30.000000',
                'total_out' => '10.000000',
                'on_hand' => '20.000000',
            ]],
            'movements' => [[
                'entry_id' => 501,
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'kind' => 'transfer_dispatch',
                'direction' => 'out',
                'source_type' => 'stock_transfer_dispatch',
                'source_id' => $transferKey,
                'source_line' => '22222222-2222-4222-8222-222222222222',
                'destination_warehouse_id' => 2,
                'dispatch_id' => null,
                'quantity' => '10.000000',
                'on_hand_before' => '30.000000',
                'on_hand_after' => '20.000000',
                'recorded_at' => '2026-12-11T05:00:00Z',
            ]],
        ])->render();

        $this->assertStringContainsString('WH-DHAKA — Dhaka Central', $ledgerHtml);
        $this->assertStringContainsString('PRD-001 — Refined Rice', $ledgerHtml);
        $this->assertStringContainsString('20.000000', $ledgerHtml);
        $this->assertStringContainsString('transfer_dispatch', $ledgerHtml);
        $this->assertStringContainsString('11-12-2026 11:00', $ledgerHtml);

        $inTransitHtml = view('preview.stock-transfer-in-transit', [
            'warehouse' => (object) ['id' => 2, 'code' => 'WH-CTG', 'name' => 'Chattogram Depot'],
            'filter_warehouse_id' => 2,
            'total_dispatches' => 1,
            'open_in_transit_count' => 0,
            'partially_received_count' => 1,
            'fully_received_count' => 0,
            'transfers' => [[
                'dispatch_entry_id' => 501,
                'transfer_key' => $transferKey,
                'line_key' => '22222222-2222-4222-8222-222222222222',
                'source_warehouse_id' => 1,
                'source_warehouse_code' => 'WH-DHAKA',
                'source_warehouse_name' => 'Dhaka Central',
                'destination_warehouse_id' => 2,
                'destination_warehouse_code' => 'WH-CTG',
                'destination_warehouse_name' => 'Chattogram Depot',
                'product_id' => 10,
                'product_code' => 'PRD-001',
                'product_name' => 'Refined Rice',
                'unit' => 'kg',
                'dispatched_quantity' => '10.000000',
                'received_quantity' => '6.250000',
                'in_transit_quantity' => '3.750000',
                'status' => 'partially_received',
                'dispatched_at' => '2026-12-11T05:00:00Z',
                'receipt_entries' => [[
                    'entry_id' => 601,
                    'receipt_key' => $receiptKey,
                    'quantity' => '6.250000',
                    'recorded_at' => '2026-12-11T07:00:00Z',
                ]],
            ]],
        ])->render();

        $this->assertStringContainsString('WH-CTG — Chattogram Depot', $inTransitHtml);
        $this->assertStringContainsString('WH-DHAKA → WH-CTG', $inTransitHtml);
        $this->assertStringContainsString('10.000000', $inTransitHtml);
        $this->assertStringContainsString('6.250000', $inTransitHtml);
        $this->assertStringContainsString('3.750000', $inTransitHtml);
        $this->assertStringContainsString('partially_received', $inTransitHtml);
        $this->assertStringContainsString('never automatically written off', $inTransitHtml);
    }
}
