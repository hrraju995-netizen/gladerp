<?php

namespace Tests\Unit;

use App\StockMovementKind;
use App\StockPostingAuthorization;
use App\StockPostingRequest;
use App\StockPostingService;
use App\StockQuantity;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Synthetic transaction callbacks prove ordering only, not real rollback or persistence. */
class StockPostingBoundaryTest extends TestCase
{
    public function test_goods_receipt_cannot_be_split_into_individual_post_calls(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transaction');
        $authorization = $this->createMock(StockPostingAuthorization::class);
        $authorization->expects($this->never())->method('authorize');
        $service = new StockPostingService($connection, $authorization);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Goods Receipts require atomic document posting.');
        $service->post(new StockPostingRequest(StockMovementKind::Receipt, 9, 7, 2, 'goods_receipt', 'receipt-1', 'line-1', '1'));
    }

    /** @return iterable<string, array{StockMovementKind, string, string, ?string, ?string, ?string}> */
    public static function movementCases(): iterable
    {
        yield 'receipt increases existing balance exactly' => [StockMovementKind::Receipt, '2', '1.25', '3.250000', null, null];
        yield 'opening increases zero balance' => [StockMovementKind::Opening, '0', '0.000001', '0.000001', null, null];
        yield 'issue decreases balance exactly' => [StockMovementKind::Issue, '2', '1.25', '0.750000', null, null];
        yield 'issue can exhaust balance' => [StockMovementKind::Issue, '2', '2', '0.000000', null, null];
        yield 'negative stock cannot insert' => [StockMovementKind::Issue, '2', '2.000001', null, null, null];
        yield 'storage overflow cannot insert' => [StockMovementKind::Receipt, '999999999999999999.999999', '0.000001', null, null, null];
        yield 'dispatch reduces source balance' => [StockMovementKind::TransferDispatch, '5', '2', '3.000000', null, null];
        yield 'partial receipt increases destination' => [StockMovementKind::TransferReceipt, '4', '1', '5.000000', '3', '1'];
        yield 'final receipt exhausts transit' => [StockMovementKind::TransferReceipt, '4', '2', '6.000000', '3', '1'];
        yield 'overreceipt cannot insert' => [StockMovementKind::TransferReceipt, '4', '2.000001', null, '3', '1'];
        yield 'missing dispatch cannot insert' => [StockMovementKind::TransferReceipt, '4', '1', null, null, '0'];
    }

