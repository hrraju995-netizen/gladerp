<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

/**
 * Exact-decimal Day Book, Cash & Bank Book (with opening/closing and internal transfer
 * reconciliation), and Comparative Profit & Loss and Balance Sheet reports derived from
 * posted General Ledger entries.
 */
final class ComparativeFinancialReport
{
    /**
     * Chronological General Ledger Day Book for an explicit date window.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     entry_count: int,
     *     reversal_count: int,
     *     total_debit_bdt: string,
     *     total_credit_bdt: string,
     *     difference_bdt: string,
     *     entries: list<array{
     *         entry_id: int,
     *         entry_key: string,
     *         posting_date: string,
     *         kind: string,
     *         reverses_entry_id: ?int,
     *         reversal_reason: ?string,
     *         source_type: string,
     *         source_id: string,
     *         debit_total_bdt: string,
     *         credit_total_bdt: string,
     *         lines: list<array{
     *             line_number: int,
     *             account_id: int,
     *             account_code: string,
     *             account_name: string,
     *             classification: string,
     *             side: string,
     *             debit_bdt: string,
     *             credit_bdt: string
     *         }>
     *     }>
     * }
     */
    public static function dayBook(
        string $fromDate,
        string $toDate,
        array $accountsById,
        iterable $entries,
    ): array {
        [$from, $to] = self::validateDateRange($fromDate, $toDate);
        $ordered = self::sortedEntriesByDate($entries);

        $totalDebit = BigDecimal::zero()->toScale(2);
        $totalCredit = BigDecimal::zero()->toScale(2);
        $reversalCount = 0;
        $dayEntries = [];

        foreach ($ordered as $entry) {
            if ($entry->postingDate < $from || $entry->postingDate > $to) {
                continue;
            }

            if ($entry->kind === 'reversal') {
                $reversalCount++;
            }

            $entryDebit = BigDecimal::zero()->toScale(2);
            $entryCredit = BigDecimal::zero()->toScale(2);
            $lines = [];

            foreach ($entry->lines as $line) {
                $meta = self::requireAccount($accountsById, $line['account_id']);
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                if ($line['side'] === 'debit') {
                    $entryDebit = $entryDebit->plus($amount)->toScale(2);
                } else {
                    $entryCredit = $entryCredit->plus($amount)->toScale(2);
                }
                $lines[] = [
                    'line_number' => $line['line_number'],
                    'account_id' => $line['account_id'],
                    'account_code' => $meta['code'],
                    'account_name' => $meta['name'],
                    'classification' => $meta['classification']->value,
                    'side' => $line['side'],
                    'debit_bdt' => $line['side'] === 'debit' ? $line['amount_bdt'] : '0.00',
                    'credit_bdt' => $line['side'] === 'credit' ? $line['amount_bdt'] : '0.00',
                ];
            }

            if (! $entryDebit->isEqualTo($entryCredit)) {
                throw new DomainException('Day Book entry is unbalanced.');
            }

            $totalDebit = $totalDebit->plus($entryDebit)->toScale(2);
            $totalCredit = $totalCredit->plus($entryCredit)->toScale(2);

            $dayEntries[] = [
                'entry_id' => $entry->entryId,
                'entry_key' => $entry->entryKey,
                'posting_date' => $entry->postingDate,
                'kind' => $entry->kind,
                'reverses_entry_id' => $entry->reversesEntryId,
                'reversal_reason' => $entry->reversalReason,
                'source_type' => $entry->sourceType,
                'source_id' => $entry->sourceId,
                'debit_total_bdt' => (string) $entryDebit,
                'credit_total_bdt' => (string) $entryCredit,
                'lines' => $lines,
            ];
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'entry_count' => count($dayEntries),
            'reversal_count' => $reversalCount,
            'total_debit_bdt' => (string) $totalDebit,
            'total_credit_bdt' => (string) $totalCredit,
            'difference_bdt' => (string) $totalDebit->minus($totalCredit)->toScale(2),
            'entries' => $dayEntries,
        ];
    }

