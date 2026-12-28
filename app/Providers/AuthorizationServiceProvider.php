<?php

namespace App\Providers;

use App\AdministratorAccess;
use App\AdministratorPermissions;
use App\Models\User;
use App\UserAdministrationPolicy;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Throwable;

/** Not registered. Enable only after reviewed provisioning and runtime verification. */
final class AuthorizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AdministratorAccess::class, fn (Application $app): AdministratorAccess => new AdministratorAccess(
            $app->make(Connection::class),
        ));
    }

    public function boot(Gate $gate): void
    {
        $gate->policy(User::class, UserAdministrationPolicy::class);
        foreach (AdministratorPermissions::all() as $ability) {
            $gate->define($ability, fn (User $user): bool => $this->allows($user, $ability));
        }
    }

    private function allows(User $user, string $ability): bool
    {
        try {
            return $this->app->make(AdministratorAccess::class)->allows($user, $ability);
        } catch (Throwable) {
            return false;
        }
    }
}
