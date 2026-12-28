<?php

namespace App\Providers;

use App\Http\AuthenticationJsonResponse;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TwoFactorProviderContract;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Responses\FailedTwoFactorLoginResponse as FailedChallengeResponse;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

/** Not registered: activation requires separate infrastructure and runtime approval. */
final class AuthenticationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TwoFactorProviderContract::class, fn (Application $app): TwoFactorAuthenticationProvider => new TwoFactorAuthenticationProvider(
            $app->make(Google2FA::class), $app->make(Repository::class),
        ));
        $this->app->bind(FailedTwoFactorLoginResponse::class, FailedChallengeResponse::class);
        $this->app->when(TwoFactorAuthenticatedSessionController::class)
            ->needs(StatefulGuard::class)
            ->give(fn () => $this->app->make('auth')->guard('web'));
    }

    public function boot(): void
    {
        Route::middleware([AuthenticationJsonResponse::class, 'web'])
            ->prefix('auth')->name('auth.')
            ->group(base_path('routes/authentication.php'));
    }
}
