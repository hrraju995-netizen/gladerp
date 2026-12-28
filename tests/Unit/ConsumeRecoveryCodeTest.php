<?php

namespace Tests\Unit;

use App\ConsumeRecoveryCode;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConsumeRecoveryCodeTest extends TestCase
{
    public function test_account_access_version_change_rejects_recovery_before_decryption_or_writes(): void
    {
        $user = $this->user();
        $connection = $this->connection(1);
        $query = $this->createMock(Builder::class);
        $connection->expects($this->once())->method('table')->with('users')->willReturn($query);
        $query->method('where')->willReturnSelf();
        $query->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $query->method('first')->willReturn((object) array_replace($user->getAttributes(), ['account_access_version' => 2]));
        $query->expects($this->never())->method('update');
        $encrypter = $this->createMock(Encrypter::class);
        $encrypter->expects($this->never())->method('decrypt');
        $encrypter->expects($this->never())->method('encrypt');

        $this->expectExceptionMessage('Recovery verification could not be completed.');
        (new ConsumeRecoveryCode($connection, $encrypter))->consume($user, 'synthetic-used');
    }

    public function test_second_stale_snapshot_cannot_consume_the_same_code_again(): void
    {
        $storedCiphertext = 'synthetic-old-ciphertext';
        $first = $this->user();
        $second = $this->user();
        $connection = $this->connection(2);
        $read = $this->createMock(Builder::class);
        $write = $this->createMock(Builder::class);
        $connection->expects($this->exactly(3))->method('table')->with('users')->willReturnOnConsecutiveCalls($read, $write, $read);
        $read->expects($this->exactly(2))->method('where')->with('id', 7)->willReturnSelf();
        $read->expects($this->exactly(2))->method('lockForUpdate')->willReturnSelf();
        $read->expects($this->exactly(2))->method('first')->willReturnCallback(function () use ($first, &$storedCiphertext): object {
            return (object) array_replace($first->getAttributes(), ['two_factor_recovery_codes' => $storedCiphertext]);
        });
        $write->expects($this->exactly(2))->method('where')->willReturnCallback(function (string $key, mixed $value) use ($write): Builder {
            $this->assertSame($key === 'id' ? 7 : 'synthetic-old-ciphertext', $value);
            $this->assertContains($key, ['id', 'two_factor_recovery_codes']);

            return $write;
        });
        $write->expects($this->once())->method('update')->with(['two_factor_recovery_codes' => 'synthetic-new-ciphertext'])
            ->willReturnCallback(function () use (&$storedCiphertext): int {
                $storedCiphertext = 'synthetic-new-ciphertext';

                return 1;
            });
        $encrypter = $this->createMock(Encrypter::class);
        $encrypter->expects($this->exactly(2))->method('decrypt')->willReturnCallback(fn (string $ciphertext): string => match ($ciphertext) {
            'synthetic-old-ciphertext' => '["synthetic-used","synthetic-remaining"]',
            'synthetic-new-ciphertext' => '["synthetic-remaining"]',
            default => throw new RuntimeException('Unexpected synthetic ciphertext.'),
        });
        $encrypter->expects($this->once())->method('encrypt')->with('["synthetic-remaining"]')->willReturn('synthetic-new-ciphertext');
        $consumer = new ConsumeRecoveryCode($connection, $encrypter);
        $consumer->consume($first, 'synthetic-used');
        $this->assertSame('synthetic-new-ciphertext', $first->getAttributes()['two_factor_recovery_codes']);
        try {
            $consumer->consume($second, 'synthetic-used');
            $this->fail('The same recovery code was consumed twice.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Recovery verification could not be completed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertSame('synthetic-old-ciphertext', $second->getAttributes()['two_factor_recovery_codes']);
    }

    public function test_zero_row_update_does_not_mark_the_user_snapshot_as_consumed(): void
    {
        $user = $this->user();
        $before = $user->getAttributes();
        $connection = $this->connection(1);
        $query = $this->createMock(Builder::class);
        $connection->expects($this->exactly(2))->method('table')->with('users')->willReturn($query);
        $query->method('where')->willReturnSelf();
        $query->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $query->method('first')->willReturn((object) $before);
        $query->expects($this->once())->method('update')->willReturn(0);
        $encrypter = $this->createMock(Encrypter::class);
        $encrypter->method('decrypt')->willReturn('["synthetic-used"]');
        $encrypter->method('encrypt')->with('[]')->willReturn('synthetic-empty-ciphertext');
        try {
            (new ConsumeRecoveryCode($connection, $encrypter))->consume($user, 'synthetic-used');
            $this->fail('A zero-row update was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNull($exception->getPrevious());
        }
        $this->assertSame($before, $user->getAttributes());
    }

    public function test_current_disabled_account_does_not_decrypt_or_write_codes(): void
    {
        $user = $this->user();
        $connection = $this->connection(1);
        $query = $this->createMock(Builder::class);
        $connection->expects($this->once())->method('table')->willReturn($query);
        $query->method('where')->willReturnSelf();
        $query->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $query->method('first')->willReturn((object) array_replace($user->getAttributes(), ['account_state' => 'disabled']));
        $query->expects($this->never())->method('update');
        $encrypter = $this->createMock(Encrypter::class);
        $encrypter->expects($this->never())->method('decrypt');
        $this->expectExceptionMessage('Recovery verification could not be completed.');
        (new ConsumeRecoveryCode($connection, $encrypter))->consume($user, 'synthetic-used');
    }

    private function connection(int $transactions): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->exactly($transactions))->method('transaction')->with($this->isInstanceOf(Closure::class), 1)
            ->willReturnCallback(fn (Closure $callback): mixed => $callback());

        return $connection;
    }

    private function user(): User
    {
        $user = new User;
        $user->setConnection('synthetic');
        $user->setRawAttributes([
            'id' => 7, 'account_state' => 'active', 'account_access_version' => 1, 'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-secret-ciphertext', 'two_factor_confirmed_at' => '2026-11-15',
            'two_factor_recovery_codes' => 'synthetic-old-ciphertext',
        ]);

        return $user;
    }
}
