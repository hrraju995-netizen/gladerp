<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Contracts\Support\Responsable;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invokes Fortify's two-factor challenge completion and resolves the Responsable
 * response against the validated TwoFactorLoginRequest instance directly.
 */
final class CompleteMfaChallengeController
{
    public function __construct(private TwoFactorAuthenticatedSessionController $fortify) {}

    public function __invoke(TwoFactorLoginRequest $request): Response
    {
        $result = $this->fortify->store($request);

        return $result instanceof Responsable ? $result->toResponse($request) : $result;
    }
}
