<?php

namespace Tests\Unit;

use App\Models\User;
use App\UserAccountWorkflow;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UserAccountWorkflowTest extends TestCase
{
    public function test_invalid_details_are_rejected_before_hashing_or_database_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactionLevel');
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $hashing = $this->createMock(HashManager::class);
        $hashing->expects($this->never())->method('getDefaultDriver');
        $workflow = new UserAccountWorkflow($connection, $this->createMock(Gate::class), $hashing);

        foreach ([[0, 'Example', 'person@example.invalid'], [1, ' ', 'person@example.invalid'],
            [1, str_repeat('x', 256), 'person@example.invalid'], [1, "name\0", 'person@example.invalid'],
            [1, 'Example', 'not-an-email']] as [$actorId, $name, $email]) {
            try {
                $workflow->createPending($actorId, $name, $email);
                $this->fail('Invalid details were accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Account details are invalid.', $exception->getMessage());
            }
        }
    }

    public function test_unconfigured_hashing_prevents_database_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactionLevel');
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('bcrypt');

        $this->expectExceptionMessage('Account creation is not configured.');
        (new UserAccountWorkflow($connection, $this->createMock(Gate::class), $hashing))
            ->createPending(1, 'Example', 'person@example.invalid');
    }

    public function test_missing_or_ineligible_actor_never_reaches_authorization_or_insertion(): void
    {
        foreach ([null, 'pending', 'disabled', 'unknown'] as $state) {
            $connection = $this->connection();
            $read = $this->createMock(Builder::class);
            $read->method('where')->willReturnSelf();
            $read->expects($this->once())->method('lockForUpdate')->willReturnSelf();
            $read->method('first')->willReturn($state === null ? null : (object) ['id' => 1, 'account_state' => $state]);
            $read->expects($this->never())->method('insertGetId');
            $connection->expects($this->once())->method('table')->with('users')->willReturn($read);
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->never())->method('forUser');
            $hashing = $this->hashing();
            $hashing->expects($this->never())->method('driver');

            $this->assertCreationDenied(new UserAccountWorkflow($connection, $gate, $hashing));
        }
    }

    public function test_active_actor_without_permission_cannot_create_an_account(): void
    {
        $connection = $this->connection();
        $read = $this->actorQuery();
        $read->expects($this->never())->method('insertGetId');
        $connection->expects($this->once())->method('table')->with('users')->willReturn($read);
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('create', User::class)
            ->willThrowException(new RuntimeException('Synthetic denial.'));
        $hashing = $this->hashing();
        $hashing->expects($this->never())->method('driver');

        $this->assertCreationDenied(new UserAccountWorkflow($connection, $gate, $hashing));
    }

    public function test_authorized_creation_inserts_only_a_pending_account_and_returns_its_id(): void
    {
        $this->exerciseAuthorizedCreation(false);
    }

    public function test_insert_failure_is_sanitized_and_escapes_the_transaction_callback(): void
    {
        $this->exerciseAuthorizedCreation(true);
    }

    public function test_audit_failure_does_not_return_a_created_account(): void
    {
        $this->exerciseAuthorizedCreation(false, true);
    }

    public function test_locked_actor_authorization_failure_stops_hashing_and_insertion(): void
    {
        $connection = $this->connection();
        $connection->expects($this->once())->method('table')->with('users')->willReturn($this->actorQuery());
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('create', User::class)->willReturn(Response::allow());
        $hashing = $this->hashing();
        $hashing->expects($this->never())->method('driver');
        $calls = 0;
        try {
            (new UserAccountWorkflow($connection, $gate, $hashing))->createPending(1, 'Example User', 'person@example.invalid',
                function (User $actor) use (&$calls): void {
                    $calls++;
                    $this->assertSame(1, $actor->getKey());
                    $this->assertSame('synthetic', $actor->getConnectionName());
                    $this->assertSame('active', $actor->account_state);
                    throw new RuntimeException('Synthetic revoked session.');
                });
            $this->fail('Revoked authorization was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Account could not be created.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertSame(1, $calls);
    }

    public function test_locked_actor_authorization_runs_before_a_successful_insert(): void
    {
        $this->exerciseAuthorizedCreation(false, false, true);
    }

    private function exerciseAuthorizedCreation(bool $failInsert, bool $failAudit = false, bool $checkLockedActor = false): void
    {
        $connection = $this->connection();
        $lockedChecks = 0;
        $write = $this->createMock(Builder::class);
        $write->expects($this->once())->method('insertGetId')->willReturnCallback(function (array $values) use ($failInsert, $checkLockedActor, &$lockedChecks): int {
            $this->assertSame($checkLockedActor ? 1 : 0, $lockedChecks);
            $this->assertSame(['name', 'email', 'password', 'account_state', 'email_verified_at', 'remember_token', 'created_at', 'updated_at'], array_keys($values));
            $this->assertSame('Example User', $values['name']);
            $this->assertSame('person@example.invalid', $values['email']);
            $this->assertSame('synthetic-hash', $values['password']);
            $this->assertSame('pending', $values['account_state']);
            $this->assertNull($values['email_verified_at']);
            $this->assertNull($values['remember_token']);

            if ($failInsert) {
                throw new RuntimeException('Synthetic storage failure.');
            }

            return 42;
        });
        $audit = $this->createMock(Builder::class);
        $audit->expects($failInsert ? $this->never() : $this->once())->method('insert')->with($this->callback(function (array $values): bool {
            return $values['user_id'] === 42 && $values['actor_id'] === 1 && $values['action'] === 'created_pending'
                && $values['before_state'] === null && $values['after_state'] === 'pending'
                && $values['after_access_version'] === 1
                && array_intersect(['password', 'email', 'token'], array_keys($values)) === [];
        }))->willReturn(! $failAudit);
        $connection->expects($this->exactly($failInsert ? 2 : 3))->method('table')->willReturnOnConsecutiveCalls($this->actorQuery(), $write, $audit);
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('forUser')
            ->with($this->callback(fn (User $actor): bool => $actor->getKey() === 1 && $actor->account_state === 'active'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('create', User::class)->willReturn(Response::allow());
        $hasher = $this->createMock(Hasher::class);
        $hasher->expects($this->once())->method('make')->with($this->callback(fn (string $secret): bool => preg_match('/\A[a-f0-9]{64}\z/', $secret) === 1))->willReturn('synthetic-hash');
        $hasher->method('info')->willReturn(['algoName' => 'argon2id']);
        $hashing = $this->hashing();
        $hashing->method('driver')->willReturn($hasher);
        $workflow = new UserAccountWorkflow($connection, $gate, $hashing);

        if ($failInsert || $failAudit) {
            $this->assertCreationDenied($workflow);
        } else {
            $authorization = $checkLockedActor ? function (User $actor) use (&$lockedChecks): void {
                $this->assertSame(1, $actor->getKey());
                $this->assertTrue($actor->exists);
                $lockedChecks++;
            } : null;
            $this->assertSame(42, $workflow->createPending(1, ' Example User ', 'person@example.invalid', $authorization));
            $this->assertSame($checkLockedActor ? 1 : 0, $lockedChecks);
        }
    }

    private function assertCreationDenied(UserAccountWorkflow $workflow): void
    {
        try {
            $workflow->createPending(1, 'Example User', 'person@example.invalid');
            $this->fail('Account creation was unexpectedly allowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Account could not be created.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    private function connection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
        $connection->method('getName')->willReturn('synthetic');
        $connection->expects($this->once())->method('transaction')->willReturnCallback(function (Closure $callback, int $attempts): mixed {
            $this->assertSame(1, $attempts);

            return $callback();
        });

        return $connection;
    }

    private function hashing(): HashManager
    {
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');

        return $hashing;
    }

    private function actorQuery(): Builder
    {
        $read = $this->createMock(Builder::class);
        $read->expects($this->once())->method('where')->with('id', 1)->willReturnSelf();
        $read->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $read->method('first')->willReturn((object) ['id' => 1, 'account_state' => 'active']);

        return $read;
    }
}
