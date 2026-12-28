<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\ComparativeFinancialReport;
use App\LedgerAccountClass;
use App\PostedJournalEntry;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for Day Book, Cash & Bank Book, and Comparative P&L / Balance Sheet. */
class ComparativeFinancialReportTest extends TestCase
{
    /** @return array<int, array{code: string, name: string, classification: LedgerAccountClass}> */
    private function accounts(): array
    {
        return [
            101 => ['code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => LedgerAccountClass::Assets],
            102 => ['code' => 'SYN-BANK', 'name' => 'Bank Account', 'classification' => LedgerAccountClass::Assets],
            301 => ['code' => 'SYN-EQ', 'name' => 'Owner Capital', 'classification' => LedgerAccountClass::Equity],
            401 => ['code' => 'SYN-SALES', 'name' => 'Sales Income', 'classification' => LedgerAccountClass::Income],
            501 => ['code' => 'SYN-EXP', 'name' => 'Operating Expense', 'classification' => LedgerAccountClass::Expenses],
        ];
    }

    /** @return list<PostedJournalEntry> */
    private function ledgerEntries(): array
    {
        $saleNov = PostedJournalEntry::posting(
            100,
            '10000000-0000-4000-8000-000000000100',
            'manual_journal',
            'JV-NOV-1',
            '2026-11-15',
            9,
            [
                ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '500.00'],
                ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '500.00'],
            ],
        );

        $saleDec = PostedJournalEntry::posting(
            101,
            '10000000-0000-4000-8000-000000000101',
            'sales_receipt',
            'RCP-DEC-1',
            '2026-12-10',
            9,
            [
                ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00'],
            ],
        );

        $expenseDec = PostedJournalEntry::posting(
            102,
            '10000000-0000-4000-8000-000000000102',
            'debit_voucher',
            'DV-DEC-1',
            '2026-12-11',
            9,
            [
                ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50'],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50'],
            ],
        );

        $transferDec = PostedJournalEntry::posting(
            103,
            '10000000-0000-4000-8000-000000000103',
            'contra_transfer',
            'CTR-DEC-1',
            '2026-12-11',
            9,
            [
                ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '300.50'],
                ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '300.50'],
            ],
        );

        return [$saleNov, $saleDec, $expenseDec, $transferDec];
    }

    public function test_day_book_filters_orders_and_totals_balanced_entries(): void
    {
        $dayBook = ComparativeFinancialReport::dayBook(
            '2026-12-10',
            '2026-12-11',
            $this->accounts(),
            $this->ledgerEntries(),
        );

        $this->assertSame(3, $dayBook['entry_count']);
        $this->assertSame(0, $dayBook['reversal_count']);
        $this->assertSame('1551.00', $dayBook['total_debit_bdt']);
        $this->assertSame('1551.00', $dayBook['total_credit_bdt']);
        $this->assertSame('0.00', $dayBook['difference_bdt']);
        $this->assertSame(101, $dayBook['entries'][0]['entry_id']);
        $this->assertSame(103, $dayBook['entries'][2]['entry_id']);

        try {
            ComparativeFinancialReport::dayBook('2026-12-12', '2026-12-10', $this->accounts(), $this->ledgerEntries());
            $this->fail('Inverted date range was accepted by Day Book.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_cash_book_reconciles_opening_handoff_scenario_and_internal_transfers(): void
    {
        $cashBook = ComparativeFinancialReport::cashBook(
            '2026-12-10',
            '2026-12-11',
            [101, 102],
            $this->accounts(),
            $this->ledgerEntries(),
        );

        $this->assertSame('500.00', $cashBook['opening_bdt']);
        $this->assertSame('1000.00', $cashBook['external_inflow_bdt']);
        $this->assertSame('250.50', $cashBook['external_outflow_bdt']);
        $this->assertSame(1, $cashBook['internal_transfer_count']);
        $this->assertSame('1249.50', $cashBook['closing_bdt']);

        $this->assertSame('SYN-CASH', $cashBook['accounts'][0]['code']);
        $this->assertSame('500.00', $cashBook['accounts'][0]['opening_bdt']);
        $this->assertSame('1000.00', $cashBook['accounts'][0]['receipts_bdt']);
        $this->assertSame('551.00', $cashBook['accounts'][0]['payments_bdt']);
        $this->assertSame('949.00', $cashBook['accounts'][0]['closing_bdt']);

        $this->assertSame('SYN-BANK', $cashBook['accounts'][1]['code']);
        $this->assertSame('300.50', $cashBook['accounts'][1]['closing_bdt']);

        $this->assertCount(3, $cashBook['movements']);
        $this->assertFalse($cashBook['movements'][0]['is_internal_transfer']);
        $this->assertTrue($cashBook['movements'][2]['is_internal_transfer']);
        $this->assertSame('0.00', $cashBook['movements'][2]['net_combined_change_bdt']);
        $this->assertSame('1249.50', $cashBook['movements'][2]['running_combined_bdt']);

        try {
            ComparativeFinancialReport::cashBook(
                '2026-12-10',
                '2026-12-11',
                [401],
                $this->accounts(),
                $this->ledgerEntries(),
            );
            $this->fail('Non-asset account was accepted in Cash Book.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_comparative_profit_and_loss_and_balance_sheet_compute_exact_variances(): void
    {
        $entries = $this->ledgerEntries();
        $accounts = $this->accounts();

        $pnl = ComparativeFinancialReport::comparativeProfitAndLoss(
            '2026-12-01',
            '2026-12-31',
            '2026-11-01',
            '2026-11-30',
            $accounts,
            $entries,
        );

        $this->assertSame('1000.00', $pnl['total_income']['current_bdt']);
        $this->assertSame('500.00', $pnl['total_income']['prior_bdt']);
        $this->assertSame('500.00', $pnl['total_income']['variance_bdt']);
        $this->assertSame('100.00', $pnl['total_income']['variance_percent']);

        $this->assertSame('250.50', $pnl['total_expense']['current_bdt']);
        $this->assertSame('0.00', $pnl['total_expense']['prior_bdt']);
        $this->assertNull($pnl['total_expense']['variance_percent']);

        $this->assertSame('749.50', $pnl['net_earnings']['current_bdt']);
        $this->assertSame('500.00', $pnl['net_earnings']['prior_bdt']);
        $this->assertSame('249.50', $pnl['net_earnings']['variance_bdt']);
        $this->assertSame('49.90', $pnl['net_earnings']['variance_percent']);

        $bs = ComparativeFinancialReport::comparativeBalanceSheet(
            '2026-12-11',
            '2026-11-30',
            $accounts,
            $entries,
        );

        $this->assertSame('0.00', $bs['current_difference_bdt']);
        $this->assertSame('0.00', $bs['prior_difference_bdt']);
        $this->assertSame('1249.50', $bs['assets']['current_bdt']);
        $this->assertSame('500.00', $bs['assets']['prior_bdt']);
        $this->assertSame('749.50', $bs['assets']['variance_bdt']);
        $this->assertSame('149.90', $bs['assets']['variance_percent']);
        $this->assertSame('1249.50', $bs['current_earnings']['current_bdt']);
    }
}
