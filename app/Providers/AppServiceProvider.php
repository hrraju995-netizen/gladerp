<?php

namespace App\Providers;

use App\ActiveAccountCredentials;
use App\AuthenticationRateLimits;
use App\ClearAuthenticationSession;
use App\ConsumeRecoveryCode;
use App\Http\ExpiringTwoFactorLoginRequest;
use App\Http\VerifiedTwoFactorLoginResponse;
use App\MfaChallengeWindow;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ClearAuthenticationSession::class, fn (Application $app): ClearAuthenticationSession => new ClearAuthenticationSession(
            $app->make('auth')->guard('web'),
        ));
        $this->app->bind(ConsumeRecoveryCode::class, fn (Application $app): ConsumeRecoveryCode => new ConsumeRecoveryCode(
            $app->make(Connection::class), Fortify::currentEncrypter(),
        ));
        $this->app->bind(TwoFactorLoginRequest::class, ExpiringTwoFactorLoginRequest::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::authenticateUsing(fn (Request $request): ?User => $this->app->make(ActiveAccountCredentials::class)($request));

        $this->callAfterResolving(Dispatcher::class, function (Dispatcher $events): void {
            $events->listen(TwoFactorAuthenticationChallenged::class, function (TwoFactorAuthenticationChallenged $event): void {
                if (! $event->user instanceof User) {
                    throw new HttpException(403, 'Start sign-in again.');
                }

                $this->app->make(MfaChallengeWindow::class)->start($this->app->make('request'), $event->user);
            });
        });

        $this->app->bind(TwoFactorLoginResponse::class, fn (Application $app): VerifiedTwoFactorLoginResponse => new VerifiedTwoFactorLoginResponse(
            $app->make(VerifiedMfaSession::class),
            $app->make('auth')->guard('web'),
        ));

        $this->callAfterResolving(RateLimiter::class, function (RateLimiter $limiter): void {
            $limits = new AuthenticationRateLimits;
            $limiter->for('shade-login', $limits->login(...));
            $limiter->for('shade-two-factor', $limits->challenge(...));
            $limiter->for('shade-password-link', $limits->passwordLink(...));
            $limiter->for('shade-password-reset', $limits->passwordReset(...));
        });
    }
}
