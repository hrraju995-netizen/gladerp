<?php

namespace Tests\Unit;

use App\InvitationDelivery;
use App\UserInvitationWorkflow;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UserInvitationWorkflowTest extends TestCase
{
    public function test_disabled_delivery_prevents_database_and_authorization_work(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactionLevel');
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->never())->method('forUser');
        $workflow = new UserInvitationWorkflow($connection, $gate, $this->createMock(HashManager::class));

        $this->expectExceptionMessage('Invitation delivery is not enabled.');
        $workflow->issue(1, 2);
    }

    public function test_invalid_passwords_and_confirmation_fail_before_database_or_hashing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactionLevel');
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $hashing = $this->createMock(HashManager::class);
        $hashing->expects($this->never())->method('getDefaultDriver');
        $workflow = new UserInvitationWorkflow($connection, $this->createMock(Gate::class), $hashing);

        foreach ([['short', 'short'], [str_repeat('x', 129), str_repeat('x', 129)],
            [str_repeat('x', 15), 'different'], [str_repeat('x', 15)."\0", str_repeat('x', 15)."\0"],
            [str_repeat('x', 15)."\xff", str_repeat('x', 15)."\xff"]] as [$password, $confirmation]) {
            try {
                $workflow->activate(2, str_repeat('a', 64), $password, $confirmation);
                $this->fail('Invalid password was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invitation activation could not be completed.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    public function test_incompatible_hash_driver_fails_before_database_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactionLevel');
        $connection->expects($this->never())->method('transaction');
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('bcrypt');
        $workflow = new UserInvitationWorkflow($connection, $this->createMock(Gate::class), $hashing);

        $this->expectExceptionMessage('Invitation activation is not configured.');
        $workflow->activate(2, str_repeat('a', 64), str_repeat('x', 15), str_repeat('x', 15));
    }

    public function test_issue_and_resend_deliver_only_after_the_transaction_returns(): void
    {
        foreach ([false, true] as $existingInvitation) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
            $connection->method('getName')->willReturn('synthetic');
            $committed = false;
            $connection->expects($this->once())->method('transaction')->willReturnCallback(
                function ($callback, $attempts) use (&$committed): void {
                    $this->assertSame(1, $attempts);
                    $callback();
                    $committed = true;
                }
            );
            $users = $this->query();
            $users->expects($this->once())->method('lockForUpdate')->willReturnSelf();
            $users->method('get')->willReturn(new Collection([
                (object) ['id' => 1, 'email' => 'admin@example.invalid', 'account_state' => 'active'],
                (object) ['id' => 2, 'email' => 'invitee@example.invalid', 'account_state' => 'pending', 'account_access_version' => 1],
            ]));
            $read = $this->query();
            $read->expects($this->once())->method('lockForUpdate')->willReturnSelf();
            $read->method('first')->willReturn($existingInvitation ? (object) ['user_id' => 2] : null);
            $write = $this->query();
            $stored = [];
            $write->expects($this->once())->method($existingInvitation ? 'update' : 'insert')
                ->willReturnCallback(function ($values) use (&$stored, $existingInvitation) {
                    $stored = $values;

                    return $existingInvitation ? 1 : true;
                });
            $audit = $this->query();
            $audit->expects($this->once())->method('insert')->with($this->callback(fn (array $values): bool => $values['action'] === 'invitation_prepared' && $values['user_id'] === 2 && $values['actor_id'] === 1
                && $values['after_access_version'] === 1 && ! array_key_exists('token_hash', $values)
                && ! array_key_exists('token', $values) && ! array_key_exists('email', $values)
            ))->willReturn(true);
            $connection->expects($this->exactly(4))->method('table')->willReturnOnConsecutiveCalls($users, $read, $write, $audit);
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('forUser')->with($this->callback(fn ($actor) => $actor->getKey() === 1))->willReturnSelf();
            $gate->expects($this->once())->method('authorize')->with('issue-user-invitation', $this->callback(fn ($recipient) => $recipient->getKey() === 2))->willReturn(Response::allow());
            $delivery = $this->createMock(InvitationDelivery::class);
            $delivery->method('isAvailable')->willReturn(true);
            $delivery->expects($this->once())->method('send')->willReturnCallback(
                function ($email, $userId, $token, $expiresAt) use (&$committed, &$stored): void {
                    $this->assertTrue($committed);
                    $this->assertSame('invitee@example.invalid', $email);
                    $this->assertSame(2, $userId);
                    $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token);
                    $this->assertSame(hash('sha256', $token), $stored['token_hash']);
                    $this->assertArrayNotHasKey('token', $stored);
                    $this->assertNull($stored['consumed_at']);
                    $this->assertNull($stored['revoked_at']);
                    $this->assertSame(86400, $expiresAt->getTimestamp() - (new DateTimeImmutable($stored['issued_at']))->getTimestamp());
                }
            );

            (new UserInvitationWorkflow($connection, $gate, $this->createMock(HashManager::class), $delivery))->issue(1, 2);
        }
    }

    public function test_activation_orders_both_writes_inside_one_transaction(): void
    {
        $this->exerciseActivation(1);
    }

    public function test_unauthorized_issuer_cannot_write_or_deliver_an_invitation(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
        $connection->method('getName')->willReturn('synthetic');
        $connection->expects($this->once())->method('transaction')->willReturnCallback(function ($callback): void {
            $callback();
        });
        $users = $this->query();
        $users->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $users->method('get')->willReturn(new Collection([
            (object) ['id' => 1, 'email' => 'admin@example.invalid', 'account_state' => 'active'],
            (object) ['id' => 2, 'email' => 'invitee@example.invalid', 'account_state' => 'pending'],
        ]));
        $users->expects($this->never())->method('insert');
        $users->expects($this->never())->method('update');
        $connection->expects($this->once())->method('table')->with('users')->willReturn($users);
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->willThrowException(new RuntimeException('Synthetic denial.'));
        $delivery = $this->createMock(InvitationDelivery::class);
        $delivery->method('isAvailable')->willReturn(true);
        $delivery->expects($this->never())->method('send');

        $this->expectExceptionMessage('Invitation could not be issued or delivered.');
        (new UserInvitationWorkflow($connection, $gate, $this->createMock(HashManager::class), $delivery))->issue(1, 2);
    }

    public function test_activation_rejects_an_outer_transaction_without_queries(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects($this->never())->method('transaction');
        $connection->expects($this->never())->method('table');
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');

        $this->expectExceptionMessage('Invitation activation is not configured.');
        (new UserInvitationWorkflow($connection, $this->createMock(Gate::class), $hashing))
            ->activate(2, str_repeat('a', 64), str_repeat('x', 15), str_repeat('x', 15));
    }

    public function test_failed_consumption_throws_inside_transaction_and_skips_session_cleanup(): void
    {
        $this->exerciseActivation(0);
    }

    private function exerciseActivation(int $consumedRows): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
        $connection->method('getName')->willReturn('synthetic');
        $events = [];
        $connection->expects($this->once())->method('transaction')->willReturnCallback(
            function ($callback, $attempts) use (&$events): void {
                $this->assertSame(1, $attempts);
                $events[] = 'begin';
                try {
                    $callback();
                    $events[] = 'commit';
                } catch (RuntimeException $exception) {
                    $events[] = 'rollback-requested';
                    throw $exception;
                }
            }
        );
        $users = $this->query();
        $users->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $users->method('first')->willReturn((object) ['id' => 2, 'email' => 'invitee@example.invalid', 'account_state' => 'pending', 'account_access_version' => 1]);
        $issuedAt = new DateTimeImmutable('-1 minute', new DateTimeZone('UTC'));
        $invitation = $this->query();
        $invitation->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $invitation->method('first')->willReturn((object) [
            'user_id' => 2, 'email' => 'invitee@example.invalid', 'token_hash' => hash('sha256', str_repeat('a', 64)),
            'issued_at' => $issuedAt->format('Y-m-d H:i:sP'),
            'expires_at' => $issuedAt->modify('+24 hours')->format('Y-m-d H:i:sP'),
            'consumed_at' => null, 'revoked_at' => null,
        ]);
        $userWrite = $this->query();
        $userWrite->expects($this->once())->method('update')->willReturnCallback(function ($values) use (&$events): int {
            $this->assertSame('synthetic-password-hash', $values['password']);
            $this->assertSame('active', $values['account_state']);
            $this->assertSame(2, $values['account_access_version']);
            $this->assertNull($values['remember_token']);
            $events[] = 'user-write';

            return 1;
        });
        $consume = $this->query();
        $consume->expects($this->once())->method('update')->willReturnCallback(function ($values) use (&$events, $consumedRows): int {
            $this->assertNotEmpty($values['consumed_at']);
            $events[] = 'consume';

            return $consumedRows;
        });
        $sessions = $this->query();
        $sessions->expects($consumedRows === 1 ? $this->once() : $this->never())->method('delete')->willReturnCallback(function () use (&$events): int {
            $events[] = 'session-cleanup';

            return 0;
        });
        $audit = $this->query();
        $audit->expects($consumedRows === 1 ? $this->once() : $this->never())->method('insert')->willReturnCallback(function (array $values) use (&$events): bool {
            $this->assertSame('invitation_activated', $values['action']);
            $this->assertSame(2, $values['after_access_version']);
            $events[] = 'audit';

            return true;
        });
        $connection->expects($this->exactly($consumedRows === 1 ? 6 : 4))->method('table')
            ->willReturnOnConsecutiveCalls($users, $invitation, $userWrite, $consume, $sessions, $audit);
        $hasher = $this->createMock(Hasher::class);
        $password = str_repeat('ক', 15).' space';
        $hasher->expects($this->once())->method('make')->with($password)->willReturn('synthetic-password-hash');
        $hasher->method('info')->willReturn(['algoName' => 'argon2id']);
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');
        $hashing->method('driver')->willReturn($hasher);
        $workflow = new UserInvitationWorkflow($connection, $this->createMock(Gate::class), $hashing);

        try {
            $workflow->activate(2, str_repeat('a', 64), $password, $password);
            $this->assertSame(1, $consumedRows);
        } catch (RuntimeException $exception) {
            $this->assertSame(0, $consumedRows);
            $this->assertSame('Invitation activation could not be completed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertSame($consumedRows === 1
            ? ['begin', 'user-write', 'consume', 'session-cleanup', 'audit', 'commit']
            : ['begin', 'user-write', 'consume', 'rollback-requested'], $events);
    }

    private function query(): Builder
    {
        $query = $this->createMock(Builder::class);
        foreach (['where', 'whereIn', 'whereNull', 'orderBy'] as $method) {
            $query->method($method)->willReturnSelf();
        }

        return $query;
    }
}
