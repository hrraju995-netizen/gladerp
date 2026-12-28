<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\BootstrapChartOfAccountsCommand;
use App\Console\Commands\BootstrapFirstUserCommand;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Encryption\Encrypter;
use Illuminate\Hashing\HashManager;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Unit tests for shade:user:bootstrap and shade:coa:bootstrap Artisan commands. */
class BootstrapCommandsTest extends TestCase
{
    public function test_first_user_command_rejects_short_password_and_invalid_email_before_connection_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transaction');
        $hashing = $this->createMock(HashManager::class);
        $hashing->expects($this->never())->method('driver');

        [$code, $text] = $this->runUserCommand($connection, $hashing, [
            'name' => 'Initial Admin',
            'email' => 'not-an-email',
            '--password' => 'StrongPassword123456',
        ]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('valid email', $text);

        [$code2, $text2] = $this->runUserCommand($connection, $hashing, [
            'name' => 'Initial Admin',
            'email' => 'admin@example.com',
            '--password' => 'too-short',
        ]);
        $this->assertSame(1, $code2);
        $this->assertStringContainsString('15 to 128', $text2);
    }

    public function test_first_user_command_rejects_non_empty_users_table_or_consumed_bootstrap(): void
    {
        foreach ([true, false] as $consumedState) {
            $connection = $this->createMock(Connection::class);
            $connection->method('transactionLevel')->willReturn(0);
            $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
                ->willReturnCallback(static fn (callable $callback): mixed => $callback());
            $connection->method('table')->willReturnCallback(
                static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
            );
            $connection->method('select')->willReturnCallback(static function (string $sql) use ($consumedState): array {
                if (str_contains($sql, 'from "administrator_provisioning_state"')) {
                    return [(object) ['id' => 1, 'bootstrapped_user_id' => $consumedState ? 7 : null]];
                }
                if (str_contains($sql, 'from "users"')) {
                    return [(object) ['exists' => true]];
                }

                throw new RuntimeException('Unexpected SQL: '.$sql);
            });
            $connection->expects($this->never())->method('insert');

            $hashing = $this->argonHashManager('$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$hash');
            [$code, $text] = $this->runUserCommand($connection, $hashing, [
                'name' => 'Initial Admin',
                'email' => 'admin@example.com',
                '--password' => 'VeryStrongAdminPass123!',
            ]);
            $this->assertSame(1, $code);
            $this->assertNotSame('', trim($text));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_first_user_command_bootstraps_active_user_with_encrypted_mfa_on_empty_database(): void
    {
        $encrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
        Fortify::$encrypter = $encrypter;

        $insertedUser = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $callback): mixed => $callback());
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );
        $selectCallback = static function (string $sql, array $bindings = []) use (&$insertedUser): array {
            if (str_contains($sql, 'from "administrator_provisioning_state"')) {
                return [(object) ['id' => 1, 'bootstrapped_user_id' => null]];
            }
            if (str_contains($sql, 'from "users"') && str_contains($sql, 'exists')) {
                return [(object) ['exists' => false]];
            }
            if (str_contains($sql, 'from "administrator_access"')) {
                return [(object) ['exists' => false]];
            }
            if (str_contains($sql, 'insert into "users"')) {
                $insertedUser = ['sql' => $sql, 'bindings' => $bindings];

                return [(object) ['id' => 1]];
            }

            throw new RuntimeException('Unexpected SQL: '.$sql);
        };
        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings),
        );
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings = []) use (&$insertedUser): bool {
            $insertedUser = ['sql' => $sql, 'bindings' => $bindings];

            return true;
        });

        $hashing = $this->argonHashManager('$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$hash');
        [$code, $text] = $this->runUserCommand($connection, $hashing, [
            'name' => 'Shade Root Admin',
            'email' => 'root@shade.local',
            '--password' => 'VeryStrongAdminPass123!',
            '--confirm-mfa' => true,
        ]);

        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('user_id=#1', $text);
        $this->assertStringContainsString('mfa_confirmed=true', $text);
        $this->assertStringContainsString('TOTP Secret:', $text);
        $this->assertStringContainsString('Recovery Codes:', $text);
        $this->assertNotNull($insertedUser);
        $this->assertStringContainsString('insert into "users"', $insertedUser['sql']);
    }

    public function test_coa_bootstrap_command_validates_actor_and_creates_standard_accounts_idempotently(): void
    {
        $badConn = $this->createMock(Connection::class);
        $badConn->expects($this->never())->method('transaction');
        [$badCode, $badText] = $this->runCoaCommand($badConn, ['actor_id' => '0']);
        $this->assertSame(1, $badCode);
        $this->assertStringContainsString('positive integer', $badText);

        $nextId = 1;
        $insertedCodes = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $callback): mixed => $callback());
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );
        $selectCallback = static function (string $sql, array $bindings = []) use (&$nextId, &$insertedCodes): array {
            if (str_contains($sql, 'from "users"')) {
                return [(object) ['id' => 1]];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                return [];
            }
            if (str_contains($sql, 'insert into "ledger_accounts"')) {
                $insertedCodes[] = $bindings[1] ?? '';

                return [(object) ['id' => $nextId++]];
            }

            throw new RuntimeException('Unexpected COA SQL: '.$sql);
        };
        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings),
        );
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings = []) use (&$insertedCodes): bool {
            $insertedCodes[] = $bindings;

            return true;
        });

        [$code, $text] = $this->runCoaCommand($connection, ['actor_id' => '1']);
        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('created=27', $text);
        $this->assertCount(27, $insertedCodes);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: int, 1: string}
     */
    private function runUserCommand(Connection $connection, HashManager $hashing, array $args): array
    {
        $command = new BootstrapFirstUserCommand;
        $output = new BufferedOutput;
        $input = new ArrayInput($args);
        $input->bind($command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));
        $code = $command->handle($connection, $hashing);

        return [$code, $output->fetch()];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: int, 1: string}
     */
    private function runCoaCommand(Connection $connection, array $args): array
    {
        $command = new BootstrapChartOfAccountsCommand;
        $output = new BufferedOutput;
        $input = new ArrayInput($args);
        $input->bind($command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));
        $code = $command->handle($connection);

        return [$code, $output->fetch()];
    }

    private function argonHashManager(string $hash): HashManager
    {
        $hasher = $this->createMock(Hasher::class);
        $hasher->method('make')->willReturn($hash);
        $hasher->method('info')->willReturn(['algoName' => 'argon2id']);

        $manager = $this->createMock(HashManager::class);
        $manager->method('getDefaultDriver')->willReturn('argon2id');
        $manager->method('driver')->willReturn($hasher);

        return $manager;
    }
}