    #[DataProvider('movementCases')]
    public function test_movement_arithmetic_and_transfer_limits_before_inserting(
        StockMovementKind $kind, string $balance, string $quantity, ?string $expectedAfter,
        ?string $dispatched, ?string $received,
    ): void {
        $request = new StockPostingRequest($kind, 9, 7, 2, 'synthetic', 'D-1', '1', $quantity,
            $kind === StockMovementKind::TransferDispatch ? 3 : null,
            $kind === StockMovementKind::TransferReceipt ? 41 : null);
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $callback) => $callback());
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation')
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $authorized = false;
        $authorization = $this->createMock(StockPostingAuthorization::class);
        $authorization->expects($this->once())->method('authorize')->with($connection, $request)
            ->willReturnCallback(static function () use (&$authorized): void {
                $authorized = true;
            });
        $steps = [
            ['products', (object) ['id' => 7, 'is_active' => true], [['id', 7]], true],
            ['stock_ledger_entries', null, [[$request->identity()]], false],
            ['warehouses', (object) ['id' => 2, 'is_active' => true], [['id', 2]], true],
        ];
        if ($kind === StockMovementKind::TransferDispatch) {
            $steps[] = ['warehouses', (object) ['id' => 3, 'is_active' => true], [['id', 3]], true];
        }
        $canReachBalance = true;
        if ($kind === StockMovementKind::TransferReceipt) {
            $steps[] = ['stock_ledger_entries', $dispatched === null ? null : (object) ['quantity' => $dispatched],
                [['id', 41], ['kind', 'transfer_dispatch'], ['product_id', 7], ['destination_warehouse_id', 2]], true];
            if ($dispatched !== null) {
                $steps[] = ['stock_ledger_entries', (object) ['quantity' => $received],
                    [['dispatch_id', 41], ['kind', 'transfer_receipt']], false];
            }
            $canReachBalance = $expectedAfter !== null;
        }
        if ($canReachBalance) {
            $steps[] = ['stock_ledger_entries', (object) ['quantity' => $balance], [['product_id', 7], ['warehouse_id', 2]], false];
        }
        $queries = [];
        $conditionChecks = [];
        foreach ($steps as [$table, $row, $conditions, $locked]) {
            $query = $this->createMock(Builder::class);
            $query->expects($this->once())->method('useWritePdo')->willReturnSelf();
            $query->expects($locked ? $this->once() : $this->never())->method('lockForUpdate')->willReturnSelf();
            $check = (object) ['expected' => array_map(static fn (array $condition): array => [...array_pad($condition, 3, null), 'and'], $conditions), 'actual' => []];
            $conditionChecks[] = $check;
            $query->expects($this->exactly(count($conditions)))->method('where')
                ->willReturnCallback(static function (...$arguments) use ($query, $check): Builder {
                    $check->actual[] = $arguments;

                    return $query;
                });
            $aggregate = match ($conditions[0][0]) {
                'product_id' => "COALESCE(SUM(CASE WHEN kind IN ('opening', 'receipt', 'transfer_receipt') THEN quantity ELSE -quantity END), 0)::text AS quantity",
                'dispatch_id' => 'COALESCE(SUM(quantity), 0)::text AS quantity',
                default => null,
            };
            if ($aggregate === null) {
                $query->expects($this->never())->method('selectRaw');
            } else {
                $query->expects($this->once())->method('selectRaw')->with($aggregate)->willReturnSelf();
            }
            $query->expects($this->once())->method('first')->willReturn($row);
            $query->expects($this->never())->method('insertGetId');
            $queries[] = [$table, $query];
        }
        if ($expectedAfter !== null) {
            $insert = $this->createMock(Builder::class);
            $insert->expects($this->once())->method('insertGetId')->with($this->callback(function (array $values) use ($request, $balance, $expectedAfter): bool {
                foreach ($request->identity() as $key => $value) {
                    $this->assertSame($value, $values[$key]);
                }
                $this->assertSame($request->fingerprint(), $values['request_hash']);
                $this->assertSame(9, $values['actor_id']);
                $this->assertSame(7, $values['product_id']);
                $this->assertSame(2, $values['warehouse_id']);
                $this->assertSame($request->destinationWarehouseId, $values['destination_warehouse_id']);
                $this->assertSame($request->dispatchId, $values['dispatch_id']);
                $this->assertSame($request->quantity->decimal(), $values['quantity']);
                $this->assertSame(StockQuantity::from($balance, 18)->decimal(), $values['on_hand_before']);
                $this->assertSame($expectedAfter, $values['on_hand_after']);

                return true;
            }))->willReturn(123);
            $queries[] = ['stock_ledger_entries', $insert];
        }
        $connection->expects($this->exactly(count($queries)))->method('table')
            ->willReturnCallback(function (string $table) use (&$queries, &$authorized): Builder {
                $this->assertTrue($authorized);
                [$expectedTable, $query] = array_shift($queries);
                $this->assertSame($expectedTable, $table);

                return $query;
            });
        try {
            $result = (new StockPostingService($connection, $authorization))->post($request);
            $this->assertNotNull($expectedAfter);
            $this->assertSame(['id' => '123', 'replayed' => false], $result);
        } catch (RuntimeException $exception) {
            $this->assertNull($expectedAfter);
            $this->assertSame('Stock posting was not confirmed. Reconcile the source before retrying.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertCount(0, $queries);
        foreach ($conditionChecks as $check) {
            $this->assertSame($check->expected, $check->actual);
        }
    }

    public function test_identical_replay_returns_existing_id_and_conflict_never_inserts(): void
    {
        foreach ([true, false] as $samePayload) {
            $request = $this->request();
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(0);
            $connection->method('getDriverName')->willReturn('pgsql');
            $connection->method('transaction')->willReturnCallback(static fn (callable $callback) => $callback());
            $connection->method('selectOne')->willReturn((object) ['transaction_isolation' => 'read committed']);
            $product = $this->createMock(Builder::class);
            $product->method('useWritePdo')->willReturnSelf();
            $product->expects($this->once())->method('where')->with('id', 7)->willReturnSelf();
            $product->expects($this->once())->method('lockForUpdate')->willReturnSelf();
            $product->method('first')->willReturn((object) ['id' => 7, 'is_active' => true]);
            $ledger = $this->createMock(Builder::class);
            $ledger->method('useWritePdo')->willReturnSelf();
            $ledger->expects($this->once())->method('where')->with($request->identity())->willReturnSelf();
            $ledger->method('first')->willReturn((object) ['id' => 123, 'request_hash' => $samePayload ? $request->fingerprint() : str_repeat('0', 64)]);
            $ledger->expects($this->never())->method('insertGetId');
            $tables = [];
            $connection->expects($this->exactly(2))->method('table')->willReturnCallback(function (string $name) use (&$tables, $product, $ledger): Builder {
                $tables[] = $name;

                return match ($name) {
                    'products' => $product,
                    'stock_ledger_entries' => $ledger,
                    default => throw new RuntimeException('Unexpected table access.'),
                };
            });
            $authorization = $this->createMock(StockPostingAuthorization::class);
            $authorization->expects($this->once())->method('authorize')->with($connection, $request);
            try {
                $result = (new StockPostingService($connection, $authorization))->post($request);
                $this->assertTrue($samePayload);
                $this->assertSame(['id' => '123', 'replayed' => true], $result);
            } catch (RuntimeException $exception) {
                $this->assertFalse($samePayload);
                $this->assertSame('Stock posting was not confirmed. Reconcile the source before retrying.', $exception->getMessage());
            }
            $this->assertSame(['products', 'stock_ledger_entries'], $tables);
        }
    }

    public function test_missing_source_authorization_denies_before_ledger_queries(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->once())->method('transaction')->willReturnCallback(static fn (callable $callback) => $callback());
        $connection->expects($this->never())->method('table');
        $connection->expects($this->never())->method('selectOne');
        $request = $this->request();
        $authorization = $this->createMock(StockPostingAuthorization::class);
        $authorization->expects($this->once())->method('authorize')->with($connection, $request)
            ->willThrowException(new RuntimeException('Synthetic private denial.'));
        try {
            (new StockPostingService($connection, $authorization))->post($request);
            $this->fail('Unauthorized posting accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Stock posting was not confirmed. Reconcile the source before retrying.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_nested_transaction_is_rejected_without_authorization_or_queries(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $authorization = $this->createMock(StockPostingAuthorization::class);
        $authorization->expects($this->never())->method('authorize');
        $this->expectException(DomainException::class);
        (new StockPostingService($connection, $authorization))->post($this->request());
    }

    public function test_snapshot_isolation_is_rejected_before_balance_queries(): void
    {
        foreach (['repeatable read', 'serializable', 'unknown'] as $isolation) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(0);
            $connection->method('getDriverName')->willReturn('pgsql');
            $connection->method('transaction')->willReturnCallback(static fn (callable $callback) => $callback());
            $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation')->willReturn((object) ['transaction_isolation' => $isolation]);
            $connection->expects($this->never())->method('table');
            $authorization = $this->createMock(StockPostingAuthorization::class);
            $authorization->expects($this->once())->method('authorize');
            try {
                (new StockPostingService($connection, $authorization))->post($this->request());
                $this->fail('Unsupported isolation accepted.');
            } catch (RuntimeException $exception) {
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    private function request(): StockPostingRequest
    {
        return new StockPostingRequest(StockMovementKind::Receipt, 9, 7, 2, 'synthetic', 'D-1', '1', '1');
    }
}
