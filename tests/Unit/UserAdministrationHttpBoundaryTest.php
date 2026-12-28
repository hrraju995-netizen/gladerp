<?php

namespace Tests\Unit;

use App\Http\UserAdministrationController;
use App\UserAdministrationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Synthetic validation/container only. The account service and database never resolve. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class UserAdministrationHttpBoundaryTest extends TestCase
{
    public function test_every_action_authorizes_before_validation_or_service_resolution(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        foreach (['workspace' => 'view', 'index' => 'view', 'search' => 'view', 'store' => 'create', 'disable' => 'disable', 'reactivate' => 'reactivate', 'invite' => 'invite'] as $method => $ability) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->never())->method('allows');
            $gate->expects($this->once())->method('authorize')->with('security.users.'.$ability)->willThrowException(new AuthorizationException('Synthetic denial.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);
            try {
                $controller = new UserAdministrationController;
                if (in_array($method, ['workspace', 'index', 'search', 'store'], true)) {
                    $controller->{$method}(new Request);
                } else {
                    $controller->{$method}(new Request, 'invalid');
                }
                $this->fail('Unauthorized action was accepted.');
            } catch (AuthorizationException) {
                $this->assertSame(0, $resolutions);
            }
        }
    }

    public function test_search_rejects_query_strings_unknown_fields_and_invalid_filters_before_service_resolution(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        $this->allow($container);
        $valid = ['page' => 1, 'search' => '', 'state' => 'all'];
        foreach ([new Request(['search' => 'synthetic'], $valid), new Request([], $valid + ['password' => 'synthetic']),
            new Request([], array_replace($valid, ['page' => 0])), new Request([], array_replace($valid, ['page' => 10001])),
            new Request([], array_replace($valid, ['search' => ['synthetic']])),
            new Request([], array_replace($valid, ['search' => str_repeat('a', 256)])),
            new Request([], array_replace($valid, ['search' => "synthetic\nname"])),
            new Request([], array_replace($valid, ['state' => 'unknown'])), new Request([], ['page' => 1, 'state' => 'all'])] as $request) {
            $request->setMethod('POST');
            try {
                (new UserAdministrationController)->search($request);
                $this->fail('Invalid private account search was accepted.');
            } catch (ValidationException) {
                $this->assertSame(0, $resolutions);
            }
        }
    }

    public function test_valid_empty_search_and_each_state_reach_only_the_synthetic_service_binding(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        $this->allow($container);
        foreach (['all', 'pending', 'active', 'disabled'] as $index => $state) {
            $response = (new UserAdministrationController)->search(Request::create('/security/users/search', 'POST', ['page' => 1, 'search' => '', 'state' => $state]));
            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame($index + 1, $resolutions);
            $this->assertStringNotContainsString('synthetic-private-detail', $response->getContent());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_creation_rejects_credentials_and_server_owned_fields(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        $this->allow($container);
        foreach (['password', 'password_confirmation', 'actor_id', 'account_state', 'account_access_version', 'is_admin', 'permissions', 'warehouse_ids', 'token'] as $field) {
            try {
                (new UserAdministrationController)->store(Request::create('/security/users', 'POST', ['name' => 'Synthetic Person', 'email' => 'person@example.invalid', $field => 'synthetic-forged']));
                $this->fail('Server-owned creation field was accepted.');
            } catch (ValidationException) {
                $this->assertSame(0, $resolutions);
            }
        }
    }

    public function test_state_changes_require_canonical_id_and_exact_version_payload(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        $this->allow($container);
        foreach (['disable', 'reactivate'] as $action) {
            foreach ([['0', ['expected_version' => 1]], ['01', ['expected_version' => 1]], ['9223372036854775808', ['expected_version' => 1]],
                ['2', []], ['2', ['expected_version' => 0]], ['2', ['expected_version' => 2147483648]],
                ['2', ['expected_version' => 1, 'actor_id' => 1]], ['2', ['expected_version' => 1, 'account_state' => 'active']]] as [$id, $payload]) {
                try {
                    (new UserAdministrationController)->{$action}(Request::create('/synthetic', 'POST', $payload), $id);
                    $this->fail('Invalid account mutation input was accepted.');
                } catch (ValidationException) {
                    $this->assertSame(0, $resolutions);
                }
            }
        }
    }

    public function test_invitation_delivery_is_blocked_before_service_resolution(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        $this->allow($container);
        $response = (new UserAdministrationController)->invite(new Request, '2');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(['message' => 'Invitation delivery is not enabled. No invitation was issued.'], $response->getData(true));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(0, $resolutions);
    }

    public function test_unavailable_service_returns_a_sanitized_failure(): void
    {
        $resolutions = 0;
        $container = $this->container($resolutions);
        $this->allow($container);
        $response = (new UserAdministrationController)->index(new Request(['page' => 1]));
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame(1, $resolutions);
        $this->assertStringNotContainsString('synthetic-private-detail', $response->getContent());
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    private function container(int &$resolutions): Container
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en')));
        $container->bind(UserAdministrationService::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('synthetic-private-detail');
        });

        return $container;
    }

    private function allow(Container $container): void
    {
        $gate = $this->createMock(Gate::class);
        $gate->method('authorize')->willReturn(Response::allow());
        $container->instance(Gate::class, $gate);
        Facade::clearResolvedInstance(Gate::class);
    }
}