    /**
     * Cash & Bank Book with opening balance prior to from_date, external inflows/outflows,
     * internal cash/bank transfer detection (zero net impact on combined liquidity),
     * per-account closing balances, and GeneralLedgerReport::cashBankSummary reconciliation.
     *
     * @param  list<int>  $cashBankAccountIds
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     opening_bdt: string,
     *     external_inflow_bdt: string,
     *     external_outflow_bdt: string,
     *     internal_transfer_count: int,
     *     closing_bdt: string,
     *     accounts: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         opening_bdt: string,
     *         receipts_bdt: string,
     *         payments_bdt: string,
     *         closing_bdt: string
     *     }>,
     *     movements: list<array{
     *         entry_id: int,
     *         entry_key: string,
     *         posting_date: string,
     *         kind: string,
     *         reverses_entry_id: ?int,
     *         source_type: string,
     *         source_id: string,
     *         is_internal_transfer: bool,
     *         account_movements: list<array{
     *             account_id: int,
     *             account_code: string,
     *             account_name: string,
     *             debit_bdt: string,
     *             credit_bdt: string
     *         }>,
     *         net_combined_change_bdt: string,
     *         running_combined_bdt: string
     *     }>
     * }
     */
    public static function cashBook(
        string $fromDate,
        string $toDate,
        array $cashBankAccountIds,
        array $accountsById,
        iterable $entries,
    ): array {
        [$from, $to] = self::validateDateRange($fromDate, $toDate);
        $accountSet = self::validateCashBankAccounts($cashBankAccountIds, $accountsById);
        $ordered = self::sortedEntriesByDate($entries);
        $zero = BigDecimal::zero()->toScale(2);

        /** @var array<int, array{opening: BigDecimal, receipts: BigDecimal, payments: BigDecimal}> $perAccount */
        $perAccount = [];
        foreach (array_keys($accountSet) as $accountId) {
            $perAccount[$accountId] = [
                'opening' => $zero,
                'receipts' => $zero,
                'payments' => $zero,
            ];
        }

        $entriesUpToToDate = [];
        $openingCombined = $zero;
        $runningCombined = $zero;
        $externalInflow = $zero;
        $externalOutflow = $zero;
        $internalTransferCount = 0;
        $movements = [];

        foreach ($ordered as $entry) {
            if ($entry->postingDate > $to) {
                continue;
            }
            $entriesUpToToDate[] = $entry;

            $touchesCashBank = false;
            $allLinesInCashBank = true;
            $netCombined = $zero;
            $accountMovements = [];

            foreach ($entry->lines as $line) {
                $accountId = $line['account_id'];
                $meta = self::requireAccount($accountsById, $accountId);
                if (! isset($accountSet[$accountId])) {
                    $allLinesInCashBank = false;

                    continue;
                }

                $touchesCashBank = true;
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                $delta = $line['side'] === 'debit' ? $amount : $amount->negated();
                $netCombined = $netCombined->plus($delta)->toScale(2);

                if ($entry->postingDate < $from) {
                    $perAccount[$accountId]['opening'] = $perAccount[$accountId]['opening']->plus($delta)->toScale(2);
                } else {
                    if ($line['side'] === 'debit') {
                        $perAccount[$accountId]['receipts'] = $perAccount[$accountId]['receipts']->plus($amount)->toScale(2);
                    } else {
                        $perAccount[$accountId]['payments'] = $perAccount[$accountId]['payments']->plus($amount)->toScale(2);
                    }
                    $accountMovements[] = [
                        'account_id' => $accountId,
                        'account_code' => $meta['code'],
                        'account_name' => $meta['name'],
                        'debit_bdt' => $line['side'] === 'debit' ? $line['amount_bdt'] : '0.00',
                        'credit_bdt' => $line['side'] === 'credit' ? $line['amount_bdt'] : '0.00',
                    ];
                }
            }

            if (! $touchesCashBank) {
                continue;
            }

            if ($entry->postingDate < $from) {
                $openingCombined = $openingCombined->plus($netCombined)->toScale(2);
                $runningCombined = $openingCombined;

                continue;
            }

            $isInternalTransfer = $allLinesInCashBank && $netCombined->isZero();
            if ($isInternalTransfer) {
                $internalTransferCount++;
            } elseif ($netCombined->isPositive()) {
                $externalInflow = $externalInflow->plus($netCombined)->toScale(2);
            } elseif ($netCombined->isNegative()) {
                $externalOutflow = $externalOutflow->plus($netCombined->abs())->toScale(2);
            }

            $runningCombined = $runningCombined->plus($netCombined)->toScale(2);
            $movements[] = [
                'entry_id' => $entry->entryId,
                'entry_key' => $entry->entryKey,
                'posting_date' => $entry->postingDate,
                'kind' => $entry->kind,
                'reverses_entry_id' => $entry->reversesEntryId,
                'source_type' => $entry->sourceType,
                'source_id' => $entry->sourceId,
                'is_internal_transfer' => $isInternalTransfer,
                'account_movements' => $accountMovements,
                'net_combined_change_bdt' => (string) $netCombined,
                'running_combined_bdt' => (string) $runningCombined,
            ];
        }

        $reconciledSummary = GeneralLedgerReport::cashBankSummary(
            $cashBankAccountIds,
            $accountsById,
            $entriesUpToToDate,
        );
        if ((string) $runningCombined !== $reconciledSummary['closing_bdt']) {
            throw new DomainException('Cash Book closing balance failed to reconcile with cash/bank summary.');
        }

        $accounts = [];
        foreach ($perAccount as $accountId => $totals) {
            $meta = $accountsById[$accountId];
            $closing = $totals['opening']->plus($totals['receipts'])->minus($totals['payments'])->toScale(2);
            $accounts[] = [
                'account_id' => $accountId,
                'code' => $meta['code'],
                'name' => $meta['name'],
                'opening_bdt' => (string) $totals['opening'],
                'receipts_bdt' => (string) $totals['receipts'],
                'payments_bdt' => (string) $totals['payments'],
                'closing_bdt' => (string) $closing,
            ];
        }

        usort(
            $accounts,
            static fn (array $left, array $right): int => [$left['account_id'], $left['code']]
                <=> [$right['account_id'], $right['code']],
        );

        return [
            'from_date' => $from,
            'to_date' => $to,
            'opening_bdt' => (string) $openingCombined,
            'external_inflow_bdt' => (string) $externalInflow,
            'external_outflow_bdt' => (string) $externalOutflow,
            'internal_transfer_count' => $internalTransferCount,
            'closing_bdt' => (string) $runningCombined,
            'accounts' => $accounts,
            'movements' => $movements,
        ];
    }

