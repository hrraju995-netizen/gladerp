<?php

namespace Tests\Unit;

use Closure;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\IntegrationMigrationTransaction;
use Tests\IntegrationRunPlan;

/** Mocked transaction orchestration only; does not prove PostgreSQL atomicity. */
class IntegrationMigrationTransactionTest extends TestCase
{
    public function test_all_stages_use_the_same_outer_transaction_and_manifest_is_rechecked(): void
    {
        $events = [];
        $level = 0;
        $connection = $this->connection($level);
        $connection->expects($this->once())->method('transaction')->with($this->isInstanceOf(Closure::class), 1)
            ->willReturnCallback(function (Closure $callback) use ($connection, &$level, &$events): void {
                $events[] = 'begin';
                $level = 1;
                $callback($connection);
                $events[] = 'commit';
                $level = 0;
            });
        $read = function () use (&$events): array {
            $events[] = 'manifest';

            return $this->manifest();
        };
        $stage = function (string $name) use ($connection, &$level, &$events): Closure {
            return function (Connection $active) use ($connection, &$level, &$events, $name): void {
                $this->assertSame($connection, $active);
                $this->assertSame(1, $level);
                $events[] = $name;
            };
        };
        IntegrationMigrationTransaction::execute($this->plan(), $connection, $read, $stage('repository'), $stage('migrations-and-history'), $stage('postconditions'));
        $this->assertSame(['manifest', 'begin', 'manifest', 'repository', 'migrations-and-history', 'postconditions', 'manifest', 'commit'], $events);
    }

    public function test_invalid_operation_driver_or_existing_transaction_stops_before_callbacks(): void
    {
        foreach ([['test', 'pgsql', 0], ['migrate', 'mysql', 0], ['migrate', 'pgsql', 1]] as [$operation, $driver, $level]) {
            $connection = $this->connection($level, $driver);
            $connection->expects($this->never())->method('transaction');
            $calls = 0;
            $callback = function () use (&$calls): array {
                $calls++;

                return $this->manifest();
            };
            $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan($operation), $connection, $callback, $callback, $callback, $callback));
            $this->assertSame(0, $calls);
        }
    }

    public function test_initial_manifest_change_prevents_transaction_and_stage_execution(): void
    {
        $level = 0;
        $connection = $this->connection($level);
        $connection->expects($this->never())->method('transaction');
        $calls = 0;
        $stage = function () use (&$calls): void {
            $calls++;
        };
        $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan(), $connection, fn (): array => [], $stage, $stage, $stage));
        $this->assertSame(0, $calls);
    }

    public function test_each_stage_failure_propagates_to_transaction_without_running_later_stages(): void
    {
        foreach ([0, 1, 2] as $failure) {
            $level = 0;
            $connection = $this->connection($level);
            $events = [];
            $connection->expects($this->once())->method('transaction')->with($this->isInstanceOf(Closure::class), 1)
                ->willReturnCallback(function (Closure $callback) use ($connection, &$level, &$events): void {
                    $level = 1;
                    try {
                        $callback($connection);
                        $events[] = 'unexpected-commit';
                    } catch (RuntimeException $exception) {
                        $events[] = 'rollback-requested';
                        throw $exception;
                    } finally {
                        $level = 0;
                    }
                });
            $stages = [];
            foreach ([0, 1, 2] as $index) {
                $stages[] = function () use ($failure, $index, &$events): void {
                    $events[] = $index;
                    if ($index === $failure) {
                        throw new RuntimeException('synthetic-sensitive-error');
                    }
                };
            }
            $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan(), $connection, fn (): array => $this->manifest(), ...$stages));
            $this->assertSame([...range(0, $failure), 'rollback-requested'], $events);
        }
    }

    public function test_manifest_change_inside_transaction_stops_before_repository_work(): void
    {
        $level = 0;
        $connection = $this->connection($level);
        $connection->expects($this->once())->method('transaction')->willReturnCallback(function (Closure $callback) use ($connection, &$level): void {
            $level = 1;
            $callback($connection);
        });
        $reads = 0;
        $calls = 0;
        $read = function () use (&$reads): array {
            return ++$reads === 1 ? $this->manifest() : [];
        };
        $stage = function () use (&$calls): void {
            $calls++;
        };
        $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan(), $connection, $read, $stage, $stage, $stage));
        $this->assertSame(2, $reads);
        $this->assertSame(0, $calls);
    }

    public function test_commit_failure_is_sanitized_and_not_retried(): void
    {
        $level = 0;
        $connection = $this->connection($level);
        $calls = 0;
        $connection->expects($this->once())->method('transaction')->with($this->isInstanceOf(Closure::class), 1)
            ->willReturnCallback(function (Closure $callback) use ($connection, &$level): void {
                $level = 1;
                $callback($connection);
                throw new RuntimeException('synthetic-commit-secret');
            });
        $stage = function () use (&$calls): void {
            $calls++;
        };
        $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan(), $connection, fn (): array => $this->manifest(), $stage, $stage, $stage));
        $this->assertSame(3, $calls);
    }

    public function test_unbalanced_transaction_stops_later_stages(): void
    {
        foreach ([0, 2] as $unexpectedLevel) {
            $level = 0;
            $connection = $this->connection($level);
            $connection->expects($this->once())->method('transaction')->willReturnCallback(function (Closure $callback) use ($connection, &$level): void {
                $level = 1;
                $callback($connection);
            });
            $calls = 0;
            $breakTransaction = function () use (&$level, &$calls, $unexpectedLevel): void {
                $calls++;
                $level = $unexpectedLevel;
            };
            $later = function () use (&$calls): void {
                $calls++;
            };
            $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan(), $connection, fn (): array => $this->manifest(), $breakTransaction, $later, $later));
            $this->assertSame(1, $calls);
        }
    }

    public function test_final_manifest_change_escapes_callback_before_commit(): void
    {
        $level = 0;
        $connection = $this->connection($level);
        $committed = false;
        $connection->expects($this->once())->method('transaction')->willReturnCallback(function (Closure $callback) use ($connection, &$level, &$committed): void {
            $level = 1;
            $callback($connection);
            $committed = true;
        });
        $reads = 0;
        $calls = 0;
        $read = function () use (&$reads): array {
            return ++$reads < 3 ? $this->manifest() : [];
        };
        $stage = function () use (&$calls): void {
            $calls++;
        };
        $this->rejects(fn () => IntegrationMigrationTransaction::execute($this->plan(), $connection, $read, $stage, $stage, $stage));
        $this->assertSame(3, $reads);
        $this->assertSame(3, $calls);
        $this->assertFalse($committed);
    }

    private function connection(int &$level, string $driver = 'pgsql'): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriverName')->willReturn($driver);
        $connection->method('transactionLevel')->willReturnCallback(static function () use (&$level): int {
            return $level;
        });
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');

        return $connection;
    }

    /** @return array<string, string> */
    private function manifest(): array
    {
        return ['2026_11_26_000001_synthetic.php' => str_repeat('a', 64)];
    }

    private function plan(string $operation = 'migrate'): IntegrationRunPlan
    {
        $target = ['host' => '127.0.0.1', 'port' => '55432', 'database' => 'shade_erp_integration_test', 'username' => $operation === 'migrate' ? 'shade_erp_integration_migrator' : 'shade_erp_integration_app'];

        return IntegrationRunPlan::prepare($operation, '1', $target, $target, $this->manifest(), $this->manifest());
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe migration transaction accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Integration migration transaction failed; outcome requires review. Do not retry automatically.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
