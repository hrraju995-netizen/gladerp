<?php

declare(strict_types=1);

namespace App;

/**
 * Supported General Ledger financial reports eligible for scoped export.
 */
enum FinancialReportExportKind: string
{
    case TrialBalance = 'trial_balance';
    case ProfitAndLoss = 'profit_and_loss';
    case BalanceSheet = 'balance_sheet';
    case DayBook = 'day_book';

    public function label(): string
    {
        return match ($this) {
            self::TrialBalance => 'Trial Balance',
            self::ProfitAndLoss => 'Profit & Loss',
            self::BalanceSheet => 'Balance Sheet',
            self::DayBook => 'Day Book',
        };
    }

    public function filenamePrefix(): string
    {
        return match ($this) {
            self::TrialBalance => 'trial-balance',
            self::ProfitAndLoss => 'profit-and-loss',
            self::BalanceSheet => 'balance-sheet',
            self::DayBook => 'day-book',
        };
    }

    public function requiresFromDate(): bool
    {
        return match ($this) {
            self::TrialBalance, self::BalanceSheet => false,
            self::ProfitAndLoss, self::DayBook => true,
        };
    }
}
