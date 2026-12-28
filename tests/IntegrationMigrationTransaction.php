<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * Transaction component, not a runnable or authorized migration harness.
 * The future harness must verify infrastructure, session identity and privileges
 * before supplying a connection. All callbacks are trusted harness code, not input.
 * They must use this same connection and must never commit, reconnect or run DDL
 * outside PostgreSQL transactions. This class is not a PHP or SQL sandbox.
 */
final class IntegrationMigrationTransaction
{
    /**
     * Repository creation, migration execution/history and postconditions share one
     * outer transaction. No retries: a commit failure can have an unknown outcome.
     *
     * @param  Closure(): array<string, string>  $readManifest
     * @param  Closure(Connection): void  $prepareRepository
     * @param  Closure(Connection): void  $runMigrations
     * @param  Closure(Connection): void  $verifyResult
     */
    public static function execute(
        IntegrationRunPlan $plan,
        Connection $connection,
        Closure $readManifest,
        Closure $prepareRepository,
        Closure $runMigrations,
        Closure $verifyResult,
    ): void {
        try {
            if ($plan->operation !== 'migrate'
                || $connection->getDriverName() !== 'pgsql'
                || $connection->transactionLevel() !== 0
            ) {
                self::reject();
            }

            IntegrationMigrationManifest::compare($readManifest(), $plan->migrations);

            $connection->transaction(function (Connection $active) use ($connection, $plan, $readManifest, $prepareRepository, $runMigrations, $verifyResult): void {
                if ($active !== $connection) {
                    self::reject();
                }
                self::assertOuterTransaction($active);
                IntegrationMigrationManifest::compare($readManifest(), $plan->migrations);

                foreach ([$prepareRepository, $runMigrations, $verifyResult] as $stage) {
                    $stage($active);
                    self::assertOuterTransaction($active);
                }

                IntegrationMigrationManifest::compare($readManifest(), $plan->migrations);
            }, 1);

            if ($connection->transactionLevel() !== 0) {
                self::reject();
            }
        } catch (Throwable) {
            self::reject();
        }
    }

    private static function assertOuterTransaction(Connection $connection): void
    {
        if ($connection->transactionLevel() !== 1) {
            self::reject();
        }
    }

    /** No exception chain: underlying errors may contain connection information. */
    private static function reject(): never
    {
        throw new RuntimeException('Integration migration transaction failed; outcome requires review. Do not retry automatically.');
    }
}
