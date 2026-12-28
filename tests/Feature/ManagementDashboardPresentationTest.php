<?php

namespace Tests\Feature;

use App\ManagementDashboardReport;
use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class ManagementDashboardPresentationTest extends TestCase
{
    public function test_dashboard_route_remains_inactive_and_renders_with_and_without_financial_kpis(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('dashboard.warehouse'));

        $queues = array_fill_keys(ManagementDashboardReport::QUEUE_KEYS, 0);
        $queues['purchase_orders'] = 2;
        $queues['supplier_bills'] = 1;

        $baseData = [
            'warehouse' => (object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central'],
            'warehouse_id' => 1,
            'as_of_date' => '2026-12-11',
            'fiscal_year_code' => 'FY2026-2027',
            'fiscal_year_start' => '2026-07-01',
            'fiscal_year_end' => '2026-06-30',
            'fiscal_month' => 6,
            'inventory_snapshot' => [
                'tracked_products_count' => 1,
                'positive_on_hand_count' => 1,
                'zero_on_hand_count' => 0,
                'total_movements_count' => 1,
                'open_in_transit_count' => 0,
                'partially_received_transfers_count' => 0,
                'active_in_transit_total' => 0,
            ],
            'pending_approvals' => $queues,
            'total_pending_approvals' => 3,
        ];

        $executiveHtml = view('preview.management-dashboard', [
            ...$baseData,
            'financial_access_granted' => true,
            'financial_snapshot' => [
                'fy_income_bdt' => '1000.00',
                'fy_expense_bdt' => '250.50',
                'fy_net_earnings_bdt' => '749.50',
                'assets_bdt' => '749.50',
                'liabilities_bdt' => '0.00',
                'total_equity_bdt' => '749.50',
                'balance_sheet_difference_bdt' => '0.00',
                'total_payable_bdt' => '0.00',
                'payable_overdue_over_30_bdt' => '0.00',
                'total_receivable_bdt' => '0.00',
                'receivable_overdue_over_30_bdt' => '0.00',
                'cash_bank_closing_bdt' => '749.50',
            ],
        ])->render();

        $this->assertStringContainsString('WH-DHAKA — Dhaka Central', $executiveHtml);
        $this->assertStringContainsString('FY2026-2027', $executiveHtml);
        $this->assertStringContainsString('749.50', $executiveHtml);
        $this->assertStringContainsString('Executive Financial KPIs', $executiveHtml);

        $warehouseOnlyHtml = view('preview.management-dashboard', [
            ...$baseData,
            'financial_access_granted' => false,
            'financial_snapshot' => null,
        ])->render();

        $this->assertStringContainsString('WH-DHAKA — Dhaka Central', $warehouseOnlyHtml);
        $this->assertStringContainsString('Total pending approvals', $warehouseOnlyHtml);
        $this->assertStringNotContainsString('Executive Financial KPIs', $warehouseOnlyHtml);
        $this->assertStringContainsString('without accounting.reports.view permission', $warehouseOnlyHtml);
    }
}