    /**
     * Period-over-period Comparative Profit & Loss Statement with exact BDT and
     * Half-Up percentage variances.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     current_period: array{from_date: string, to_date: string},
     *     prior_period: array{from_date: string, to_date: string},
     *     rows: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         classification: string,
     *         current_bdt: string,
     *         prior_bdt: string,
     *         variance_bdt: string,
     *         variance_percent: ?string
     *     }>,
     *     total_income: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     total_expense: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     net_earnings: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string}
     * }
     */
    public static function comparativeProfitAndLoss(
        string $currentFrom,
        string $currentTo,
        string $priorFrom,
        string $priorTo,
        array $accountsById,
        iterable $entries,
    ): array {
        [$currFrom, $currTo] = self::validateDateRange($currentFrom, $currentTo);
        [$prevFrom, $prevTo] = self::validateDateRange($priorFrom, $priorTo);
        $ordered = self::sortedEntriesByDate($entries);

        $currentSummary = self::periodProfitAndLoss($currFrom, $currTo, $accountsById, $ordered);
        $priorSummary = self::periodProfitAndLoss($prevFrom, $prevTo, $accountsById, $ordered);

        /** @var array<int, array{code: string, name: string, classification: string, current: string, prior: string}> $merged */
        $merged = [];
        foreach ($currentSummary['rows'] as $row) {
            $amount = $row['classification'] === LedgerAccountClass::Income->value
                ? $row['income_bdt']
                : $row['expense_bdt'];
            $merged[$row['account_id']] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'classification' => $row['classification'],
                'current' => $amount,
                'prior' => '0.00',
            ];
        }
        foreach ($priorSummary['rows'] as $row) {
            $amount = $row['classification'] === LedgerAccountClass::Income->value
                ? $row['income_bdt']
                : $row['expense_bdt'];
            if (! isset($merged[$row['account_id']])) {
                $merged[$row['account_id']] = [
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'classification' => $row['classification'],
                    'current' => '0.00',
                    'prior' => $amount,
                ];
            } else {
                $merged[$row['account_id']]['prior'] = $amount;
            }
        }

