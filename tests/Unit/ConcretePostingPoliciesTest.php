<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CashVoucherDocument;
use App\CashVoucherKind;
use App\CommercialChargeBreakdown;
use App\DatabaseCashVoucherPostingPolicy;
use App\DatabaseCommercialChargePostingPolicy;
use App\DatabaseContraTransferPostingPolicy;
use App\DatabaseFinancialPostingPolicy;
use App\DatabaseFinancialReportExportPolicy;
use App\DatabaseFiscalPeriodControlPolicy;
use App\DatabaseOpeningBalancePostingPolicy;
use App\DatabaseStockPostingPolicy;
use App\FinancialOpeningBalanceDocument;
use App\FinancialReportExportFormat;
use App\FinancialReportExportKind;
use App\FiscalPeriodLockAction;
use App\FiscalPeriodLockRequestDocument;
use App\InAppLowStockAlertDelivery;
use App\StockMovementKind;
use App\StockPostingRequest;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConcretePostingPoliciesTest extends TestCase
{
    private const DOC_UUID = '11111111-1111-4111-8111-111111111111';

    private const LINE_UUID = '22222222-2222-4222-8222-222222222222';

    public function test_stock_posting_and_contra_policies_verify_master_and_period_rules(): void
    {
        $connection = $this->mockConnection(function (string $sql): array {
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return [];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                return [(object) ['id' => 11], (object) ['id' => 12]];
            }

            return [(object) ['exists' => true, 'id' => 1]];
        });

        $stockPolicy = new DatabaseStockPostingPolicy;
        $stockPolicy->authorize($connection, new StockPostingRequest(
            StockMovementKind::Issue,
            9,
            55,
            2,
            'delivery',
            self::DOC_UUID,
            self::LINE_UUID,
            '4.500000',
        ));
        $this->addToAssertionCount(1);

        $contraPolicy = new DatabaseContraTransferPostingPolicy;
        $contraPolicy->authorizeContraTransferPosting($connection, self::DOC_UUID, 11, 12, '500.00', 9, '2026-12-15');
        $this->addToAssertionCount(1);

        try {
            $contraPolicy->authorizeContraTransferPosting($connection, self::DOC_UUID, 11, 11, '500.00', 9, '2026-12-15');
            $this->fail('Same source and destination account accepted.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('distinct', $error->getMessage());
        }
    }

    public function test_financial_and_commercial_policies_resolve_coa_accounts_and_reject_locked_periods(): void
    {
        $locked = false;
        $connection = $this->mockConnection(function (string $sql, array $bindings) use (&$locked): array {
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $locked ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']] : [];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                $code = (string) ($bindings[0] ?? '1210');
                $map = [
                    '1130' => (object) ['id' => 1130, 'classification' => 'assets'],
                    '1210' => (object) ['id' => 1210, 'classification' => 'assets'],
                    '1410' => (object) ['id' => 1410, 'classification' => 'assets'],
                    '2100' => (object) ['id' => 2100, 'classification' => 'liabilities'],
                    '2210' => (object) ['id' => 2210, 'classification' => 'liabilities'],
                    '4100' => (object) ['id' => 4100, 'classification' => 'income'],
                    '4210' => (object) ['id' => 4210, 'classification' => 'income'],
                    '5205' => (object) ['id' => 5205, 'classification' => 'expenses'],
                ];

                return isset($map[$code]) ? [$map[$code]] : [];
            }

            return [(object) ['exists' => true, 'id' => 1]];
        });

        $finPolicy = new DatabaseFinancialPostingPolicy;
        $billMap = $finPolicy->resolveSupplierBillPosting($connection, self::DOC_UUID, 9, '2026-12-15');
        $this->assertSame(['debit_account_id' => 1210, 'payable_account_id' => 2100], $billMap);

        $invMap = $finPolicy->resolveSalesInvoicePosting($connection, self::DOC_UUID, 9, '2026-12-15');
        $this->assertSame(['receivable_account_id' => 1130, 'credit_account_id' => 4100], $invMap);

        $commPolicy = new DatabaseCommercialChargePostingPolicy;
        $breakdown = CommercialChargeBreakdown::evaluate(
            'supplier_bill',
            '1000.00',
            '50.00',
            '150.00',
            'deduct',
            '50.00',
            '100.00',
            '0.00',
            '1150.00',
            'net_settlement',
            'expense_or_income',
        );
        $accounts = $commPolicy->resolveItemizedSupplierBillAccounts($connection, self::DOC_UUID, $breakdown, 9, '2026-12-15');
        $this->assertSame(1210, $accounts['debit_account_id']);
        $this->assertSame(2100, $accounts['payable_account_id']);
        $this->assertSame(1410, $accounts['vat_tax_account_id']);
        $this->assertSame(5205, $accounts['freight_account_id']);
        $this->assertSame(2210, $accounts['ait_account_id']);
        $this->assertSame(4210, $accounts['discount_account_id']);

        $locked = true;
        $this->expectException(DomainException::class);
        $finPolicy->resolveSupplierBillPosting($connection, self::DOC_UUID, 9, '2026-12-15');
    }

    public function test_workflow_export_and_alert_policies_enforce_approvals_and_shapes(): void
    {
        $voucher = CashVoucherDocument::draft(
            creatorId: 7,
            voucherKey: self::DOC_UUID,
            kind: CashVoucherKind::DebitVoucher,
            voucherDate: '2026-12-15',
            cashBankAccountId: 1110,
            payeeOrPayer: 'Electricity Vendor',
            reference: 'DV-01',
            narration: 'Office utilities',
            lines: [['line_key' => self::LINE_UUID, 'account_id' => 5210, 'amount_bdt' => '500.00', 'line_note' => 'Monthly bill']],
        )->submit(8, 1)->approve(9, 2);
        (new DatabaseCashVoucherPostingPolicy)->authorize($voucher, 9);

        $opening = FinancialOpeningBalanceDocument::draft(
            creatorId: 7,
            openingKey: self::DOC_UUID,
            effectiveDate: '2026-07-01',
            reference: 'OB-01',
            cutoverNote: 'Cutover',
            lines: [
                ['line_key' => self::LINE_UUID, 'account_id' => 1110, 'side' => 'debit', 'amount_bdt' => '5000.00', 'note' => 'Cash'],
                ['line_key' => '33333333-3333-4333-8333-333333333333', 'account_id' => 3100, 'side' => 'credit', 'amount_bdt' => '5000.00', 'note' => 'Equity'],
            ],
        )->submit(8, 1)->approve(9, 2);
        (new DatabaseOpeningBalancePostingPolicy)->authorize($opening, 9);

        $lockDoc = FiscalPeriodLockRequestDocument::draft(
            creatorId: 7,
            requestKey: self::DOC_UUID,
            action: FiscalPeriodLockAction::Lock,
            startDate: '2026-07-01',
            endDate: '2026-07-31',
            targetLockId: null,
            reason: 'Monthly close',
        )->submit(8, 1)->approve(9, 2);
        (new DatabaseFiscalPeriodControlPolicy)->authorize($lockDoc, 9);

        $exportPolicy = new DatabaseFinancialReportExportPolicy;
        $exportPolicy->authorize(FinancialReportExportKind::TrialBalance, FinancialReportExportFormat::Csv, null, '2026-12-15', 9);
        $exportPolicy->authorize(FinancialReportExportKind::ProfitAndLoss, FinancialReportExportFormat::PrintHtml, '2026-07-01', '2026-12-15', 9);

        $alertResult = (new InAppLowStockAlertDelivery)->dispatch(1, 9, ['triggered_alerts' => 3]);
        $this->assertSame(['channel' => 'in_app_audit', 'delivered_count' => 3], $alertResult);

        $this->expectException(DomainException::class);
        $exportPolicy->authorize(FinancialReportExportKind::TrialBalance, FinancialReportExportFormat::Csv, '2026-07-01', '2026-12-15', 9);
    }

    /**
     * @param  \Closure(string, array<int, mixed>): array<int, object>  $selectCallback
     */
    private function mockConnection(\Closure $selectCallback): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );
        $connection->method('select')->willReturnCallback(static function (string $sql, array $bindings, bool $readPdo = false) use ($selectCallback): array {
            if ($readPdo) {
                throw new RuntimeException('Unexpected read replica query');
            }

            return $selectCallback($sql, $bindings);
        });

        return $connection;
    }
}
