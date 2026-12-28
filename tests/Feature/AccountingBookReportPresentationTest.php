<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class AccountingBookReportPresentationTest extends TestCase
{
    public function test_accounting_book_routes_remain_inactive_and_views_render(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.day-book',
            'accounting.cash-book',
            'accounting.comparative-statements',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $dayBookHtml = view('preview.day-book', [
            'from_date' => '2026-12-10',
            'to_date' => '2026-12-11',
            'entry_count' => 1,
            'reversal_count' => 0,
            'total_debit_bdt' => '1000.00',
            'total_credit_bdt' => '1000.00',
            'difference_bdt' => '0.00',
            'entries' => [[
                'entry_id' => 101,
                'entry_key' => '10000000-0000-4000-8000-000000000101',
                'posting_date' => '2026-12-10',
                'kind' => 'posting',
                'reverses_entry_id' => null,
                'reversal_reason' => null,
                'source_type' => 'sales_receipt',
                'source_id' => 'RCP-101',
                'debit_total_bdt' => '1000.00',
                'credit_total_bdt' => '1000.00',
                'lines' => [
                    [
                        'line_number' => 1,
                        'account_id' => 101,
                        'account_code' => 'SYN-CASH',
                        'account_name' => 'Cash in Hand',
                        'classification' => 'assets',
                        'side' => 'debit',
                        'debit_bdt' => '1000.00',
                        'credit_bdt' => '0.00',
                    ],
                    [
                        'line_number' => 2,
                        'account_id' => 401,
                        'account_code' => 'SYN-SALES',
                        'account_name' => 'Sales Income',
                        'classification' => 'income',
                        'side' => 'credit',
                        'debit_bdt' => '0.00',
                        'credit_bdt' => '1000.00',
                    ],
                ],
            ]],
        ])->render();

        $this->assertStringContainsString('10-12-2026 to 11-12-2026', $dayBookHtml);
        $this->assertStringContainsString('1000.00 BDT', $dayBookHtml);
        $this->assertStringContainsString('SYN-CASH — Cash in Hand', $dayBookHtml);

        $cashBookHtml = view('preview.cash-book', [
            'from_date' => '2026-12-10',
            'to_date' => '2026-12-11',
            'opening_bdt' => '0.00',
            'external_inflow_bdt' => '1000.00',
            'external_outflow_bdt' => '250.50',
            'internal_transfer_count' => 1,
            'closing_bdt' => '749.50',
            'accounts' => [
                [
                    'account_id' => 101,
                    'code' => 'SYN-CASH',
                    'name' => 'Cash in Hand',
                    'opening_bdt' => '0.00',
                    'receipts_bdt' => '1000.00',
                    'payments_bdt' => '551.00',
                    'closing_bdt' => '449.00',
                ],
                [
                    'account_id' => 102,
                    'code' => 'SYN-BANK',
                    'name' => 'Bank Account',
                    'opening_bdt' => '0.00',
                    'receipts_bdt' => '300.50',
                    'payments_bdt' => '0.00',
                    'closing_bdt' => '300.50',
                ],
            ],
            'movements' => [[
                'entry_id' => 103,
                'entry_key' => '10000000-0000-4000-8000-000000000103',
                'posting_date' => '2026-12-11',
                'kind' => 'posting',
                'reverses_entry_id' => null,
                'source_type' => 'contra_transfer',
                'source_id' => 'CTR-103',
                'is_internal_transfer' => true,
                'account_movements' => [
                    ['account_id' => 102, 'account_code' => 'SYN-BANK', 'account_name' => 'Bank Account', 'debit_bdt' => '300.50', 'credit_bdt' => '0.00'],
                    ['account_id' => 101, 'account_code' => 'SYN-CASH', 'account_name' => 'Cash in Hand', 'debit_bdt' => '0.00', 'credit_bdt' => '300.50'],
                ],
                'net_combined_change_bdt' => '0.00',
                'running_combined_bdt' => '749.50',
            ]],
        ])->render();

        $this->assertStringContainsString('Closing: <strong>749.50 BDT</strong>', $cashBookHtml);
        $this->assertStringContainsString('Internal transfer', $cashBookHtml);
        $this->assertStringContainsString('449.00', $cashBookHtml);
        $this->assertStringContainsString('300.50', $cashBookHtml);

        $comparativeHtml = view('preview.comparative-statements', [
            'comparative_profit_and_loss' => [
                'current_period' => ['from_date' => '2026-12-01', 'to_date' => '2026-12-31'],
                'prior_period' => ['from_date' => '2026-11-01', 'to_date' => '2026-11-30'],
                'rows' => [[
                    'account_id' => 401,
                    'code' => 'SYN-SALES',
                    'name' => 'Sales Income',
                    'classification' => 'income',
                    'current_bdt' => '1000.00',
                    'prior_bdt' => '500.00',
                    'variance_bdt' => '500.00',
                    'variance_percent' => '100.00',
                ]],
                'total_income' => ['current_bdt' => '1000.00', 'prior_bdt' => '500.00', 'variance_bdt' => '500.00', 'variance_percent' => '100.00'],
                'total_expense' => ['current_bdt' => '250.50', 'prior_bdt' => '0.00', 'variance_bdt' => '250.50', 'variance_percent' => null],
                'net_earnings' => ['current_bdt' => '749.50', 'prior_bdt' => '500.00', 'variance_bdt' => '249.50', 'variance_percent' => '49.90'],
            ],
            'comparative_balance_sheet' => [
                'current_as_of' => '2026-12-31',
                'prior_as_of' => '2026-11-30',
                'current_difference_bdt' => '0.00',
                'prior_difference_bdt' => '0.00',
                'assets' => ['current_bdt' => '1249.50', 'prior_bdt' => '500.00', 'variance_bdt' => '749.50', 'variance_percent' => '149.90'],
                'liabilities' => ['current_bdt' => '0.00', 'prior_bdt' => '0.00', 'variance_bdt' => '0.00', 'variance_percent' => null],
                'equity_accounts' => ['current_bdt' => '0.00', 'prior_bdt' => '0.00', 'variance_bdt' => '0.00', 'variance_percent' => null],
                'current_earnings' => ['current_bdt' => '1249.50', 'prior_bdt' => '500.00', 'variance_bdt' => '749.50', 'variance_percent' => '149.90'],
                'total_equity' => ['current_bdt' => '1249.50', 'prior_bdt' => '500.00', 'variance_bdt' => '749.50', 'variance_percent' => '149.90'],
                'financing_total' => ['current_bdt' => '1249.50', 'prior_bdt' => '500.00', 'variance_bdt' => '749.50', 'variance_percent' => '149.90'],
            ],
        ])->render();

        $this->assertStringContainsString('Comparative Profit &amp; Loss', $comparativeHtml);
        $this->assertStringContainsString('749.50', $comparativeHtml);
        $this->assertStringContainsString('49.90%', $comparativeHtml);
        $this->assertStringContainsString('Balanced at both reporting dates', $comparativeHtml);
    }
}
