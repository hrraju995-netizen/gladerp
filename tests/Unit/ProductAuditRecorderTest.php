<?php

namespace Tests\Unit;

use App\ProductAuditRecorder;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ProductAuditRecorderTest extends TestCase
{
    public function test_creation_and_rename_write_only_the_allowed_event_fields(): void
    {
        foreach (['created', 'name_updated', 'deactivated', 'details_updated'] as $action) {
            $before = $action === 'created' ? null : $this->snapshot();
            $after = match ($action) {
                'created' => $this->snapshot(),
                'name_updated' => $this->snapshot(['name' => 'Changed', 'version' => 2]),
                'deactivated' => $this->snapshot(['is_active' => false, 'version' => 2]),
                'details_updated' => $this->snapshot(['category_id' => '42', 'brand_id' => '9007199254740993', 'version' => 2]),
            };
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(1);
            $query = $this->createMock(Builder::class);
            $connection->expects($this->once())->method('table')->with('product_audit_events')->willReturn($query);
            $query->expects($this->once())->method('insert')->willReturnCallback(function (array $row) use ($action, $before, $after): bool {
                $this->assertSame(['product_id', 'actor_id', 'action', 'after_version', 'before_values', 'after_values', 'occurred_at'], array_keys($row));
                $this->assertSame(7, $row['product_id']);
                $this->assertSame(9, $row['actor_id']);
                $this->assertSame($action, $row['action']);
                $this->assertSame($after['version'], $row['after_version']);
                $this->assertSame($after, json_decode($row['after_values'], true, 512, JSON_THROW_ON_ERROR));
                $this->assertSame($before, $row['before_values'] === null ? null : json_decode($row['before_values'], true, 512, JSON_THROW_ON_ERROR));
                $this->assertStringEndsWith('+00:00', $row['occurred_at']);

                return true;
            });

            (new ProductAuditRecorder($connection))->record(7, 9, $action, $before, $after);
        }
    }

    public function test_missing_transaction_rejects_before_any_query(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->never())->method('table');
        $this->expectExceptionMessage('Product audit could not be recorded.');
        (new ProductAuditRecorder($connection))->record(7, 9, 'created', null, $this->snapshot());
    }

    public function test_invalid_actors_transitions_and_extra_fields_are_rejected_before_any_query(): void
    {
        foreach ([
            [9, 'details_updated', $this->snapshot(), $this->snapshot(['name' => 'Only name', 'version' => 2])],
            [9, 'details_updated', $this->snapshot(), $this->snapshot(['category_id' => '1', 'version' => 2, 'is_active' => false])],
            [9, 'name_updated', $this->snapshot(), $this->snapshot(['category_id' => '1', 'name' => 'Changed', 'version' => 2])],
            [9, 'deactivated', $this->snapshot(), $this->snapshot(['category_id' => '1', 'is_active' => false, 'version' => 2])],
            [9, 'created', null, $this->snapshot(['category_id' => 42])],
            [9, 'created', null, $this->snapshot(['brand_id' => '9223372036854775808'])],
            [0, 'created', null, $this->snapshot()],
            [9, 'deleted', $this->snapshot(), $this->snapshot()],
            [9, 'created', null, $this->snapshot(['version' => 2])],
            [9, 'name_updated', null, $this->snapshot()],
            [9, 'name_updated', $this->snapshot(), $this->snapshot(['version' => 2])],
            [9, 'name_updated', $this->snapshot(), $this->snapshot(['code' => 'other', 'name' => 'Changed', 'version' => 2])],
            [9, 'name_updated', $this->snapshot(), $this->snapshot(['unit' => 'other', 'name' => 'Changed', 'version' => 2])],
            [9, 'created', null, $this->snapshot(['unexpected_private_field' => 'synthetic'])],
            [9, 'created', null, $this->snapshot(['is_active' => false])],
            [9, 'created', null, $this->snapshot(['is_active' => null])],
            [9, 'deactivated', $this->snapshot(), $this->snapshot(['is_active' => false])],
            [9, 'deactivated', $this->snapshot(), $this->snapshot(['is_active' => false, 'name' => 'Changed', 'version' => 2])],
            [9, 'deactivated', $this->snapshot(), $this->snapshot(['is_active' => false, 'code' => 'Changed', 'version' => 2])],
            [9, 'deactivated', $this->snapshot(), $this->snapshot(['is_active' => false, 'unit' => 'Changed', 'version' => 2])],
            [9, 'deactivated', $this->snapshot(['is_active' => false]), $this->snapshot(['is_active' => false, 'version' => 2])],
            [9, 'name_updated', $this->snapshot(['is_active' => false]), $this->snapshot(['is_active' => false, 'name' => 'Changed', 'version' => 2])],
            [9, 'name_updated', $this->snapshot(), $this->snapshot(['is_active' => false, 'name' => 'Changed', 'version' => 2])],
        ] as [$actor, $action, $before, $after]) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(1);
            $connection->expects($this->never())->method('table');
            try {
                (new ProductAuditRecorder($connection))->record(7, $actor, $action, $before, $after);
                $this->fail('Invalid audit event was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Product audit could not be recorded.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    public function test_false_insert_and_database_exception_propagate_sanitized_failure(): void
    {
        foreach ([false, true] as $throws) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(1);
            $query = $this->createMock(Builder::class);
            $connection->expects($this->once())->method('table')->willReturn($query);
            $insert = $query->expects($this->once())->method('insert');
            if ($throws) {
                $insert->willThrowException(new RuntimeException('Synthetic private database error.'));
            } else {
                $insert->willReturn(false);
            }
            try {
                (new ProductAuditRecorder($connection))->record(7, 9, 'created', null, $this->snapshot());
                $this->fail('Audit failure was ignored.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Product audit could not be recorded.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    /** @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function snapshot(array $changes = []): array
    {
        return array_replace(['code' => 'DEMO', 'name' => 'Synthetic', 'unit' => 'piece', 'version' => 1, 'is_active' => true, 'category_id' => null, 'brand_id' => null], $changes);
    }
}
