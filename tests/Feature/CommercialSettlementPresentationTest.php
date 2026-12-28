<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** Blade/route declarations only; no browser, authentication or database execution. */
class CommercialSettlementPresentationTest extends TestCase
{
    public function test_commercial_settlement_routes_remain_inactive(): void
    {
        foreach ([
            'workspace',
            'advances.store',
            'bills.charges',
            'bills.post-itemized',
            'invoices.charges',
            'invoices.post-itemized',
            'delivery-rules.store',
            'delivery-overrides.store',
            'delivery-eligibility.evaluate',
        ] as $action) {
            $this->assertNull(app('router')->getRoutes()->getByName('commercial.settlements.'.$action));
        }
    }

    public function test_route_source_preserves_protected_middleware_and_http_methods(): void
    {
        $this->assertNull(app('router')->getRoutes()->getByName('commercial.settlements.workspace'));
        require base_path('routes/commercial-settlements.php');
        app('router')->getRoutes()->refreshNameLookups();

        foreach ([
            'workspace' => ['GET', 'HEAD'],
            'advances.store' => ['POST'],
            'bills.charges' => ['POST'],
            'bills.post-itemized' => ['POST'],
            'invoices.charges' => ['POST'],
            'invoices.post-itemized' => ['POST'],
            'delivery-rules.store' => ['POST'],
            'delivery-overrides.store' => ['POST'],
            'delivery-eligibility.evaluate' => ['GET', 'HEAD'],
        ] as $action => $methods) {
            $route = app('router')->getRoutes()->getByName('commercial.settlements.'.$action);
            $this->assertNotNull($route);
            $this->assertSame($methods, $route->methods());
            foreach (['web', 'auth:web', 'account.active', 'auth.mfa'] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
        }
    }

    public function test_commercial_workspace_gates_each_mutation_control_cleanly(): void
    {
        $this->withoutVite();

        $allDenied = view('preview.commercial-settlements', [
            'actorId' => '9',
            'permissions' => [
                'determineBillCharges' => false,
                'postBillItemized' => false,
                'determineInvoiceCharges' => false,
                'postInvoiceItemized' => false,
                'manageDeliveryRule' => false,
                'overrideDeliveryEligibility' => false,
            ],
        ])->render();
        $this->assertStringContainsString('data-commercial-settlements', $allDenied);
        $this->assertStringContainsString('data-delivery-eligibility-controls disabled', $allDenied);
        $this->assertStringNotContainsString('data-bill-charges-submit', $allDenied);
        $this->assertStringNotContainsString('data-advance-save', $allDenied);
        $this->assertStringNotContainsString('data-delivery-override-approve', $allDenied);
        $this->assertStringNotContainsString('<form', $allDenied);

        $allGranted = view('preview.commercial-settlements', [
            'actorId' => '9',
            'endpoints' => ['advance' => '/commercial/settlements/orders/__ORDER__/advances'],
            'permissions' => [
                'recordAdvance' => true,
                'determineBillCharges' => true,
                'postBillItemized' => true,
                'determineInvoiceCharges' => true,
                'postInvoiceItemized' => true,
                'manageDeliveryRule' => true,
                'overrideDeliveryEligibility' => true,
            ],
        ])->render();
        foreach ([
            'data-advance-save',
            'data-advance-voucher',
            'data-bill-charges-submit disabled',
            'data-bill-itemized-post disabled',
            'data-invoice-charges-submit disabled',
            'data-invoice-itemized-post disabled',
            'data-delivery-rule-save disabled',
            'data-delivery-override-approve disabled',
        ] as $needle) {
            $this->assertStringContainsString($needle, $allGranted);
        }
    }
}
