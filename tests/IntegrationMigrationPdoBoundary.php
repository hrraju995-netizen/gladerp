<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Pins an already established handle without resolving lazy PDO connections.
 * Detects state changes at checkpoints; cannot undo an earlier raw-PDO commit or
 * revoke retained handles. Infrastructure and connection provenance are external.
 */
final readonly class IntegrationMigrationPdoBoundary
{
    private function __construct(private Connection $connection, private PDO $pdo) {}

    public static function capture(Connection $connection): self
    {
        try {
            $pdo = $connection->getRawPdo();
            if (! $pdo instanceof PDO) {
                self::reject();
            }
            $boundary = new self($connection, $pdo);
            $boundary->assertState(false);

            return $boundary;
        } catch (Throwable) {
            self::reject();
        }
    }

    public function assertState(bool $insideTransaction): void
    {
        try {
            if ($this->connection->getRawPdo() !== $this->pdo
                || $this->connection->getRawReadPdo() !== null
                || $this->connection->hasDirectConnection()
                || $this->connection->transactionLevel() !== ($insideTransaction ? 1 : 0)
                || $this->pdo->inTransaction() !== $insideTransaction
            ) {
                self::reject();
            }
        } catch (Throwable) {
            self::reject();
        }
    }

    private static function reject(): never
    {
        throw new RuntimeException('Integration migration PDO state rejected; outcome requires review.');
    }
}
