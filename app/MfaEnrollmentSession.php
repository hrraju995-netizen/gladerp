<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Only callers that have just checked credentials may supply the user. */
final class MfaEnrollmentSession
{
    public const KEY = 'auth.pending_mfa_enrollment';

    public function start(Request $request, User $verifiedUser): void
    {
        $fingerprint = $this->fingerprint($verifiedUser);

        if (! $request->hasSession() || $fingerprint === null) {
            $this->reject($request);
        }

        $this->clear($request);

        if (! $request->session()->regenerate(true)) {
            $this->reject($request);
        }

        $now = time();
        $request->session()->put(self::KEY, [
            'user_id' => (string) $verifiedUser->getKey(),
            'session_id' => $request->session()->getId(),
            'fingerprint' => $fingerprint,
            'issued_at' => $now,
            'expires_at' => $now + 600,
        ]);
    }

    public function requireUser(Request $request, User $freshlyVerifiedUser): void
    {
        $proof = $request->hasSession() ? $request->session()->get(self::KEY) : null;
        $fingerprint = $this->fingerprint($freshlyVerifiedUser);
        $now = time();

        if (! is_array($proof) || $fingerprint === null
            || ($proof['user_id'] ?? null) !== (string) $freshlyVerifiedUser->getKey()
            || ($proof['session_id'] ?? null) !== $request->session()->getId()
            || ! is_string($proof['fingerprint'] ?? null) || ! hash_equals($fingerprint, $proof['fingerprint'])
            || ! is_int($proof['issued_at'] ?? null) || ! is_int($proof['expires_at'] ?? null)
            || $proof['expires_at'] - $proof['issued_at'] !== 600
            || $proof['issued_at'] > $now || $now >= $proof['expires_at']) {
            $this->reject($request);
        }
    }

    public function clear(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget([self::KEY, VerifiedMfaSession::KEY, 'login']);
        }
    }

    private function fingerprint(User $user): ?string
    {
        $attributes = $user->getAttributes();

        if (! AccountState::permitsAuthenticationForStoredValue($attributes['account_state'] ?? null)
            || ! AccountAccessVersion::valid($attributes['account_access_version'] ?? null)
            || ($attributes['two_factor_confirmed_at'] ?? null) !== null
            || ! is_string($attributes['password'] ?? null) || $attributes['password'] === ''
            || ! is_string($attributes['email'] ?? null)
            || preg_match('/\A[1-9][0-9]*\z/', (string) $user->getKey()) !== 1) {
            return null;
        }

        return hash('sha256', serialize([(string) $user->getKey(), $attributes['account_access_version'], $attributes['email'], $attributes['password']]));
    }

    private function reject(Request $request): never
    {
        $this->clear($request);

        throw new HttpException(403, 'Start sign-in again.');
    }
}
