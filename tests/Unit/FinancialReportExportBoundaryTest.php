<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FinancialReportExportAuthorization;
use App\FinancialReportExportFormat;
use App\FinancialReportExportFormatter;
use App\FinancialReportExportKind;
use App\FinancialReportExportService;
use App\GeneralLedgerReport;
use App\Http\FinancialReportExportController;
use App\LedgerAccountClass;
use App\Models\User;
use App\PostedJournalEntry;
use App\VerifiedMfaSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Mocked PostgreSQL connection only: no PDO, live SQL, environment access or migrations. */
class FinancialReportExportBoundaryTest extends TestCase
{
    private const EXPORT_KEY = '11111111-1111-4111-8111-111111111111';

    private const ENTRY_KEY_1 = '22222222-2222-4222-8222-222222222221';

    private const ENTRY_KEY_2 = '22222222-2222-4222-8222-222222222222';

    public function test_export_remains_disabled_without_q33_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('accounting.reports.export')->willReturn(Response::allow());
        $service = new FinancialReportExportService($unwiredConnection, $gate);

        try {
            $service->exportReport(
                $request,
                self::EXPORT_KEY,
                FinancialReportExportKind::ProfitAndLoss,
                FinancialReportExportFormat::Csv,
                '2026-12-01',
                '2026-12-31',
            );
            $this->fail('Financial report export succeeded without FinancialReportExportAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_fresh_export_replay_conflict_and_audit_log(): void
    {
        [$freshService, $freshReq, $freshTrace] = $this->exportFixture('export_fresh');
        $fresh = $freshService->exportReport(
            $freshReq,
            self::EXPORT_KEY,
            FinancialReportExportKind::ProfitAndLoss,
            FinancialReportExportFormat::Csv,
            '2026-12-01',
            '2026-12-31',
        );

        $this->assertFalse($fresh['replayed']);
        $this->assertSame('profit-and-loss-2026-12-01-to-2026-12-31.csv', $fresh['filename']);
        $this->assertSame('749.50', $fresh['summary']['net_earnings_bdt']);
        $this->assertStringContainsString("'=SUM(A1:A2) Misc Income", $fresh['csv']);
        $this->assertSame(['accounting.reports.export', 'accounting.reports.export'], $freshTrace->abilities);
        $this->assertCount(1, $freshTrace->writes);
        $this->assertStringContainsString('insert into "financial_report_export_events"', $freshTrace->writes[0]);

        [$replayService, $replayReq] = $this->exportFixture('export_replay');
        $replay = $replayService->exportReport(
            $replayReq,
            self::EXPORT_KEY,
            FinancialReportExportKind::ProfitAndLoss,
            FinancialReportExportFormat::Csv,
            '2026-12-01',
            '2026-12-31',
        );
        $this->assertTrue($replay['replayed']);
        $this->assertSame($fresh['payload_sha256'], $replay['payload_sha256']);

        [$conflictService, $conflictReq] = $this->exportFixture('export_conflict');
        $conflicted = false;
        try {
            $conflictService->exportReport(
                $conflictReq,
                self::EXPORT_KEY,
                FinancialReportExportKind::ProfitAndLoss,
                FinancialReportExportFormat::Csv,
                '2026-12-01',
                '2026-12-31',
            );
        } catch (DomainException $error) {
            $conflicted = str_contains($error->getMessage(), 'conflicts');
        }
        $this->assertTrue($conflicted);

        [$auditService, $auditReq, $auditTrace] = $this->exportFixture('audit_log');
        $log = $auditService->auditLog($auditReq, '2026-12-01', '2026-12-31');
        $this->assertSame(['accounting.reports.export-audit.view', 'accounting.reports.export-audit.view'], $auditTrace->abilities);
        $this->assertSame(1, $log['total_exports']);
        $this->assertSame(self::EXPORT_KEY, $log['events'][0]['export_key']);
        $this->assertSame('profit_and_loss', $log['events'][0]['report_kind']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_export_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('accounting.reports.export')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(FinancialReportExportService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new FinancialReportExportController)->export(new Request([], ['format' => 'invalid']), 'invalid-kind');
    }

    /**
     * @return array{FinancialReportExportService, Request, \stdClass}
     */
    private function exportFixture(string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];

        $accounts = [
            101 => ['code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => LedgerAccountClass::Assets],
            401 => ['code' => 'SYN-REV', 'name' => '=SUM(A1:A2) Misc Income', 'classification' => LedgerAccountClass::Income],
            501 => ['code' => 'SYN-EXP', 'name' => 'Office Expense', 'classification' => LedgerAccountClass::Expenses],
        ];
        $entries = [
            PostedJournalEntry::posting(
                10,
                self::ENTRY_KEY_1,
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
                self::ENTRY_KEY_2,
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
        $formatted = FinancialReportExportFormatter::format(
            FinancialReportExportKind::ProfitAndLoss,
            FinancialReportExportFormat::Csv,
            '2026-12-01',
            '2026-12-31',
            GeneralLedgerReport::profitAndLoss($accounts, $entries),
        );

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (
            $mode, $trace, $formatted
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                return [
                    (object) [
                        'id' => 10,
                        'entry_key' => self::ENTRY_KEY_1,
                        'kind' => 'posting',
                        'reverses_entry_id' => null,
                        'reversal_reason' => null,
                        'source_type' => 'cash_voucher',
                        'source_id' => '11111111-1111-4111-8111-111111111111',
                        'posting_date' => '2026-12-11',
                        'posted_by' => 9,
                    ],
                    (object) [
                        'id' => 11,
                        'entry_key' => self::ENTRY_KEY_2,
                        'kind' => 'posting',
                        'reverses_entry_id' => null,
                        'reversal_reason' => null,
                        'source_type' => 'cash_voucher',
                        'source_id' => '11111111-1111-4111-8111-111111111112',
                        'posting_date' => '2026-12-11',
                        'posted_by' => 9,
                    ],
                ];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                return [
                    (object) ['journal_entry_id' => 10, 'line_number' => 1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 10, 'line_number' => 2, 'account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 11, 'line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 11, 'line_number' => 2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                ];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                return [
                    (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => 'assets'],
                    (object) ['id' => 401, 'code' => 'SYN-REV', 'name' => '=SUM(A1:A2) Misc Income', 'classification' => 'income'],
                    (object) ['id' => 501, 'code' => 'SYN-EXP', 'name' => 'Office Expense', 'classification' => 'expenses'],
                ];
            }
            if (str_contains($sql, 'from "financial_report_export_events"')) {
                $digest = $mode === 'export_conflict'
                    ? str_repeat('0', 64)
                    : $formatted['payload_sha256'];

                return [(object) [
                    'export_key' => self::EXPORT_KEY,
                    'report_kind' => 'profit_and_loss',
                    'format' => 'csv',
                    'from_date' => '2026-12-01',
                    'to_date' => '2026-12-31',
                    'row_count' => $formatted['row_count'],
                    'payload_sha256' => $digest,
                    'exported_by' => 9,
                    'exported_at' => '2026-12-12 00:15:00+00',
                ]];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected financial export SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return in_array($mode, ['export_replay', 'export_conflict'], true) ? 0 : 1;
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createMock(FinancialReportExportAuthorization::class);

        return [new FinancialReportExportService($connection, $gate, $policy), $request, $trace];
    }

    /**
     * @return array<string, mixed>
     */
    private function account(): array
    {
        return [
            'id' => 9,
            'account_state' => 'active',
            'account_access_version' => 1,
            'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-ciphertext',
            'two_factor_confirmed_at' => '2026-01-01',
        ];
    }

    private function request(): Request
    {
        $account = $this->account();
        $user = new User;
        $user->setRawAttributes($account);
        $request = new Request;
        $request->setUserResolver(static fn (): User => $user);
        $session = new Store('synthetic', new ArraySessionHandler(120), str_repeat('a', 40));
        $session->put(VerifiedMfaSession::KEY, [
            'user_id' => '9',
            'session_id' => $session->getId(),
            'fingerprint' => hash('sha256', serialize([
                '9',
                $account['account_access_version'],
                $account['password'],
                $account['two_factor_secret'],
                $account['two_factor_confirmed_at'],
            ])),
        ]);
        $request->setLaravelSession($session);

        return $request;
    }
}
