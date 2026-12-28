<?php

namespace Tests\Unit;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\IntegrationMigrationAdapter;
use Tests\IntegrationMigrationResolver;
use Tests\IntegrationRunPlan;

/** Rejection paths only: no PDO construction, migration loading or Laravel boot. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class IntegrationMigrationAdapterTest extends TestCase
{
    public function test_lazy_pdo_is_rejected_without_resolving_or_installing_facades(): void
    {
        $calls = 0;
        $connection = $this->connection($calls);
        $this->assertNull(Facade::getFacadeApplication());
        $this->assertNull(DB::getFacadeRoot());
        $this->assertNull(Schema::getFacadeRoot());
        $this->rejects($connection);
        $this->assertSame(0, $calls);
        $this->assertNull(DB::getFacadeRoot());
        $this->assertNull(Schema::getFacadeRoot());
    }

    public function test_existing_facade_binding_is_preserved_on_rejection(): void
    {
        $calls = 0;
        $connection = $this->connection($calls);
        $existing = new \stdClass;
        DB::swap($existing);
        try {
            $this->rejects($connection);
            $this->assertSame($existing, DB::getFacadeRoot());
            $this->assertSame(0, $calls);
        } finally {
            DB::clearResolvedInstance();
        }
    }

    private function connection(int &$calls): PostgresConnection
    {
        $config = $this->target() + [
            'driver' => 'pgsql', 'name' => IntegrationMigrationResolver::NAME,
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public',
            'timezone' => 'Asia/Dhaka', 'sslmode' => 'prefer', 'url' => '',
        ];

        return new PostgresConnection(static function () use (&$calls): never {
            $calls++;
            throw new RuntimeException('Synthetic PDO resolution must not happen.');
        }, 'shade_erp_integration_test', '', $config);
    }

    /** @return array{host: string, port: string, database: string, username: string} */
    private function target(): array
    {
        return ['host' => '127.0.0.1', 'port' => '55432', 'database' => 'shade_erp_integration_test', 'username' => 'shade_erp_integration_migrator'];
    }

    private function rejects(PostgresConnection $connection): void
    {
        $manifest = ['2026_11_26_000001_synthetic.php' => str_repeat('a', 64)];
        $plan = IntegrationRunPlan::prepare('migrate', '1', $this->target(), $this->target(), $manifest, $manifest);
        try {
            IntegrationMigrationAdapter::execute($plan, $connection);
            $this->fail('Unsafe adapter input accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Integration migration adapter stopped; outcome requires review. Do not retry automatically.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
