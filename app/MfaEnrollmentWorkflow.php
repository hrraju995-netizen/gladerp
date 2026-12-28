<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Hashing\HashManager;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use RuntimeException;
use Throwable;

/**
 * Self-service enrollment source, not exposed by HTTP routes. The user must be
 * supplied by a trusted credential-verified enrollment session or authenticated
 * web guard, never constructed from request IDs.
 */
final class MfaEnrollmentWorkflow
{
    public function __construct(
        private Connection $connection,
        private HashManager $hashing,
        private EnableTwoFactorAuthentication $enable,
        private ConfirmTwoFactorAuthentication $confirm,
    ) {}

    public function begin(User $actor, #[\SensitiveParameter] string $password): void
    {
        $this->enroll($actor, $password, null);
    }

    public function confirm(User $actor, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code): void
    {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            throw new RuntimeException('MFA enrollment could not be completed.');
        }

        $this->enroll($actor, $password, $code);
    }

    private function enroll(User $actor, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code): void
    {
        try {
            $connectionName = $this->connection->getName();

            if (! is_string($connectionName) || $connectionName === ''
                || ($actor->getConnectionName() !== null && $actor->getConnectionName() !== $connectionName)
                || preg_match('/\A[1-9][0-9]*\z/', (string) $actor->getKey()) !== 1
                || ! mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")
                || mb_strlen($password, 'UTF-8') < 15 || mb_strlen($password, 'UTF-8') > 128
                || $this->hashing->getDefaultDriver() !== 'argon2id'
                || $this->connection->transactionLevel() !== 0) {
                throw new RuntimeException('Enrollment unavailable.');
            }

            $this->connection->transaction(function () use ($actor, $password, $code, $connectionName): void {
                $row = $this->connection->table('users')->where('id', $actor->getKey())->lockForUpdate()->first();
                $hasher = $this->hashing->driver();

                if ($row === null || ! AccountState::permitsAuthenticationForStoredValue($row->account_state ?? null)
                    || ! AccountAccessVersion::valid($row->account_access_version ?? null)
                    || $row->account_access_version !== ($actor->getAttributes()['account_access_version'] ?? null)
                    || ! is_string($row->password ?? null)
                    || ($hasher->info($row->password)['algoName'] ?? null) !== 'argon2id'
                    || ! $hasher->check($password, $row->password)
                    || ($row->two_factor_confirmed_at ?? null) !== null) {
                    throw new RuntimeException('Enrollment denied.');
                }

                $user = new User;
                $user->setConnection($connectionName);
                $user->setRawAttributes((array) $row, true);
                $user->exists = true;

                if ($code === null) {
                    if (($row->two_factor_secret ?? null) !== null || ($row->two_factor_recovery_codes ?? null) !== null) {
                        throw new RuntimeException('Enrollment already started.');
                    }

                    ($this->enable)($user, false);
                } else {
                    if (! is_string($row->two_factor_secret ?? null) || $row->two_factor_secret === ''
                        || ! is_string($row->two_factor_recovery_codes ?? null) || $row->two_factor_recovery_codes === '') {
                        throw new RuntimeException('Enrollment missing.');
                    }

                    ($this->confirm)($user, $code);
                }

                $saved = $this->connection->table('users')->where('id', $actor->getKey())->first();

                if ($saved === null || ($saved->account_state ?? null) !== 'active'
                    || ($saved->account_access_version ?? null) !== $row->account_access_version
                    || ($saved->password ?? null) !== $row->password
                    || ! is_string($saved->two_factor_secret ?? null) || $saved->two_factor_secret === ''
                    || ! is_string($saved->two_factor_recovery_codes ?? null) || $saved->two_factor_recovery_codes === ''
                    || ($code === null && ($saved->two_factor_confirmed_at ?? null) !== null)
                    || ($code !== null && (($saved->two_factor_confirmed_at ?? null) === null
                        || $saved->two_factor_secret !== $row->two_factor_secret
                        || $saved->two_factor_recovery_codes !== $row->two_factor_recovery_codes))) {
                    throw new RuntimeException('Enrollment was not persisted.');
                }
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('MFA enrollment could not be completed.');
        }
    }
}
