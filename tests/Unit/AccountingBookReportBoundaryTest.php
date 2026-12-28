<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AccountingBookReportService;
use App\Http\AccountingBookReportController;
use App\Models\User;
use App\VerifiedMfaSession;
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
class AccountingBookReportBoundaryTest extends TestCase
{
    public function test_day_book_cash_book_and_comparative_statements_load_and_reconcile(): void
    {
        [$dayService, $dayRequest, $dayTrace] = $this->reportFixture('day_book');
        $dayBook = $dayService->dayBookReport($dayRequest, '2026-12-10', '2026-12-11');
        $this->assertSame(['accounting.reports.view', 'accounting.reports.view'], $dayTrace->abilities);
        $this->assertSame([], $dayTrace->unexpected);
        $this->assertSame(3, $dayBook['entry_count']);
        $this->assertSame('1551.00', $dayBook['total_debit_bdt']);

        [$cashService, $cashRequest, $cashTrace] = $this->reportFixture('cash_book');
        $cashBook = $cashService->cashBookReport($cashRequest, '2026-12-10', '2026-12-11', [101, 102]);
        $this->assertSame(['accounting.reports.view', 'accounting.reports.view'], $cashTrace->abilities);
        $this->assertSame([], $cashTrace->unexpected);
        $this->assertSame('0.00', $cashBook['opening_bdt']);
        $this->assertSame('1000.00', $cashBook['external_inflow_bdt']);
        $this->assertSame('250.50', $cashBook['external_outflow_bdt']);
        $this->assertSame(1, $cashBook['internal_transfer_count']);
        $this->assertSame('749.50', $cashBook['closing_bdt']);

        [$compService, $compRequest, $compTrace] = $this->reportFixture('comparative');
        $statements = $compService->comparativeStatementsReport(
            $compRequest,
            '2026-12-01',
            '2026-12-31',
            '2026-11-01',
            '2026-11-30',
        );
        $this->assertSame(['accounting.reports.view', 'accounting.reports.view'], $compTrace->abilities);
        $this->assertSame([], $compTrace->unexpected);
        $this->assertSame('749.50', $statements['comparative_profit_and_loss']['net_earnings']['current_bdt']);
        $this->assertSame('0.00', $statements['comparative_balance_sheet']['current_difference_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('accounting.reports.view')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(AccountingBookReportService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new AccountingBookReportController)->cashBook(new Request(['from_date' => 'invalid']));
    }

    /**
     * @return array{AccountingBookReportService, Request, \stdClass}
     */
    private function reportFixture(string $mode): array
    {
        $trace = (object) ['abilities' => [], 'unexpected' => []];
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

        $accounts = [
            101 => (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => 'assets'],
            102 => (object) ['id' => 102, 'code' => 'SYN-BANK', 'name' => 'Bank Account', 'classification' => 'assets'],
            401 => (object) ['id' => 401, 'code' => 'SYN-SALES', 'name' => 'Sales Income', 'classification' => 'income'],
            501 => (object) ['id' => 501, 'code' => 'SYN-EXP', 'name' => 'Operating Expense', 'classification' => 'expenses'],
        ];

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($mode, $trace, $accounts): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                $result = [];
                foreach ($bindings as $id) {
                    $intId = (int) $id;
                    if (isset($accounts[$intId])) {
                        $result[] = $accounts[$intId];
                    }
                }

                return $result;
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                if (str_contains($sql, 'select distinct "journal_entry_id"')) {
                    return [(object) ['journal_entry_id' => 101], (object) ['journal_entry_id' => 102], (object) ['journal_entry_id' => 103]];
                }

                return [
                    (object) ['journal_entry_id' => 101, 'line_number' => 1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 101, 'line_number' => 2, 'account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 102, 'line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 102, 'line_number' => 2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 103, 'line_number' => 1, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '300.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 103, 'line_number' => 2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '300.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                ];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if (str_contains($sql, 'select "id" from "journal_entries"')) {
                    return [(object) ['id' => 101], (object) ['id' => 102], (object) ['id' => 103]];
                }

                return [
                    (object) [
                        'id' => 101, 'entry_key' => '10000000-0000-4000-8000-000000000101', 'kind' => 'posting',
                        'reverses_entry_id' => null, 'reversal_reason' => null, 'source_type' => 'sales_receipt',
                        'source_id' => 'RCP-101', 'posting_date' => '2026-12-10', 'posted_by' => 9,
                    ],
                    (object) [
                        'id' => 102, 'entry_key' => '10000000-0000-4000-8000-000000000102', 'kind' => 'posting',
                        'reverses_entry_id' => null, 'reversal_reason' => null, 'source_type' => 'debit_voucher',
                        'source_id' => 'DV-102', 'posting_date' => '2026-12-11', 'posted_by' => 9,
                    ],
                    (object) [
                        'id' => 103, 'entry_key' => '10000000-0000-4000-8000-000000000103', 'kind' => 'posting',
                        'reverses_entry_id' => null, 'reversal_reason' => null, 'source_type' => 'contra_transfer',
                        'source_id' => 'CTR-103', 'posting_date' => '2026-12-11', 'posted_by' => 9,
                    ],
                ];
            }

            $trace->unexpected[] = $mode.': '.$sql;
            throw new RuntimeException('Unexpected report SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        return [new AccountingBookReportService($connection, $gate), $request, $trace];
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
