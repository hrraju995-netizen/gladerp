<?php

namespace App\Http;

use App\ClearAuthenticationSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Future POST endpoint requires web/CSRF; no active-account or MFA gate. */
final class EndSignInController
{
    public function __construct(private ClearAuthenticationSession $cleanup) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $this->cleanup->clear($request)) {
            throw new HttpException(503, 'Sign-out could not be completed.');
        }

        return new JsonResponse(['next' => 'sign-in'], 200, ['Cache-Control' => 'no-store']);
    }
}
