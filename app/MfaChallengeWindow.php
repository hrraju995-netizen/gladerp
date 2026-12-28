<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class MfaChallengeWindow
{
    public const KEY = 'login.challenge_window';

    public function start(Request $request, User $user): void
    {
        $identity = $request->hasSession() ? $request->session()->get('login.id') : null;
        $fingerprint = $this->fingerprint($user);

        if (! $request->hasSession()
            || $fingerprint === null
            || (! is_int($identity) && ! is_string($identity))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $user->getKey()) !== 1
            || (string) $identity !== (string) $user->getKey()) {
            $this->reject($request);
        }

        $request->session()->forget([self::KEY, VerifiedMfaSession::KEY]);

        try {
            $rotated = $request->session()->regenerate(true);
        } catch (Throwable) {
            $this->reject($request);
        }

        if (! $rotated) {
            $this->reject($request);
        }

        $issuedAt = time();
        $request->session()->put(self::KEY, [
            'user_id' => (string) $user->getKey(),
            'session_id' => $request->session()->getId(),
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + 300,
            'fingerprint' => $fingerprint,
        ]);
        $request->session()->put('login.remember', false);
    }

    public function matchesUser(Request $request, User $user): bool
    {
        $proof = $request->hasSession() ? $request->session()->get(self::KEY) : null;
        $fingerprint = $this->fingerprint($user);

        return is_array($proof) && $fingerprint !== null
            && ($proof['user_id'] ?? null) === (string) $user->getKey()
            && is_string($proof['fingerprint'] ?? null)
            && hash_equals($fingerprint, $proof['fingerprint']);
    }

    private function fingerprint(User $user): ?string
    {
        $values = $user->getAttributes();
        if (! AccountState::permitsAuthenticationForStoredValue($values['account_state'] ?? null)
            || ! AccountAccessVersion::valid($values['account_access_version'] ?? null)) {
            return null;
        }
        foreach (['password', 'two_factor_secret', 'two_factor_confirmed_at'] as $field) {
            if (! is_string($values[$field] ?? null) || $values[$field] === '') {
                return null;
            }
        }

        return hash('sha256', serialize([(string) $user->getKey(), $values['account_access_version'], $values['password'], $values['two_factor_secret'], $values['two_factor_confirmed_at']]));
    }

    public function requireFresh(Request $request): void
    {
        $window = $request->hasSession() ? $request->session()->get(self::KEY) : null;
        $identity = $request->hasSession() ? $request->session()->get('login.id') : null;
        $now = time();

        if (! is_array($window) || (! is_int($identity) && ! is_string($identity))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $identity) !== 1
            || ($window['user_id'] ?? null) !== (string) $identity
            || ($window['session_id'] ?? null) !== $request->session()->getId()
            || ! is_int($window['issued_at'] ?? null) || ! is_int($window['expires_at'] ?? null)
            || ! is_string($window['fingerprint'] ?? null)
            || $window['expires_at'] - $window['issued_at'] !== 300
            || $window['issued_at'] > $now || $now >= $window['expires_at']) {
            $this->reject($request);
        }
    }

    private function reject(Request $request): never
    {
        if ($request->hasSession()) {
            $request->session()->forget(['login', VerifiedMfaSession::KEY]);
        }

        throw new HttpException(403, 'Start sign-in again.');
    }
}
