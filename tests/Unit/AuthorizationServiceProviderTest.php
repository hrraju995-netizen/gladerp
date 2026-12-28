<?php

namespace Tests\Unit;

use App\AdministratorAccess;
use App\AdministratorPermissions;
use App\Models\User;
use App\Providers\AuthorizationServiceProvider;
use App\UserAdministrationPolicy;
use Illuminate\Auth\Access\Gate;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AuthorizationServiceProviderTest extends TestCase
{
    public function test_provider_defines_only_named_abilities_and_guests_cannot_resolve_access_service(): void
    {
        $container = new Container;
        $resolutions = 0;
        $container->bind(AdministratorAccess::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Guests must not resolve administrator access.');
        });
        $gate = new Gate($container, static fn () => null);
        (new AuthorizationServiceProvider($container))->boot($gate);
        $this->assertSame(UserAdministrationPolicy::class, $gate->policies()[User::class]);
        $this->assertSame(AdministratorPermissions::all(), array_keys($gate->abilities()));
        foreach (AdministratorPermissions::all() as $ability) {
            $this->assertFalse($gate->allows($ability));
        }
        $this->assertFalse($gate->allows('stock.post'));
        $this->assertSame(0, $resolutions);
    }

    public function test_service_resolution_failure_denies_an_authenticated_user(): void
    {
        $container = new Container;
        $resolutions = 0;
        $container->bind(AdministratorAccess::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Synthetic unavailable service.');
        });
        $user = new User;
        $user->setRawAttributes(['id' => 7]);
        $gate = new Gate($container, static fn () => $user);
        (new AuthorizationServiceProvider($container))->boot($gate);
        $this->assertFalse($gate->allows('catalog.products.view'));
        $this->assertSame(1, $resolutions);
        $this->assertFalse($gate->allows('stock.post'));
        $this->assertSame(1, $resolutions);
    }
}
