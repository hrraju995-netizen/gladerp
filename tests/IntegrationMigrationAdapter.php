<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Source-only adapter for a future separately approved, clean child process.
 * No CLI registration, credentials loader or connection factory is provided.
 * The caller must establish approved OS/cluster/role evidence BEFORE connecting.
 * Session observations cannot prove cluster isolation, and reviewed PHP is trusted
 * code, not sandboxed code. A failed/ambiguous commit requires manual review.
 * Supply a freshly constructed connection without callbacks/custom grammars in a
 * clean process; this adapter does not audit arbitrary PHP objects or containers.
 * The connection is single-use: its reconnect handler is permanently disabled.
 */
final class IntegrationMigrationAdapter
{
    private const SESSION_SQL = <<<'SQL'
SELECT current_database() AS database_name, session_user::text AS login_role,
       current_user::text AS effective_role, host(inet_server_addr()) AS host,
       inet_server_port()::text AS port, current_setting('TimeZone') AS timezone,
       current_setting('server_encoding') AS encoding,
       current_setting('search_path') AS search_path,
       current_setting('transaction_read_only') AS read_only,
       current_setting('server_version_num') AS server_version_num,
       pg_get_userbyid(datdba)::text AS owner_role
FROM pg_catalog.pg_database WHERE datname = current_database()
SQL;

    public static function execute(IntegrationRunPlan $plan, PostgresConnection $connection): void
    {
        $facadesInstalled = false;
        try {
            if (Facade::getFacadeApplication() !== null
                || DB::getFacadeRoot() !== null || Schema::getFacadeRoot() !== null
                || get_class($connection) !== PostgresConnection::class
                || $plan->operation !== 'migrate'
            ) {
                self::reject();
            }
            self::validateConnection($plan, $connection);
            $pdoBoundary = IntegrationMigrationPdoBoundary::capture($connection);
            $connection->setReconnector(static function (Connection $unused): never {
                self::reject();
            });
            IntegrationMigrationManifest::compare(IntegrationMigrationManifest::verifyProject(), $plan->migrations);
            self::validateSession($plan, $connection, false, $pdoBoundary, false);

            $resolver = new IntegrationMigrationResolver($connection);
            $repository = new DatabaseMigrationRepository($resolver, 'migrations');
            $repository->setSource(IntegrationMigrationResolver::NAME);
            $schema = $connection->getSchemaBuilder();
            $facadesInstalled = true;
            DB::swap($connection);
            Schema::swap($schema);

            IntegrationMigrationTransaction::execute(
                $plan,
                $connection,
                IntegrationMigrationManifest::verifyProject(...),
                static function (Connection $active) use ($plan, $repository, $pdoBoundary): void {
                    self::validateSession($plan, $active, false, $pdoBoundary, true);
                    $active->statement('SET LOCAL ROLE shade_erp_integration_owner');
                    self::validateSession($plan, $active, true, $pdoBoundary, true);
                    self::assertEmptyDatabase($active);
                    $pdoBoundary->assertState(true);
                    if ($repository->getConnection() !== $active || $repository->repositoryExists()) {
                        self::reject();
                    }
                    $pdoBoundary->assertState(true);
                    $repository->createRepository();
                    $pdoBoundary->assertState(true);
                },
                static function (Connection $active) use ($plan, $repository, $pdoBoundary): void {
                    foreach ($plan->migrations as $filename => $digest) {
                        IntegrationMigrationManifest::compare(IntegrationMigrationManifest::verifyProject(), $plan->migrations);
                        self::validateSession($plan, $active, true, $pdoBoundary, true);
                        $path = dirname(__DIR__).'/database/migrations/'.$filename;
                        if (hash_file('sha256', $path) !== $digest) {
                            self::reject();
                        }
                        $migration = require $path;
                        if (! $migration instanceof Migration || $migration->getConnection() !== null
                            || $migration->withinTransaction !== true || ! $migration->shouldRun()
                            || ! method_exists($migration, 'up')
                        ) {
                            self::reject();
                        }
                        $migration->up();
                        $pdoBoundary->assertState(true);
                        if ($active->transactionLevel() !== 1 || DB::getFacadeRoot() !== $active
                            || Schema::getFacadeRoot()?->getConnection() !== $active
                        ) {
                            self::reject();
                        }
                        $repository->log(substr($filename, 0, -4), 1);
                        $pdoBoundary->assertState(true);
                    }
                },
                static function (Connection $active) use ($plan, $repository, $pdoBoundary): void {
                    self::validateSession($plan, $active, true, $pdoBoundary, true);
                    $expected = array_map(static fn (string $name): string => substr($name, 0, -4), array_keys($plan->migrations));
                    if ($repository->getRan() !== $expected
                        || $repository->getMigrationBatches() !== array_fill_keys($expected, 1)
                    ) {
                        self::reject();
                    }
                    $pdoBoundary->assertState(true);
                },
            );
            $pdoBoundary->assertState(false);
        } catch (Throwable) {
            self::reject();
        } finally {
            if ($facadesInstalled) {
                DB::clearResolvedInstance();
                Schema::clearResolvedInstance();
            }
        }
    }

