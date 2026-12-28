<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Pure financial report export serializer producing tabular headers, rows,
 * summary totals, formula-injection-safe CSV, and deterministic SHA-256 digests.
 */
final class FinancialReportExportFormatter
{
    /**
     * @param  array<string, mixed>  $report
     * @return array{
     *     kind: string,
     *     kind_label: string,
     *     format: string,
     *     from_date: ?string,
     *     to_date: string,
     *     filename: string,
     *     headers: list<string>,
     *     rows: list<list<string>>,
     *     summary: array<string, string>,
     *     row_count: int,
     *     csv: string,
     *     payload_sha256: string,
     * }
     */
    public static function format(
        FinancialReportExportKind $kind,
        FinancialReportExportFormat $format,
        ?string $fromDate,
        string $toDate,
        array $report,
    ): array {
        $normalizedTo = SupplierPaymentDocument::validateCalendarDate($toDate);
        $normalizedFrom = null;

        if ($kind->requiresFromDate()) {
            if ($fromDate === null) {
                throw new DomainException($kind->label().' export requires from_date.');
            }
            $normalizedFrom = SupplierPaymentDocument::validateCalendarDate($fromDate);
            if ($normalizedFrom > $normalizedTo) {
                throw new DomainException($kind->label().' export from_date cannot follow to_date.');
            }
        } elseif ($fromDate !== null) {
            throw new DomainException($kind->label().' export uses as-of to_date only and cannot specify from_date.');
        }

        [$headers, $rows, $summary] = match ($kind) {
            FinancialReportExportKind::TrialBalance => self::formatTrialBalance($report),
            FinancialReportExportKind::ProfitAndLoss => self::formatProfitAndLoss($report),
            FinancialReportExportKind::BalanceSheet => self::formatBalanceSheet($report),
            FinancialReportExportKind::DayBook => self::formatDayBook($report),
        };

        $csv = TradeRegisterReport::toSafeCsv($headers, $rows);
        $periodSlug = $normalizedFrom !== null
            ? $normalizedFrom.'-to-'.$normalizedTo
            : 'as-of-'.$normalizedTo;

        return [
            'kind' => $kind->value,
            'kind_label' => $kind->label(),
            'format' => $format->value,
            'from_date' => $normalizedFrom,
            'to_date' => $normalizedTo,
            'filename' => sprintf('%s-%s.%s', $kind->filenamePrefix(), $periodSlug, $format->extension()),
            'headers' => $headers,
            'rows' => $rows,
            'summary' => $summary,
            'row_count' => count($rows),
            'csv' => $csv,
            'payload_sha256' => hash('sha256', $csv),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{0: list<string>, 1: list<list<string>>, 2: array<string, string>}
     */
    private static function formatTrialBalance(array $report): array
    {
        $headers = [
            'Account Code',
            'Account Name',
            'Classification',
            'Debit Movement (BDT)',
            'Credit Movement (BDT)',
            'Closing Debit (BDT)',
            'Closing Credit (BDT)',
        ];

        $rows = [];
        foreach (($report['rows'] ?? []) as $row) {
            $rows[] = [
                (string) $row['code'],
                (string) $row['name'],
                (string) $row['classification'],
                (string) $row['debit_movement_bdt'],
                (string) $row['credit_movement_bdt'],
                (string) $row['debit_balance_bdt'],
                (string) $row['credit_balance_bdt'],
            ];
        }

        $summary = [
            'movement_debit_bdt' => (string) ($report['movement_debit_bdt'] ?? '0.00'),
            'movement_credit_bdt' => (string) ($report['movement_credit_bdt'] ?? '0.00'),
            'closing_debit_bdt' => (string) ($report['closing_debit_bdt'] ?? '0.00'),
            'closing_credit_bdt' => (string) ($report['closing_credit_bdt'] ?? '0.00'),
        ];

        return [$headers, $rows, $summary];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{0: list<string>, 1: list<list<string>>, 2: array<string, string>}
     */
    private static function formatProfitAndLoss(array $report): array
    {
        $headers = [
            'Account Code',
            'Account Name',
            'Classification',
            'Income (BDT)',
            'Expense (BDT)',
        ];

        $rows = [];
        foreach (($report['rows'] ?? []) as $row) {
            $rows[] = [
                (string) $row['code'],
                (string) $row['name'],
                (string) $row['classification'],
                (string) $row['income_bdt'],
                (string) $row['expense_bdt'],
            ];
        }

        $summary = [
            'total_income_bdt' => (string) ($report['total_income_bdt'] ?? '0.00'),
            'total_expense_bdt' => (string) ($report['total_expense_bdt'] ?? '0.00'),
            'net_earnings_bdt' => (string) ($report['net_earnings_bdt'] ?? '0.00'),
        ];

        return [$headers, $rows, $summary];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{0: list<string>, 1: list<list<string>>, 2: array<string, string>}
     */
    private static function formatBalanceSheet(array $report): array
    {
        $headers = ['Section', 'Amount (BDT)'];

        $assets = (string) ($report['assets_bdt'] ?? '0.00');
        $liabilities = (string) ($report['liabilities_bdt'] ?? '0.00');
        $equityAccounts = (string) ($report['equity_accounts_bdt'] ?? '0.00');
        $currentEarnings = (string) ($report['current_earnings_bdt'] ?? '0.00');
        $totalEquity = (string) ($report['total_equity_bdt'] ?? '0.00');
        $financingTotal = (string) ($report['financing_total_bdt'] ?? '0.00');
        $difference = (string) ($report['difference_bdt'] ?? '0.00');

        $rows = [
            ['Assets', $assets],
            ['Liabilities', $liabilities],
            ['Equity Accounts', $equityAccounts],
            ['Current Period Earnings', $currentEarnings],
            ['Total Equity', $totalEquity],
            ['Liabilities + Total Equity', $financingTotal],
            ['Balance Difference', $difference],
        ];

        $summary = [
            'assets_bdt' => $assets,
            'liabilities_bdt' => $liabilities,
            'equity_accounts_bdt' => $equityAccounts,
            'current_earnings_bdt' => $currentEarnings,
            'total_equity_bdt' => $totalEquity,
            'financing_total_bdt' => $financingTotal,
            'difference_bdt' => $difference,
        ];

        return [$headers, $rows, $summary];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{0: list<string>, 1: list<list<string>>, 2: array<string, string>}
     */
    private static function formatDayBook(array $report): array
    {
        $headers = [
            'Posting Date',
            'Entry ID',
            'Kind',
            'Source Type',
            'Source ID',
            'Line #',
            'Account Code',
            'Account Name',
            'Debit (BDT)',
            'Credit (BDT)',
        ];

        $rows = [];
        foreach (($report['entries'] ?? []) as $entry) {
            foreach (($entry['lines'] ?? []) as $line) {
                $rows[] = [
                    (string) $entry['posting_date'],
                    (string) $entry['entry_id'],
                    (string) $entry['kind'],
                    (string) $entry['source_type'],
                    (string) $entry['source_id'],
                    (string) $line['line_number'],
                    (string) $line['account_code'],
                    (string) $line['account_name'],
                    (string) $line['debit_bdt'],
                    (string) $line['credit_bdt'],
                ];
            }
        }

        $summary = [
            'entry_count' => (string) ($report['entry_count'] ?? 0),
            'reversal_count' => (string) ($report['reversal_count'] ?? 0),
            'total_debit_bdt' => (string) ($report['total_debit_bdt'] ?? '0.00'),
            'total_credit_bdt' => (string) ($report['total_credit_bdt'] ?? '0.00'),
        ];

        return [$headers, $rows, $summary];
    }
}
