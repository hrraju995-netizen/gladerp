<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Server-session evidence only. The caller must have verified the challenge
 * through Fortify; enrollment confirmation alone must never call record().
 */
final class VerifiedMfaSession
{
    public const KEY = 'auth.verified_mfa';

    public function __construct(private Connection $connection) {}

    public function record(Request $request, User $challengedUser): void
    {
        $this->forget($request);
        $user = $request->user();

        if (! $request->hasSession() || ! $user instanceof User
            || (string) $user->getKey() !== (string) $challengedUser->getKey()) {
            throw new HttpException(403, 'MFA verification required.');
        }

        $current = $this->currentFingerprint($user);
        $verified = $this->fingerprint($challengedUser->getAttributes());

        if ($current === null || $verified === null || ! hash_equals($current, $verified)) {
            throw new HttpException(403, 'MFA verification required.');
        }

        $request->session()->put(self::KEY, [
            'user_id' => (string) $user->getKey(),
            'session_id' => $request->session()->getId(),
            'fingerprint' => $current,
        ]);
    }

    public function allows(Request $request): bool
    {
        $user = $request->user();

        if (! $request->hasSession() || ! $user instanceof User) {
            return false;
        }

        $mfaRequired = function_exists('app') && app()->bound('config')
            ? (bool) config('business.mfa_required', true)
            : true;

        if (! $mfaRequired) {
            return $this->isActiveSessionUser($user);
        }

        $proof = $request->session()->get(self::KEY);

        if (! is_array($proof)
            || ($proof['user_id'] ?? null) !== (string) $user->getKey()
            || ($proof['session_id'] ?? null) !== $request->session()->getId()
            || ! is_string($proof['fingerprint'] ?? null)) {
            $this->forget($request);

            return false;
        }

        try {
            $current = $this->currentFingerprint($user);
        } catch (Throwable $exception) {
            $this->forget($request);

            throw $exception;
        }

        if ($current === null || ! hash_equals($current, $proof['fingerprint'])) {
            $this->forget($request);

            return false;
        }

        return true;
    }

    private function isActiveSessionUser(User $user): bool
    {
        if (preg_match('/\A[1-9][0-9]*\z/', (string) $user->getKey()) !== 1) {
            return false;
        }

        try {
            if ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName()) {
                throw new RuntimeException('Account connection mismatch.');
            }

            return $this->connection->table('users')->useWritePdo()
                ->where('id', $user->getKey())
                ->where('account_state', AccountState::Active->value)
                ->exists();
        } catch (Throwable) {
            throw new HttpException(503, 'MFA access is temporarily unavailable.');
        }
    }

    public function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::KEY);
        }
    }

    private function currentFingerprint(User $user): ?string
    {
        if (preg_match('/\A[1-9][0-9]*\z/', (string) $user->getKey()) !== 1) {
            return null;
        }

        try {
            if ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName()) {
                throw new RuntimeException('Account connection mismatch.');
            }

            $row = $this->connection->table('users')->useWritePdo()
                ->where('id', $user->getKey())
                ->first(['id', 'account_state', 'account_access_version', 'password', 'two_factor_secret', 'two_factor_confirmed_at']);

            return $row === null ? null : $this->fingerprint((array) $row);
        } catch (Throwable) {
            throw new HttpException(503, 'MFA access is temporarily unavailable.');
        }
    }

    /** @param array<string, mixed> $attributes */
    private function fingerprint(array $attributes): ?string
    {
        if (! AccountState::permitsAuthenticationForStoredValue($attributes['account_state'] ?? null)
            || ! AccountAccessVersion::valid($attributes['account_access_version'] ?? null)) {
            return null;
        }

        foreach (['password', 'two_factor_secret', 'two_factor_confirmed_at'] as $field) {
            if (! is_string($attributes[$field] ?? null) || $attributes[$field] === '') {
                return null;
            }
        }

        return hash('sha256', serialize([
            (string) ($attributes['id'] ?? ''),
            $attributes['account_access_version'],
            $attributes['password'],
            $attributes['two_factor_secret'],
            $attributes['two_factor_confirmed_at'],
        ]));
    }
}
