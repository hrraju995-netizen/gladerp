<?php

declare(strict_types=1);

namespace Tests;

use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/** No factory, fallback, read/write routing, manager or dynamically added connections. */
final class IntegrationMigrationResolver implements ConnectionResolverInterface
{
    public const NAME = 'shade_integration_migration';

    public function __construct(private readonly Connection $connection) {}

    public function connection(mixed $name = null): Connection
    {
        if ($name !== null && $name !== self::NAME) {
            throw new DomainException('Integration migration connection rejected.');
        }

        return $this->connection;
    }

    public function getDefaultConnection(): string
    {
        return self::NAME;
    }

    public function setDefaultConnection(mixed $name): void
    {
        if ($name !== self::NAME) {
            throw new DomainException('Integration migration connection rejected.');
        }
    }
}
