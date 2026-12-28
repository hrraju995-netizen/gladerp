<?php

namespace Tests\Unit;

use App\AdministratorProvisioning;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AdministratorProvisioningTest extends TestCase
{
    public function test_invalid_private_requests_reject_before_connection_use(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactionLevel');
        $connection->expects($this->never())->method('transaction');
        $service = new AdministratorProvisioning($connection);
        foreach ([[0, 'bootstrap', 0, 'OP-1', 'APP-1'], [true, 'grant', 1, 'OP-1', 'APP-1'],
            [7, 'grant', 1.5, 'OP-1', 'APP-1'], [7, 'wildcard', 0, 'OP-1', 'APP-1'],
            [7, 'bootstrap', -1, 'OP-1', 'APP-1'], [7, 'grant', 1, '', 'APP-1'],
            [7, 'revoke', 1, 'OP-1', "invalid\nreference"]] as $arguments) {
            try {
                $service->apply(...$arguments);
                $this->fail('Invalid provisioning request accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid private provisioning request.', $exception->getMessage());
            }
        }
    }

    public function test_nested_transaction_is_rejected_without_writes(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $this->expectExceptionMessage('Administrator access change was not confirmed.');
        (new AdministratorProvisioning($connection))->apply(7, 'bootstrap', 0, 'OP-1', 'APP-1');
    }

    public function test_missing_or_consumed_bootstrap_marker_cannot_reach_account_mutations(): void
    {
        foreach ([null, (object) ['id' => 1, 'bootstrapped_user_id' => 9]] as $state) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(0);
            $connection->expects($this->once())->method('transaction')->willReturnCallback(function (callable $callback, int $attempts): mixed {
                $this->assertSame(1, $attempts);

                return $callback();
            });
            $query = $this->createMock(Builder::class);
            $connection->expects($this->once())->method('table')->with('administrator_provisioning_state')->willReturn($query);
            $query->expects($this->once())->method('where')->with('id', 1)->willReturnSelf();
            $query->expects($this->once())->method('lockForUpdate')->willReturnSelf();
            $query->expects($this->once())->method('first')->willReturn($state);
            $query->expects($this->never())->method('insert');
            $query->expects($this->never())->method('update');
            try {
                (new AdministratorProvisioning($connection))->apply(7, 'bootstrap', 0, 'OP-1', 'APP-1');
                $this->fail('Unavailable bootstrap accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Administrator access change was not confirmed.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }
}
