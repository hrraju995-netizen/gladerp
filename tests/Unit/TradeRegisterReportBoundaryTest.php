<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\TradeRegisterReportController;
use App\Models\User;
use App\TradeRegisterReportService;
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
class TradeRegisterReportBoundaryTest extends TestCase
{
    private const BILL_1 = '11111111-1111-4111-8111-111111111111';

    private const PAY_1 = '33333333-3333-4333-8333-333333333333';

    private const INV_1 = '44444444-4444-4444-8444-444444444444';

    private const INV_2 = '55555555-5555-4555-8555-555555555555';

    private const RCP_1 = '66666666-6666-4666-8666-666666666666';

    public function test_purchase_and_sales_registers_and_csv_exports_enforce_separate_permissions(): void
    {
        [$purchaseService, $purchaseRequest, $purchaseTrace] = $this->registerFixture('purchase');
        $purchase = $purchaseService->purchaseRegister($purchaseRequest, 1, '2026-12-01', '2026-12-31');
        $this->assertSame(['purchase.reports.view', 'purchase.reports.view'], $purchaseTrace->abilities);
        $this->assertSame([], $purchaseTrace->unexpected);
        $this->assertSame('900.00', $purchase['total_amount_bdt']);
        $this->assertSame('610.00', $purchase['total_outstanding_bdt']);

        [$purchaseExpService, $purchaseExpRequest, $purchaseExpTrace] = $this->registerFixture('purchase');
        $purchaseCsv = $purchaseExpService->exportPurchaseRegisterCsv($purchaseExpRequest, 1, '2026-12-01', '2026-12-31');
        $this->assertSame(['purchase.reports.export', 'purchase.reports.export'], $purchaseExpTrace->abilities);
        $this->assertSame('purchase-register-WH-DHAKA-2026-12-01-to-2026-12-31.csv', $purchaseCsv['filename']);
        $this->assertStringContainsString('"Shapla Traders"', $purchaseCsv['csv']);

        [$salesService, $salesRequest, $salesTrace] = $this->registerFixture('sales');
        $sales = $salesService->salesRegister($salesRequest, 1, '2026-12-01', '2026-12-31');
        $this->assertSame(['sales.reports.view', 'sales.reports.view'], $salesTrace->abilities);
        $this->assertSame([], $salesTrace->unexpected);
        $this->assertSame(1, $sales['active_documents']);
        $this->assertSame(1, $sales['reversed_documents']);
        $this->assertSame('100.00', $sales['total_amount_bdt']);
        $this->assertSame('150.00', $sales['total_settled_bdt']);
        $this->assertSame('-20.00', $sales['total_outstanding_bdt']);

        [$salesExpService, $salesExpRequest, $salesExpTrace] = $this->registerFixture('sales');
        $salesCsv = $salesExpService->exportSalesRegisterCsv($salesExpRequest, 1, '2026-12-01', '2026-12-31');
        $this->assertSame(['sales.reports.export', 'sales.reports.export'], $salesExpTrace->abilities);
        $this->assertStringContainsString('Refunds (BDT)', $salesCsv['csv']);
        $this->assertSame('sales-register-WH-DHAKA-2026-12-01-to-2026-12-31.csv', $salesCsv['filename']);
        $this->assertStringContainsString('"\'=Padma Store"', $salesCsv['csv']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_export_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('purchase.reports.export')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(TradeRegisterReportService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new TradeRegisterReportController)->exportPurchaseRegister(new Request(['from_date' => 'invalid']), '1');
    }

    /**
     * @return array{TradeRegisterReportService, Request, \stdClass}
     */
    private function registerFixture(string $mode): array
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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($mode, $trace): array {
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
            if (str_contains($sql, 'from "supplier_bill_postings"')) {
                return [(object) [
                    'bill_key' => self::BILL_1,
                    'supplier_id' => 5,
                    'warehouse_id' => 1,
                    'journal_entry_id' => 101,
                    'payable_bdt' => '1000.00',
                    'posting_date' => '2026-12-10',
                ]];
            }
            if (str_contains($sql, 'from "supplier_payment_postings"')) {
                return [(object) [
                    'payment_key' => self::PAY_1,
                    'bill_key' => self::BILL_1,
                    'supplier_id' => 5,
                    'warehouse_id' => 1,
                    'journal_entry_id' => 102,
                    'amount_bdt' => '250.00',
                    'posting_date' => '2026-12-11',
                ]];
            }
            if (str_contains($sql, 'from "sales_invoice_postings"')) {
                return [
                    (object) [
                        'invoice_key' => self::INV_1,
                        'customer_id' => 7,
                        'warehouse_id' => 1,
                        'journal_entry_id' => 201,
                        'receivable_bdt' => '1000.00',
                        'posting_date' => '2026-12-10',
                    ],
                    (object) [
                        'invoice_key' => self::INV_2,
                        'customer_id' => 7,
                        'warehouse_id' => 1,
                        'journal_entry_id' => 202,
                        'receivable_bdt' => '300.00',
                        'posting_date' => '2026-12-11',
                    ],
                ];
            }
            if (str_contains($sql, 'from "customer_receipt_postings"')) {
                return [(object) [
                    'receipt_key' => self::RCP_1,
                    'invoice_key' => self::INV_1,
                    'customer_id' => 7,
                    'warehouse_id' => 1,
                    'journal_entry_id' => 203,
                    'amount_bdt' => '250.00',
                    'posting_date' => '2026-12-11',
                ]];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "transfer"')) {
                $this->assertSame('2026-12-31', $bindings[0]);

                return [(object) ['invoice_key' => self::INV_1, 'movement' => '30.00']];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "rf"')) {
                $this->assertStringContainsString('"rev"."posting_date" <= ?', $sql);
                $this->assertSame('2026-12-31', $bindings[0]);

                return [(object) ['invoice_key' => self::INV_1, 'refunded' => '100.00']];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "sc"')) {
                $this->assertSame('2026-12-31', $bindings[0]);
                $this->assertStringContainsString('"undo"."posting_date" <= ?', $sql);

                $this->assertStringContainsString("CASE WHEN sc.side = 'credit'", $sql);

                return [(object) ['bill_key' => self::BILL_1, 'amount' => in_array('supplier_credit_application', $bindings, true) ? '-60.00' : '20.00']];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "dn"')) {
                $this->assertSame('2026-12-31', $bindings[0]);
                $this->assertStringContainsString('"undo"."posting_date" <= ?', $sql);

                return [(object) ['bill_key' => self::BILL_1, 'debited' => '100.00']];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "cn"')) {
                $this->assertStringContainsString('"reversal"."posting_date" <= ?', $sql);
                $this->assertSame('2026-12-31', $bindings[0]);

                return [(object) ['invoice_key' => self::INV_1, 'credited' => '900.00']];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if ($mode !== 'sales') {
                    $this->assertStringContainsString('"posting_date" <= ?', $sql);
                    $this->assertSame('2026-12-31', end($bindings));
                }

                return $mode === 'sales' ? [(object) ['reverses_entry_id' => 202]] : [];
            }
            if (str_contains($sql, 'from "suppliers"')) {
                return [(object) ['id' => 5, 'code' => 'SUP-001', 'name' => 'Shapla Traders']];
            }
            if (str_contains($sql, 'from "customers"')) {
                return [(object) ['id' => 7, 'code' => 'CUS-001', 'name' => '=Padma Store']];
            }

            $trace->unexpected[] = $mode.': '.$sql;
            throw new RuntimeException('Unexpected register SQL: '.$sql);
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

        return [new TradeRegisterReportService($connection, $gate), $request, $trace];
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
