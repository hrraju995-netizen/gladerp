<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\LedgerAccountClass;
use App\ManagementDashboardReport;
use App\PostedJournalEntry;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for ManagementDashboardReport financial KPIs and operational composition. */
class ManagementDashboardReportTest extends TestCase
{
    private const BILL_1 = '11111111-1111-4111-8111-111111111111';

    private const INV_1 = '22222222-2222-4222-8222-222222222222';

    private const RCP_1 = '33333333-3333-4333-8333-333333333333';

    public function test_financial_snapshot_and_compose_derive_fiscal_year_kpis_and_queues(): void
    {
        $accounts = [
            101 => ['code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => LedgerAccountClass::Assets],
            104 => ['code' => 'SYN-AR', 'name' => 'Accounts Receivable', 'classification' => LedgerAccountClass::Assets],
            201 => ['code' => 'SYN-AP', 'name' => 'Accounts Payable', 'classification' => LedgerAccountClass::Liabilities],
            401 => ['code' => 'SYN-SALES', 'name' => 'Sales Income', 'classification' => LedgerAccountClass::Income],
            501 => ['code' => 'SYN-EXP', 'name' => 'Purchase / Expense', 'classification' => LedgerAccountClass::Expenses],
        ];

        $entries = [
            PostedJournalEntry::posting(
                101,
                '10000000-0000-4000-8000-000000000101',
                'supplier_bill',
                self::BILL_1,
                '2026-10-01',
                9,
                [
                    ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50'],
                    ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '250.50', 'supplier_id' => 5, 'bill_key' => self::BILL_1],
                ],
            ),
            PostedJournalEntry::posting(
                102,
                '10000000-0000-4000-8000-000000000102',
                'sales_invoice',
                self::INV_1,
                '2026-11-01',
                9,
                [
                    ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '1000.00', 'customer_id' => 7, 'invoice_key' => self::INV_1],
                    ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00'],
                ],
            ),
            PostedJournalEntry::posting(
                103,
                '10000000-0000-4000-8000-000000000103',
                'customer_receipt',
                self::RCP_1,
                '2026-12-10',
                9,
                [
                    ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '400.00'],
                    ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '400.00', 'customer_id' => 7, 'invoice_key' => self::INV_1],
                ],
            ),
        ];

        $financial = ManagementDashboardReport::financialSnapshot('2026-12-11', $accounts, $entries, [101]);
        $this->assertSame('1000.00', $financial['fy_income_bdt']);
        $this->assertSame('250.50', $financial['fy_expense_bdt']);
        $this->assertSame('749.50', $financial['fy_net_earnings_bdt']);
        $this->assertSame('1000.00', $financial['assets_bdt']);
        $this->assertSame('250.50', $financial['liabilities_bdt']);
        $this->assertSame('749.50', $financial['total_equity_bdt']);
        $this->assertSame('0.00', $financial['balance_sheet_difference_bdt']);
        $this->assertSame('250.50', $financial['total_payable_bdt']);
        $this->assertSame('250.50', $financial['payable_overdue_over_30_bdt']);
        $this->assertSame('600.00', $financial['total_receivable_bdt']);
        $this->assertSame('600.00', $financial['receivable_overdue_over_30_bdt']);
        $this->assertSame('400.00', $financial['cash_bank_closing_bdt']);

        $queues = array_fill_keys(ManagementDashboardReport::QUEUE_KEYS, 0);
        $queues['purchase_orders'] = 2;
        $queues['supplier_bills'] = 1;

        $composed = ManagementDashboardReport::compose(
            1,
            '2026-12-11',
            [
                'warehouse_id' => 1,
                'products' => [
                    ['on_hand' => '25.000000'],
                    ['on_hand' => '0.000000'],
                ],
                'movements' => [['entry_id' => 1], ['entry_id' => 2]],
            ],
            [
                'open_in_transit_count' => 1,
                'partially_received_count' => 2,
                'fully_received_count' => 3,
                'total_dispatches' => 6,
            ],
            $queues,
            $financial,
        );

        $this->assertSame('FY2026-2027', $composed['fiscal_year_code']);
        $this->assertSame('2026-07-01', $composed['fiscal_year_start']);
        $this->assertSame(6, $composed['fiscal_month']);
        $this->assertSame(2, $composed['inventory_snapshot']['tracked_products_count']);
        $this->assertSame(1, $composed['inventory_snapshot']['positive_on_hand_count']);
        $this->assertSame(1, $composed['inventory_snapshot']['zero_on_hand_count']);
        $this->assertSame(3, $composed['inventory_snapshot']['active_in_transit_total']);
        $this->assertSame(3, $composed['total_pending_approvals']);
        $this->assertTrue($composed['financial_access_granted']);

        $incomplete = $queues;
        unset($incomplete['stock_adjustments']);
        try {
            ManagementDashboardReport::compose(
                1,
                '2026-12-11',
                ['warehouse_id' => 1, 'products' => [], 'movements' => []],
                ['open_in_transit_count' => 0, 'partially_received_count' => 0, 'fully_received_count' => 0, 'total_dispatches' => 0],
                $incomplete,
            );
            $this->fail('Incomplete approval queues were accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