        $rows = [];
        foreach ($merged as $accountId => $item) {
            $variance = self::compareAmounts($item['current'], $item['prior']);
            $rows[] = [
                'account_id' => $accountId,
                'code' => $item['code'],
                'name' => $item['name'],
                'classification' => $item['classification'],
                ...$variance,
            ];
        }

        usort(
            $rows,
            static fn (array $left, array $right): int => [
                $left['classification'] === LedgerAccountClass::Income->value ? 0 : 1,
                $left['code'],
                $left['account_id'],
            ] <=> [
                $right['classification'] === LedgerAccountClass::Income->value ? 0 : 1,
                $right['code'],
                $right['account_id'],
            ],
        );

        return [
            'current_period' => ['from_date' => $currFrom, 'to_date' => $currTo],
            'prior_period' => ['from_date' => $prevFrom, 'to_date' => $prevTo],
            'rows' => $rows,
            'total_income' => self::compareAmounts(
                $currentSummary['total_income_bdt'],
                $priorSummary['total_income_bdt'],
            ),
            'total_expense' => self::compareAmounts(
                $currentSummary['total_expense_bdt'],
                $priorSummary['total_expense_bdt'],
            ),
            'net_earnings' => self::compareAmounts(
                $currentSummary['net_earnings_bdt'],
                $priorSummary['net_earnings_bdt'],
            ),
        ];
    }

    /**
     * As-of Comparative Balance Sheet comparing cumulative position at current_as_of
     * against prior_as_of using GeneralLedgerReport::balanceSheet().
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     current_as_of: string,
     *     prior_as_of: string,
     *     current_difference_bdt: string,
     *     prior_difference_bdt: string,
     *     assets: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     liabilities: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     equity_accounts: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     current_earnings: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     total_equity: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string},
     *     financing_total: array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string}
     * }
     */
    public static function comparativeBalanceSheet(
        string $currentAsOf,
        string $priorAsOf,
        array $accountsById,
        iterable $entries,
    ): array {
        $currentDate = SupplierPaymentDocument::validateCalendarDate($currentAsOf);
        $priorDate = SupplierPaymentDocument::validateCalendarDate($priorAsOf);
        $ordered = self::sortedEntriesByDate($entries);

        $currentEntries = array_values(array_filter(
            $ordered,
            static fn (PostedJournalEntry $entry): bool => $entry->postingDate <= $currentDate,
        ));
        $priorEntries = array_values(array_filter(
            $ordered,
            static fn (PostedJournalEntry $entry): bool => $entry->postingDate <= $priorDate,
        ));

        $current = GeneralLedgerReport::balanceSheet($accountsById, $currentEntries);
        $prior = GeneralLedgerReport::balanceSheet($accountsById, $priorEntries);

        return [
            'current_as_of' => $currentDate,
            'prior_as_of' => $priorDate,
            'current_difference_bdt' => $current['difference_bdt'],
            'prior_difference_bdt' => $prior['difference_bdt'],
            'assets' => self::compareAmounts($current['assets_bdt'], $prior['assets_bdt']),
            'liabilities' => self::compareAmounts($current['liabilities_bdt'], $prior['liabilities_bdt']),
            'equity_accounts' => self::compareAmounts($current['equity_accounts_bdt'], $prior['equity_accounts_bdt']),
            'current_earnings' => self::compareAmounts($current['current_earnings_bdt'], $prior['current_earnings_bdt']),
            'total_equity' => self::compareAmounts($current['total_equity_bdt'], $prior['total_equity_bdt']),
            'financing_total' => self::compareAmounts($current['financing_total_bdt'], $prior['financing_total_bdt']),
        ];
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  list<PostedJournalEntry>  $ordered
     * @return array{
     *     rows: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         classification: string,
     *         income_bdt: string,
     *         expense_bdt: string
     *     }>,
     *     total_income_bdt: string,
     *     total_expense_bdt: string,
     *     net_earnings_bdt: string
     * }
     */
    private static function periodProfitAndLoss(
        string $fromDate,
        string $toDate,
        array $accountsById,
        array $ordered,
    ): array {
        $periodEntries = [];
        $periodIds = [];
        $hasCrossPeriodReversal = false;

        foreach ($ordered as $entry) {
            if ($entry->postingDate >= $fromDate && $entry->postingDate <= $toDate) {
                $periodEntries[] = $entry;
                $periodIds[$entry->entryId] = true;
            }
        }
        foreach ($periodEntries as $entry) {
            if ($entry->kind === 'reversal' && ! isset($periodIds[$entry->reversesEntryId])) {
                $hasCrossPeriodReversal = true;
                break;
            }
        }

        if (! $hasCrossPeriodReversal) {
            return GeneralLedgerReport::profitAndLoss($accountsById, $periodEntries);
        }

        $zero = BigDecimal::zero()->toScale(2);
        /** @var array<int, array{debit: BigDecimal, credit: BigDecimal}> $totalsByAccount */
        $totalsByAccount = [];

        foreach ($periodEntries as $entry) {
            foreach ($entry->lines as $line) {
                $accountId = $line['account_id'];
                self::requireAccount($accountsById, $accountId);
                if (! isset($totalsByAccount[$accountId])) {
                    $totalsByAccount[$accountId] = ['debit' => $zero, 'credit' => $zero];
                }
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                if ($line['side'] === 'debit') {
                    $totalsByAccount[$accountId]['debit'] = $totalsByAccount[$accountId]['debit']->plus($amount)->toScale(2);
                } else {
                    $totalsByAccount[$accountId]['credit'] = $totalsByAccount[$accountId]['credit']->plus($amount)->toScale(2);
                }
            }
        }

        $totalIncome = $zero;
        $totalExpense = $zero;
        $rows = [];

        foreach ($totalsByAccount as $accountId => $totals) {
            $meta = self::requireAccount($accountsById, $accountId);
            if ($meta['classification'] === LedgerAccountClass::Income) {
                $netIncome = $totals['credit']->minus($totals['debit'])->toScale(2);
                $totalIncome = $totalIncome->plus($netIncome)->toScale(2);
                $rows[] = [
                    'account_id' => $accountId,
                    'code' => $meta['code'],
                    'name' => $meta['name'],
                    'classification' => $meta['classification']->value,
                    'income_bdt' => (string) $netIncome,
                    'expense_bdt' => '0.00',
                ];
            } elseif ($meta['classification'] === LedgerAccountClass::Expenses) {
                $netExpense = $totals['debit']->minus($totals['credit'])->toScale(2);
                $totalExpense = $totalExpense->plus($netExpense)->toScale(2);
                $rows[] = [
                    'account_id' => $accountId,
                    'code' => $meta['code'],
                    'name' => $meta['name'],
                    'classification' => $meta['classification']->value,
                    'income_bdt' => '0.00',
                    'expense_bdt' => (string) $netExpense,
                ];
            }
        }

        usort(
            $rows,
            static fn (array $left, array $right): int => [$left['account_id'], $left['code']]
                <=> [$right['account_id'], $right['code']],
        );

        return [
            'rows' => $rows,
            'total_income_bdt' => (string) $totalIncome,
            'total_expense_bdt' => (string) $totalExpense,
            'net_earnings_bdt' => (string) $totalIncome->minus($totalExpense)->toScale(2),
        ];
    }

    /**
     * @return array{current_bdt: string, prior_bdt: string, variance_bdt: string, variance_percent: ?string}
     */
    private static function compareAmounts(string $currentBdt, string $priorBdt): array
    {
        $current = BigDecimal::of($currentBdt)->toScale(2);
        $prior = BigDecimal::of($priorBdt)->toScale(2);
        $variance = $current->minus($prior)->toScale(2);
        $percent = $prior->isZero()
            ? null
            : (string) $variance->multipliedBy('100')->dividedBy($prior->abs(), 2, RoundingMode::HalfUp);

        return [
            'current_bdt' => (string) $current,
            'prior_bdt' => (string) $prior,
            'variance_bdt' => (string) $variance,
            'variance_percent' => $percent,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function validateDateRange(string $fromDate, string $toDate): array
    {
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Report start date cannot follow end date.');
        }

        return [$from, $to];
    }

    /**
     * @param  list<int>  $cashBankAccountIds
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @return array<int, true>
     */
    private static function validateCashBankAccounts(array $cashBankAccountIds, array $accountsById): array
    {
        if (! array_is_list($cashBankAccountIds) || $cashBankAccountIds === []) {
            throw new DomainException('At least one cash or bank asset ledger account is required.');
        }

        $accountSet = [];
        foreach ($cashBankAccountIds as $id) {
            if (! is_int($id) || $id < 1 || isset($accountSet[$id])) {
                throw new DomainException('Duplicate or invalid cash/bank ledger account identity.');
            }
            $meta = self::requireAccount($accountsById, $id);
            if ($meta['classification'] !== LedgerAccountClass::Assets) {
                throw new DomainException('Cash and bank accounts must belong to the assets classification.');
            }
            $accountSet[$id] = true;
        }

        return $accountSet;
    }

    /**
     * @param  iterable<PostedJournalEntry>  $entries
     * @return list<PostedJournalEntry>
     */
    private static function sortedEntriesByDate(iterable $entries): array
    {
        $list = [];
        $seenIds = [];

        foreach ($entries as $entry) {
            if (! $entry instanceof PostedJournalEntry) {
                throw new DomainException('All ledger entries must be PostedJournalEntry instances.');
            }
            if (isset($seenIds[$entry->entryId])) {
                throw new DomainException('Duplicate journal entry ID in ledger set.');
            }
            $seenIds[$entry->entryId] = $entry;
            $list[] = $entry;
        }

        usort(
            $list,
            static fn (PostedJournalEntry $left, PostedJournalEntry $right): int => [$left->postingDate, $left->entryId]
                <=> [$right->postingDate, $right->entryId],
        );

        foreach ($list as $entry) {
            if ($entry->kind === 'reversal') {
                $originalId = $entry->reversesEntryId;
                if ($originalId !== null && isset($seenIds[$originalId])) {
                    $original = $seenIds[$originalId];
                    if ($original->kind !== 'posting'
                        || $original->sourceType !== $entry->sourceType
                        || $original->sourceId !== $entry->sourceId
                        || $original->balancedTotalBdt !== $entry->balancedTotalBdt) {
                        throw new DomainException('Reversal entry metadata does not match original posting.');
                    }
                }
            }
        }

        return $list;
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @return array{code: string, name: string, classification: LedgerAccountClass}
     */
    private static function requireAccount(array $accountsById, int $accountId): array
    {
        $meta = $accountsById[$accountId] ?? null;
        if (! is_array($meta) || ! is_string($meta['code'] ?? null) || ! is_string($meta['name'] ?? null)) {
            throw new DomainException('Unknown ledger account in report.');
        }
        $class = $meta['classification'] ?? null;
        if (is_string($class)) {
            $class = LedgerAccountClass::tryFrom($class);
        }
        if (! $class instanceof LedgerAccountClass) {
            throw new DomainException('Invalid ledger account classification.');
        }

        return ['code' => $meta['code'], 'name' => $meta['name'], 'classification' => $class];
    }
}
