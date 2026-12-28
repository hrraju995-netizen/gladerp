<?php

namespace App\Http;

use App\AccountAccessVersion;
use App\Models\AccountState;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class RequireActiveAccount
{
    public function __construct(private Connection $connection) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
        } catch (Throwable) {
            throw new HttpException(503, 'Account access is temporarily unavailable.');
        }

        if ($user === null) {
            throw new HttpException(401, 'Authentication required.');
        }

        if (! $user instanceof User || preg_match('/\A[1-9][0-9]*\z/', (string) $user->getKey()) !== 1) {
            throw new HttpException(403, 'Account access denied.');
        }

        $passwordOnly = app()->bound('config') && (bool) config('business.mfa_required', true) === false;
        try {
            if ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName()) {
                throw new \RuntimeException('Account connection mismatch.');
            }

            $row = $this->connection->table('users')->useWritePdo()
                ->where('id', $user->getKey())->first($passwordOnly
                    ? ['id', 'account_state', 'account_access_version', 'remember_token', 'password']
                    : ['id', 'account_state']);
        } catch (Throwable) {
            throw new HttpException(503, 'Account access is temporarily unavailable.');
        }

        if ($row === null || ! AccountState::permitsAuthenticationForStoredValue($row->account_state ?? null)) {
            throw new HttpException(403, 'Account access denied.');
        }

        if ($passwordOnly) {
            $session = $request->session();
            $version = $row->account_access_version ?? null;
            $guard = Auth::guard('web');
            if ($guard instanceof SessionGuard && $guard->viaRemember()) {
                $cookie = $request->cookies->get($guard->getRecallerName());
                $cookiePasswordHash = is_string($cookie) ? (explode('|', $cookie)[2] ?? '') : '';
                if (AccountAccessVersion::valid($version) && $user->account_access_version === $version
                    && is_string($row->remember_token) && $row->remember_token !== ''
                    && $user->getRememberToken() === $row->remember_token
                    && is_string($row->password) && hash_equals($guard->hashPasswordForCookie($row->password), $cookiePasswordHash)) {
                    $session->put(AccountAccessVersion::SESSION_KEY, $version);
                }
            }

            if (! AccountAccessVersion::valid($version) || $session->get(AccountAccessVersion::SESSION_KEY) !== $version) {
                if ($guard instanceof SessionGuard) {
                    $guard->logoutCurrentDevice();
                }
                $session->invalidate();
                $session->regenerateToken();

                throw new AuthenticationException('Unauthenticated.', ['web']);
            }
        }

        return $next($request);
    }
}
