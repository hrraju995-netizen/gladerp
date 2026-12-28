<?php

namespace Tests\Unit;

use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\IntegrationRunPlan;

/** Synthetic input validation only; no Laravel boot, PDO, environment or filesystem IO. */
class IntegrationRunPlanTest extends TestCase
{
    public function test_each_operation_uses_its_own_role_and_canonical_migration_order(): void
    {
        foreach (['migrate', 'test'] as $operation) {
            $target = $this->target($operation);
            $manifest = $this->manifest();
            $plan = IntegrationRunPlan::prepare($operation, '1', $target, array_reverse($target, true), array_reverse($manifest, true), $manifest);
            $this->assertSame($operation, $plan->operation);
            $this->assertSame($target['username'], $plan->target['username']);
            $this->assertSame($manifest, $plan->migrations);
            $this->assertSame('shade_erp_integration_test', $plan->target['database']);
        }
    }

    public function test_missing_or_non_exact_opt_in_and_unapproved_operations_are_rejected(): void
    {
        foreach ([null, false, true, 1, '', '0', 'true', ' 1'] as $optIn) {
            $this->rejects(fn () => $this->plan(optIn: $optIn));
        }
        foreach (['', 'fresh', 'migrate:fresh', 'rollback', 'reset', 'seed', 'drop', 'test --configuration=other.xml'] as $operation) {
            $this->rejects(fn () => $this->plan(operation: $operation));
        }
    }

    public function test_unsafe_targets_are_rejected_even_when_both_inputs_match(): void
    {
        foreach ([
            'host' => ['localhost', '::1', '127.0.0.2', '127.0.0.1;port=5432', null],
            'port' => ['5432', '', '055432', '0', '65536', 55432, '55432 ', null],
            'database' => ['shade_erp_test', 'postgres', 'template1', 'production', null],
            'username' => ['shade_erp_test', 'shade_erp_test_admin', 'postgres', 'shade_erp_integration_app', null],
        ] as $key => $values) {
            foreach ($values as $value) {
                $target = array_replace($this->target(), [$key => $value]);
                $this->rejects(fn () => $this->plan(target: $target, approved: $target));
            }
        }
    }

    public function test_role_separation_missing_keys_and_extra_configuration_are_rejected(): void
    {
        $migrationTarget = $this->target();
        $this->rejects(fn () => $this->plan(operation: 'test', target: $migrationTarget, approved: $migrationTarget));
        foreach (array_keys($migrationTarget) as $key) {
            $target = $migrationTarget;
            unset($target[$key]);
            $this->rejects(fn () => $this->plan(target: $target, approved: $target));
        }
        foreach (['url', 'password', 'read', 'write', 'options', 'schema', 'search_path'] as $key) {
            $target = $migrationTarget + [$key => 'synthetic-secret'];
            $this->rejects(fn () => $this->plan(target: $target, approved: $target));
        }
    }

    public function test_a_non_5432_port_must_still_match_the_reviewed_target(): void
    {
        $target = $this->target();
        $approved = array_replace($target, ['port' => '55433']);
        $this->rejects(fn () => $this->plan(target: $target, approved: $approved));
        $plan = $this->plan(target: $approved, approved: $approved);
        $this->assertSame('55433', $plan->target['port']);
    }

    public function test_changed_added_removed_and_empty_migration_sets_are_rejected(): void
    {
        $reviewed = $this->manifest();
        $changed = array_replace($reviewed, [array_key_first($reviewed) => str_repeat('c', 64)]);
        $added = $reviewed + ['2026_11_26_000003_extra.php' => str_repeat('d', 64)];
        $removed = array_slice($reviewed, 1, null, true);
        foreach ([$changed, $added, $removed, []] as $observed) {
            $this->rejects(fn () => $this->plan(observed: $observed, reviewed: $reviewed));
            $this->rejects(fn () => $this->plan(observed: $reviewed, reviewed: $observed));
        }
        $this->rejects(fn () => $this->plan(observed: [], reviewed: []));
    }

    public function test_paths_and_invalid_digests_are_rejected_even_in_matching_manifests(): void
    {
        foreach (['../2026_11_26_000001_first.php', 'C:\\temp\\first.php', '.env.testing', '2026_11_26_000001_first.php:stream', '2026_11_26_000001_first.php'."\n"] as $filename) {
            $manifest = [$filename => str_repeat('a', 64)];
            $this->rejects(fn () => $this->plan(observed: $manifest, reviewed: $manifest));
        }
        foreach (['', str_repeat('A', 64), str_repeat('a', 63), null, []] as $digest) {
            $manifest = ['2026_11_26_000001_first.php' => $digest];
            $this->rejects(fn () => $this->plan(observed: $manifest, reviewed: $manifest));
        }
    }

    /** @return array{host: string, port: string, database: string, username: string} */
    private function target(string $operation = 'migrate'): array
    {
        return [
            'host' => '127.0.0.1',
            'port' => '55432',
            'database' => 'shade_erp_integration_test',
            'username' => $operation === 'test' ? 'shade_erp_integration_app' : 'shade_erp_integration_migrator',
        ];
    }

    /** @return array<string, string> */
    private function manifest(): array
    {
        return [
            '2026_11_26_000001_first.php' => str_repeat('a', 64),
            '2026_11_26_000002_second.php' => str_repeat('b', 64),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $target
     * @param  array<string, mixed>|null  $approved
     * @param  array<string, mixed>|null  $observed
     * @param  array<string, mixed>|null  $reviewed
     */
    private function plan(
        string $operation = 'migrate',
        mixed $optIn = '1',
        ?array $target = null,
        ?array $approved = null,
        ?array $observed = null,
        ?array $reviewed = null,
    ): IntegrationRunPlan {
        return IntegrationRunPlan::prepare($operation, $optIn, $target ?? $this->target(), $approved ?? $this->target(), $observed ?? $this->manifest(), $reviewed ?? $this->manifest());
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe integration run plan accepted.');
        } catch (DomainException $exception) {
            $this->assertSame('Integration run plan rejected.', $exception->getMessage());
        }
    }
}
