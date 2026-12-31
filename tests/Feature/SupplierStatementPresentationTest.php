<?php

namespace Tests\Feature;

use App\FiscalPeriod;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class SupplierStatementPresentationTest extends TestCase
{
    public function test_settlement_routes_remain_inactive_and_statements_render_independently(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.suppliers.statement',
            'accounting.accounts.statement',
            'accounting.statements',
            'accounting.cash-flow-aging',
            'purchase.supplier-bills.post',
            'purchase.supplier-payments.store',
            'purchase.supplier-payments.update',
            'purchase.supplier-payments.review',
            'purchase.supplier-payments.post',
            'accounting.journals.reverse',
            'accounting.journal-drafts.review',
            'accounting.journal-drafts.post',
            'accounting.journals.cash-flow',
            'accounting.customers.statement',
            'accounting.receivable-aging',
            'sales.invoices.store',
            'sales.invoices.update',
            'sales.invoices.review',
            'sales.invoices.receivable',
            'sales.invoices.post',
            'sales.customer-receipts.store',
            'sales.customer-receipts.update',
            'sales.customer-receipts.review',
            'sales.customer-receipts.post',
            'sales.credit-notes.apply',
            'sales.credit-notes.refund',
            'sales.credit-notes.refunds.reverse',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $billKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $paymentKey = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

        $supplierHtml = view('preview.supplier-statement', [
            'supplier' => (object) ['id' => 5, 'code' => 'SUP-001', 'name' => 'Shapla Traders'],
            'total_billed_bdt' => '1000.00',
            'total_settled_bdt' => '250.00',
            'closing_payable_bdt' => '750.00',
            'bills' => [
                $billKey => [
                    'billed_bdt' => '1000.00',
                    'settled_bdt' => '250.00',
                    'outstanding_bdt' => '750.00',
                ],
            ],
            'lines' => [
                [
                    'entry_id' => 101,
                    'entry_key' => '10000000-0000-4000-8000-000000000101',
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'supplier_bill',
                    'source_id' => $billKey,
                    'bill_key' => $billKey,
                    'account_id' => 201,
                    'account_code' => 'SYN-AP',
                    'debit_bdt' => '0.00',
                    'credit_bdt' => '1000.00',
                    'running_payable_bdt' => '1000.00',
                ],
                [
                    'entry_id' => 102,
                    'entry_key' => '10000000-0000-4000-8000-000000000102',
                    'posting_date' => '2026-12-11',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'supplier_payment',
                    'source_id' => $paymentKey,
                    'bill_key' => $billKey,
                    'account_id' => 201,
                    'account_code' => 'SYN-AP',
                    'debit_bdt' => '250.00',
                    'credit_bdt' => '0.00',
                    'running_payable_bdt' => '750.00',
                ],
            ],
        ])->render();

        $this->assertStringContainsString('SUP-001 — Shapla Traders', $supplierHtml);
        $this->assertStringContainsString('Total posted bills: <strong>1000.00 BDT</strong>', $supplierHtml);
        $this->assertStringContainsString('Total settled: <strong>250.00 BDT</strong>', $supplierHtml);
        $this->assertStringContainsString('Closing payable: <strong>750.00 BDT</strong>', $supplierHtml);
        $this->assertStringContainsString('<code>'.$billKey.'</code>', $supplierHtml);
        $this->assertStringContainsString('<code>'.$paymentKey.'</code>', $supplierHtml);
        $this->assertStringContainsString('10-12-2026', $supplierHtml);
        $this->assertStringContainsString('11-12-2026', $supplierHtml);

        $accountHtml = view('preview.account-statement', [
            'account_id' => 201,
            'code' => 'SYN-AP',
            'name' => 'Synthetic Accounts Payable Control',
            'classification' => 'liabilities',
            'debit_movement_bdt' => '250.00',
            'credit_movement_bdt' => '1000.00',
            'closing_side' => 'credit',
            'closing_balance_bdt' => '750.00',
            'lines' => [
                [
                    'entry_id' => 101,
                    'entry_key' => '10000000-0000-4000-8000-000000000101',
                    'line_number' => 2,
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'supplier_bill',
                    'source_id' => $billKey,
                    'bill_key' => $billKey,
                    'supplier_id' => 5,
                    'debit_bdt' => '0.00',
                    'credit_bdt' => '1000.00',
                    'balance_side' => 'credit',
                    'balance_bdt' => '1000.00',
                ],
            ],
        ])->render();
        $this->assertStringContainsString('Account Statement · SYN-AP — Synthetic Accounts Payable Control', $accountHtml);
        $this->assertStringContainsString('Closing balance (credit): <strong>750.00 BDT</strong>', $accountHtml);
        $this->assertStringContainsString('Supplier #5', $accountHtml);

        $statementsHtml = view('preview.financial-statements', [
            'balance_sheet' => [
                'assets_bdt' => '2750.00',
                'liabilities_bdt' => '750.00',
                'equity_accounts_bdt' => '2000.00',
                'current_earnings_bdt' => '0.00',
                'total_equity_bdt' => '2000.00',
                'financing_total_bdt' => '2750.00',
                'difference_bdt' => '0.00',
            ],
            'profit_and_loss' => [
                'rows' => [
                    ['account_id' => 401, 'code' => 'SYN-SALES', 'name' => 'Synthetic Sales', 'classification' => 'income', 'income_bdt' => '1000.00', 'expense_bdt' => '0.00'],
                    ['account_id' => 501, 'code' => 'SYN-EXP', 'name' => 'Synthetic Expense', 'classification' => 'expenses', 'income_bdt' => '0.00', 'expense_bdt' => '250.50'],
                ],
                'total_income_bdt' => '1000.00',
                'total_expense_bdt' => '250.50',
                'net_earnings_bdt' => '749.50',
            ],
            'trial_balance' => [
                'rows' => [
                    [
                        'account_id' => 201,
                        'code' => 'SYN-AP',
                        'name' => 'Synthetic Accounts Payable Control',
                        'classification' => 'liabilities',
                        'debit_movement_bdt' => '250.00',
                        'credit_movement_bdt' => '1000.00',
                        'debit_balance_bdt' => '0.00',
                        'credit_balance_bdt' => '750.00',
                    ],
                ],
                'movement_debit_bdt' => '3250.00',
                'movement_credit_bdt' => '3250.00',
                'closing_debit_bdt' => '2750.00',
                'closing_credit_bdt' => '2750.00',
            ],
        ])->render();
        $this->assertStringContainsString('Balance Sheet (BDT)', $statementsHtml);
        $this->assertStringContainsString('749.50', $statementsHtml);
        $this->assertStringContainsString('3250.00', $statementsHtml);

        $cashFlowAgingHtml = view('preview.cash-flow-aging', [
            'as_of_date' => '2026-12-11',
            'fiscal_period' => FiscalPeriod::forDate('2026-12-11'),
            'cash_flow' => [
                'inflow_bdt' => '0.00',
                'outflow_bdt' => '4000.00',
                'net_cash_change_bdt' => '-4000.00',
                'internal_transfer_count' => 1,
                'categories' => [
                    'operating' => ['entry_count' => 1, 'inflow_bdt' => '0.00', 'outflow_bdt' => '1000.50', 'net_bdt' => '-1000.50'],
                    'investing' => ['entry_count' => 1, 'inflow_bdt' => '0.00', 'outflow_bdt' => '2000.00', 'net_bdt' => '-2000.00'],
                    'financing' => ['entry_count' => 0, 'inflow_bdt' => '0.00', 'outflow_bdt' => '0.00', 'net_bdt' => '0.00'],
                    'pending' => ['entry_count' => 1, 'inflow_bdt' => '0.00', 'outflow_bdt' => '999.50', 'net_bdt' => '-999.50'],
                ],
            ],
            'payable_aging' => [
                'as_of_date' => '2026-12-11',
                'suppliers' => [
                    5 => [
                        'supplier_id' => 5,
                        '0_30_bdt' => '0.00',
                        '31_60_bdt' => '750.00',
                        '61_90_bdt' => '0.00',
                        '91_plus_bdt' => '500.00',
                        'total_outstanding_bdt' => '1250.00',
                    ],
                ],
                'buckets' => [
                    '0_30_bdt' => '0.00',
                    '31_60_bdt' => '750.00',
                    '61_90_bdt' => '0.00',
                    '91_plus_bdt' => '500.00',
                ],
                'total_outstanding_bdt' => '1250.00',
            ],
        ])->render();
        $this->assertStringContainsString('FY2026-2027', $cashFlowAgingHtml);
        $this->assertStringContainsString('1000.50', $cashFlowAgingHtml);
        $this->assertStringContainsString('2000.00', $cashFlowAgingHtml);
        $this->assertStringContainsString('999.50', $cashFlowAgingHtml);
        $this->assertStringContainsString('1250.00', $cashFlowAgingHtml);

        $invoiceKey = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        $receiptKey = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

        $customerHtml = view('preview.customer-statement', [
            'customer' => (object) ['id' => 7, 'code' => 'CUS-001', 'name' => 'Padma Retailers'],
            'total_invoiced_bdt' => '1000.00',
            'total_settled_bdt' => '250.00',
            'closing_receivable_bdt' => '750.00',
            'invoices' => [
                $invoiceKey => [
                    'invoiced_bdt' => '1000.00',
                    'settled_bdt' => '250.00',
                    'outstanding_bdt' => '750.00',
                ],
            ],
            'lines' => [
                [
                    'entry_id' => 301,
                    'entry_key' => '10000000-0000-4000-8000-000000000301',
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'sales_invoice',
                    'source_id' => $invoiceKey,
                    'invoice_key' => $invoiceKey,
                    'account_id' => 104,
                    'account_code' => 'SYN-AR',
                    'debit_bdt' => '1000.00',
                    'credit_bdt' => '0.00',
                    'running_receivable_bdt' => '1000.00',
                ],
                [
                    'entry_id' => 302,
                    'entry_key' => '10000000-0000-4000-8000-000000000302',
                    'posting_date' => '2026-12-11',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'customer_receipt',
                    'source_id' => $receiptKey,
                    'invoice_key' => $invoiceKey,
                    'account_id' => 104,
                    'account_code' => 'SYN-AR',
                    'debit_bdt' => '0.00',
                    'credit_bdt' => '250.00',
                    'running_receivable_bdt' => '750.00',
                ],
            ],
        ])->render();
        $this->assertStringContainsString('CUS-001 — Padma Retailers', $customerHtml);
        $this->assertStringContainsString('Total posted invoices: <strong>1000.00 BDT</strong>', $customerHtml);
        $this->assertStringContainsString('Closing receivable: <strong>750.00 BDT</strong>', $customerHtml);
        $this->assertStringContainsString('<code>'.$invoiceKey.'</code>', $customerHtml);

        $arAccountHtml = view('preview.account-statement', [
            'account_id' => 104,
            'code' => 'SYN-AR',
            'name' => 'Synthetic Accounts Receivable Control',
            'classification' => 'assets',
            'debit_movement_bdt' => '1000.00',
            'credit_movement_bdt' => '250.00',
            'closing_side' => 'debit',
            'closing_balance_bdt' => '750.00',
            'lines' => [
                [
                    'entry_id' => 301,
                    'entry_key' => '10000000-0000-4000-8000-000000000301',
                    'line_number' => 1,
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'sales_invoice',
                    'source_id' => $invoiceKey,
                    'bill_key' => null,
                    'supplier_id' => null,
                    'invoice_key' => $invoiceKey,
                    'customer_id' => 7,
                    'debit_bdt' => '1000.00',
                    'credit_bdt' => '0.00',
                    'balance_side' => 'debit',
                    'balance_bdt' => '1000.00',
                ],
            ],
        ])->render();
        $this->assertStringContainsString('Customer #7', $arAccountHtml);
        $this->assertStringContainsString('<code>'.$invoiceKey.'</code>', $arAccountHtml);

        $receivableAgingHtml = view('preview.receivable-aging', [
            'as_of_date' => '2026-12-11',
            'fiscal_period' => FiscalPeriod::forDate('2026-12-11'),
            'receivable_aging' => [
                'as_of_date' => '2026-12-11',
                'customers' => [
                    7 => [
                        'customer_id' => 7,
                        '0_30_bdt' => '750.00',
                        '31_60_bdt' => '0.00',
                        '61_90_bdt' => '0.00',
                        '91_plus_bdt' => '0.00',
                        'total_outstanding_bdt' => '750.00',
                    ],
                ],
                'buckets' => [
                    '0_30_bdt' => '750.00',
                    '31_60_bdt' => '0.00',
                    '61_90_bdt' => '0.00',
                    '91_plus_bdt' => '0.00',
                ],
                'total_outstanding_bdt' => '750.00',
            ],
        ])->render();
        $this->assertStringContainsString('FY2026-2027', $receivableAgingHtml);
        $this->assertStringContainsString('Customer #7', $receivableAgingHtml);
        $this->assertStringContainsString('750.00', $receivableAgingHtml);
    }

    public function test_refund_form_requires_permission_and_shows_the_invoice_limit(): void
    {
        $this->withoutVite();
        require base_path('routes/customer-settlements.php');
        app('router')->getRoutes()->refreshNameLookups();
        $invoice = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $note = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $data = [
            'customer' => (object) ['id' => 7, 'code' => 'CUS-001', 'name' => 'Retailer'],
            'total_invoiced_bdt' => '1000.00', 'total_settled_bdt' => '750.00', 'total_credited_bdt' => '400.00',
            'total_refunded_bdt' => '50.00', 'closing_receivable_bdt' => '-100.00', 'invoices' => [], 'lines' => [],
            'refund_options' => [['invoice_key' => $invoice, 'credit_note_key' => $note, 'available_bdt' => '100.00']],
        ];
        $target = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        $data['credit_targets'] = [$target => '60.00'];
        $this->assertStringNotContainsString('Apply credit', view('preview.customer-statement', $data)->render());
        Gate::define('sales.credit-notes.apply', static fn (?object $user = null): bool => true);
        $application = view('preview.customer-statement', $data)->render();
        $this->assertStringContainsString(route('sales.credit-notes.apply', [$invoice, $note]), $application);
        $this->assertStringContainsString($target.' · 60.00 BDT due', $application);
        $this->assertStringContainsString('name="application_key"', $application);
        $this->assertStringNotContainsString('Record refund', view('preview.customer-statement', $data)->render());
        Gate::define('sales.refunds.post', static fn (?object $user = null): bool => true);
        $html = view('preview.customer-statement', $data)->render();
        $this->assertStringContainsString(route('sales.credit-notes.refund', [$invoice, $note]), $html);
        $this->assertStringContainsString('max="100.00"', $html);
        $this->assertStringContainsString('name="refund_key"', $html);
        $this->assertStringContainsString('name="_token"', $html);
    }

    public function test_supplier_credit_forms_require_access_and_use_the_selected_bill_and_note(): void
    {
        $this->withoutVite();
        require base_path('routes/supplier-settlements.php');
        app('router')->getRoutes()->refreshNameLookups();
        $bill = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $note = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $data = ['supplier' => (object) ['id' => 5, 'code' => 'S5', 'name' => 'Supplier'],
            'total_billed_bdt' => '1000.00', 'total_settled_bdt' => '250.00', 'closing_payable_bdt' => '-150.00',
            'lines' => [], 'bills' => [], 'supplier_credit_options' => [['bill_key' => $bill, 'debit_note_key' => $note, 'available_bdt' => '150.00']]];
        $this->assertStringNotContainsString('Record supplier refund', view('preview.supplier-statement', $data)->render());
        Gate::define('purchase.refunds.post', static fn (?object $user = null): bool => true);
        $html = view('preview.supplier-statement', $data)->render();
        $this->assertStringContainsString(route('purchase.debit-notes.refund', [$bill, $note]), $html);
        $this->assertStringContainsString('name="refund_key"', $html);
        $data['supplier_credit_targets'] = ['cccccccc-cccc-4ccc-8ccc-cccccccccccc' => '200.00'];
        $this->assertStringNotContainsString('Apply supplier credit', view('preview.supplier-statement', $data)->render());
        Gate::define('purchase.debit-notes.apply', static fn (?object $user = null): bool => true);
        $html = view('preview.supplier-statement', $data)->render();
        $this->assertStringContainsString(route('purchase.debit-notes.apply', [$bill, $note]), $html);
        $this->assertStringContainsString('name="target_bill_key"', $html);
        $this->assertStringContainsString('200.00 BDT due', $html);
        $data['lines'] = [['entry_id' => 102, 'entry_key' => $note, 'kind' => 'posting', 'source_type' => 'supplier_credit_refund', 'posting_date' => '2026-12-15', 'source_id' => $bill.':'.$note, 'account_id' => 201, 'account_code' => 'AP', 'reverses_entry_id' => null, 'bill_key' => $bill, 'credit_bdt' => '40.00', 'debit_bdt' => '0.00', 'running_payable_bdt' => '-110.00']];
        $data['active_supplier_credits'] = [102 => ['credit' => $bill]];
        $this->assertStringNotContainsString('Reverse supplier refund', view('preview.supplier-statement', $data)->render());
        Gate::define('accounting.journals.reverse', static fn (?object $user = null): bool => true);
        $html = view('preview.supplier-statement', $data)->render();
        $this->assertStringContainsString(route('purchase.debit-notes.refunds.reverse', [102, $note]), $html);
        $this->assertStringContainsString('name="reason"', $html);
        $data['lines'][0]['source_type'] = 'supplier_credit_application';
        $target = array_key_first($data['supplier_credit_targets']);
        $data['active_supplier_credits'][102]['debit'] = $target;
        $data['lines'][] = array_replace($data['lines'][0], ['bill_key' => $target, 'credit_bdt' => '0.00', 'debit_bdt' => '40.00']);
        $html = view('preview.supplier-statement', $data)->render();
        $this->assertSame(1, substr_count($html, route('purchase.debit-notes.applications.reverse', [102, $note])));
        $data['active_supplier_credits'] = [];
        $this->assertStringNotContainsString('Reverse supplier credit application', view('preview.supplier-statement', $data)->render());
        $data['lines'][0]['source_type'] = 'supplier_credit_refund';
        $this->assertStringNotContainsString('Reverse supplier refund', view('preview.supplier-statement', $data)->render());
        $this->assertStringContainsString('max="150.00"', $html);
        $this->assertStringContainsString('name="_token"', $html);
    }

    public function test_only_active_refunds_have_an_authorized_correction_form(): void
    {
        $this->withoutVite();
        require base_path('routes/customer-settlements.php');
        app('router')->getRoutes()->refreshNameLookups();
        $refund = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $data = [
            'customer' => (object) ['id' => 7, 'code' => 'CUS-001', 'name' => 'Retailer'],
            'total_invoiced_bdt' => '1000.00', 'total_settled_bdt' => '750.00', 'total_credited_bdt' => '400.00',
            'total_refunded_bdt' => '150.00', 'closing_receivable_bdt' => '0.00', 'invoices' => [],
            'active_refunds' => [302 => $refund],
            'lines' => [[
                'entry_id' => 302, 'entry_key' => $refund, 'posting_date' => '2026-12-10', 'kind' => 'posting',
                'reverses_entry_id' => null, 'source_type' => 'customer_credit_refund', 'source_id' => 'note:'.$refund,
                'invoice_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'account_id' => 104, 'account_code' => 'AR',
                'debit_bdt' => '150.00', 'credit_bdt' => '0.00', 'running_receivable_bdt' => '0.00',
            ]],
        ];
        $this->assertStringNotContainsString('Reverse refund', view('preview.customer-statement', $data)->render());
        Gate::define('accounting.journals.reverse', static fn (?object $user = null): bool => true);
        $html = view('preview.customer-statement', $data)->render();
        $this->assertStringContainsString(route('sales.credit-notes.refunds.reverse', [302, $refund]), $html);
        $this->assertStringContainsString('name="reason" required', $html);
        $this->assertStringContainsString('name="reversal_entry_key"', $html);
        $this->assertStringContainsString('Restore 150.00 BDT', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $data['active_refunds'] = [];
        $data['lines'][0]['source_type'] = 'customer_credit_application';
        $data['active_applications'] = [302 => ['debit' => $data['lines'][0]['invoice_key'], 'credit' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']];
        $html = view('preview.customer-statement', $data)->render();
        $this->assertStringContainsString(route('sales.credit-notes.applications.reverse', [302, $refund]), $html);
        $this->assertStringContainsString('Reverse credit application', $html);
        $this->assertStringContainsString('name="reason" required', $html);
        $data['active_applications'] = [];
        $this->assertStringNotContainsString('Reverse credit application', view('preview.customer-statement', $data)->render());
        $data['lines'][0]['source_type'] = 'customer_credit_refund';
        $this->assertStringNotContainsString('Reverse refund', view('preview.customer-statement', $data)->render());
    }

    public function test_drilldown_links_connect_statements_to_accounts_and_suppliers_when_routes_are_loaded(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        require base_path('routes/supplier-settlements.php');
        require base_path('routes/customer-settlements.php');
        $routes->refreshNameLookups();

        $billKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

        $statementsHtml = view('preview.financial-statements', [
            'balance_sheet' => [
                'assets_bdt' => '2750.00',
                'liabilities_bdt' => '750.00',
                'equity_accounts_bdt' => '2000.00',
                'current_earnings_bdt' => '0.00',
                'total_equity_bdt' => '2000.00',
                'financing_total_bdt' => '2750.00',
                'difference_bdt' => '0.00',
            ],
            'profit_and_loss' => [
                'rows' => [],
                'total_income_bdt' => '0.00',
                'total_expense_bdt' => '0.00',
                'net_earnings_bdt' => '0.00',
            ],
            'trial_balance' => [
                'rows' => [
                    [
                        'account_id' => 201,
                        'code' => 'SYN-AP',
                        'name' => 'Synthetic Accounts Payable Control',
                        'classification' => 'liabilities',
                        'debit_movement_bdt' => '250.00',
                        'credit_movement_bdt' => '1000.00',
                        'debit_balance_bdt' => '0.00',
                        'credit_balance_bdt' => '750.00',
                    ],
                ],
                'movement_debit_bdt' => '1250.00',
                'movement_credit_bdt' => '1250.00',
                'closing_debit_bdt' => '1000.00',
                'closing_credit_bdt' => '1000.00',
            ],
        ])->render();
        $this->assertStringContainsString('href="/accounting/accounts/201/statement"', $statementsHtml);

        $accountHtml = view('preview.account-statement', [
            'account_id' => 201,
            'code' => 'SYN-AP',
            'name' => 'Synthetic Accounts Payable Control',
            'classification' => 'liabilities',
            'debit_movement_bdt' => '250.00',
            'credit_movement_bdt' => '1000.00',
            'closing_side' => 'credit',
            'closing_balance_bdt' => '750.00',
            'lines' => [
                [
                    'entry_id' => 101,
                    'entry_key' => '10000000-0000-4000-8000-000000000101',
                    'line_number' => 2,
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'supplier_bill',
                    'source_id' => $billKey,
                    'bill_key' => $billKey,
                    'supplier_id' => 5,
                    'debit_bdt' => '0.00',
                    'credit_bdt' => '1000.00',
                    'balance_side' => 'credit',
                    'balance_bdt' => '1000.00',
                ],
            ],
        ])->render();
        $this->assertStringContainsString('href="/accounting/statements"', $accountHtml);
        $this->assertStringContainsString('href="/accounting/suppliers/5/statement"', $accountHtml);

        $supplierHtml = view('preview.supplier-statement', [
            'supplier' => (object) ['id' => 5, 'code' => 'SUP-001', 'name' => 'Shapla Traders'],
            'total_billed_bdt' => '1000.00',
            'total_settled_bdt' => '0.00',
            'closing_payable_bdt' => '1000.00',
            'bills' => [
                $billKey => ['billed_bdt' => '1000.00', 'settled_bdt' => '0.00', 'outstanding_bdt' => '1000.00'],
            ],
            'lines' => [
                [
                    'entry_id' => 101,
                    'entry_key' => '10000000-0000-4000-8000-000000000101',
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'supplier_bill',
                    'source_id' => $billKey,
                    'bill_key' => $billKey,
                    'account_id' => 201,
                    'account_code' => 'SYN-AP',
                    'debit_bdt' => '0.00',
                    'credit_bdt' => '1000.00',
                    'running_payable_bdt' => '1000.00',
                ],
            ],
        ])->render();
        $this->assertStringContainsString('href="/accounting/accounts/201/statement"', $supplierHtml);

        $cashFlowAgingDrilldownHtml = view('preview.cash-flow-aging', [
            'as_of_date' => '2026-12-11',
            'fiscal_period' => FiscalPeriod::forDate('2026-12-11'),
            'cash_flow' => [
                'inflow_bdt' => '0.00',
                'outflow_bdt' => '0.00',
                'net_cash_change_bdt' => '0.00',
                'internal_transfer_count' => 0,
                'categories' => [
                    'operating' => ['entry_count' => 0, 'inflow_bdt' => '0.00', 'outflow_bdt' => '0.00', 'net_bdt' => '0.00'],
                    'investing' => ['entry_count' => 0, 'inflow_bdt' => '0.00', 'outflow_bdt' => '0.00', 'net_bdt' => '0.00'],
                    'financing' => ['entry_count' => 0, 'inflow_bdt' => '0.00', 'outflow_bdt' => '0.00', 'net_bdt' => '0.00'],
                    'pending' => ['entry_count' => 0, 'inflow_bdt' => '0.00', 'outflow_bdt' => '0.00', 'net_bdt' => '0.00'],
                ],
            ],
            'payable_aging' => [
                'as_of_date' => '2026-12-11',
                'suppliers' => [
                    5 => [
                        'supplier_id' => 5,
                        '0_30_bdt' => '1000.00',
                        '31_60_bdt' => '0.00',
                        '61_90_bdt' => '0.00',
                        '91_plus_bdt' => '0.00',
                        'total_outstanding_bdt' => '1000.00',
                    ],
                ],
                'buckets' => [
                    '0_30_bdt' => '1000.00',
                    '31_60_bdt' => '0.00',
                    '61_90_bdt' => '0.00',
                    '91_plus_bdt' => '0.00',
                ],
                'total_outstanding_bdt' => '1000.00',
            ],
        ])->render();
        $this->assertStringContainsString('href="/accounting/suppliers/5/statement"', $cashFlowAgingDrilldownHtml);

        $invoiceKey = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        $customerDrilldownHtml = view('preview.customer-statement', [
            'customer' => (object) ['id' => 7, 'code' => 'CUS-001', 'name' => 'Padma Retailers'],
            'total_invoiced_bdt' => '1000.00',
            'total_settled_bdt' => '0.00',
            'closing_receivable_bdt' => '1000.00',
            'invoices' => [
                $invoiceKey => ['invoiced_bdt' => '1000.00', 'settled_bdt' => '0.00', 'outstanding_bdt' => '1000.00'],
            ],
            'lines' => [
                [
                    'entry_id' => 301,
                    'entry_key' => '10000000-0000-4000-8000-000000000301',
                    'posting_date' => '2026-12-10',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'source_type' => 'sales_invoice',
                    'source_id' => $invoiceKey,
                    'invoice_key' => $invoiceKey,
                    'account_id' => 104,
                    'account_code' => 'SYN-AR',
                    'debit_bdt' => '1000.00',
                    'credit_bdt' => '0.00',
                    'running_receivable_bdt' => '1000.00',
                ],
            ],
        ])->render();
        $this->assertStringContainsString('href="/accounting/accounts/104/statement"', $customerDrilldownHtml);

        $receivableAgingDrilldownHtml = view('preview.receivable-aging', [
            'as_of_date' => '2026-12-11',
            'fiscal_period' => FiscalPeriod::forDate('2026-12-11'),
            'receivable_aging' => [
                'as_of_date' => '2026-12-11',
                'customers' => [
                    7 => [
                        'customer_id' => 7,
                        '0_30_bdt' => '1000.00',
                        '31_60_bdt' => '0.00',
                        '61_90_bdt' => '0.00',
                        '91_plus_bdt' => '0.00',
                        'total_outstanding_bdt' => '1000.00',
                    ],
                ],
                'buckets' => [
                    '0_30_bdt' => '1000.00',
                    '31_60_bdt' => '0.00',
                    '61_90_bdt' => '0.00',
                    '91_plus_bdt' => '0.00',
                ],
                'total_outstanding_bdt' => '1000.00',
            ],
        ])->render();
        $this->assertStringContainsString('href="/accounting/customers/7/statement"', $receivableAgingDrilldownHtml);
    }
}
