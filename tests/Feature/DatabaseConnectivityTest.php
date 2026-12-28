<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\RequiresEnvironmentVariable;
use Tests\TestCase;

#[RequiresEnvironmentVariable('SHADE_ERP_RUN_DB_TESTS', '1')]
final class DatabaseConnectivityTest extends TestCase
{
    /**
     * Connectivity and session timezone only; this is not infrastructure acceptance.
     * Before execution, independently approve the isolated instance and restricted role.
     * Actual database, login/effective roles and server endpoint identity still need
     * approved expected values and exact probes before adding identity assertions.
     * Configuration target checks do not establish those infrastructure facts.
     */
    public function test_testing_connection_uses_postgresql(): void
    {
        $connection = DB::connection('pgsql');

        $this->assertSame('pgsql', $connection->getName());
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame(1, (int) $connection->selectOne('SELECT 1 AS ready')->ready);
        $this->assertSame('Asia/Dhaka', $connection->selectOne('SHOW TIME ZONE')->TimeZone);
    }
}
