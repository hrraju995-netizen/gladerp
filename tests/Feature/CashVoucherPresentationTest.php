<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class CashVoucherPresentationTest extends TestCase
{
    public function test_cash_voucher_routes_remain_inactive_and_register_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.vouchers.register',
            'accounting.vouchers.store',
            'accounting.vouchers.update',
            'accounting.vouchers.review',
            'accounting.vouchers.post',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $html = view('preview.cash-voucher-register', [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-31',
            'kind_filter' => null,
            'total_vouchers' => 2,
            'active_vouchers' => 2,
            'reversed_vouchers' => 0,
            'total_receipts_bdt' => '1000.00',
            'total_payments_bdt' => '250.50',
            'net_cash_flow_bdt' => '749.50',
            'vouchers' => [
                [
                    'voucher_key' => '11111111-1111-4111-8111-111111111111',
                    'kind' => 'credit_voucher',
                    'kind_label' => 'Credit Voucher',
                    'journal_entry_id' => 951,
                    'posting_date' => '2026-12-11',
                    'cash_bank_account_code' => 'SYN-CASH',
                    'cash_bank_account_name' => 'Cash in Hand',
                    'payee_or_payer' => 'Synthetic Sundry Payer',
                    'reference' => 'CRV-2026-001',
                    'narration' => 'Cash receipt against miscellaneous income',
                    'line_count' => 1,
                    'total_amount_bdt' => '1000.00',
                    'is_reversed' => false,
                    'status' => 'posted',
                ],
                [
                    'voucher_key' => '22222222-2222-4222-8222-222222222222',
                    'kind' => 'debit_voucher',
                    'kind_label' => 'Debit Voucher',
                    'journal_entry_id' => 952,
                    'posting_date' => '2026-12-11',
                    'cash_bank_account_code' => 'SYN-CASH',
                    'cash_bank_account_name' => 'Cash in Hand',
                    'payee_or_payer' => 'Synthetic Utility Desk',
                    'reference' => null,
                    'narration' => 'Petty cash office expense payment',
                    'line_count' => 2,
                    'total_amount_bdt' => '250.50',
                    'is_reversed' => false,
                    'status' => 'posted',
                ],
            ],
        ])->render();

        $this->assertStringContainsString('01-12-2026 to 31-12-2026', $html);
        $this->assertStringContainsString('1000.00 BDT', $html);
        $this->assertStringContainsString('250.50 BDT', $html);
        $this->assertStringContainsString('749.50 BDT', $html);
        $this->assertStringContainsString('Credit Voucher', $html);
        $this->assertStringContainsString('Debit Voucher', $html);
        $this->assertStringContainsString('SYN-CASH — Cash in Hand', $html);
        $this->assertStringContainsString('Q12/Q28/Q34 policy rules', $html);
    }
}
