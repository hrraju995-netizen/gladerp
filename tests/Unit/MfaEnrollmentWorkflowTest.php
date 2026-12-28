<?php

namespace Tests\Unit;

use App\MfaEnrollmentWorkflow;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MfaEnrollmentWorkflowTest extends TestCase
{
    public function test_start_and_confirmation_delegate_to_fortify_after_current_password_check(): void
    {
        $this->exercise(false);
        $this->exercise(true);
    }

    public function test_ineligible_current_accounts_never_invoke_enrollment_actions(): void
    {
        foreach (['pending', 'disabled', null, 'unknown'] as $state) {
            $this->exercise(false, ['account_state' => $state], denied: true);
        }
    }

    public function test_bad_password_existing_enrollment_and_missing_secret_are_denied(): void
    {
        $this->exercise(false, passwordMatches: false, denied: true);
        $this->exercise(false, ['two_factor_secret' => 'existing'], denied: true);
        $this->exercise(false, ['two_factor_confirmed_at' => '2026-11-15'], denied: true);
        $this->exercise(true, ['two_factor_secret' => null], denied: true);
    }

    public function test_an_action_that_does_not_persist_enrollment_is_rejected(): void
    {
        $this->exercise(false, persisted: false);
        $this->exercise(true, persisted: false);
    }

    public function test_malformed_code_does_not_start_transaction_or_call_actions(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transaction');
        $enable = $this->createMock(EnableTwoFactorAuthentication::class);
        $enable->expects($this->never())->method('__invoke');
        $confirm = $this->createMock(ConfirmTwoFactorAuthentication::class);
        $confirm->expects($this->never())->method('__invoke');
        $workflow = new MfaEnrollmentWorkflow($connection, $this->createMock(HashManager::class), $enable, $confirm);

        $this->expectExceptionMessage('MFA enrollment could not be completed.');
        $workflow->confirm(new User, str_repeat('x', 15), 'not-a-code');
    }

    /** @param array<string, mixed> $changes */
    private function exercise(bool $confirmation, array $changes = [], bool $passwordMatches = true, bool $denied = false, bool $persisted = true): void
    {
        $row = (object) array_replace([
            'id' => 7, 'account_state' => 'active', 'account_access_version' => 1, 'password' => 'synthetic-hash',
            'two_factor_secret' => $confirmation ? 'synthetic-ciphertext' : null,
            'two_factor_recovery_codes' => $confirmation ? 'synthetic-recovery-ciphertext' : null,
            'two_factor_confirmed_at' => null,
        ], $changes);
        $saved = clone $row;
        if ($persisted) {
            $saved->two_factor_secret = 'synthetic-ciphertext';
            $saved->two_factor_recovery_codes = 'synthetic-recovery-ciphertext';
            $saved->two_factor_confirmed_at = $confirmation ? '2026-11-15 00:00:00+00' : null;
        }

        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->once())->method('transaction')->with($this->isInstanceOf(Closure::class), 1)
            ->willReturnCallback(fn (Closure $callback): mixed => $callback());
        $query = $this->createMock(Builder::class);
        $calls = $denied ? 1 : 2;
        $connection->expects($this->exactly($calls))->method('table')->with('users')->willReturn($query);
        $query->expects($this->exactly($calls))->method('where')->with('id', 7)->willReturnSelf();
        $query->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $query->expects($this->exactly($calls))->method('first')->willReturnOnConsecutiveCalls($row, $saved);
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');
        $hasher = $this->createMock(Hasher::class);
        $hasher->method('info')->willReturn(['algoName' => 'argon2id']);
        $hasher->expects($row->account_state === 'active' ? $this->once() : $this->never())
            ->method('check')->with(str_repeat('x', 15), 'synthetic-hash')->willReturn($passwordMatches);
        $hashing->method('driver')->willReturn($hasher);
        $enable = $this->createMock(EnableTwoFactorAuthentication::class);
        $confirm = $this->createMock(ConfirmTwoFactorAuthentication::class);
        $checkUser = $this->callback(fn (User $user): bool => $user->exists
            && $user->getKey() === 7 && $user->getConnectionName() === 'synthetic'
            && $user->getAttributes()['account_state'] === 'active');
        $enable->expects(! $confirmation && ! $denied ? $this->once() : $this->never())
            ->method('__invoke')->with($checkUser, false);
        $confirm->expects($confirmation && ! $denied ? $this->once() : $this->never())
            ->method('__invoke')->with($checkUser, '123456');
        $actor = new User;
        $actor->setRawAttributes(['id' => 7, 'account_state' => 'active', 'account_access_version' => 1]);
        $before = $actor->getAttributes();
        $workflow = new MfaEnrollmentWorkflow($connection, $hashing, $enable, $confirm);

        try {
            if ($confirmation) {
                $workflow->confirm($actor, str_repeat('x', 15), '123456');
            } else {
                $workflow->begin($actor, str_repeat('x', 15));
            }
            $this->assertFalse($denied || ! $persisted);
        } catch (RuntimeException $exception) {
            $this->assertTrue($denied || ! $persisted);
            $this->assertSame('MFA enrollment could not be completed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertSame($before, $actor->getAttributes());
    }
}
