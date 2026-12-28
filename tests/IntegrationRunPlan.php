<?php

declare(strict_types=1);

namespace Tests;

use DomainException;

/**
 * Offline input validation for a future, separately authorized integration runner.
 * This value object neither establishes approval provenance nor verifies a server.
 * No environment files, credentials, connections, migrations or processes are opened.
 */
final readonly class IntegrationRunPlan
{
    /**
     * @param  array{host: string, port: string, database: string, username: string}  $target
     * @param  array<string, string>  $migrations
     */
    private function __construct(
        public string $operation,
        public array $target,
        public array $migrations,
    ) {}

    /**
     * All arguments must eventually come from independently reviewed runner inputs.
     * A caller supplying matching arrays is not infrastructure or execution approval.
     * The reserved role/database names are a proposed contract, not provisioned resources.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $approvedTarget
     * @param  array<string, mixed>  $observedMigrations
     * @param  array<string, mixed>  $reviewedMigrations
     */
    public static function prepare(
        string $operation,
        mixed $optIn,
        array $target,
        array $approvedTarget,
        array $observedMigrations,
        array $reviewedMigrations,
    ): self {
        if ($optIn !== '1' || ! in_array($operation, ['migrate', 'test'], true)) {
            self::reject();
        }

        self::validateTarget($target, $operation);
        self::validateTarget($approvedTarget, $operation);
        ksort($target);
        ksort($approvedTarget);
        if ($target !== $approvedTarget) {
            self::reject();
        }

        self::validateManifest($observedMigrations);
        self::validateManifest($reviewedMigrations);
        ksort($observedMigrations, SORT_STRING);
        ksort($reviewedMigrations, SORT_STRING);
        if ($observedMigrations !== $reviewedMigrations) {
            self::reject();
        }

        return new self($operation, $target, $observedMigrations);
    }

    /** @param array<string, mixed> $target */
    private static function validateTarget(array $target, string $operation): void
    {
        $keys = array_keys($target);
        sort($keys);
        if ($keys !== ['database', 'host', 'port', 'username']
            || $target['host'] !== '127.0.0.1'
            || ! is_string($target['port'])
            || preg_match('/^[1-9][0-9]{0,4}$/D', $target['port']) !== 1
            || (int) $target['port'] > 65535
            || $target['port'] === '5432'
            || $target['database'] !== 'shade_erp_integration_test'
            || $target['username'] !== match ($operation) {
                'migrate' => 'shade_erp_integration_migrator',
                'test' => 'shade_erp_integration_app',
            }
        ) {
            self::reject();
        }
    }

    /** @param array<string, mixed> $manifest */
    private static function validateManifest(array $manifest): void
    {
        if ($manifest === []) {
            self::reject();
        }

        foreach ($manifest as $filename => $digest) {
            if (! is_string($filename)
                || preg_match('/^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+\.php$/D', $filename) !== 1
                || ! is_string($digest)
                || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1
            ) {
                self::reject();
            }
        }
    }

    /** Never include caller-supplied configuration or values in diagnostic text. */
    private static function reject(): never
    {
        throw new DomainException('Integration run plan rejected.');
    }
}
