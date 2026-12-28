<?php

namespace App\Http;

use App\AccountAccessVersion;
use App\ActiveAccountCredentials;
use App\MfaChallengeWindow;
use App\MfaEnrollmentSession;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Http\Requests\LoginRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** No public route yet. Requires web/CSRF, guest:web and throttle:shade-login. */
final class BeginSignInController
{
    public function __construct(
        private ActiveAccountCredentials $credentials,
        private MfaEnrollmentSession $enrollment,
        private MfaChallengeWindow $challenge,
    ) {}

    public function __invoke(LoginRequest $request): JsonResponse
    {
        if (! $request->hasSession() || $request->user() !== null) {
            throw new HttpException(403, 'Sign-in unavailable.');
        }

        $this->enrollment->clear($request);

        try {
            $user = ($this->credentials)($request);

            if ($user === null) {
                return new JsonResponse(['message' => 'Email or password could not be verified.'], 422, ['Cache-Control' => 'no-store']);
            }

            $mfaRequired = function_exists('app') && app()->bound('config')
                ? (bool) config('business.mfa_required', true)
                : true;

            if (! $mfaRequired) {
                app('auth')->guard('web')->login($user, (bool) $request->boolean('remember'));
                $request->session()->regenerate(true);
                $request->session()->put(AccountAccessVersion::SESSION_KEY, $user->account_access_version);

                return new JsonResponse(['next' => 'hub'], 200, ['Cache-Control' => 'no-store']);
            }

            $attributes = $user->getAttributes();

            if (($attributes['two_factor_confirmed_at'] ?? null) === null) {
                $this->enrollment->start($request, $user);

                return new JsonResponse(['next' => 'mfa-enrollment'], 200, ['Cache-Control' => 'no-store']);
            }

            if (! is_string($attributes['two_factor_secret'] ?? null) || $attributes['two_factor_secret'] === '') {
                throw new HttpException(403, 'Sign-in unavailable.');
            }

            $request->session()->put('login.id', $user->getKey());
            $this->challenge->start($request, $user);

            return new JsonResponse(['next' => 'mfa-challenge'], 200, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            $this->enrollment->clear($request);

            throw new HttpException(503, 'Sign-in could not be completed.');
        }
    }
}
