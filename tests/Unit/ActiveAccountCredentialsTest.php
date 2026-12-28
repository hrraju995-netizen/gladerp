<?php

namespace Tests\Unit;

use App\ActiveAccountCredentials;
use App\Models\User;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Support\Timebox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ActiveAccountCredentialsTest extends TestCase
{
    public function test_invalid_input_never_reaches_database_or_hasher(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $hashing = $this->createMock(HashManager::class);
        $hashing->expects($this->never())->method('driver');
        $timebox = $this->createMock(Timebox::class);
        $timebox->expects($this->never())->method('call');
        $credentials = new ActiveAccountCredentials($connection, $hashing, $timebox);

        foreach ([['email' => ['unexpected']], ['password' => ['unexpected']],
            ['email' => 'invalid'], ['password' => 'short'], ['password' => str_repeat('x', 129)]] as $changes) {
            $this->assertNull($credentials($this->request($changes)));
        }
    }

    public function test_missing_pending_disabled_and_unknown_accounts_are_not_authenticated(): void
    {
        foreach ([null, 'pending', 'disabled', 'unknown'] as $state) {
            $this->assertNull($this->exercise($state));
        }
    }

    public function test_valid_credentials_return_current_user_without_authenticating_session(): void
    {
        $user = $this->exercise('active');
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame(7, $user->getKey());
        $this->assertSame('synthetic', $user->getConnectionName());
        $this->assertTrue($user->exists);
        $this->assertSame('Current name', $user->getAttributes()['name']);
    }

    public function test_password_mismatch_and_changes_during_verification_are_denied(): void
    {
        $this->assertNull($this->exercise('active', matches: false));
        foreach ([['account_state' => 'disabled'], ['account_access_version' => 2], ['password' => 'changed-hash'],
            ['email' => 'changed@example.invalid'], ['id' => 8]] as $changes) {
            $this->assertNull($this->exercise('active', changes: $changes));
        }
    }

    public function test_query_failure_is_not_exposed_as_database_error(): void
    {
        $this->assertNull($this->exercise('active', queryFails: true));
    }

    /** @param array<string, mixed> $changes */
    private function exercise(?string $state, bool $matches = true, array $changes = [], bool $queryFails = false): ?User
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $initial = $this->createMock(Builder::class);
        $current = $this->createMock(Builder::class);
        $verified = $state === 'active' && $matches && ! $queryFails;
        $connection->expects($this->exactly($verified ? 2 : 1))->method('table')->with('users')
            ->willReturnOnConsecutiveCalls($initial, $current);
        $initial->expects($this->once())->method('useWritePdo')->willReturnSelf();
        $initial->expects($this->once())->method('where')->with('email', 'person@example.invalid')->willReturnSelf();
        $row = (object) ['id' => 7, 'email' => 'person@example.invalid', 'password' => 'synthetic-hash', 'account_state' => $state, 'account_access_version' => 1];
        if ($queryFails) {
            $initial->method('first')->willThrowException(new RuntimeException('Synthetic private database error.'));
        } else {
            $initial->method('first')->willReturn($state === null ? null : $row);
        }
        $current->expects($verified ? $this->once() : $this->never())->method('useWritePdo')->willReturnSelf();
        $current->expects($verified ? $this->once() : $this->never())->method('where')->with('id', 7)->willReturnSelf();
        $current->method('first')->willReturn((object) array_replace((array) $row, ['name' => 'Current name'], $changes));
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');
        $hasher = $this->createMock(Hasher::class);
        $hashing->expects($state === 'active' && ! $queryFails ? $this->once() : $this->never())->method('driver')->willReturn($hasher);
        $hasher->method('info')->willReturn(['algoName' => 'argon2id']);
        $hasher->expects($state === 'active' && ! $queryFails ? $this->once() : $this->never())
            ->method('check')->with(str_repeat('x', 15), 'synthetic-hash')->willReturn($matches);
        $timebox = $this->createMock(Timebox::class);
        $timebox->expects($this->once())->method('call')->with($this->isCallable(), 200000)
            ->willReturnCallback(fn (callable $callback): mixed => $callback());

        return (new ActiveAccountCredentials($connection, $hashing, $timebox))($this->request());
    }

    /** @param array<string, mixed> $changes */
    private function request(array $changes = []): Request
    {
        return Request::create('/synthetic-login', 'POST', array_replace([
            'email' => 'person@example.invalid', 'password' => str_repeat('x', 15),
        ], $changes));
    }
}
