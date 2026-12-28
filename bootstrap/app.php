<?php

use App\Http\ApplyUiLocale;
use App\Http\RequireActiveAccount;
use App\Http\RequireFreshMfaChallenge;
use App\Http\RequireVerifiedMfa;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo('/login');
        $middleware->web(append: [ApplyUiLocale::class]);
        $middleware->alias([
            'account.active' => RequireActiveAccount::class,
            'auth.mfa' => RequireVerifiedMfa::class,
            'mfa.challenge.fresh' => RequireFreshMfaChallenge::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
