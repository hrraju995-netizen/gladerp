<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\ComparativeFinancialReport;
use App\FinancialReportExportFormat;
use App\FinancialReportExportFormatter;
use App\FinancialReportExportKind;
use App\GeneralLedgerReport;
use App\LedgerAccountClass;
use App\PostedJournalEntry;
use DomainException;
use PHPUnit\Framework\TestCase;

class FinancialReportExportFormatterTest extends TestCase
{
    public function test_formats_all_four_reports_and_neutralizes_spreadsheet_formulas(): void
    {
        $accounts = [
            101 => ['code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => LedgerAccountClass::Assets],
            401 => ['code' => 'SYN-REV', 'name' => '=SUM(A1:A2) Misc Income', 'classification' => LedgerAccountClass::Income],
            501 => ['code' => 'SYN-EXP', 'name' => 'Office Expense', 'classification' => LedgerAccountClass::Expenses],
        ];

        $entries = [
            PostedJournalEntry::posting(
                10,
                '22222222-2222-4222-8222-222222222221',
                'cash_voucher',
                '11111111-1111-4111-8111-111111111111',
                '2026-12-11',
                9,
                [
                    ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                    ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00'],
                ],
            ),
            PostedJournalEntry::posting(
                11,
                '22222222-2222-4222-8222-222222222222',
                'cash_voucher',
                '11111111-1111-4111-8111-111111111112',
                '2026-12-11',
                9,
                [
                    ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50'],
                    ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50'],
                ],
            ),
        ];

        $trial = FinancialReportExportFormatter::format(
            FinancialReportExportKind::TrialBalance,
            FinancialReportExportFormat::Csv,
            null,
            '2026-12-31',
            GeneralLedgerReport::trialBalance($accounts, $entries),
        );
        $this->assertSame('trial-balance-as-of-2026-12-31.csv', $trial['filename']);
        $this->assertSame(3, $trial['row_count']);
        $this->assertSame('1000.00', $trial['summary']['closing_debit_bdt']);
        $this->assertSame('1000.00', $trial['summary']['closing_credit_bdt']);
        $this->assertStringContainsString("'=SUM(A1:A2) Misc Income", $trial['csv']);
        $this->assertSame(64, strlen($trial['payload_sha256']));

        $pnl = FinancialReportExportFormatter::format(
            FinancialReportExportKind::ProfitAndLoss,
            FinancialReportExportFormat::PrintHtml,
            '2026-12-01',
            '2026-12-31',
            GeneralLedgerReport::profitAndLoss($accounts, $entries),
        );
        $this->assertSame('profit-and-loss-2026-12-01-to-2026-12-31.html', $pnl['filename']);
        $this->assertSame(2, $pnl['row_count']);
        $this->assertSame('1000.00', $pnl['summary']['total_income_bdt']);
        $this->assertSame('250.50', $pnl['summary']['total_expense_bdt']);
        $this->assertSame('749.50', $pnl['summary']['net_earnings_bdt']);

        $bs = FinancialReportExportFormatter::format(
            FinancialReportExportKind::BalanceSheet,
            FinancialReportExportFormat::Csv,
            null,
            '2026-12-31',
            GeneralLedgerReport::balanceSheet($accounts, $entries),
        );
        $this->assertSame('749.50', $bs['summary']['assets_bdt']);
        $this->assertSame('749.50', $bs['summary']['total_equity_bdt']);
        $this->assertSame('0.00', $bs['summary']['difference_bdt']);

        $dayBook = FinancialReportExportFormatter::format(
            FinancialReportExportKind::DayBook,
            FinancialReportExportFormat::Csv,
            '2026-12-01',
            '2026-12-31',
            ComparativeFinancialReport::dayBook('2026-12-01', '2026-12-31', $accounts, $entries),
        );
        $this->assertSame(4, $dayBook['row_count']);
        $this->assertSame('1250.50', $dayBook['summary']['total_debit_bdt']);
        $this->assertSame('1250.50', $dayBook['summary']['total_credit_bdt']);
    }

    public function test_rejects_mismatched_date_range_requirements(): void
    {
        try {
            FinancialReportExportFormatter::format(
                FinancialReportExportKind::ProfitAndLoss,
                FinancialReportExportFormat::Csv,
                null,
                '2026-12-31',
                ['rows' => []],
            );
            $this->fail('Accepted Profit & Loss export without from_date.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(DomainException::class);
        FinancialReportExportFormatter::format(
            FinancialReportExportKind::TrialBalance,
            FinancialReportExportFormat::Csv,
            '2026-12-01',
            '2026-12-31',
            ['rows' => []],
        );
    }
}
