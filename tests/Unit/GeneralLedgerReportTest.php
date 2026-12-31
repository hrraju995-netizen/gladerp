<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\GeneralLedgerReport;
use App\LedgerAccountClass;
use App\PostedJournalEntry;
use App\SupplierBillPayable;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end pure decimal reconciliation from Supplier Bill -> Payable -> Supplier Payment
 * -> Reversal -> Supplier Statement -> Account Statement -> Trial Balance -> P&L -> Balance Sheet.
 */
class GeneralLedgerReportTest extends TestCase
{
    private const BILL = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const PAYMENT = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const FINAL_PAYMENT = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    /** @return array<int, array{code: string, name: string, classification: LedgerAccountClass}> */
    private function syntheticAccounts(): array
    {
        return [
            101 => ['code' => 'SYN-CASH', 'name' => 'Synthetic Cash', 'classification' => LedgerAccountClass::Assets],
            102 => ['code' => 'SYN-BANK', 'name' => 'Synthetic Bank', 'classification' => LedgerAccountClass::Assets],
            103 => ['code' => 'SYN-PURCHASE-ASSET', 'name' => 'Synthetic Bill Debit Target', 'classification' => LedgerAccountClass::Assets],
            104 => ['code' => 'SYN-AR', 'name' => 'Synthetic Accounts Receivable Control', 'classification' => LedgerAccountClass::Assets],
            201 => ['code' => 'SYN-AP', 'name' => 'Synthetic Accounts Payable Control', 'classification' => LedgerAccountClass::Liabilities],
            301 => ['code' => 'SYN-CAPITAL', 'name' => 'Synthetic Capital', 'classification' => LedgerAccountClass::Equity],
            401 => ['code' => 'SYN-SALES', 'name' => 'Synthetic Sales Income', 'classification' => LedgerAccountClass::Income],
            501 => ['code' => 'SYN-EXPENSE', 'name' => 'Synthetic Operating Expense', 'classification' => LedgerAccountClass::Expenses],
        ];
    }

