<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class ContraTransferPresentationTest extends TestCase
{
    public function test_contra_routes_remain_inactive_and_register_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.contra.register',
            'accounting.contra.store',
            'accounting.contra.update',
            'accounting.contra.review',
            'accounting.contra.post',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $transferKey = '11111111-1111-4111-8111-111111111111';
        $html = view('preview.contra-transfer-register', [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-31',
            'total_transfers' => 1,
            'active_transfers' => 1,
            'reversed_transfers' => 0,
            'total_transferred_bdt' => '300.50',
            'combined_liquidity_impact_bdt' => '0.00',
            'transfers' => [[
                'transfer_key' => $transferKey,
                'journal_entry_id' => 901,
                'posting_date' => '2026-12-11',
                'source_account_code' => 'SYN-CASH',
                'source_account_name' => 'Cash in Hand',
                'destination_account_code' => 'SYN-BANK',
                'destination_account_name' => 'Bank Account',
                'reference_note' => 'Cash deposit slip #CD-01',
                'amount_bdt' => '300.50',
                'is_reversed' => false,
                'status' => 'posted',
            ]],
        ])->render();

        $this->assertStringContainsString('01-12-2026 to 31-12-2026', $html);
        $this->assertStringContainsString('300.50', $html);
        $this->assertStringContainsString('Combined Cash/Bank Liquidity Impact: <strong>0.00 BDT</strong>', $html);
        $this->assertStringContainsString('SYN-CASH — Cash in Hand', $html);
        $this->assertStringContainsString('SYN-BANK — Bank Account', $html);
        $this->assertStringContainsString('Q28 expense/charge policy approval', $html);
    }
}
