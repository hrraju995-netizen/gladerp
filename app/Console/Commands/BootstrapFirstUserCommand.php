<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AccountState;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Hashing\HashManager;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Throwable;

/**
 * Single-use operator CLI command to create the very first Active user account on an
 * empty database before running `shade:admin:provision bootstrap`.
 */
final class BootstrapFirstUserCommand extends Command
{
    protected $signature = 'shade:user:bootstrap
        {name : Full name of the initial administrator}
        {email : Email address}
        {--password= : Initial password (15 to 128 UTF-8 characters)}
        {--confirm-mfa : Generate and confirm TOTP secret and 8 recovery codes immediately}';

    protected $description = 'Create the initial active user on an empty database before bootstrapping administrator access.';

    public function handle(Connection $connection, HashManager $hashing): int
    {
        if (PHP_SAPI !== 'cli') {
            $this->error('This command must be executed from PHP CLI.');

            return self::FAILURE;
        }

        $nameRaw = $this->argument('name');
        $emailRaw = $this->argument('email');
        $passwordRaw = $this->option('password');
        $confirmMfa = (bool) $this->option('confirm-mfa');

        $name = is_string($nameRaw) ? trim($nameRaw) : '';
        if ($name === '' || preg_match('//u', $name) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
            || mb_strlen($name, 'UTF-8') > 255) {
            $this->error('Name must be 1 to 255 single-line UTF-8 characters.');

            return self::FAILURE;
        }

        $email = is_string($emailRaw) ? trim($emailRaw) : '';
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Provide a valid email address.');

            return self::FAILURE;
        }

        if (! is_string($passwordRaw) || ! mb_check_encoding($passwordRaw, 'UTF-8')
            || str_contains($passwordRaw, "\0")
            || mb_strlen($passwordRaw, 'UTF-8') < 15
            || mb_strlen($passwordRaw, 'UTF-8') > 128) {
            $this->error('Option --password must be 15 to 128 UTF-8 characters.');

            return self::FAILURE;
        }

        if ($hashing->getDefaultDriver() !== 'argon2id') {
            $this->error('Default hash driver must be argon2id.');

            return self::FAILURE;
        }

        $passwordHash = $hashing->driver()->make($passwordRaw);
        if (($hashing->driver()->info($passwordHash)['algoName'] ?? null) !== 'argon2id') {
            $this->error('Generated password hash is not argon2id.');

            return self::FAILURE;
        }

        $totpSecret = null;
        /** @var list<string> $recoveryCodes */
        $recoveryCodes = [];
        $encryptedSecret = null;
        $encryptedRecoveryCodes = null;

        if ($confirmMfa) {
            try {
                $totpSecret = (new Google2FA)->generateSecretKey();
                $recoveryCodes = array_map(
                    static fn (): string => RecoveryCode::generate(),
                    range(1, 8),
                );
                $encrypter = Fortify::currentEncrypter();
                $encryptedSecret = $encrypter->encrypt($totpSecret);
                $encryptedRecoveryCodes = $encrypter->encrypt(json_encode($recoveryCodes, JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                $this->error('Failed to prepare MFA credentials: '.$exception->getMessage());

                return self::FAILURE;
            }
        }

        try {
            if ($connection->transactionLevel() !== 0) {
                throw new RuntimeException('Initial user bootstrap requires a top-level database transaction.');
            }

            $userId = $connection->transaction(function () use (
                $connection,
                $name,
                $email,
                $passwordHash,
                $confirmMfa,
                $encryptedSecret,
                $encryptedRecoveryCodes,
            ): int {
                $state = $connection->table('administrator_provisioning_state')
                    ->where('id', 1)
                    ->lockForUpdate()
                    ->first(['id', 'bootstrapped_user_id']);
                if ($state === null || $state->bootstrapped_user_id !== null) {
                    throw new RuntimeException('Provisioning state missing or bootstrap already consumed.');
                }

                if ($connection->table('users')->useWritePdo()->exists()) {
                    throw new RuntimeException('Initial user bootstrap requires an empty users table.');
                }

                if ($connection->table('administrator_access')->useWritePdo()->exists()) {
                    throw new RuntimeException('Administrator access entries already exist.');
                }

                $now = now('UTC');
                $id = $connection->table('users')->insertGetId([
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash,
                    'account_state' => AccountState::Active->value,
                    'account_access_version' => 1,
                    'two_factor_secret' => $encryptedSecret,
                    'two_factor_recovery_codes' => $encryptedRecoveryCodes,
                    'two_factor_confirmed_at' => $confirmMfa ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if (! is_int($id) || $id < 1) {
                    throw new RuntimeException('Initial user creation failed.');
                }

                return $id;
            }, 1);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Initial user created (user_id=#%d, email=%s, mfa_confirmed=%s).',
            $userId,
            $email,
            $confirmMfa ? 'true' : 'false',
        ));
        if ($confirmMfa && $totpSecret !== null) {
            $this->line('TOTP Secret: '.$totpSecret);
            $this->line('Recovery Codes: '.implode(', ', $recoveryCodes));
        }

        return self::SUCCESS;
    }
}
