<?php

namespace Tests\Unit;

use Closure;
use Illuminate\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\IntegrationMigrationPdoBoundary;

/** Synthetic PDO only: parent constructor is never called and no driver is opened. */
class IntegrationMigrationPdoBoundaryTest extends TestCase
{
    public function test_same_handle_supports_idle_active_and_completed_transaction_checkpoints(): void
    {
        $pdo = $this->pdo();
        $raw = $pdo;
        $level = 0;
        $connection = $this->connection($raw, $level);
        $boundary = IntegrationMigrationPdoBoundary::capture($connection);
        $pdo->active = true;
        $level = 1;
        $boundary->assertState(true);
        $pdo->active = false;
        $level = 0;
        $boundary->assertState(false);
        $this->assertSame(3, $pdo->checks);
    }

    public function test_missing_and_lazy_handles_are_rejected_without_resolving_them(): void
    {
        $calls = 0;
        $lazy = function () use (&$calls): never {
            $calls++;
            throw new RuntimeException('Must not resolve PDO.');
        };
        foreach ([null, $lazy] as $raw) {
            $level = 0;
            $connection = $this->connection($raw, $level);
            $this->rejects(fn () => IntegrationMigrationPdoBoundary::capture($connection));
        }
        $this->assertSame(0, $calls);
    }

    public function test_preexisting_transaction_is_rejected_during_capture(): void
    {
        foreach ([[0, true], [1, true]] as [$level, $active]) {
            $pdo = $this->pdo();
            $pdo->active = $active;
            $raw = $pdo;
            $connection = $this->connection($raw, $level);
            $this->rejects(fn () => IntegrationMigrationPdoBoundary::capture($connection));
            $this->assertSame($level === 0 ? 1 : 0, $pdo->checks);
        }
    }

    public function test_replaced_handle_is_rejected_before_inspecting_either_handle_again(): void
    {
        $pdo = $this->pdo();
        $raw = $pdo;
        $level = 0;
        $boundary = IntegrationMigrationPdoBoundary::capture($this->connection($raw, $level));
        $replacement = $this->pdo();
        $raw = $replacement;
        $this->rejects(fn () => $boundary->assertState(false));
        $this->assertSame(1, $pdo->checks);
        $this->assertSame(0, $replacement->checks);
    }

    public function test_laravel_counter_and_pdo_transaction_disagreement_is_rejected(): void
    {
        foreach ([[false, 0, true], [true, 1, false], [true, 2, true], [false, 1, false]] as [$expectedActive, $levelAfter, $pdoAfter]) {
            $pdo = $this->pdo();
            $raw = $pdo;
            $level = 0;
            $boundary = IntegrationMigrationPdoBoundary::capture($this->connection($raw, $level));
            $level = $levelAfter;
            $pdo->active = $pdoAfter;
            $this->rejects(fn () => $boundary->assertState($expectedActive));
        }
    }

    public function test_read_or_direct_route_is_rejected_without_resolving_a_handle(): void
    {
        foreach ([false, true] as $direct) {
            $pdo = $this->pdo();
            $raw = $pdo;
            $level = 0;
            $connection = $this->connection($raw, $level, $direct ? null : $pdo, $direct);
            $this->rejects(fn () => IntegrationMigrationPdoBoundary::capture($connection));
            $this->assertSame(0, $pdo->checks);
        }
    }

    public function test_pdo_state_errors_are_sanitized_without_exception_chaining(): void
    {
        $pdo = $this->pdo();
        $raw = $pdo;
        $level = 0;
        $boundary = IntegrationMigrationPdoBoundary::capture($this->connection($raw, $level));
        $pdo->fail = true;
        $this->rejects(fn () => $boundary->assertState(false));
        $this->assertSame(2, $pdo->checks);
    }

    private function connection(mixed &$raw, int &$level, ?PDO $read = null, bool $direct = false): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getRawPdo')->willReturnCallback(static function () use (&$raw): mixed {
            return $raw;
        });
        $connection->method('getRawReadPdo')->willReturn($read);
        $connection->method('hasDirectConnection')->willReturn($direct);
        $connection->method('transactionLevel')->willReturnCallback(static function () use (&$level): int {
            return $level;
        });
        foreach (['getPdo', 'getReadPdo', 'getDirectPdo', 'reconnect', 'select', 'statement', 'transaction'] as $method) {
            $connection->expects($this->never())->method($method);
        }

        return $connection;
    }

    private function pdo(): MigrationBoundaryPdoDouble
    {
        return new MigrationBoundaryPdoDouble;
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe PDO transaction state accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Integration migration PDO state rejected; outcome requires review.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}

/** No native PDO connection. Only the explicitly overridden method is used. */
final class MigrationBoundaryPdoDouble extends PDO
{
    public bool $active = false;

    public bool $fail = false;

    public int $checks = 0;

    public function __construct()
    {
        $this->checks = 0;
    }

    public function inTransaction(): bool
    {
        $this->checks++;
        if ($this->fail) {
            throw new RuntimeException('Synthetic sensitive state failure.');
        }

        return $this->active;
    }
}
