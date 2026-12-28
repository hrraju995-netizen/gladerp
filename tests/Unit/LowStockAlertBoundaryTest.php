<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\LowStockAlertController;
use App\LowStockAlertDelivery;
use App\LowStockAlertService;
use App\Models\User;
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
class LowStockAlertBoundaryTest extends TestCase
{
    private const ACK_KEY = '11111111-1111-4111-8111-111111111111';

    public function test_alert_dispatch_remains_disabled_without_q36_delivery_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('inventory.alerts.dispatch')->willReturn(Response::allow());
        $service = new LowStockAlertService($unwiredConnection, $gate);

        try {
            $service->dispatchAlerts($request, 5);
            $this->fail('Low-stock alert dispatch succeeded without LowStockAlertDelivery.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_configure_evaluate_acknowledge_and_authorized_dispatch_respect_boundaries(): void
    {
        [$createService, $createReq, $createTrace] = $this->alertFixture('threshold_create');
        $created = $createService->saveThreshold(
            request: $createReq,
            warehouseId: 5,
            productId: 202,
            expectedVersion: null,
            minimumQuantity: '10.000000',
            reorderTargetQuantity: '25.000000',
            note: 'Initial threshold',
        );
        $this->assertSame(['inventory.alerts.configure', 'inventory.alerts.configure'], $createTrace->abilities);
        $this->assertSame('41', $created['threshold_id']);
        $this->assertSame(1, $created['version']);
        $this->assertCount(2, $createTrace->writes);
        $this->assertStringContainsString('insert into "low_stock_thresholds"', $createTrace->writes[0]);
        $this->assertStringContainsString('insert into "low_stock_threshold_events"', $createTrace->writes[1]);

        [$updateService, $updateReq, $updateTrace] = $this->alertFixture('threshold_update');
        $updated = $updateService->saveThreshold(
            request: $updateReq,
            warehouseId: 5,
            productId: 202,
            expectedVersion: 1,
            minimumQuantity: '12.000000',
            reorderTargetQuantity: '30.000000',
            note: 'Adjusted for demand',
            isActive: true,
        );
        $this->assertSame(2, $updated['version']);
        $this->assertCount(2, $updateTrace->writes);
        $this->assertStringContainsString('update "low_stock_thresholds"', $updateTrace->writes[0]);

        foreach (['ack_fresh', 'ack_replay'] as $mode) {
            [$ackService, $ackReq, $ackTrace] = $this->alertFixture($mode);
            $ack = $ackService->acknowledgeAlert($ackReq, self::ACK_KEY, 5, 202, 'PO raised #PO-109');
            $this->assertSame(['inventory.alerts.acknowledge', 'inventory.alerts.acknowledge'], $ackTrace->abilities);
            $this->assertSame($mode === 'ack_replay', $ack['replayed']);
            $this->assertSame('4.500000', $ack['on_hand_quantity']);
        }

        [$healthyService, $healthyReq, $healthyTrace] = $this->alertFixture('ack_healthy');
        try {
            $healthyService->acknowledgeAlert($healthyReq, self::ACK_KEY, 5, 202, 'Invalid ack on healthy item');
            $this->fail('Healthy stock above minimum allowed alert acknowledgment.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('exceeds the minimum', $error->getMessage());
            $this->assertSame([], $healthyTrace->writes);
        }

        [$evalService, $evalReq, $evalTrace] = $this->alertFixture('evaluate');
        $report = $evalService->evaluateWarehouseAlerts($evalReq, 5);
        $this->assertSame(['inventory.alerts.view', 'inventory.alerts.view'], $evalTrace->abilities);
        $this->assertSame('WH-MAIN', $report['warehouse_code']);
        $this->assertSame(2, $report['triggered_alerts']);
        $this->assertSame('SKU-01', $report['alerts'][0]['product_code']);
        $this->assertSame('5.500000', $report['alerts'][1]['shortfall_quantity']);
        $this->assertSame('20.500000', $report['alerts'][1]['suggested_replenishment_quantity']);

        [$dispatchService, $dispatchReq, $dispatchTrace] = $this->alertFixture('dispatch');
        $dispatched = $dispatchService->dispatchAlerts($dispatchReq, 5);
        $this->assertSame(['inventory.alerts.dispatch', 'inventory.alerts.dispatch'], $dispatchTrace->abilities);
        $this->assertSame(2, $dispatched['triggered_alerts']);
        $this->assertSame('internal_audit_channel', $dispatched['channel']);
        $this->assertSame(2, $dispatched['delivered_count']);
    }

    public function test_unassigned_warehouse_and_inactive_product_are_rejected(): void
    {
        [$unassignedService, $unassignedReq, $unassignedTrace] = $this->alertFixture('unassigned_warehouse');
        $unassignedRejected = false;
        try {
            $unassignedService->evaluateWarehouseAlerts($unassignedReq, 5);
        } catch (DomainException) {
            $unassignedRejected = true;
        }
        $this->assertTrue($unassignedRejected);
        $this->assertSame([], $unassignedTrace->writes);

        [$inactiveProdService, $inactiveProdReq, $inactiveProdTrace] = $this->alertFixture('inactive_product');
        $inactiveRejected = false;
        try {
            $inactiveProdService->saveThreshold($inactiveProdReq, 5, 202, null, '10.000000', null, null);
        } catch (DomainException) {
            $inactiveRejected = true;
        }
        $this->assertTrue($inactiveRejected);
        $this->assertSame([], $inactiveProdTrace->writes);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_dispatch_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('inventory.alerts.dispatch')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(LowStockAlertService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new LowStockAlertController)->dispatchAlerts(new Request, 'not-an-int');
    }

    /**
     * @return array{LowStockAlertService, Request, \stdClass}
     */
    private function alertFixture(string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
        $ackHash = hash('sha256', json_encode([
            'low_stock_alert_acknowledgment',
            self::ACK_KEY,
            41,
            5,
            202,
            '4.500000',
            '10.000000',
            'PO raised #PO-109',
        ], JSON_THROW_ON_ERROR));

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
            $mode, $trace, $ackHash
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "low_stock_thresholds"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                return [(object) ['id' => 41]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return $mode === 'unassigned_warehouse' ? [] : [(object) ['warehouse_id' => 5]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['id' => 5, 'code' => 'WH-MAIN', 'name' => 'Main Dhaka Warehouse', 'is_active' => true]];
            }
            if (str_contains($sql, 'from "products"')) {
                if (str_contains($sql, '"is_active"')) {
                    return [(object) ['id' => 202, 'is_active' => $mode !== 'inactive_product']];
                }

                return [
                    (object) ['id' => 201, 'code' => 'SKU-01', 'name' => 'Barcode Scanner', 'unit' => 'pcs'],
                    (object) ['id' => 202, 'code' => 'SKU-02', 'name' => 'Thermal Paper Roll', 'unit' => 'box'],
                    (object) ['id' => 203, 'code' => 'SKU-03', 'name' => 'POS Printer', 'unit' => 'pcs'],
                ];
            }
            if (str_contains($sql, 'from "low_stock_thresholds"')) {
                if (in_array($mode, ['threshold_create', 'inactive_product'], true)) {
                    return [];
                }
                if (in_array($mode, ['threshold_update', 'ack_fresh', 'ack_replay', 'ack_healthy'], true)) {
                    return [(object) [
                        'id' => 41,
                        'warehouse_id' => 5,
                        'product_id' => 202,
                        'minimum_quantity' => '10.000000',
                        'reorder_target_quantity' => '25.000000',
                        'note' => 'Initial threshold',
                        'is_active' => true,
                        'version' => 1,
                    ]];
                }

                return [
                    (object) ['id' => 40, 'product_id' => 201, 'minimum_quantity' => '10.000000', 'reorder_target_quantity' => null, 'is_active' => true],
                    (object) ['id' => 41, 'product_id' => 202, 'minimum_quantity' => '10.000000', 'reorder_target_quantity' => '25.000000', 'is_active' => true],
                    (object) ['id' => 42, 'product_id' => 203, 'minimum_quantity' => '10.000000', 'reorder_target_quantity' => '20.000000', 'is_active' => true],
                ];
            }
            if (str_contains($sql, 'from "stock_ledger_entries"')) {
                if (in_array($mode, ['ack_fresh', 'ack_replay'], true)) {
                    return [(object) ['on_hand_after' => '4.500000']];
                }
                if ($mode === 'ack_healthy') {
                    return [(object) ['on_hand_after' => '50.000000']];
                }

                return [
                    (object) ['id' => 10, 'product_id' => 202, 'on_hand_after' => '12.000000'],
                    (object) ['id' => 11, 'product_id' => 202, 'on_hand_after' => '4.500000'],
                    (object) ['id' => 12, 'product_id' => 203, 'on_hand_after' => '50.000000'],
                ];
            }
            if (str_contains($sql, 'from "low_stock_alert_acknowledgments"')) {
                if (in_array($mode, ['ack_fresh', 'ack_replay'], true)) {
                    return [(object) [
                        'acknowledgment_key' => self::ACK_KEY,
                        'threshold_id' => 41,
                        'warehouse_id' => 5,
                        'product_id' => 202,
                        'on_hand_quantity' => '4.500000',
                        'minimum_quantity' => '10.000000',
                        'note' => 'PO raised #PO-109',
                        'acknowledgment_hash' => $ackHash,
                        'acknowledged_by' => 9,
                        'acknowledged_at' => '2026-12-12 00:05:00+00',
                    ]];
                }

                return [(object) [
                    'threshold_id' => 41,
                    'acknowledged_at' => '2026-12-12 00:05:00+00',
                    'acknowledged_by' => 9,
                    'note' => 'PO raised #PO-109',
                ]];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected low-stock SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return $mode === 'ack_replay' ? 0 : 1;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql) use ($trace): bool {
            $trace->writes[] = $sql;

            return true;
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $delivery = $this->createMock(LowStockAlertDelivery::class);
        if ($mode === 'dispatch') {
            $delivery->expects($this->once())->method('dispatch')
                ->willReturn(['channel' => 'internal_audit_channel', 'delivered_count' => 2]);
        } else {
            $delivery->expects($this->never())->method('dispatch');
        }

        return [new LowStockAlertService($connection, $gate, $delivery), $request, $trace];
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
