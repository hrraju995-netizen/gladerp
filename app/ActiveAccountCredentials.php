<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Support\Timebox;
use Throwable;

/** Credential eligibility only; returning a User is not MFA or authorization. */
final class ActiveAccountCredentials
{
    public function __construct(
        private Connection $connection,
        private HashManager $hashing,
        private Timebox $timebox,
    ) {}

    public function __invoke(Request $request): ?User
    {
        $email = $request->input('email');
        $password = $request->input('password');

        if (! is_string($email) || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ! is_string($password) || ! mb_check_encoding($password, 'UTF-8')
            || str_contains($password, "\0") || mb_strlen($password, 'UTF-8') < 15 || mb_strlen($password, 'UTF-8') > 128) {
            return null;
        }

        return $this->verify($email, $password);
    }

    private function verify(string $email, #[\SensitiveParameter] string $password): ?User
    {
        return $this->timebox->call(function () use ($email, $password): ?User {
            try {
                $name = $this->connection->getName();

                if (! is_string($name) || $name === '' || $this->hashing->getDefaultDriver() !== 'argon2id') {
                    return null;
                }

                $row = $this->connection->table('users')->useWritePdo()->where('email', $email)->first();

                if ($row === null || ! AccountState::permitsAuthenticationForStoredValue($row->account_state ?? null)
                    || ! AccountAccessVersion::valid($row->account_access_version ?? null)
                    || (! is_int($row->id ?? null) && ! is_string($row->id ?? null))
                    || preg_match('/\A[1-9][0-9]*\z/', (string) $row->id) !== 1
                    || ! is_string($row->password ?? null)) {
                    return null;
                }

                $hasher = $this->hashing->driver();

                if (($hasher->info($row->password)['algoName'] ?? null) !== 'argon2id'
                    || ! $hasher->check($password, $row->password)) {
                    return null;
                }

                $current = $this->connection->table('users')->useWritePdo()->where('id', $row->id)->first();

                if ($current === null || ! AccountState::permitsAuthenticationForStoredValue($current->account_state ?? null)
                    || ($current->account_access_version ?? null) !== $row->account_access_version
                    || (string) ($current->id ?? '') !== (string) $row->id
                    || ($current->email ?? null) !== $email || ($current->password ?? null) !== $row->password) {
                    return null;
                }

                $user = new User;
                $user->setConnection($name);
                $user->setRawAttributes((array) $current, true);
                $user->exists = true;

                return $user;
            } catch (Throwable) {
                return null;
            }
        }, 200000);
    }
}
