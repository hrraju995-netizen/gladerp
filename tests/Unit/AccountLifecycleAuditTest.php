<?php

namespace Tests\Unit;

use App\AccountLifecycleAudit;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AccountLifecycleAuditTest extends TestCase
{
    public function test_audit_requires_an_existing_transaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->never())->method('table');

        $this->expectExceptionMessage('Account audit could not be recorded.');
        (new AccountLifecycleAudit($connection))->record(2, 1, 'disabled', 'active', 'disabled', 2);
    }

    public function test_invalid_transition_metadata_is_rejected_without_insertion(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects($this->never())->method('table');
        foreach ([['reactivated', 'pending', 'active', 2], ['disabled', 'active', 'disabled', 0],
            ['created_pending', 'active', 'pending', 1], ['unknown', 'active', 'disabled', 2]] as [$action, $before, $after, $version]) {
            try {
                (new AccountLifecycleAudit($connection))->record(2, 1, $action, $before, $after, $version);
                $this->fail('Invalid audit metadata was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Account audit could not be recorded.', $exception->getMessage());
            }
        }
    }

    public function test_audit_contains_only_fixed_metadata_and_rejects_false_insertion(): void
    {
        foreach ([true, false] as $inserted) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(1);
            $query = $this->createMock(Builder::class);
            $connection->expects($this->once())->method('table')->with('account_lifecycle_audit_events')->willReturn($query);
            $captured = null;
            $query->expects($this->once())->method('insert')->willReturnCallback(function (array $values) use (&$captured, $inserted): bool {
                $captured = $values;

                return $inserted;
            });
            $failed = false;
            try {
                (new AccountLifecycleAudit($connection))->record(2, 1, 'disabled', 'active', 'disabled', 2);
            } catch (RuntimeException) {
                $failed = true;
            }
            $this->assertSame(! $inserted, $failed);
            $this->assertSame(['user_id', 'actor_id', 'action', 'before_state', 'after_state', 'after_access_version', 'occurred_at'], array_keys($captured));
            $this->assertSame('disabled', $captured['after_state']);
            $this->assertSame(2, $captured['after_access_version']);
        }
    }
}
