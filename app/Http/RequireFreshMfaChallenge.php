<?php

namespace App\Http;

use App\MfaChallengeWindow;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireFreshMfaChallenge
{
    public function __construct(private MfaChallengeWindow $window) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->window->requireFresh($request);

        return $next($request);
    }
}
