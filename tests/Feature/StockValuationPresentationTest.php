<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\InventoryCostingMethod;
use Tests\TestCase;

/** Blade/route declarations only; no browser, authentication or database execution. */
class StockValuationPresentationTest extends TestCase
{
    public function test_stock_valuation_routes_remain_inactive(): void
    {
        foreach (['workspace', 'report', 'baseline.store'] as $action) {
            $this->assertNull(app('router')->getRoutes()->getByName('inventory.valuation.'.$action));
        }
    }

    public function test_route_source_preserves_protected_middleware_and_http_methods(): void
    {
        $this->assertNull(app('router')->getRoutes()->getByName('inventory.valuation.workspace'));
        require base_path('routes/stock-valuation.php');
        app('router')->getRoutes()->refreshNameLookups();

        foreach ([
            'workspace' => ['GET', 'HEAD'],
            'report' => ['GET', 'HEAD'],
            'baseline.store' => ['POST'],
        ] as $action => $methods) {
            $route = app('router')->getRoutes()->getByName('inventory.valuation.'.$action);
            $this->assertNotNull($route);
            $this->assertSame($methods, $route->methods());
            foreach (['web', 'auth:web', 'account.active', 'auth.mfa'] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
        }
    }

    public function test_valuation_workspace_renders_safe_disabled_controls(): void
    {
        $this->withoutVite();
        $methods = array_map(
            static fn (InventoryCostingMethod $method): array => ['value' => $method->value, 'label' => $method->label()],
            InventoryCostingMethod::cases(),
        );

        foreach ([false, true] as $canManage) {
            $html = view('preview.stock-valuation', [
                'reportEndpoint' => '/inventory/valuation/warehouses/__WAREHOUSE__',
                'baselineEndpoint' => '/inventory/valuation/baselines',
                'actorId' => '9',
                'permissions' => ['manage' => $canManage],
                'methods' => $methods,
            ])->render();

            $this->assertStringContainsString('data-stock-valuation', $html);
            $this->assertStringContainsString('data-valuation-controls disabled', $html);
            $this->assertStringContainsString('value="weighted_average"', $html);
            $this->assertStringContainsString('value="fifo"', $html);

            if ($canManage) {
                $this->assertStringContainsString('data-valuation-baseline-save disabled', $html);
            } else {
                $this->assertStringNotContainsString('data-valuation-baseline-save', $html);
            }
            $this->assertStringNotContainsString('<form', $html);
        }
    }
}
