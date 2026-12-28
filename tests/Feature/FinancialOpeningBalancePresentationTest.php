<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class FinancialOpeningBalancePresentationTest extends TestCase
{
    public function test_opening_balance_routes_remain_inactive_and_reconciliation_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.opening-balances.reconciliation',
            'accounting.opening-balances.store',
            'accounting.opening-balances.update',
            'accounting.opening-balances.review',
            'accounting.opening-balances.post',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $html = view('preview.opening-balances', [
            'fiscal_year_code' => 'FY2026-2027',
            'total_batches' => 1,
            'active_batches' => 1,
            'reversed_batches' => 0,
            'total_debit_bdt' => '25000.00',
            'total_credit_bdt' => '25000.00',
            'is_balanced' => true,
            'class_totals' => [
                'assets' => ['debit_bdt' => '25000.00', 'credit_bdt' => '0.00'],
                'liabilities' => ['debit_bdt' => '0.00', 'credit_bdt' => '5000.00'],
                'equity' => ['debit_bdt' => '0.00', 'credit_bdt' => '20000.00'],
                'income' => ['debit_bdt' => '0.00', 'credit_bdt' => '0.00'],
                'expenses' => ['debit_bdt' => '0.00', 'credit_bdt' => '0.00'],
            ],
            'batches' => [[
                'opening_key' => '11111111-1111-4111-8111-111111111111',
                'effective_date' => '2026-07-01',
                'journal_entry_id' => 961,
                'reference' => 'CUTOVER-FY26-27',
                'cutover_note' => 'Initial COA cutover trial balance',
                'balanced_total_bdt' => '25000.00',
                'is_reversed' => false,
                'status' => 'posted',
            ]],
            'lines' => [
                [
                    'opening_key' => '11111111-1111-4111-8111-111111111111',
                    'effective_date' => '2026-07-01',
                    'journal_entry_id' => 961,
                    'account_code' => 'SYN-CASH',
                    'account_name' => 'Cash in Hand',
                    'classification' => 'assets',
                    'side' => 'debit',
                    'amount_bdt' => '15000.00',
                    'note' => 'Cash in hand',
                    'is_reversed' => false,
                    'status' => 'posted',
                ],
                [
                    'opening_key' => '11111111-1111-4111-8111-111111111111',
                    'effective_date' => '2026-07-01',
                    'journal_entry_id' => 961,
                    'account_code' => 'SYN-INV',
                    'account_name' => 'Inventory Control',
                    'classification' => 'assets',
                    'side' => 'debit',
                    'amount_bdt' => '10000.00',
                    'note' => 'Opening stock GL control',
                    'is_reversed' => false,
                    'status' => 'posted',
                ],
                [
                    'opening_key' => '11111111-1111-4111-8111-111111111111',
                    'effective_date' => '2026-07-01',
                    'journal_entry_id' => 961,
                    'account_code' => 'SYN-AP',
                    'account_name' => 'Accounts Payable',
                    'classification' => 'liabilities',
                    'side' => 'credit',
                    'amount_bdt' => '5000.00',
                    'note' => 'Trade payables control',
                    'is_reversed' => false,
                    'status' => 'posted',
                ],
                [
                    'opening_key' => '11111111-1111-4111-8111-111111111111',
                    'effective_date' => '2026-07-01',
                    'journal_entry_id' => 961,
                    'account_code' => 'SYN-EQ',
                    'account_name' => 'Owner Equity',
                    'classification' => 'equity',
                    'side' => 'credit',
                    'amount_bdt' => '20000.00',
                    'note' => 'Owner equity',
                    'is_reversed' => false,
                    'status' => 'posted',
                ],
            ],
        ])->render();

        $this->assertStringContainsString('Financial Opening Balances · FY2026-2027', $html);
        $this->assertStringContainsString('01-07-2026', $html);
        $this->assertStringContainsString('25000.00 BDT', $html);
        $this->assertStringContainsString('Balanced', $html);
        $this->assertStringContainsString('SYN-CASH — Cash in Hand', $html);
        $this->assertStringContainsString('SYN-EQ — Owner Equity', $html);
        $this->assertStringContainsString('Q10/Q17/Q39', $html);
    }
}
