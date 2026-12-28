<?php

namespace Tests\Unit;

use Closure;
use DomainException;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;
use Tests\IntegrationMigrationResolver;
use Tests\IntegrationMigrationSession;
use Tests\IntegrationRunPlan;

/** Synthetic observations and mocked connections only; no server identity proof. */
class IntegrationMigrationTargetTest extends TestCase
{
    public function test_login_and_owner_phases_require_different_effective_roles(): void
    {
        foreach ([false, true] as $ownerSelected) {
            $observed = $this->observed($ownerSelected);
            IntegrationMigrationSession::validate($this->plan(), array_reverse($observed, true), $ownerSelected);
            $this->addToAssertionCount(1);
            $this->rejects(fn () => IntegrationMigrationSession::validate($this->plan(), $observed, ! $ownerSelected));
        }
    }

    public function test_every_identity_field_is_required_and_strictly_matched(): void
    {
        foreach ([false, true] as $ownerSelected) {
            foreach (array_keys($this->observed($ownerSelected)) as $key) {
                foreach ([null, '', 'unexpected', 55432] as $value) {
                    $observed = array_replace($this->observed($ownerSelected), [$key => $value]);
                    $this->rejects(fn () => IntegrationMigrationSession::validate($this->plan(), $observed, $ownerSelected));
                }
                $observed = $this->observed($ownerSelected);
                unset($observed[$key]);
                $this->rejects(fn () => IntegrationMigrationSession::validate($this->plan(), $observed, $ownerSelected));
            }
        }
    }

    public function test_connectivity_database_production_port_and_role_substitution_are_rejected(): void
    {
        foreach ([
            ['database_name' => 'shade_erp_test'],
            ['port' => '5432'],
            ['host' => 'localhost'],
            ['login_role' => 'shade_erp_test_admin'],
            ['login_role' => 'shade_erp_integration_app'],
            ['owner_role' => 'shade_erp_integration_migrator'],
            ['search_path' => '"$user", public'],
            ['read_only' => 'on'],
            ['server_version_num' => '170000'],
        ] as $change) {
            $observed = array_replace($this->observed(false), $change);
            $this->rejects(fn () => IntegrationMigrationSession::validate($this->plan(), $observed, false));
        }
    }

    public function test_extra_observations_and_test_operation_are_rejected(): void
    {
        $this->rejects(fn () => IntegrationMigrationSession::validate($this->plan(), $this->observed(false) + ['extra' => 'synthetic'], false));
        $this->rejects(fn () => IntegrationMigrationSession::validate($this->plan('test'), $this->observed(false), false));
    }

    public function test_resolver_returns_only_supplied_connection_without_pdo_resolution(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $resolver = new IntegrationMigrationResolver($connection);
        $this->assertSame($connection, $resolver->connection());
        $this->assertSame($connection, $resolver->connection(IntegrationMigrationResolver::NAME));
        $resolver->setDefaultConnection(IntegrationMigrationResolver::NAME);
        $this->assertSame(IntegrationMigrationResolver::NAME, $resolver->getDefaultConnection());
        foreach (['', 'pgsql', 'production', 'shade_integration_migration::read', 'shade_integration_migration::write', 'shade_integration_migration::direct', [], false] as $name) {
            foreach ([fn () => $resolver->connection($name), fn () => $resolver->setDefaultConnection($name)] as $operation) {
                $this->rejects($operation, 'Integration migration connection rejected.');
                $this->assertSame($connection, $resolver->connection());
                $this->assertSame(IntegrationMigrationResolver::NAME, $resolver->getDefaultConnection());
            }
        }
        $this->rejects(fn () => $resolver->setDefaultConnection(null), 'Integration migration connection rejected.');
    }

    /** @return array<string, string> */
    private function observed(bool $ownerSelected): array
    {
        return [
            'database_name' => 'shade_erp_integration_test',
            'login_role' => 'shade_erp_integration_migrator',
            'effective_role' => $ownerSelected ? 'shade_erp_integration_owner' : 'shade_erp_integration_migrator',
            'host' => '127.0.0.1', 'port' => '55432', 'timezone' => 'Asia/Dhaka',
            'encoding' => 'UTF8', 'search_path' => 'public', 'read_only' => 'off',
            'owner_role' => 'shade_erp_integration_owner',
            'server_version_num' => '160014',
        ];
    }

    private function plan(string $operation = 'migrate'): IntegrationRunPlan
    {
        $target = [
            'host' => '127.0.0.1', 'port' => '55432', 'database' => 'shade_erp_integration_test',
            'username' => $operation === 'migrate' ? 'shade_erp_integration_migrator' : 'shade_erp_integration_app',
        ];
        $manifest = ['2026_11_26_000001_synthetic.php' => str_repeat('a', 64)];

        return IntegrationRunPlan::prepare($operation, '1', $target, $target, $manifest, $manifest);
    }

    private function rejects(Closure $operation, string $message = 'Integration migration session rejected.'): void
    {
        try {
            $operation();
            $this->fail('Unexpected integration target accepted.');
        } catch (DomainException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
