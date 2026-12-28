<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class FinancialReportExportPresentationTest extends TestCase
{
    public function test_export_routes_remain_inactive_and_print_view_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.reports.export',
            'accounting.reports.export-audit',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $digest = str_repeat('a', 64);
        $html = view('preview.financial-export-print', [
            'export_key' => '11111111-1111-4111-8111-111111111111',
            'kind' => 'profit_and_loss',
            'kind_label' => 'Profit & Loss',
            'format' => 'print_html',
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-31',
            'filename' => 'profit-and-loss-2026-12-01-to-2026-12-31.html',
            'headers' => ['Account Code', 'Account Name', 'Classification', 'Income (BDT)', 'Expense (BDT)'],
            'rows' => [
                ['SYN-REV', 'Misc Income', 'income', '1000.00', '0.00'],
                ['SYN-EXP', 'Office Expense', 'expenses', '0.00', '250.50'],
            ],
            'summary' => [
                'total_income_bdt' => '1000.00',
                'total_expense_bdt' => '250.50',
                'net_earnings_bdt' => '749.50',
            ],
            'row_count' => 2,
            'payload_sha256' => $digest,
        ])->render();

        $this->assertStringContainsString('Profit &amp; Loss Export', $html);
        $this->assertStringContainsString('01-12-2026 to 31-12-2026', $html);
        $this->assertStringContainsString('749.50', $html);
        $this->assertStringContainsString($digest, $html);
        $this->assertStringContainsString('SYN-REV', $html);
        $this->assertStringContainsString('Q30/Q33 policy rules', $html);
    }
}
