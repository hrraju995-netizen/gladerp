<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ErpRole;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

/** Blade/route/console declarations only; no browser, authentication or database execution. */
class UserPermissionPresentationTest extends TestCase
{
    public function test_user_permission_routes_remain_inactive(): void
    {
        foreach (['workspace', 'index', 'show', 'update'] as $action) {
            $this->assertNull(app('router')->getRoutes()->getByName('security.permissions.'.$action));
        }
    }

    public function test_route_source_preserves_protected_middleware_and_http_methods(): void
    {
        $this->assertNull(app('router')->getRoutes()->getByName('security.permissions.workspace'));
        require base_path('routes/user-permissions.php');
        app('router')->getRoutes()->refreshNameLookups();

        foreach ([
            'workspace' => ['GET', 'HEAD'],
            'index' => ['GET', 'HEAD'],
            'show' => ['GET', 'HEAD'],
            'update' => ['POST'],
        ] as $action => $methods) {
            $route = app('router')->getRoutes()->getByName('security.permissions.'.$action);
            $this->assertNotNull($route);
            $this->assertSame($methods, $route->methods());
            foreach (['web', 'auth:web', 'account.active', 'auth.mfa'] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
        }
    }

    public function test_permission_workspace_renders_role_and_override_controls_safely(): void
    {
        $this->withoutVite();
        $roles = array_map(
            static fn (ErpRole $role): array => ['value' => $role->value, 'label' => $role->label()],
            ErpRole::cases(),
        );

        foreach ([false, true] as $canManage) {
            $html = view('preview.user-permissions', [
                'endpoint' => '/security/permissions',
                'actorId' => '9',
                'permissions' => ['manage' => $canManage],
                'roles' => $roles,
            ])->render();

            foreach ([
                'data-user-permissions',
                'data-permission-list-controls disabled',
                'data-permission-editor disabled',
                'data-permission-roles',
                'data-permission-grants',
                'data-permission-revokes',
                'This protected permission matrix route is not activated.',
            ] as $needle) {
                $this->assertStringContainsString($needle, $html);
            }

            if ($canManage) {
                $this->assertStringContainsString('data-permission-save disabled', $html);
            } else {
                $this->assertStringNotContainsString('data-permission-save', $html);
            }

            $this->assertStringNotContainsString('<form', $html);
            $this->assertStringNotContainsString('type="password"', $html);
        }
    }

    public function test_provision_administrator_artisan_command_is_registered(): void
    {
        $commands = app(Kernel::class)->all();
        $this->assertArrayHasKey('shade:admin:provision', $commands);
    }
}
