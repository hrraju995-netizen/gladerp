<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\StockValuationController;
use App\InventoryCostingMethod;
use App\Models\User;
use App\StockValuationService;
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

/** Mocked PostgreSQL boundary tests for Q19 Stock Valuation service & controller. */
class StockValuationBoundaryTest extends TestCase
{
    public function test_record_unit_cost_baseline_and_warehouse_valuation_report_enforce_gates_and_persist_atomically(): void
    {
        $writes = [];
        $connection = $this->connectionFixture(false, $writes);
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $abilities = [];
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use (&$abilities): Response {
            $abilities[] = $ability;

            return Response::allow();
        });

        $service = new StockValuationService($connection, $gate);
        $baseline = $service->recordUnitCostBaseline($request, 'opening', 1, '105.50', 'OPN-SHEET-01');

        $this->assertSame(['inventory.valuation.manage', 'inventory.valuation.manage'], $abilities);
        $this->assertFalse($baseline['replayed']);
        $this->assertSame('1055.00', $baseline['total_cost_bdt']);
        $this->assertCount(1, $writes);
        $this->assertStringContainsString('insert into "opening_stock_unit_costs"', $writes[0]);

        $reportWrites = [];
        $reportConnection = $this->connectionFixture(true, $reportWrites);
        $reportGate = $this->createMock(Gate::class);
        $reportAbilities = [];
        $reportGate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $reportGate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use (&$reportAbilities): Response {
            $reportAbilities[] = $ability;

            return Response::allow();
        });

        $reportService = new StockValuationService($reportConnection, $reportGate);
        $report = $reportService->warehouseValuationReport($request, 1, InventoryCostingMethod::WeightedAverage, '2026-12-15', true);

        $this->assertSame(['inventory.valuation.view', 'inventory.valuation.view'], $reportAbilities);
        $this->assertTrue($report['is_valuation_complete']);
        $this->assertSame('1150.00', $report['closing_on_hand_value_bdt']);
        $this->assertSame('460.00', $report['net_cogs_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_valuation_manage_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('inventory.valuation.manage')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(StockValuationService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new StockValuationController)->storeBaseline(new Request([], ['baseline_kind' => 'bad']));
    }

    /**
     * @param  list<string>  $writes
     */
    private function connectionFixture(bool $forReport, array &$writes): Connection
    {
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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($forReport): array {
            if ($readPdo) {
                throw new RuntimeException('Unexpected read replica query');
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return [(object) ['exists' => true, 'warehouse_id' => 1]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['id' => 1, 'code' => 'WH-1', 'name' => 'Dhaka Central']];
            }
            if (str_contains($sql, 'from "stock_ledger_entries"')) {
                if (! $forReport) {
                    return [(object) [
                        'id' => 1, 'kind' => 'opening', 'source_type' => 'opening_stock',
                        'warehouse_id' => 1, 'product_id' => 10, 'quantity' => '10.000000',
                    ]];
                }

                return [
                    (object) [
                        'id' => 1, 'source_type' => 'opening_stock', 'source_id' => 'OPN-1', 'source_line' => 'L1',
                        'kind' => 'opening', 'product_id' => 10, 'warehouse_id' => 1,
                        'destination_warehouse_id' => null, 'dispatch_id' => null,
                        'quantity' => '10.000000', 'on_hand_before' => '0.000000', 'on_hand_after' => '10.000000',
                        'recorded_at' => '2026-12-01T06:00:00Z',
                    ],
                    (object) [
                        'id' => 2, 'source_type' => 'goods_receipt', 'source_id' => 'GRN-1', 'source_line' => 'L1',
                        'kind' => 'receipt', 'product_id' => 10, 'warehouse_id' => 1,
                        'destination_warehouse_id' => null, 'dispatch_id' => null,
                        'quantity' => '4.000000', 'on_hand_before' => '10.000000', 'on_hand_after' => '14.000000',
                        'recorded_at' => '2026-12-02T06:00:00Z',
                    ],
                    (object) [
                        'id' => 3, 'source_type' => 'delivery', 'source_id' => 'DEL-1', 'source_line' => 'L1',
                        'kind' => 'issue', 'product_id' => 10, 'warehouse_id' => 1,
                        'destination_warehouse_id' => null, 'dispatch_id' => null,
                        'quantity' => '4.000000', 'on_hand_before' => '14.000000', 'on_hand_after' => '10.000000',
                        'recorded_at' => '2026-12-03T06:00:00Z',
                    ],
                ];
            }
            if (str_contains($sql, 'from "opening_stock_unit_costs"')) {
                return $forReport ? [(object) ['stock_ledger_entry_id' => 1, 'unit_cost_bdt' => '105.000000']] : [];
            }
            if (str_contains($sql, 'from "supplier_bill_allocation_lines"')) {
                return [(object) ['receipt_key' => 'GRN-1', 'order_line_key' => 'L1', 'quantity' => '4.000000', 'unit_price_bdt' => '140.000000']];
            }
            if (str_contains($sql, 'from "products"')) {
                return [(object) ['id' => 10, 'code' => 'PRD-010', 'name' => 'Basmati Rice', 'unit' => 'kg']];
            }

            throw new RuntimeException('Unexpected SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('insert')->willReturnCallback(static function (string $sql) use (&$writes): bool {
            $writes[] = $sql;

            return true;
        });

        return $connection;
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
