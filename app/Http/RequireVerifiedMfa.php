<?php

namespace App\Http;

use App\Models\User;
use App\VerifiedMfaSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RequireVerifiedMfa
{
    public function __construct(private VerifiedMfaSession $mfa) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mfaRequired = function_exists('app') && app()->bound('config')
            ? (bool) config('business.mfa_required', true)
            : true;

        if (! $mfaRequired && $request->user() instanceof User) {
            return $next($request);
        }

        if (! $this->mfa->allows($request)) {
            throw new HttpException(403, 'MFA verification required.');
        }

        return $next($request);
    }
}
