<?php

namespace Tests\Unit;

use App\Http\AuthenticationJsonResponse;
use App\Http\ClearFailedMfaChallenge;
use App\Http\ExpiringTwoFactorLoginRequest;
use App\Providers\AuthenticationServiceProvider;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class AuthenticationHttpContractTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_inactive_provider_defines_only_six_post_routes_with_expected_boundaries(): void
    {
        $base = dirname(__DIR__, 2);
        $this->assertNotContains(AuthenticationServiceProvider::class, require $base.'/bootstrap/providers.php');
        $application = new Application($base);
        $router = new Router(new Dispatcher($application), $application);
        $application->instance('router', $router);
        Facade::setFacadeApplication($application);
        (new AuthenticationServiceProvider($application))->boot();
        $routes = $router->getRoutes();
        $routes->refreshNameLookups();
        $this->assertCount(6, $routes);
        $names = [];
        foreach ($routes as $route) {
            $names[] = $route->getName();
            $this->assertSame(['POST'], $route->methods());
            $this->assertStringStartsWith('auth/', $route->uri());
            $this->assertContains('web', $route->middleware());
            $this->assertContains(AuthenticationJsonResponse::class, $route->middleware());
        }
        $this->assertSame([
            'auth.sign-in', 'auth.mfa.enrollment', 'auth.mfa.enrollment.details',
            'auth.mfa.enrollment.confirm', 'auth.mfa.challenge', 'auth.sign-out',
        ], $names);
        foreach (array_slice($names, 0, 4) as $name) {
            $this->assertContains('guest:web', $routes->getByName($name)->middleware());
            $this->assertContains('throttle:shade-login', $routes->getByName($name)->middleware());
        }
        $challenge = $routes->getByName('auth.mfa.challenge')->middleware();
        $this->assertContains('guest:web', $challenge);
        $this->assertContains(ClearFailedMfaChallenge::class, $challenge);
        $this->assertContains('throttle:shade-two-factor', $challenge);
        $this->assertSame([AuthenticationJsonResponse::class, 'web'], $routes->getByName('auth.sign-out')->middleware());
    }

    public function test_json_contract_prevents_redirect_response_and_sets_sensitive_response_headers(): void
    {
        $request = Request::create('/synthetic', 'POST');
        $request->headers->set('Accept', 'text/html');
        $called = 0;
        $response = (new AuthenticationJsonResponse)->handle($request, function (Request $request) use (&$called): Response {
            $called++;
            $this->assertTrue($request->wantsJson());

            return new RedirectResponse('/synthetic-unexpected');
        });
        $this->assertSame(1, $called);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Location'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_challenge_requires_one_bounded_factor_without_database_validation(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $rules = (new ExpiringTwoFactorLoginRequest)->rules();
        foreach ([
            [['code' => '012345'], true],
            [['recovery_code' => 'synthetic-recovery'], true],
            [[], false],
            [['code' => '', 'recovery_code' => ''], false],
            [['code' => '012345', 'recovery_code' => 'synthetic-recovery'], false],
            [['code' => '12345'], false],
            [['code' => '1234567'], false],
            [['code' => ['012345']], false],
            [['recovery_code' => str_repeat('x', 257)], false],
            [['recovery_code' => ['synthetic']], false],
        ] as [$input, $expected]) {
            $this->assertSame($expected, $factory->make($input, $rules)->passes());
        }
    }
}
