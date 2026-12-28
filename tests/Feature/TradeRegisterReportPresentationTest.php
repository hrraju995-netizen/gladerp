<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class TradeRegisterReportPresentationTest extends TestCase
{
    public function test_trade_report_routes_remain_inactive_and_registers_render(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'purchase.reports.register',
            'purchase.reports.register.export',
            'sales.reports.register',
            'sales.reports.register.export',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $billKey = '11111111-1111-4111-8111-111111111111';
        $invoiceKey = '44444444-4444-4444-8444-444444444444';

        $purchaseHtml = view('preview.trade-register', [
            'register_kind' => 'purchase',
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'warehouse_id' => 1,
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-31',
            'filter_party_id' => null,
            'total_documents' => 1,
            'active_documents' => 1,
            'reversed_documents' => 0,
            'total_amount_bdt' => '1000.00',
            'total_settled_bdt' => '250.00',
            'total_outstanding_bdt' => '750.00',
            'by_party' => [[
                'party_id' => 5,
                'party_code' => 'SUP-001',
                'party_name' => 'Shapla Traders',
                'document_count' => 1,
                'reversed_count' => 0,
                'total_amount_bdt' => '1000.00',
                'total_settled_bdt' => '250.00',
                'total_outstanding_bdt' => '750.00',
            ]],
            'documents' => [[
                'document_key' => $billKey,
                'party_id' => 5,
                'party_code' => 'SUP-001',
                'party_name' => 'Shapla Traders',
                'journal_entry_id' => 101,
                'posting_date' => '2026-12-10',
                'posted_amount_bdt' => '1000.00',
                'effective_amount_bdt' => '1000.00',
                'settled_bdt' => '250.00',
                'outstanding_bdt' => '750.00',
                'is_reversed' => false,
                'status' => 'partially_paid',
            ]],
        ])->render();

        $this->assertStringContainsString('Purchase Register · WH-DHAKA — Dhaka Central', $purchaseHtml);
        $this->assertStringContainsString('01-12-2026 to 31-12-2026', $purchaseHtml);
        $this->assertStringContainsString('SUP-001 — Shapla Traders', $purchaseHtml);
        $this->assertStringContainsString('partially_paid', $purchaseHtml);
        $this->assertStringContainsString('750.00', $purchaseHtml);

        $salesHtml = view('preview.trade-register', [
            'register_kind' => 'sales',
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'warehouse_id' => 1,
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-31',
            'filter_party_id' => null,
            'total_documents' => 1,
            'active_documents' => 0,
            'reversed_documents' => 1,
            'total_amount_bdt' => '0.00',
            'total_settled_bdt' => '0.00',
            'total_outstanding_bdt' => '0.00',
            'by_party' => [[
                'party_id' => 7,
                'party_code' => 'CUS-001',
                'party_name' => 'Padma Store',
                'document_count' => 1,
                'reversed_count' => 1,
                'total_amount_bdt' => '0.00',
                'total_settled_bdt' => '0.00',
                'total_outstanding_bdt' => '0.00',
            ]],
            'documents' => [[
                'document_key' => $invoiceKey,
                'party_id' => 7,
                'party_code' => 'CUS-001',
                'party_name' => 'Padma Store',
                'journal_entry_id' => 202,
                'posting_date' => '2026-12-11',
                'posted_amount_bdt' => '300.00',
                'effective_amount_bdt' => '0.00',
                'settled_bdt' => '0.00',
                'outstanding_bdt' => '0.00',
                'is_reversed' => true,
                'status' => 'reversed',
            ]],
        ])->render();

        $this->assertStringContainsString('Sales Register · WH-DHAKA — Dhaka Central', $salesHtml);
        $this->assertStringContainsString('CUS-001 — Padma Store', $salesHtml);
        $this->assertStringContainsString('reversed', $salesHtml);
    }
}