    private static function validateConnection(IntegrationRunPlan $plan, PostgresConnection $connection): void
    {
        $expected = $plan->target + [
            'driver' => 'pgsql', 'name' => IntegrationMigrationResolver::NAME,
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public',
            'timezone' => 'Asia/Dhaka', 'sslmode' => 'prefer', 'url' => '',
        ];
        foreach ($expected as $key => $value) {
            if ($connection->getConfig($key) !== $value) {
                self::reject();
            }
        }
        $keys = array_keys($connection->getConfig());
        if (array_diff($keys, [...array_keys($expected), 'password']) !== []
            || $connection->getDatabaseName() !== $plan->target['database']
            || $connection->getTablePrefix() !== ''
            || $connection->getEventDispatcher() !== null
            || $connection->logging() || $connection->pretending()
            || $connection->transactionLevel() !== 0
            || ! $connection->getRawPdo() instanceof PDO
            || $connection->getRawReadPdo() !== null
            || $connection->hasDirectConnection()
        ) {
            self::reject();
        }
    }

    private static function validateSession(
        IntegrationRunPlan $plan,
        Connection $connection,
        bool $ownerSelected,
        IntegrationMigrationPdoBoundary $pdoBoundary,
        bool $insideTransaction,
    ): void {
        $pdoBoundary->assertState($insideTransaction);
        $row = $connection->selectOne(self::SESSION_SQL, [], false);
        $pdoBoundary->assertState($insideTransaction);
        if (! is_object($row)) {
            self::reject();
        }
        IntegrationMigrationSession::validate($plan, get_object_vars($row), $ownerSelected);
    }

    private static function assertEmptyDatabase(Connection $connection): void
    {
        $row = $connection->selectOne(<<<'SQL'
SELECT (
    (SELECT count(*) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
     WHERE n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg_toast%')
  + (SELECT count(*) FROM pg_catalog.pg_namespace
     WHERE nspname NOT IN ('public', 'pg_catalog', 'information_schema', 'pg_toast'))
  + (SELECT count(*) FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
     WHERE n.nspname NOT IN ('pg_catalog', 'information_schema'))
  + (SELECT count(*) FROM pg_catalog.pg_type t JOIN pg_catalog.pg_namespace n ON n.oid = t.typnamespace
     WHERE n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg_toast%')
  + (SELECT count(*) FROM pg_catalog.pg_event_trigger)
  + (SELECT count(*) FROM pg_catalog.pg_largeobject_metadata)
  + (SELECT count(*) FROM pg_catalog.pg_extension WHERE extname <> 'plpgsql')
)::text AS unexpected_objects
SQL, [], false);
        if (! is_object($row) || ($row->unexpected_objects ?? null) !== '0') {
            self::reject();
        }
    }

    private static function reject(): never
    {
        throw new RuntimeException('Integration migration adapter stopped; outcome requires review. Do not retry automatically.');
    }
}
