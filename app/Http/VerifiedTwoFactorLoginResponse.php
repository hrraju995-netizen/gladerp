<?php

namespace App\Http;

use App\ClearAuthenticationSession;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Laravel\Fortify\Http\Responses\TwoFactorLoginResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Fortify calls this response after code verification, guard login and session
 * rotation. Do not reuse it for password login or enrollment confirmation.
 */
final class VerifiedTwoFactorLoginResponse extends TwoFactorLoginResponse
{
    public function __construct(private VerifiedMfaSession $mfa, private SessionGuard $guard) {}

    public function toResponse($request): Response
    {
        if (! $request instanceof Request) {
            throw new HttpException(403, 'MFA verification required.');
        }

        try {
            if (! $request instanceof TwoFactorLoginRequest || ! $request->challengedUser() instanceof User) {
                throw new HttpException(403, 'MFA verification required.');
            }

            $this->mfa->record($request, $request->challengedUser());

            return parent::toResponse($request);
        } catch (Throwable $exception) {
            $cleaned = (new ClearAuthenticationSession($this->guard))->clear($request);
            $status = $cleaned && $exception instanceof HttpException && $exception->getStatusCode() === 403 ? 403 : 503;

            throw new HttpException($status, 'Sign-in could not be completed.');
        }
    }
}
