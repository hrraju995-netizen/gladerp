<?php

declare(strict_types=1);

namespace Tests;

use DomainException;

/** Validates observations, not their provenance, infrastructure approval or role ACLs. */
final class IntegrationMigrationSession
{
    /** @param array<string, mixed> $observed */
    public static function validate(IntegrationRunPlan $plan, array $observed, bool $ownerSelected): void
    {
        $version = $observed['server_version_num'] ?? null;
        if (! is_string($version) || preg_match('/^16[0-9]{4}$/D', $version) !== 1) {
            throw new DomainException('Integration migration session rejected.');
        }
        $expected = [
            'database_name' => $plan->target['database'],
            'login_role' => 'shade_erp_integration_migrator',
            'effective_role' => $ownerSelected ? 'shade_erp_integration_owner' : 'shade_erp_integration_migrator',
            'host' => $plan->target['host'],
            'port' => $plan->target['port'],
            'timezone' => 'Asia/Dhaka',
            'encoding' => 'UTF8',
            'search_path' => 'public',
            'read_only' => 'off',
            'owner_role' => 'shade_erp_integration_owner',
            'server_version_num' => $version,
        ];
        ksort($expected);
        ksort($observed);
        if ($plan->operation !== 'migrate' || $observed !== $expected) {
            throw new DomainException('Integration migration session rejected.');
        }
    }
}
