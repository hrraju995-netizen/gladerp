<?php

namespace App\Http;

use App\Models\AccountState;
use App\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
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

        try {
            if ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName()) {
                throw new \RuntimeException('Account connection mismatch.');
            }

            $row = $this->connection->table('users')->useWritePdo()
                ->where('id', $user->getKey())->first(['id', 'account_state']);
        } catch (Throwable) {
            throw new HttpException(503, 'Account access is temporarily unavailable.');
        }

        if ($row === null || ! AccountState::permitsAuthenticationForStoredValue($row->account_state ?? null)) {
            throw new HttpException(403, 'Account access denied.');
        }

        return $next($request);
    }
}
