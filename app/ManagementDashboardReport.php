<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

/**
 * Warehouse-scoped Management Executive Dashboard & Pending Approval Queue Summary.
 * Strictly separates warehouse operational metrics from company-wide financial KPIs.
 */
final class ManagementDashboardReport
{
    /** @var list<string> */
    public const QUEUE_KEYS = [
        'purchase_orders',
        'sales_orders',
        'goods_receipts',
        'sales_deliveries',
        'supplier_bills',
        'supplier_payments',
        'sales_invoices',
        'customer_receipts',
        'stock_transfers',
        'stock_transfer_receipts',
        'purchase_returns',
        'sales_returns',
        'stock_adjustments',
    ];

    /**
     * Compute Fiscal-Year P&L, as-of Balance Sheet, AP/AR aging totals (>30d overdue),
     * and optional Cash/Bank closing liquidity from posted General Ledger entries.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @param  list<int>  $cashBankAccountIds
     * @return array{
     *     fy_income_bdt: string,
     *     fy_expense_bdt: string,
     *     fy_net_earnings_bdt: string,
     *     assets_bdt: string,
     *     liabilities_bdt: string,
     *     total_equity_bdt: string,
     *     balance_sheet_difference_bdt: string,
     *     total_payable_bdt: string,
     *     payable_overdue_over_30_bdt: string,
     *     total_receivable_bdt: string,
     *     receivable_overdue_over_30_bdt: string,
     *     cash_bank_closing_bdt: ?string
     * }
     */
    public static function financialSnapshot(
        string $asOfDate,
        array $accountsById,
        iterable $entries,
        array $cashBankAccountIds = [],
    ): array {
        $period = FiscalPeriod::forDate($asOfDate);
        $upToCutoff = [];
        foreach ($entries as $entry) {
            if (! $entry instanceof PostedJournalEntry) {
                throw new DomainException('All ledger entries must be PostedJournalEntry instances.');
            }
            if ($entry->postingDate <= $period->calendarDate) {
                $upToCutoff[] = $entry;
            }
        }

        $pnl = ComparativeFinancialReport::comparativeProfitAndLoss(
            $period->startDate,
            $period->calendarDate,
            $period->startDate,
            $period->calendarDate,
            $accountsById,
            $upToCutoff,
        );
        $balanceSheet = GeneralLedgerReport::balanceSheet($accountsById, $upToCutoff);
        $payableAging = GeneralLedgerReport::supplierPayableAging($period->calendarDate, $accountsById, $upToCutoff);
        $receivableAging = GeneralLedgerReport::customerReceivableAging($period->calendarDate, $accountsById, $upToCutoff);

        $payableOver30 = BigDecimal::of($payableAging['buckets']['31_60_bdt'])
            ->plus($payableAging['buckets']['61_90_bdt'])
            ->plus($payableAging['buckets']['91_plus_bdt'])
            ->toScale(2);

        $receivableOver30 = BigDecimal::of($receivableAging['buckets']['31_60_bdt'])
            ->plus($receivableAging['buckets']['61_90_bdt'])
            ->plus($receivableAging['buckets']['91_plus_bdt'])
            ->toScale(2);

        $cashBankClosing = $cashBankAccountIds === []
            ? null
            : GeneralLedgerReport::cashBankSummary($cashBankAccountIds, $accountsById, $upToCutoff)['closing_bdt'];

        return [
            'fy_income_bdt' => $pnl['total_income']['current_bdt'],
            'fy_expense_bdt' => $pnl['total_expense']['current_bdt'],
            'fy_net_earnings_bdt' => $pnl['net_earnings']['current_bdt'],
            'assets_bdt' => $balanceSheet['assets_bdt'],
            'liabilities_bdt' => $balanceSheet['liabilities_bdt'],
            'total_equity_bdt' => $balanceSheet['total_equity_bdt'],
            'balance_sheet_difference_bdt' => $balanceSheet['difference_bdt'],
            'total_payable_bdt' => $payableAging['total_outstanding_bdt'],
            'payable_overdue_over_30_bdt' => (string) $payableOver30,
            'total_receivable_bdt' => $receivableAging['total_outstanding_bdt'],
            'receivable_overdue_over_30_bdt' => (string) $receivableOver30,
            'cash_bank_closing_bdt' => $cashBankClosing,
        ];
    }

    /**
     * Compose warehouse operational metrics, submitted approval queue totals, and optional
     * authorized financial snapshot into a single dashboard payload.
     *
     * @param  array{
     *     warehouse_id: int,
     *     products: list<array{on_hand: string}>,
     *     movements: list<mixed>
     * }  $warehouseStockSummary
     * @param  array{
     *     open_in_transit_count: int,
     *     partially_received_count: int,
     *     fully_received_count: int,
     *     total_dispatches: int
     * }  $inTransitReport
     * @param  array<string, int>  $pendingApprovals
     * @param  array<string, mixed>|null  $financialSnapshot
     * @return array<string, mixed>
     */
    public static function compose(
        int $warehouseId,
        string $asOfDate,
        array $warehouseStockSummary,
        array $inTransitReport,
        array $pendingApprovals,
        ?array $financialSnapshot = null,
    ): array {
        if ($warehouseId < 1 || ($warehouseStockSummary['warehouse_id'] ?? null) !== $warehouseId) {
            throw new DomainException('Warehouse dashboard identity mismatch.');
        }

        $period = FiscalPeriod::forDate($asOfDate);

        if (count($pendingApprovals) !== count(self::QUEUE_KEYS)
            || array_diff(self::QUEUE_KEYS, array_keys($pendingApprovals)) !== []) {
            throw new DomainException('Incomplete pending approval queue counts.');
        }

        $totalPending = 0;
        $normalizedQueues = [];
        foreach (self::QUEUE_KEYS as $key) {
            $count = $pendingApprovals[$key];
            if (! is_int($count) || $count < 0) {
                throw new DomainException('Invalid pending approval queue count.');
            }
            $normalizedQueues[$key] = $count;
            $totalPending += $count;
        }

        $positiveOnHand = 0;
        $zeroOnHand = 0;
        foreach ($warehouseStockSummary['products'] as $product) {
            $qty = StockQuantity::from($product['on_hand'], 18);
            if ($qty->isZero()) {
                $zeroOnHand++;
            } else {
                $positiveOnHand++;
            }
        }

        $openInTransit = (int) $inTransitReport['open_in_transit_count'];
        $partialInTransit = (int) $inTransitReport['partially_received_count'];

        return [
            'warehouse_id' => $warehouseId,
            'as_of_date' => $period->calendarDate,
            'fiscal_year_code' => $period->fiscalYearCode,
            'fiscal_year_start' => $period->startDate,
            'fiscal_year_end' => $period->endDate,
            'fiscal_month' => $period->fiscalMonth,
            'inventory_snapshot' => [
                'tracked_products_count' => count($warehouseStockSummary['products']),
                'positive_on_hand_count' => $positiveOnHand,
                'zero_on_hand_count' => $zeroOnHand,
                'total_movements_count' => count($warehouseStockSummary['movements']),
                'open_in_transit_count' => $openInTransit,
                'partially_received_transfers_count' => $partialInTransit,
                'active_in_transit_total' => $openInTransit + $partialInTransit,
            ],
            'pending_approvals' => $normalizedQueues,
            'total_pending_approvals' => $totalPending,
            'financial_access_granted' => $financialSnapshot !== null,
            'financial_snapshot' => $financialSnapshot,
        ];
    }
}
