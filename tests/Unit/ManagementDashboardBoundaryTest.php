<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\ManagementDashboardController;
use App\ManagementDashboardService;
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
class ManagementDashboardBoundaryTest extends TestCase
{
    public function test_executive_and_warehouse_only_actors_enforce_financial_least_privilege(): void
    {
        [$execService, $execRequest, $execTrace] = $this->dashboardFixture(true);
        $execDashboard = $execService->warehouseDashboard($execRequest, 1, '2026-12-11', [101]);
        $this->assertSame(['dashboard.view', 'dashboard.view'], $execTrace->abilities);
        $this->assertSame([], $execTrace->unexpected);
        $this->assertTrue($execDashboard['financial_access_granted']);
        $this->assertSame('1000.00', $execDashboard['financial_snapshot']['fy_income_bdt']);
        $this->assertSame('749.50', $execDashboard['financial_snapshot']['fy_net_earnings_bdt']);
        $this->assertSame('0.00', $execDashboard['financial_snapshot']['balance_sheet_difference_bdt']);
        $this->assertSame(3, $execDashboard['total_pending_approvals']);

        [$whService, $whRequest, $whTrace] = $this->dashboardFixture(false);
        $whDashboard = $whService->warehouseDashboard($whRequest, 1, '2026-12-11', [101]);
        $this->assertSame(['dashboard.view', 'dashboard.view'], $whTrace->abilities);
        $this->assertSame([], $whTrace->unexpected);
        $this->assertFalse($whDashboard['financial_access_granted']);
        $this->assertNull($whDashboard['financial_snapshot']);
        $this->assertSame(1, $whDashboard['inventory_snapshot']['tracked_products_count']);
        $this->assertSame(3, $whDashboard['total_pending_approvals']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_dashboard_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('dashboard.view')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(ManagementDashboardService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new ManagementDashboardController)->show(new Request(['as_of_date' => 'invalid']), 'bad');
    }

    /**
     * @return array{ManagementDashboardService, Request, \stdClass}
     */
    private function dashboardFixture(bool $allowFinancial): array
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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($allowFinancial, $trace): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return [(object) ['warehouse_id' => 1]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['id' => 1, 'code' => 'WH-DHAKA', 'name' => 'Dhaka Central']];
            }
            if (str_contains($sql, 'from "stock_ledger_entries"')) {
                if (str_contains($sql, '"kind" = ?')) {
                    return [];
                }

                return [(object) [
                    'id' => 1, 'source_type' => 'opening_stock', 'source_id' => 'OPN-1', 'source_line' => 'L1',
                    'kind' => 'opening', 'product_id' => 10, 'warehouse_id' => 1,
                    'destination_warehouse_id' => null, 'dispatch_id' => null,
                    'quantity' => '25.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '25.000000',
                    'recorded_at' => '2026-12-10T04:00:00Z',
                ]];
            }
            if (str_contains($sql, 'from "products"')) {
                return [(object) ['id' => 10, 'code' => 'PRD-001', 'name' => 'Refined Rice', 'unit' => 'kg']];
            }
            if (str_contains($sql, 'select count(*) as "aggregate"') || str_contains($sql, 'select count(*) as aggregate')) {
                if (str_contains($sql, 'from "trade_order_documents"') || str_contains($sql, 'from "supplier_bill_drafts"')) {
                    return [(object) ['aggregate' => 1]];
                }

                return [(object) ['aggregate' => 0]];
            }
            if (! $allowFinancial
                && (str_contains($sql, 'from "ledger_accounts"')
                    || str_contains($sql, 'from "journal_entries"')
                    || str_contains($sql, 'from "journal_entry_lines"'))) {
                $trace->unexpected[] = 'unauthorized GL query: '.$sql;
                throw new RuntimeException('Financial table queried without accounting.reports.view');
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                $all = [
                    101 => (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => 'assets'],
                    401 => (object) ['id' => 401, 'code' => 'SYN-SALES', 'name' => 'Sales Income', 'classification' => 'income'],
                    501 => (object) ['id' => 501, 'code' => 'SYN-EXP', 'name' => 'Operating Expense', 'classification' => 'expenses'],
                ];
                if ($bindings !== []) {
                    $filtered = [];
                    foreach ($bindings as $id) {
                        if (isset($all[(int) $id])) {
                            $filtered[] = $all[(int) $id];
                        }
                    }

                    return $filtered;
                }

                return array_values($all);
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if (str_contains($sql, 'select "id" from "journal_entries"')) {
                    return [(object) ['id' => 101], (object) ['id' => 102]];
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
                ];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                return [
                    (object) ['journal_entry_id' => 101, 'line_number' => 1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 101, 'line_number' => 2, 'account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 102, 'line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '250.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 102, 'line_number' => 2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                ];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected dashboard SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(3))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });
        $gate->expects($this->once())->method('allows')->with('accounting.reports.view')->willReturn($allowFinancial);

        return [new ManagementDashboardService($connection, $gate), $request, $trace];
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
