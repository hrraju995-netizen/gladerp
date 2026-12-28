<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Blade/route declarations only; no browser, authentication or database execution. */
class UserAdministrationPresentationTest extends TestCase
{
    public function test_user_administration_routes_remain_inactive(): void
    {
        foreach (['workspace', 'index', 'search', 'store', 'disable', 'reactivate', 'invite'] as $action) {
            $this->assertNull(app('router')->getRoutes()->getByName('security.users.'.$action));
        }
    }

    public function test_route_source_preserves_protected_middleware_and_http_methods(): void
    {
        $this->assertNull(app('router')->getRoutes()->getByName('security.users.workspace'));
        require base_path('routes/user-administration.php');
        app('router')->getRoutes()->refreshNameLookups();
        foreach (['workspace' => ['GET', 'HEAD'], 'index' => ['GET', 'HEAD'], 'search' => ['POST'], 'store' => ['POST'],
            'disable' => ['POST'], 'reactivate' => ['POST'], 'invite' => ['POST']] as $action => $methods) {
            $route = app('router')->getRoutes()->getByName('security.users.'.$action);
            $this->assertNotNull($route);
            $this->assertSame($methods, $route->methods());
            foreach (['web', 'auth:web', 'account.active', 'auth.mfa'] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
        }
        foreach (['delete', 'activate', 'permissions', 'warehouse-assignments'] as $action) {
            $this->assertNull(app('router')->getRoutes()->getByName('security.users.'.$action));
        }
    }

    public function test_mutation_controls_require_each_presentation_permission(): void
    {
        $this->withoutVite();
        for ($mask = 0; $mask < 16; $mask++) {
            $permissions = ['create' => (bool) ($mask & 1), 'invite' => (bool) ($mask & 2),
                'disable' => (bool) ($mask & 4), 'reactivate' => (bool) ($mask & 8)];
            $html = view('preview.user-administration', ['endpoint' => '/security/users', 'actorId' => '7', 'permissions' => $permissions])->render();
            foreach (['data-user-list-controls disabled', 'data-user-selected-controls disabled', 'data-user-pending hidden',
                'data-user-search', 'data-user-state', 'data-user-list-reset',
                'value="pending"', 'value="active"', 'value="disabled"',
                'This protected route is not activated.', 'Invitation delivery remains disabled.'] as $text) {
                $this->assertStringContainsString($text, $html);
            }
            foreach ($permissions as $action => $allowed) {
                if ($allowed) {
                    $this->assertStringContainsString('data-user-'.$action.' disabled', $html);
                } else {
                    $this->assertStringNotContainsString('data-user-'.$action.' disabled', $html);
                }
            }
            foreach (['type="password"', 'data-invitation-token', '<form'] as $text) {
                $this->assertStringNotContainsString($text, $html);
            }
        }
    }
}
