<?php

namespace Tests\Unit;

use App\OpeningStockCreateKey;
use App\OpeningStockDocument;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Mocked reservation behavior only; no PostgreSQL lock/concurrency proof. */
class OpeningStockCreateKeyTest extends TestCase
{
    private const KEY = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    public function test_canonical_payload_fingerprint_is_stable_and_changes_with_content_or_actor(): void
    {
        $first = new OpeningStockCreateKey(1, self::KEY, $this->draft());
        $same = new OpeningStockCreateKey(1, self::KEY, $this->draft('1.000000'));
        $changed = new OpeningStockCreateKey(1, self::KEY, $this->draft('2'));
        $otherActor = new OpeningStockCreateKey(2, self::KEY, $this->draft('1', 2));
        $this->assertSame($first->fingerprint, $same->fingerprint);
        $this->assertNotSame($first->fingerprint, $changed->fingerprint);
        $this->assertNotSame($first->fingerprint, $otherActor->fingerprint);
        foreach (['', 'synthetic', strtoupper(self::KEY), 'aaaaaaaa-aaaa-1aaa-8aaa-aaaaaaaaaaaa'] as $invalid) {
            try {
                new OpeningStockCreateKey(1, $invalid, $this->draft());
                $this->fail('Invalid key accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_new_and_identical_completed_reservations_have_distinct_results(): void
    {
        foreach ([true, false] as $fresh) {
            $key = new OpeningStockCreateKey(1, self::KEY, $this->draft());
            $connection = $this->reservation($key, $fresh ? 1 : 0, $key->fingerprint, $fresh ? null : '42');
            $this->assertSame($fresh ? null : 42, $key->reserve($connection));
        }
    }

    public function test_conflicting_payload_and_incomplete_old_reservation_fail_closed(): void
    {
        $key = new OpeningStockCreateKey(1, self::KEY, $this->draft());
        foreach ([[str_repeat('0', 64), '42'], [$key->fingerprint, null], [$key->fingerprint, '0']] as [$hash, $id]) {
            try {
                $key->reserve($this->reservation($key, 0, $hash, $id));
                $this->fail('Unsafe reservation accepted.');
            } catch (DomainException|RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_completion_must_update_exactly_one_matching_uncompleted_reservation(): void
    {
        $key = new OpeningStockCreateKey(1, self::KEY, $this->draft());
        foreach ([1, 0] as $affected) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(1);
            $query = $this->createMock(Builder::class);
            $conditions = [];
            $query->expects($this->exactly(3))->method('where')->willReturnCallback(function (string $field, mixed $value) use (&$conditions, $query): Builder {
                $conditions[$field] = $value;

                return $query;
            });
            $query->expects($this->once())->method('whereNull')->with('document_id')->willReturnSelf();
            $query->expects($this->once())->method('update')->with(['document_id' => 42])->willReturn($affected);
            $connection->expects($this->once())->method('table')->with('opening_stock_create_requests')->willReturn($query);
            try {
                $key->complete($connection, 42);
                $this->assertSame(1, $affected);
            } catch (RuntimeException) {
                $this->assertSame(0, $affected);
            }
            $this->assertSame(['actor_id' => 1, 'request_key' => self::KEY, 'payload_hash' => $key->fingerprint], $conditions);
        }
    }

    public function test_no_transaction_cannot_reserve_or_complete(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->never())->method('table');
        $key = new OpeningStockCreateKey(1, self::KEY, $this->draft());
        foreach ([fn () => $key->reserve($connection), fn () => $key->complete($connection, 42)] as $operation) {
            try {
                $operation();
                $this->fail('Operation outside transaction accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function reservation(OpeningStockCreateKey $key, int $inserted, string $hash, ?string $id): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $query = $this->createMock(Builder::class);
        $query->expects($this->once())->method('insertOrIgnore')->with([
            'actor_id' => 1, 'request_key' => self::KEY, 'payload_hash' => $key->fingerprint, 'document_id' => null,
        ])->willReturn($inserted);
        $query->expects($this->once())->method('useWritePdo')->willReturnSelf();
        $conditions = [];
        $query->expects($this->exactly(2))->method('where')->willReturnCallback(function (string $field, mixed $value) use (&$conditions, $query): Builder {
            $conditions[$field] = $value;

            return $query;
        });
        $query->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $query->expects($this->once())->method('first')->with(['payload_hash', 'document_id'])->willReturnCallback(function () use (&$conditions, $hash, $id): object {
            $this->assertSame(['actor_id' => 1, 'request_key' => self::KEY], $conditions);

            return (object) ['payload_hash' => $hash, 'document_id' => $id];
        });
        $query->expects($this->never())->method('insertGetId');
        $query->expects($this->never())->method('update');
        $connection->expects($this->exactly(2))->method('table')->with('opening_stock_create_requests')->willReturn($query);

        return $connection;
    }

    private function draft(string $quantity = '1', int $actor = 1): OpeningStockDocument
    {
        return OpeningStockDocument::draft($actor, 2, '2026-07-01', 'Synthetic evidence', [['product_id' => 7, 'quantity' => $quantity]]);
    }
}
