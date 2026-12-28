<?php

namespace App\Http;

use App\ActiveAccountCredentials;
use App\MfaEnrollmentSession;
use App\MfaEnrollmentWorkflow;
use App\MfaSetupDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** No public routes yet. All operations require POST, web/CSRF and throttling. */
final class MfaEnrollmentController
{
    public function __construct(
        private ActiveAccountCredentials $credentials,
        private MfaEnrollmentSession $enrollment,
        private MfaEnrollmentWorkflow $workflow,
        private MfaSetupDetails $details,
    ) {}

    public function begin(Request $request): JsonResponse
    {
        return $this->perform($request, false);
    }

    public function confirm(Request $request): JsonResponse
    {
        return $this->perform($request, true);
    }

    public function details(Request $request): JsonResponse
    {
        try {
            if (! $request->hasSession() || $request->user() !== null) {
                throw new HttpException(403);
            }

            $user = ($this->credentials)($request);
            if ($user === null) {
                throw new HttpException(403);
            }

            $this->enrollment->requireUser($request, $user);

            return new JsonResponse($this->details->forUser($user), 200, [
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (Throwable) {
            $this->enrollment->clear($request);

            throw new HttpException(403, 'MFA setup details are unavailable. Start sign-in again.');
        }
    }

    private function perform(Request $request, bool $confirm): JsonResponse
    {
        try {
            if (! $request->hasSession() || $request->user() !== null) {
                throw new HttpException(403);
            }

            $user = ($this->credentials)($request);

            if ($user === null) {
                throw new HttpException(403);
            }

            $this->enrollment->requireUser($request, $user);

            if ($confirm) {
                $code = $request->input('code');
                if (! is_string($code)) {
                    throw new HttpException(403);
                }

                $this->workflow->confirm($user, $request->input('password'), $code);
                $this->enrollment->clear($request);
            } else {
                $this->workflow->begin($user, $request->input('password'));
            }

            return new JsonResponse(['next' => $confirm ? 'sign-in' : 'mfa-setup-details'], 200, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            $this->enrollment->clear($request);

            throw new HttpException(403, 'MFA setup could not be completed. Start sign-in again.');
        }
    }
}