    public function test_bill_to_partial_payment_reconciles_bill_outstanding_supplier_statement_ap_control_and_balance_sheet(): void
    {
        $payable = SupplierBillPayable::evaluate([
            ['quantity' => '1.500000', 'unit_price_bdt' => '101.250000'],
            ['quantity' => '2.500000', 'unit_price_bdt' => '199.250000'],
            ['quantity' => '1.200000', 'unit_price_bdt' => '291.670000'],
        ], '1000.00', [
            'discount' => 'none',
            'vat_tax' => 'none',
            'ait' => 'none',
            'freight' => 'none',
            'other_charges' => 'none',
        ]);
        $this->assertSame('1000.00', $payable->payableBdt);

        $capitalFunding = PostedJournalEntry::posting(
            1,
            '10000000-0000-4000-8000-000000000001',
            'capital_contribution',
            'CAP-0001',
            '2026-12-01',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '2000.00'],
                ['account_id' => 301, 'side' => 'credit', 'amount_bdt' => '2000.00'],
            ],
        );

        $billEntry = PostedJournalEntry::posting(
            2,
            '10000000-0000-4000-8000-000000000002',
            'supplier_bill',
            self::BILL,
            '2026-12-10',
            9,
            [
                ['account_id' => 103, 'side' => 'debit', 'amount_bdt' => $payable->payableBdt],
                ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => $payable->payableBdt, 'supplier_id' => 5, 'bill_key' => self::BILL],
            ],
        );

        $paymentEntry = PostedJournalEntry::posting(
            3,
            '10000000-0000-4000-8000-000000000003',
            'supplier_payment',
            self::PAYMENT,
            '2026-12-11',
            9,
            [
                ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '250.00'],
            ],
        );

        $accounts = $this->syntheticAccounts();
        $entries = [$capitalFunding, $billEntry, $paymentEntry];
        $adjustment = PostedJournalEntry::posting(3, '30000000-0000-4000-8000-000000000003', 'supplier_receipt_adjustment', self::BILL.':'.self::PAYMENT, '2026-12-11', 9, [
            ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
            ['account_id' => 103, 'side' => 'credit', 'amount_bdt' => '250.00'],
        ]);
        $shared = [$capitalFunding, $billEntry, $adjustment];
        $statement = GeneralLedgerReport::supplierStatement(5, $accounts, $shared);
        $this->assertSame('750.00', $statement['closing_payable_bdt']);
        $this->assertSame([], $statement['supplier_credit_options']);
        foreach (['2026-12-10' => '1000.00', '2026-12-11' => '750.00'] as $date => $amount) {
            $this->assertSame($amount, GeneralLedgerReport::supplierPayableAging($date, $accounts, $shared)['total_outstanding_bdt']);
        }
        foreach ([103 => 'debit', 201 => 'credit'] as $account => $side) {
            $ledger = GeneralLedgerReport::accountStatement($account, $accounts, $shared);
            $this->assertSame($side, $ledger['closing_side']);
            $this->assertSame('750.00', $ledger['closing_balance_bdt']);
        }
        $correctedReceipt = [$capitalFunding, $billEntry, $billEntry->reverse(3, '20000000-0000-4000-8000-000000000003', '2026-12-11', 9, 'Incorrect receipt')];
        $this->assertSame('0.00', GeneralLedgerReport::supplierStatement(5, $accounts, $correctedReceipt)['closing_payable_bdt']);
        foreach (['2026-12-10' => '1000.00', '2026-12-11' => '0.00'] as $date => $due) {
            $this->assertSame($due, GeneralLedgerReport::supplierPayableAging($date, $accounts, $correctedReceipt)['total_outstanding_bdt']);
        }
        foreach ([103, 201] as $account) {
            $this->assertSame('0.00', GeneralLedgerReport::accountStatement($account, $accounts, $correctedReceipt)['closing_balance_bdt']);
        }

        $supplierStatement = GeneralLedgerReport::supplierStatement(5, $accounts, $entries);
        $debit = PostedJournalEntry::posting(4, '10000000-0000-4000-8000-000000000004', 'supplier_debit_note', self::BILL, '2026-12-12', 9, [
            ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '900.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
            ['account_id' => 103, 'side' => 'credit', 'amount_bdt' => '900.00'],
        ]);
        $afterReturn = [...$entries, $debit];
        $adjusted = GeneralLedgerReport::supplierStatement(5, $accounts, $afterReturn);
        $this->assertSame('900.00', $adjusted['total_debited_bdt']);
        $this->assertSame('-150.00', $adjusted['closing_payable_bdt']);
        $this->assertSame('750.00', GeneralLedgerReport::supplierPayableAging('2026-12-11', $accounts, $afterReturn)['total_outstanding_bdt']);
        $this->assertSame('-150.00', GeneralLedgerReport::supplierPayableAging('2026-12-12', $accounts, $afterReturn)['total_outstanding_bdt']);
        $this->assertSame('debit', GeneralLedgerReport::accountStatement(201, $accounts, $afterReturn)['closing_side']);
        $this->assertSame('150.00', $adjusted['supplier_credit_options'][0]['available_bdt']);
        $cancelled = [...$afterReturn, $debit->reverse(5, '20000000-0000-4000-8000-000000000005', '2026-12-13', 9, 'Wrong return.')];
        $reinstated = GeneralLedgerReport::supplierStatement(5, $accounts, $cancelled);
        $this->assertSame([], $reinstated['supplier_credit_options']);
        $this->assertSame('0.00', $reinstated['total_debited_bdt']);
        $this->assertSame($supplierStatement['closing_payable_bdt'], $reinstated['closing_payable_bdt']);
        foreach (['2026-12-12' => '-150.00', '2026-12-13' => '750.00'] as $date => $due) {
            $this->assertSame($due, GeneralLedgerReport::supplierPayableAging($date, $accounts, $cancelled)['total_outstanding_bdt']);
        }
        foreach ([201, $debit->lines[1]['account_id']] as $account) {
            $this->assertSame(GeneralLedgerReport::accountStatement($account, $accounts, $entries)['closing_balance_bdt'], GeneralLedgerReport::accountStatement($account, $accounts, $cancelled)['closing_balance_bdt']);
        }
        $refundKey = '10000000-0000-4000-8000-000000000005';
        $refund = PostedJournalEntry::posting(5, $refundKey, 'supplier_credit_refund', $debit->entryKey.':'.$refundKey, '2026-12-13', 9, [
            ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '40.00'],
            ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '40.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
        ]);
        $afterRefund = [...$afterReturn, $refund];
        $refunded = GeneralLedgerReport::supplierStatement(5, $accounts, $afterRefund);
        $this->assertSame('110.00', $refunded['supplier_credit_options'][0]['available_bdt']);
        $this->assertSame('40.00', $refunded['total_refunded_bdt']);
        $this->assertSame(['credit' => self::BILL], $refunded['active_supplier_credits'][5]);
        $corrected = [...$afterRefund, $refund->reverse(6, '20000000-0000-4000-8000-000000000006', '2026-12-14', 9, 'Incorrect refund.')];
        $restored = GeneralLedgerReport::supplierStatement(5, $accounts, $corrected);
        $this->assertSame([], $restored['active_supplier_credits']);
        $this->assertSame('150.00', $restored['supplier_credit_options'][0]['available_bdt']);
        $this->assertSame('0.00', $restored['total_refunded_bdt']);
        foreach (['2026-12-13' => '-110.00', '2026-12-14' => '-150.00'] as $date => $balance) {
            $this->assertSame($balance, GeneralLedgerReport::supplierPayableAging($date, $accounts, $corrected)['total_outstanding_bdt']);
        }
        foreach ([$refund->lines[0]['account_id'], 201] as $account) {
            $this->assertSame(GeneralLedgerReport::accountStatement($account, $accounts, $afterReturn)['closing_balance_bdt'], GeneralLedgerReport::accountStatement($account, $accounts, $corrected)['closing_balance_bdt']);
        }
        $this->assertSame('-110.00', GeneralLedgerReport::supplierPayableAging('2026-12-13', $accounts, $afterRefund)['total_outstanding_bdt']);
        $this->assertSame('110.00', GeneralLedgerReport::accountStatement(201, $accounts, $afterRefund)['closing_balance_bdt']);
        $otherBill = '10000000-0000-4000-8000-000000000006';
        $target = PostedJournalEntry::posting(6, $otherBill, 'supplier_bill', $otherBill, '2026-12-14', 9, [
            ['account_id' => 103, 'side' => 'debit', 'amount_bdt' => '200.00'],
            ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '200.00', 'supplier_id' => 5, 'bill_key' => $otherBill],
        ]);
        $applicationKey = '10000000-0000-4000-8000-000000000007';
        $application = PostedJournalEntry::posting(7, $applicationKey, 'supplier_credit_application', $debit->entryKey.':'.$applicationKey, '2026-12-15', 9, [
            ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '60.00', 'supplier_id' => 5, 'bill_key' => $otherBill],
            ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '60.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
        ]);
        $beforeApply = [...$afterRefund, $target];
        $afterApply = [...$beforeApply, $application];
        $applied = GeneralLedgerReport::supplierStatement(5, $accounts, $afterApply);
        $this->assertSame('50.00', $applied['supplier_credit_options'][0]['available_bdt']);
        $this->assertSame([$otherBill => '140.00'], $applied['supplier_credit_targets']);
        $this->assertSame(['debit' => $otherBill, 'credit' => self::BILL], $applied['active_supplier_credits'][7]);
        $unapplied = [...$afterApply, $application->reverse(8, '10000000-0000-4000-8000-000000000008', '2026-12-16', 9, 'Incorrect application.')];
        $restored = GeneralLedgerReport::supplierStatement(5, $accounts, $unapplied);
        $this->assertArrayNotHasKey(7, $restored['active_supplier_credits']);
        $this->assertSame('110.00', $restored['supplier_credit_options'][0]['available_bdt']);
        $this->assertSame([$otherBill => '200.00'], $restored['supplier_credit_targets']);
        $this->assertSame('90.00', $restored['closing_payable_bdt']);
        foreach (['2026-12-15' => '140.00', '2026-12-16' => '200.00'] as $date => $due) {
            $this->assertSame($due, GeneralLedgerReport::supplierPayableAging($date, $accounts, $unapplied)['suppliers'][5]['bills'][$otherBill]['outstanding_bdt']);
        }
        $this->assertSame(GeneralLedgerReport::accountStatement(201, $accounts, $beforeApply)['closing_balance_bdt'], GeneralLedgerReport::accountStatement(201, $accounts, $unapplied)['closing_balance_bdt']);
        $this->assertSame('90.00', $applied['closing_payable_bdt']);
        foreach (['2026-12-14' => '200.00', '2026-12-15' => '140.00'] as $date => $due) {
            $aging = GeneralLedgerReport::supplierPayableAging($date, $accounts, $afterApply);
            $this->assertSame($due, $aging['suppliers'][5]['bills'][$otherBill]['outstanding_bdt']);
            $this->assertSame('90.00', $aging['total_outstanding_bdt']);
        }
        foreach ([102, 201] as $account) {
            $this->assertSame(GeneralLedgerReport::accountStatement($account, $accounts, $beforeApply)['closing_balance_bdt'],
                GeneralLedgerReport::accountStatement($account, $accounts, $afterApply)['closing_balance_bdt']);
        }
        $this->assertSame('1000.00', $supplierStatement['total_billed_bdt']);
        $this->assertSame('250.00', $supplierStatement['total_settled_bdt']);
        $this->assertSame('750.00', $supplierStatement['closing_payable_bdt']);
        $this->assertSame([
            'billed_bdt' => '1000.00',
            'settled_bdt' => '250.00',
            'outstanding_bdt' => '750.00',
        ], $supplierStatement['bills'][self::BILL]);
        $this->assertSame(['1000.00', '750.00'], array_column($supplierStatement['lines'], 'running_payable_bdt'));
        $this->assertSame([self::BILL, self::PAYMENT], array_column($supplierStatement['lines'], 'source_id'));

        $apStatement = GeneralLedgerReport::accountStatement(201, $accounts, $entries);
        $this->assertSame('250.00', $apStatement['debit_movement_bdt']);
        $this->assertSame('1000.00', $apStatement['credit_movement_bdt']);
        $this->assertSame('credit', $apStatement['closing_side']);
        $this->assertSame('750.00', $apStatement['closing_balance_bdt']);

        $bankStatement = GeneralLedgerReport::accountStatement(102, $accounts, $entries);
        $this->assertSame('2000.00', $bankStatement['debit_movement_bdt']);
        $this->assertSame('250.00', $bankStatement['credit_movement_bdt']);
        $this->assertSame('debit', $bankStatement['closing_side']);
        $this->assertSame('1750.00', $bankStatement['closing_balance_bdt']);

        $trial = GeneralLedgerReport::trialBalance($accounts, $entries);
        $this->assertSame('3250.00', $trial['movement_debit_bdt']);
        $this->assertSame('3250.00', $trial['movement_credit_bdt']);
        $this->assertSame('2750.00', $trial['closing_debit_bdt']);
        $this->assertSame('2750.00', $trial['closing_credit_bdt']);

        $balanceSheet = GeneralLedgerReport::balanceSheet($accounts, $entries);
        $this->assertSame('2750.00', $balanceSheet['assets_bdt']);
        $this->assertSame('750.00', $balanceSheet['liabilities_bdt']);
        $this->assertSame('2000.00', $balanceSheet['total_equity_bdt']);
        $this->assertSame('2750.00', $balanceSheet['financing_total_bdt']);
        $this->assertSame('0.00', $balanceSheet['difference_bdt']);
    }

    public function test_linked_payment_and_bill_reversals_restore_balances_and_full_settlement_clears_payable(): void
    {
        $accounts = $this->syntheticAccounts();
        $billEntry = PostedJournalEntry::posting(
            1,
            '20000000-0000-4000-8000-000000000001',
            'supplier_bill',
            self::BILL,
            '2026-12-10',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
            ],
        );
        $paymentEntry = PostedJournalEntry::posting(
            2,
            '20000000-0000-4000-8000-000000000002',
            'supplier_payment',
            self::PAYMENT,
            '2026-12-11',
            9,
            [
                ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.00'],
            ],
        );
        $paymentReversal = $paymentEntry->reverse(
            3,
            '20000000-0000-4000-8000-000000000003',
            '2026-12-11',
            10,
            'Wrong cash register selected on voucher.',
        );

        $afterReversal = GeneralLedgerReport::supplierStatement(5, $accounts, [$billEntry, $paymentEntry, $paymentReversal]);
        $this->assertSame('1000.00', $afterReversal['bills'][self::BILL]['outstanding_bdt']);
        $this->assertSame('0.00', $afterReversal['total_settled_bdt']);
        $this->assertSame('1000.00', $afterReversal['closing_payable_bdt']);
        $this->assertSame(['1000.00', '750.00', '1000.00'], array_column($afterReversal['lines'], 'running_payable_bdt'));

        $billReversal = $billEntry->reverse(
            4,
            '20000000-0000-4000-8000-000000000004',
            '2026-12-11',
            10,
            'Supplier invoice cancelled after payment reversal.',
        );
        $afterBillReversal = GeneralLedgerReport::supplierStatement(5, $accounts, [$billEntry, $paymentEntry, $paymentReversal, $billReversal]);
        $this->assertSame('0.00', $afterBillReversal['bills'][self::BILL]['billed_bdt']);
        $this->assertSame('0.00', $afterBillReversal['bills'][self::BILL]['settled_bdt']);
        $this->assertSame('0.00', $afterBillReversal['bills'][self::BILL]['outstanding_bdt']);
        $this->assertSame('0.00', $afterBillReversal['closing_payable_bdt']);

        $duplicateReversal = $paymentEntry->reverse(
            5,
            '20000000-0000-4000-8000-000000000005',
            '2026-12-12',
            10,
            'Duplicate reversal attempt.',
        );
        try {
            GeneralLedgerReport::supplierStatement(5, $accounts, [$billEntry, $paymentEntry, $paymentReversal, $duplicateReversal]);
            $this->fail('Duplicate journal reversal accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $fullPayment = PostedJournalEntry::posting(
            4,
            '20000000-0000-4000-8000-000000000006',
            'supplier_payment',
            self::FINAL_PAYMENT,
            '2026-12-12',
            9,
            [
                ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '1000.00'],
            ],
        );

        $settled = GeneralLedgerReport::supplierStatement(5, $accounts, [$billEntry, $paymentEntry, $paymentReversal, $fullPayment]);
        $this->assertSame('0.00', $settled['bills'][self::BILL]['outstanding_bdt']);
        $this->assertSame('1000.00', $settled['total_settled_bdt']);
        $this->assertSame('0.00', $settled['closing_payable_bdt']);
    }

    public function test_handoff_cash_profit_transfer_and_balance_sheet_benchmarks_reconcile_exactly(): void
    {
        $accounts = $this->syntheticAccounts();
        $cashSale = PostedJournalEntry::posting(
            1,
            '30000000-0000-4000-8000-000000000001',
            'cash_sale',
            'SALE-0001',
            '2026-12-10',
            9,
            [
                ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00'],
            ],
        );
        $cashExpense = PostedJournalEntry::posting(
            2,
            '30000000-0000-4000-8000-000000000002',
            'cash_expense',
            'EXP-0001',
            '2026-12-10',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50'],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50'],
            ],
        );
        $cashToBankTransfer = PostedJournalEntry::posting(
            3,
            '30000000-0000-4000-8000-000000000003',
            'contra_transfer',
            'TRF-0001',
            '2026-12-10',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '300.50'],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '300.50'],
            ],
        );

        $beforeTransfer = [$cashSale, $cashExpense];
        $cashBefore = GeneralLedgerReport::accountStatement(101, $accounts, $beforeTransfer);
        $pnlBefore = GeneralLedgerReport::profitAndLoss($accounts, $beforeTransfer);
        $bsBefore = GeneralLedgerReport::balanceSheet($accounts, $beforeTransfer);

        $this->assertSame('749.50', $cashBefore['closing_balance_bdt']);
        $this->assertSame('749.50', $pnlBefore['net_earnings_bdt']);
        $this->assertSame('0.00', $bsBefore['difference_bdt']);

        $afterTransfer = [$cashSale, $cashExpense, $cashToBankTransfer];
        $liquidity = GeneralLedgerReport::cashBankSummary([101, 102], $accounts, $afterTransfer);
        $bsAfter = GeneralLedgerReport::balanceSheet($accounts, $afterTransfer);

        $this->assertSame('1000.00', $liquidity['inflow_bdt']);
        $this->assertSame('250.50', $liquidity['outflow_bdt']);
        $this->assertSame('749.50', $liquidity['closing_bdt']);
        $this->assertSame('749.50', $bsAfter['assets_bdt']);
        $this->assertSame('0.00', $bsAfter['difference_bdt']);
    }

    public function test_cash_flow_split_reconciles_handoff_4000_outflow_benchmark_transfers_and_reversals(): void
    {
        $accounts = $this->syntheticAccounts();
        $capital = PostedJournalEntry::posting(
            1,
            '40000000-0000-4000-8000-000000000001',
            'capital_contribution',
            'CAP-0002',
            '2026-12-01',
            9,
            [
                ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '5000.00'],
                ['account_id' => 301, 'side' => 'credit', 'amount_bdt' => '5000.00'],
            ],
        );
        $outflow4000 = PostedJournalEntry::posting(
            2,
            '40000000-0000-4000-8000-000000000002',
            'cash_expense',
            'OUT-4000',
            '2026-12-10',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '4000.00'],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '4000.00'],
            ],
        );
        $internalTransfer = PostedJournalEntry::posting(
            3,
            '40000000-0000-4000-8000-000000000003',
            'contra_transfer',
            'TRF-0002',
            '2026-12-10',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '300.50'],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '300.50'],
            ],
        );

        $statement = GeneralLedgerReport::cashFlowStatement(
            [101, 102],
            $accounts,
            [$capital, $outflow4000, $internalTransfer],
            [
                1 => ['financing' => '5000.00'],
                2 => ['operating' => '1000.50', 'investing' => '2000.00'],
            ],
        );

        $this->assertSame('5000.00', $statement['inflow_bdt']);
        $this->assertSame('4000.00', $statement['outflow_bdt']);
        $this->assertSame('1000.00', $statement['net_cash_change_bdt']);
        $this->assertSame(1, $statement['internal_transfer_count']);
        $this->assertCount(2, $statement['entries']);

        $this->assertSame([
            'operating' => '-1000.50',
            'investing' => '-2000.00',
            'financing' => '0.00',
            'pending' => '-999.50',
        ], $statement['entries'][1]['portions']);
        $this->assertSame('1000.50', $statement['categories']['operating']['outflow_bdt']);
        $this->assertSame('2000.00', $statement['categories']['investing']['outflow_bdt']);
        $this->assertSame('999.50', $statement['categories']['pending']['outflow_bdt']);
        $this->assertSame('5000.00', $statement['categories']['financing']['inflow_bdt']);

        $reversedOutflow = $outflow4000->reverse(
            4,
            '40000000-0000-4000-8000-000000000004',
            '2026-12-11',
            10,
            'Reverse split outflow entry.',
        );
        $afterReversal = GeneralLedgerReport::cashFlowStatement(
            [101, 102],
            $accounts,
            [$capital, $outflow4000, $internalTransfer, $reversedOutflow],
            [
                1 => ['financing' => '5000.00'],
                2 => ['operating' => '1000.50', 'investing' => '2000.00'],
            ],
        );
        $this->assertSame('0.00', $afterReversal['categories']['operating']['net_bdt']);
        $this->assertSame('0.00', $afterReversal['categories']['investing']['net_bdt']);
        $this->assertSame('0.00', $afterReversal['categories']['pending']['net_bdt']);
        $this->assertSame('5000.00', $afterReversal['net_cash_change_bdt']);

        foreach ([
            [2 => ['operating' => '2000.50', 'investing' => '2000.00']],
            [3 => ['operating' => '100.00']],
            [4 => ['operating' => '100.00']],
        ] as $invalidAllocations) {
            try {
                GeneralLedgerReport::cashFlowStatement([101, 102], $accounts, [$capital, $outflow4000, $internalTransfer, $reversedOutflow], $invalidAllocations);
                $this->fail('Invalid cash flow split accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_supplier_payable_aging_buckets_open_bills_by_as_of_date_and_reconciles_to_subledger(): void
    {
        $accounts = $this->syntheticAccounts();
        $bill95Days = PostedJournalEntry::posting(
            1,
            '50000000-0000-4000-8000-000000000001',
            'supplier_bill',
            '11111111-1111-4111-8111-111111111111',
            '2026-09-07',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '500.00'],
                ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '500.00', 'supplier_id' => 5, 'bill_key' => '11111111-1111-4111-8111-111111111111'],
            ],
        );
        $bill45Days = PostedJournalEntry::posting(
            2,
            '50000000-0000-4000-8000-000000000002',
            'supplier_bill',
            '22222222-2222-4222-8222-222222222222',
            '2026-10-27',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => 5, 'bill_key' => '22222222-2222-4222-8222-222222222222'],
            ],
        );
        $partialOn45DayBill = PostedJournalEntry::posting(
            3,
            '50000000-0000-4000-8000-000000000003',
            'supplier_payment',
            '33333333-3333-4333-8333-333333333333',
            '2026-11-15',
            9,
            [
                ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => 5, 'bill_key' => '22222222-2222-4222-8222-222222222222'],
                ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '250.00'],
            ],
        );
        $bill10DaysOtherSupplier = PostedJournalEntry::posting(
            4,
            '50000000-0000-4000-8000-000000000004',
            'supplier_bill',
            '44444444-4444-4444-8444-444444444444',
            '2026-12-01',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '300.00'],
                ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '300.00', 'supplier_id' => 6, 'bill_key' => '44444444-4444-4444-8444-444444444444'],
            ],
        );
        $laterPaymentAfterCutoff = PostedJournalEntry::posting(
            5,
            '50000000-0000-4000-8000-000000000005',
            'supplier_payment',
            '55555555-5555-4555-8555-555555555555',
            '2026-12-20',
            9,
            [
                ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '300.00', 'supplier_id' => 6, 'bill_key' => '44444444-4444-4444-8444-444444444444'],
                ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '300.00'],
            ],
        );

        $entries = [$bill95Days, $bill45Days, $partialOn45DayBill, $bill10DaysOtherSupplier, $laterPaymentAfterCutoff];
        $aging = GeneralLedgerReport::supplierPayableAging('2026-12-11', $accounts, $entries);

        $this->assertSame('300.00', $aging['buckets']['0_30_bdt']);
        $this->assertSame('750.00', $aging['buckets']['31_60_bdt']);
        $this->assertSame('0.00', $aging['buckets']['61_90_bdt']);
        $this->assertSame('500.00', $aging['buckets']['91_plus_bdt']);
        $this->assertSame('1550.00', $aging['total_outstanding_bdt']);
        $this->assertSame('1250.00', $aging['suppliers'][5]['total_outstanding_bdt']);
        $this->assertSame('300.00', $aging['suppliers'][6]['total_outstanding_bdt']);

        $afterFinalPayment = GeneralLedgerReport::supplierPayableAging('2026-12-25', $accounts, $entries);
        $this->assertArrayNotHasKey(6, $afterFinalPayment['suppliers']);
        $this->assertSame('1250.00', $afterFinalPayment['total_outstanding_bdt']);
    }

    public function test_sales_invoice_to_partial_receipt_reversal_and_aging_reconcile_subledger_ar_cash_pnl_and_balance_sheet(): void
    {
        $accounts = $this->syntheticAccounts();
        $invoice95Days = '66666666-6666-4666-8666-666666666666';
        $invoiceMain = '77777777-7777-4777-8777-777777777777';
        $receiptPartial = '88888888-8888-4888-8888-888888888888';

        $capital = PostedJournalEntry::posting(
            1,
            '60000000-0000-4000-8000-000000000001',
            'capital_contribution',
            'CAP-AR-1',
            '2026-09-01',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '2000.00'],
                ['account_id' => 301, 'side' => 'credit', 'amount_bdt' => '2000.00'],
            ],
        );
        $invoiceEntry = PostedJournalEntry::posting(
            2,
            '60000000-0000-4000-8000-000000000002',
            'sales_invoice',
            $invoiceMain,
            '2026-12-10',
            9,
            [
                ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '1000.00', 'customer_id' => 7, 'invoice_key' => $invoiceMain],
                ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00'],
            ],
        );
        $receiptEntry = PostedJournalEntry::posting(
            3,
            '60000000-0000-4000-8000-000000000003',
            'customer_receipt',
            $receiptPartial,
            '2026-12-11',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '250.00'],
                ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '250.00', 'customer_id' => 7, 'invoice_key' => $invoiceMain],
            ],
        );

        $entries = [$capital, $invoiceEntry, $receiptEntry];
        $statement = GeneralLedgerReport::customerStatement(7, $accounts, $entries);
        $this->assertSame('1000.00', $statement['total_invoiced_bdt']);
        $this->assertSame('250.00', $statement['total_settled_bdt']);
        $this->assertSame('750.00', $statement['closing_receivable_bdt']);
        $this->assertSame([
            'invoiced_bdt' => '1000.00',
            'settled_bdt' => '250.00',
            'outstanding_bdt' => '750.00',
        ], $statement['invoices'][$invoiceMain]);
        $this->assertSame(['1000.00', '750.00'], array_column($statement['lines'], 'running_receivable_bdt'));

        $credit = PostedJournalEntry::posting(4, '60000000-0000-4000-8000-000000000004', 'customer_credit_note', 'RET-1', '2026-12-13', 9, [
            ['account_id' => 401, 'side' => 'debit', 'amount_bdt' => '900.00'],
            ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '900.00', 'customer_id' => 7, 'invoice_key' => $invoiceMain],
        ]);
        $credited = GeneralLedgerReport::customerStatement(7, $accounts, [...$entries, $credit]);
        $this->assertSame('900.00', $credited['total_credited_bdt']);
        $this->assertSame('250.00', $credited['total_settled_bdt']);
        $this->assertSame('-150.00', $credited['closing_receivable_bdt']);
        $this->assertSame('-150.00', GeneralLedgerReport::customerReceivableAging('2026-12-31', $accounts, [...$entries, $credit])['total_outstanding_bdt']);

        $this->assertSame('150.00', $credited['refund_options'][0]['available_bdt']);
        $cancelled = [...$entries, $credit, $credit->reverse(5, '60000000-0000-4000-8000-000000000015', '2026-12-15', 9, 'Wrong return')];
        $restoredInvoice = GeneralLedgerReport::customerStatement(7, $accounts, $cancelled);
        $this->assertSame('0.00', $restoredInvoice['total_credited_bdt']);
        $this->assertSame([], $restoredInvoice['refund_options']);
        $this->assertSame('750.00', $restoredInvoice['closing_receivable_bdt']);
        $this->assertSame('-150.00', GeneralLedgerReport::customerReceivableAging('2026-12-14', $accounts, $cancelled)['total_outstanding_bdt']);
        $this->assertSame('750.00', GeneralLedgerReport::customerReceivableAging('2026-12-15', $accounts, $cancelled)['total_outstanding_bdt']);
        $refundKey = '60000000-0000-4000-8000-000000000005';
        $refund = PostedJournalEntry::posting(5, $refundKey, 'customer_credit_refund', $credit->entryKey.':'.$refundKey, '2026-12-14', 9, [
            ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '150.00', 'customer_id' => 7, 'invoice_key' => $invoiceMain],
            ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '150.00'],
        ]);
        $refunded = GeneralLedgerReport::customerStatement(7, $accounts, [...$entries, $credit, $refund]);
        $this->assertSame('150.00', $refunded['total_refunded_bdt']);
        $this->assertSame('0.00', $refunded['closing_receivable_bdt']);
        $this->assertSame([], $refunded['refund_options']);
        $this->assertSame('0.00', GeneralLedgerReport::customerReceivableAging('2026-12-31', $accounts, [...$entries, $credit, $refund])['total_outstanding_bdt']);

        $this->assertSame([5 => $refundKey], $refunded['active_refunds']);
        $correction = $refund->reverse(6, '60000000-0000-4000-8000-000000000006', '2026-12-15', 9, 'Refund entered in error');
        $correctedEntries = [...$entries, $credit, $refund, $correction];
        $restored = GeneralLedgerReport::customerStatement(7, $accounts, $correctedEntries);
        $this->assertSame([], $restored['active_refunds']);
        $this->assertSame('0.00', $restored['total_refunded_bdt']);
        $this->assertSame($credited['refund_options'], $restored['refund_options']);
        $this->assertSame('-150.00', $restored['closing_receivable_bdt']);
        $this->assertSame('Refund entered in error', $restored['lines'][4]['reversal_reason']);
        $this->assertSame('0.00', GeneralLedgerReport::customerReceivableAging('2026-12-14', $accounts, $correctedEntries)['total_outstanding_bdt']);
        $this->assertSame('-150.00', GeneralLedgerReport::customerReceivableAging('2026-12-15', $accounts, $correctedEntries)['total_outstanding_bdt']);
        foreach ([102, 104] as $account) {
            $this->assertSame(GeneralLedgerReport::accountStatement($account, $accounts, [...$entries, $credit])['closing_balance_bdt'],
                GeneralLedgerReport::accountStatement($account, $accounts, $correctedEntries)['closing_balance_bdt']);
        }

        $secondKey = '60000000-0000-4000-8000-000000000007';
        $partial = PostedJournalEntry::posting(7, $secondKey, 'customer_credit_refund', $credit->entryKey.':'.$secondKey, '2026-12-16', 9, [
            ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '40.00', 'customer_id' => 7, 'invoice_key' => $invoiceMain],
            ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '40.00'],
        ]);
        $reissued = GeneralLedgerReport::customerStatement(7, $accounts, [...$correctedEntries, $partial]);
        $this->assertSame([7 => $secondKey], $reissued['active_refunds']);
        $this->assertSame('40.00', $reissued['total_refunded_bdt']);
        $this->assertSame('110.00', $reissued['refund_options'][0]['available_bdt']);

        $target = PostedJournalEntry::posting(8, '60000000-0000-4000-8000-000000000008', 'sales_invoice', $invoice95Days, '2026-12-17', 9, [
            ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '200.00', 'customer_id' => 7, 'invoice_key' => $invoice95Days],
            ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '200.00'],
        ]);
        $key = '60000000-0000-4000-8000-000000000009';
        $transfer = PostedJournalEntry::posting(9, $key, 'customer_credit_application', $credit->entryKey.':'.$key, '2026-12-18', 9, [
            ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '60.00', 'customer_id' => 7, 'invoice_key' => $invoiceMain],
            ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '60.00', 'customer_id' => 7, 'invoice_key' => $invoice95Days],
        ]);
        $beforeTransfer = [...$correctedEntries, $partial, $target];
        $afterTransfer = [...$beforeTransfer, $transfer];
        $applied = GeneralLedgerReport::customerStatement(7, $accounts, $afterTransfer);
        $this->assertSame('50.00', $applied['refund_options'][0]['available_bdt']);
        $this->assertSame([$invoice95Days => '140.00'], $applied['credit_targets']);
        $this->assertSame('90.00', $applied['closing_receivable_bdt']);
        $this->assertSame('90.00', GeneralLedgerReport::customerReceivableAging('2026-12-31', $accounts, $afterTransfer)['total_outstanding_bdt']);
        foreach ([102, 104] as $account) {
            $this->assertSame(GeneralLedgerReport::accountStatement($account, $accounts, $beforeTransfer)['closing_balance_bdt'],
                GeneralLedgerReport::accountStatement($account, $accounts, $afterTransfer)['closing_balance_bdt']);
        }

        $this->assertSame([9 => ['debit' => $invoiceMain, 'credit' => $invoice95Days]], $applied['active_applications']);
        $undo = $transfer->reverse(10, '60000000-0000-4000-8000-000000000010', '2026-12-19', 9, 'Wrong invoice');
        $afterUndo = [...$afterTransfer, $undo];
        $corrected = GeneralLedgerReport::customerStatement(7, $accounts, $afterUndo);
        $this->assertSame([], $corrected['active_applications']);
        $this->assertSame('110.00', $corrected['refund_options'][0]['available_bdt']);
        $this->assertSame([$invoice95Days => '200.00'], $corrected['credit_targets']);
        $this->assertSame('90.00', $corrected['closing_receivable_bdt']);
        $this->assertSame('Wrong invoice', $corrected['lines'][array_key_last($corrected['lines'])]['reversal_reason']);
        foreach (['2026-12-18' => '140.00', '2026-12-19' => '200.00'] as $date => $due) {
            $aging = GeneralLedgerReport::customerReceivableAging($date, $accounts, $afterUndo);
            $this->assertSame($due, $aging['customers'][7]['invoices'][$invoice95Days]['outstanding_bdt']);
            $this->assertSame('90.00', $aging['total_outstanding_bdt']);
        }
        foreach ([102, 104] as $account) {
            $this->assertSame(GeneralLedgerReport::accountStatement($account, $accounts, $beforeTransfer)['closing_balance_bdt'],
                GeneralLedgerReport::accountStatement($account, $accounts, $afterUndo)['closing_balance_bdt']);
        }

        $arStatement = GeneralLedgerReport::accountStatement(104, $accounts, $entries);
        $this->assertSame('1000.00', $arStatement['debit_movement_bdt']);
        $this->assertSame('250.00', $arStatement['credit_movement_bdt']);
        $this->assertSame('debit', $arStatement['closing_side']);
        $this->assertSame('750.00', $arStatement['closing_balance_bdt']);

        $bankStatement = GeneralLedgerReport::accountStatement(102, $accounts, $entries);
        $this->assertSame('2250.00', $bankStatement['closing_balance_bdt']);

        $cashFlow = GeneralLedgerReport::cashFlowStatement([101, 102], $accounts, $entries, [
            1 => ['financing' => '2000.00'],
            3 => ['operating' => '250.00'],
        ]);
        $this->assertSame('2250.00', $cashFlow['inflow_bdt']);
        $this->assertSame('250.00', $cashFlow['categories']['operating']['inflow_bdt']);

        $pnl = GeneralLedgerReport::profitAndLoss($accounts, $entries);
        $this->assertSame('1000.00', $pnl['total_income_bdt']);
        $this->assertSame('1000.00', $pnl['net_earnings_bdt']);

        $bs = GeneralLedgerReport::balanceSheet($accounts, $entries);
        $this->assertSame('3000.00', $bs['assets_bdt']);
        $this->assertSame('2000.00', $bs['equity_accounts_bdt']);
        $this->assertSame('1000.00', $bs['current_earnings_bdt']);
        $this->assertSame('0.00', $bs['difference_bdt']);

        $receiptReversal = $receiptEntry->reverse(4, '60000000-0000-4000-8000-000000000004', '2026-12-12', 10, 'Receipt cheque bounced.');
        $afterReceiptRev = GeneralLedgerReport::customerStatement(7, $accounts, [$invoiceEntry, $receiptEntry, $receiptReversal]);
        $this->assertSame('1000.00', $afterReceiptRev['closing_receivable_bdt']);

        $olderInvoice = PostedJournalEntry::posting(
            5,
            '60000000-0000-4000-8000-000000000005',
            'sales_invoice',
            $invoice95Days,
            '2026-09-07',
            9,
            [
                ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '400.00', 'customer_id' => 8, 'invoice_key' => $invoice95Days],
                ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '400.00'],
            ],
        );
        $futureReceipt = PostedJournalEntry::posting(
            6,
            '60000000-0000-4000-8000-000000000006',
            'customer_receipt',
            '99999999-9999-4999-8999-999999999999',
            '2026-12-20',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '400.00'],
                ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '400.00', 'customer_id' => 8, 'invoice_key' => $invoice95Days],
            ],
        );

        $aging = GeneralLedgerReport::customerReceivableAging('2026-12-11', $accounts, [$invoiceEntry, $receiptEntry, $olderInvoice, $futureReceipt]);
        $this->assertSame('750.00', $aging['buckets']['0_30_bdt']);
        $this->assertSame('400.00', $aging['buckets']['91_plus_bdt']);
        $this->assertSame('1150.00', $aging['total_outstanding_bdt']);
        $this->assertSame('750.00', $aging['customers'][7]['total_outstanding_bdt']);
        $this->assertSame('400.00', $aging['customers'][8]['total_outstanding_bdt']);
    }

    public function test_customer_opening_balance_reconciles_statement_aging_and_balance_sheet(): void
    {
        $accounts = [
            104 => ['code' => '1130', 'name' => 'Accounts Receivable', 'classification' => LedgerAccountClass::Assets],
            301 => ['code' => '3100', 'name' => 'Owners Equity', 'classification' => LedgerAccountClass::Equity],
        ];

        $opening = PostedJournalEntry::posting(
            1,
            '70000000-0000-4000-8000-000000000001',
            'customer_opening_balance',
            'cust-open-12',
            '2026-11-01',
            1,
            [
                ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '1500.50', 'customer_id' => 12, 'invoice_key' => null],
                ['account_id' => 301, 'side' => 'credit', 'amount_bdt' => '1500.50'],
            ],
        );

        $statement = GeneralLedgerReport::customerStatement(12, $accounts, [$opening]);
        $this->assertSame('1500.50', $statement['total_invoiced_bdt']);
        $this->assertSame('0.00', $statement['total_settled_bdt']);
        $this->assertSame('1500.50', $statement['closing_receivable_bdt']);
        $this->assertSame('1500.50', $statement['invoices']['cust-open-12']['outstanding_bdt']);

        $aging = GeneralLedgerReport::customerReceivableAging('2026-12-18', $accounts, [$opening]);
        $this->assertSame('1500.50', $aging['buckets']['31_60_bdt']);
        $this->assertSame('1500.50', $aging['total_outstanding_bdt']);

        $bs = GeneralLedgerReport::balanceSheet($accounts, [$opening]);
        $this->assertSame('1500.50', $bs['assets_bdt']);
        $this->assertSame('1500.50', $bs['equity_accounts_bdt']);
        $this->assertSame('0.00', $bs['difference_bdt']);
    }
}
