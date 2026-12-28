<?php

namespace App\Http;

use App\ClearAuthenticationSession;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Future challenge route only; must run inside session middleware. */
final class ClearFailedMfaChallenge
{
    public function __construct(private ClearAuthenticationSession $cleanup) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable) {
            $this->cleanup->clear($request);

            throw new HttpException(503, 'Sign-in could not be completed.');
        }

        if (! $response->isSuccessful()) {
            $cleaned = $this->cleanup->clear($request);
            $status = $cleaned && $response->isClientError() ? $response->getStatusCode() : 503;

            return new JsonResponse(['message' => 'Sign-in could not be completed.'], $status, ['Cache-Control' => 'no-store']);
        }

        return $response;
    }
}
