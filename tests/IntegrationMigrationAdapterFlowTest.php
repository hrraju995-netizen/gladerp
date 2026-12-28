<?php

namespace Tests;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Explicit-file suite outside Default. Loads reviewed migration PHP into synthetic
 * PDO only. Verifies PHP orchestration, NOT SQL correctness or PostgreSQL rollback.
 * No native PDO constructor, database driver, Laravel boot or environment loading.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class IntegrationMigrationAdapterFlowTest extends TestCase
{
    public function test_reviewed_batch_and_history_commit_once_and_facades_are_cleaned(): void
    {
        [$plan, $connection, $pdo] = $this->fixture();
        IntegrationMigrationAdapter::execute($plan, $connection);

        $expected = array_map(static fn (string $name): string => substr($name, 0, -4), array_keys($plan->migrations));
        $this->assertSame($expected, array_column($pdo->committedHistory, 'migration'));
        $this->assertSame(array_fill(0, count($expected), 1), array_column($pdo->committedHistory, 'batch'));
        $this->assertSame(1, $pdo->begins);
        $this->assertSame(1, $pdo->commits);
        $this->assertSame(0, $pdo->rollbacks);
        $this->assertSame(1, $pdo->singletonWrites);
        $this->assertSame(1, $pdo->ownerSelections);
        $this->assertSame(1, $pdo->emptyChecks);
        $this->assertGreaterThan(0, $pdo->ddlStatements);
        foreach (['trade_fulfilment_drafts', 'trade_fulfilment_draft_lines', 'trade_fulfilment_draft_events'] as $table) {
            $creates = array_filter($pdo->ddlSql, static fn (string $sql): bool => str_starts_with(strtolower($sql), 'create table "'.$table.'"'));
            $this->assertCount(1, $creates, $table);
        }
        $this->assertStringContainsString('trade_fulfilment_event_valid', implode("\n", $pdo->ddlSql));
        $this->assertSame('begin', $pdo->events[1]);
        $this->assertSame('commit', $pdo->events[array_key_last($pdo->events)]);
        $this->assertSame(count($expected), $pdo->historyAttempts);
        $this->assertSame($pdo, $connection->getRawPdo());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($pdo->inTransaction());
        $this->assertCleanFacades();
    }

    public function test_history_write_failure_rolls_back_without_retry_or_later_migrations(): void
    {
        [$plan, $connection, $pdo] = $this->fixture();
        $pdo->failHistoryAttempt = 3;
        $this->rejects($plan, $connection);
        $this->assertSame(3, $pdo->historyAttempts);
        $this->assertSame(1, $pdo->begins);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame([], $pdo->pendingHistory);
        $this->assertSame([], $pdo->committedHistory);
        $this->assertSame('rollback', $pdo->events[array_key_last($pdo->events)]);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCleanFacades();
    }

    public function test_incomplete_history_readback_prevents_commit(): void
    {
        [$plan, $connection, $pdo] = $this->fixture();
        $pdo->omitLastHistoryRow = true;
        $this->rejects($plan, $connection);
        $this->assertSame(count($plan->migrations), $pdo->historyAttempts);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame([], $pdo->committedHistory);
        $this->assertCleanFacades();
    }

    public function test_session_drift_after_first_history_write_stops_next_migration(): void
    {
        [$plan, $connection, $pdo] = $this->fixture();
        $pdo->driftAfterFirstHistory = true;
        $this->rejects($plan, $connection);
        $this->assertSame(1, $pdo->historyAttempts);
        $this->assertSame(1, $pdo->driftResponses);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame([], $pdo->committedHistory);
        $this->assertCleanFacades();
    }

    public function test_ambiguous_commit_is_reported_without_retry_or_destructive_cleanup(): void
    {
        [$plan, $connection, $pdo] = $this->fixture();
        $pdo->failAfterCommit = true;
        $this->rejects($plan, $connection);
        $this->assertSame(1, $pdo->begins);
        $this->assertSame(1, $pdo->commits);
        $this->assertSame(0, $pdo->rollbacks);
        $this->assertCount(count($plan->migrations), $pdo->committedHistory);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame('commit', $pdo->events[array_key_last($pdo->events)]);
        $this->assertCleanFacades();
    }

    public function test_nonempty_target_stops_before_repository_or_migration_ddl(): void
    {
        [$plan, $connection, $pdo] = $this->fixture();
        $pdo->unexpectedObjects = '1';
        $this->rejects($plan, $connection);
        $this->assertSame(0, $pdo->ddlStatements);
        $this->assertSame(0, $pdo->historyAttempts);
        $this->assertSame(1, $pdo->emptyChecks);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertCleanFacades();
    }

    /** @return array{IntegrationRunPlan, PostgresConnection, MigrationFlowPdoDouble} */
    private function fixture(): array
    {
        $this->assertCleanFacades();
        $manifest = IntegrationMigrationManifest::verifyProject();
        $target = ['host' => '127.0.0.1', 'port' => '55432', 'database' => 'shade_erp_integration_test', 'username' => 'shade_erp_integration_migrator'];
        $plan = IntegrationRunPlan::prepare('migrate', '1', $target, $target, $manifest, $manifest);
        $pdo = new MigrationFlowPdoDouble;
        $connection = new PostgresConnection($pdo, $target['database'], '', $target + [
            'driver' => 'pgsql', 'name' => IntegrationMigrationResolver::NAME,
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public',
            'timezone' => 'Asia/Dhaka', 'sslmode' => 'prefer', 'url' => '',
        ]);

        return [$plan, $connection, $pdo];
    }

    private function assertCleanFacades(): void
    {
        $this->assertNull(Facade::getFacadeApplication());
        $this->assertNull(DB::getFacadeRoot());
        $this->assertNull(Schema::getFacadeRoot());
    }

    private function rejects(IntegrationRunPlan $plan, PostgresConnection $connection): void
    {
        try {
            IntegrationMigrationAdapter::execute($plan, $connection);
            $this->fail('Adapter should have stopped.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Integration migration adapter stopped; outcome requires review. Do not retry automatically.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}

/**
 * In-memory orchestration recorder. DDL is recorded, never parsed or executed.
 * No native PDO method is delegated to. Unsupported operations fail in the fixture.
 */
final class MigrationFlowPdoDouble extends PDO
{
    public bool $active = false;

    public bool $owner = false;

    public bool $omitLastHistoryRow = false;

    public bool $driftAfterFirstHistory = false;

    public bool $failAfterCommit = false;

    public int $failHistoryAttempt = 0;

    public int $begins = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public int $ddlStatements = 0;

    public int $singletonWrites = 0;

    public int $ownerSelections = 0;

    public int $historyAttempts = 0;

    public int $emptyChecks = 0;

    public int $driftResponses = 0;

    public string $unexpectedObjects = '0';

    /** @var list<string> */
    public array $events = [];

    /** @var list<string> */
    public array $ddlSql = [];

    /** @var list<array{migration: string, batch: int}> */
    public array $pendingHistory = [];

    /** @var list<array{migration: string, batch: int}> */
    public array $committedHistory = [];

    public function __construct()
    {
        $this->active = false;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($options !== []) {
            throw new RuntimeException('Unexpected synthetic statement options.');
        }

        return new MigrationFlowStatementDouble($this, $query);
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        if ($this->active) {
            throw new RuntimeException('Unexpected nested synthetic transaction.');
        }
        $this->begins++;
        $this->events[] = 'begin';
        $this->active = true;

        return true;
    }

    public function commit(): bool
    {
        $this->requireOwnerTransaction();
        $this->commits++;
        $this->committedHistory = $this->pendingHistory;
        $this->active = false;
        $this->owner = false;
        $this->events[] = 'commit';
        if ($this->failAfterCommit) {
            throw new RuntimeException('Synthetic commit acknowledgement failure.');
        }

        return true;
    }

    public function rollBack(): bool
    {
        if (! $this->active) {
            throw new RuntimeException('Unexpected synthetic rollback.');
        }
        $this->rollbacks++;
        $this->pendingHistory = [];
        $this->active = false;
        $this->owner = false;
        $this->events[] = 'rollback';

        return true;
    }

    /**
     * @param  list<mixed>  $bindings
     * @return list<object>
     */
    public function record(string $sql, array $bindings): array
    {
        $normalized = strtolower(trim($sql));
        if (str_starts_with($normalized, 'select current_database() as database_name')) {
            $this->events[] = 'identity';
            $drift = $this->driftAfterFirstHistory && $this->historyAttempts > 0;
            if ($drift) {
                $this->driftResponses++;
            }

            return [(object) [
                'database_name' => $drift ? 'unexpected' : 'shade_erp_integration_test',
                'login_role' => 'shade_erp_integration_migrator',
                'effective_role' => $this->owner ? 'shade_erp_integration_owner' : 'shade_erp_integration_migrator',
                'host' => '127.0.0.1', 'port' => '55432', 'timezone' => 'Asia/Dhaka',
                'encoding' => 'UTF8', 'search_path' => 'public', 'read_only' => 'off',
                'server_version_num' => '160014', 'owner_role' => 'shade_erp_integration_owner',
            ]];
        }
        if ($sql === 'SET LOCAL ROLE shade_erp_integration_owner' && $this->active && ! $this->owner) {
            $this->owner = true;
            $this->ownerSelections++;

            return [];
        }
        $this->requireOwnerTransaction();
        if (str_ends_with($normalized, 'as unexpected_objects')) {
            $this->emptyChecks++;

            return [(object) ['unexpected_objects' => $this->unexpectedObjects]];
        }
        if ($sql === "select exists (select 1 from pg_class c, pg_namespace n where n.nspname = current_schema() and c.relname = 'migrations' and c.relkind in ('r', 'p') and n.oid = c.relnamespace)") {
            return [(object) ['exists' => false]];
        }
        if ($sql === 'insert into "migrations" ("migration", "batch") values (?, ?)') {
            $this->historyAttempts++;
            if ($this->historyAttempts === $this->failHistoryAttempt) {
                throw new RuntimeException('Synthetic history write failure.');
            }
            if (count($bindings) !== 2 || ! is_string($bindings[0]) || $bindings[1] !== 1) {
                throw new RuntimeException('Unexpected synthetic history bindings.');
            }
            $this->pendingHistory[] = ['migration' => $bindings[0], 'batch' => $bindings[1]];
            $this->events[] = 'history:'.$bindings[0];

            return [];
        }
        if (in_array($sql, [
            'select "migration" from "migrations" order by "batch" asc, "migration" asc',
            'select "batch", "migration" from "migrations" order by "batch" asc, "migration" asc',
        ], true)) {
            $rows = $this->omitLastHistoryRow ? array_slice($this->pendingHistory, 0, -1) : $this->pendingHistory;

            return array_map(static fn (array $row): object => (object) $row, $rows);
        }
        if ($sql === 'insert into "administrator_provisioning_state" ("id", "bootstrapped_user_id") values (?, ?)'
            && $bindings === [1, null]
        ) {
            $this->singletonWrites++;

            return [];
        }
        foreach (['create table ', 'alter table ', 'create unique index ', 'create index '] as $prefix) {
            if (str_starts_with($normalized, $prefix) && $bindings === []) {
                $this->ddlStatements++;
                $this->ddlSql[] = $sql;
                $this->events[] = 'ddl';

                return [];
            }
        }

        throw new RuntimeException('Unmodelled synthetic statement.');
    }

    private function requireOwnerTransaction(): void
    {
        if (! $this->active || ! $this->owner) {
            throw new RuntimeException('Synthetic write escaped owner transaction.');
        }
    }
}

/** Statement data stays in memory; native PDOStatement methods are never called. */
final class MigrationFlowStatementDouble extends PDOStatement
{
    /** @var array<int, mixed> */
    private array $bindings = [];

    /** @var list<object> */
    private array $rows = [];

    public function __construct(private MigrationFlowPdoDouble $pdo, private string $sql) {}

    public function setFetchMode(int $mode, mixed ...$args): bool
    {
        if ($mode !== PDO::FETCH_OBJ || $args !== []) {
            throw new RuntimeException('Unexpected synthetic fetch mode.');
        }

        return true;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        if (! is_int($param) || $param < 1) {
            throw new RuntimeException('Unexpected synthetic binding position.');
        }
        $this->bindings[$param] = $value;

        return true;
    }

    public function execute(?array $params = null): bool
    {
        if ($params !== null) {
            throw new RuntimeException('Unexpected synthetic execution arguments.');
        }
        ksort($this->bindings);
        $this->rows = $this->pdo->record($this->sql, array_values($this->bindings));

        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode !== PDO::FETCH_DEFAULT || $args !== []) {
            throw new RuntimeException('Unexpected synthetic fetch arguments.');
        }

        return $this->rows;
    }
}
