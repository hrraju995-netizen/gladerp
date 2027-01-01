<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\CommercialChargeBreakdown;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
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
            'bills.corrected',
            'bills.post-corrected',
            'bills.reverse-corrected',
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
            'bills.corrected' => ['GET', 'HEAD'],
            'bills.post-corrected' => ['POST'],
            'bills.reverse-corrected' => ['POST'],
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

    public function test_corrected_bill_review_displays_charges_and_suppresses_duplicate_posting(): void
    {
        $this->withoutVite();
        require base_path('routes/commercial-settlements.php');
        app('router')->getRoutes()->refreshNameLookups();
        $data = ['state' => 'posting review', 'billKey' => '11111111-1111-4111-8111-111111111111',
            'bill' => ['supplier_id' => 44, 'warehouse_id' => 1, 'invoice' => (object) ['invoice_number' => 'INV-1', 'invoice_date' => '2026-12-01'],
                'header' => (object) ['submitted_hash' => str_repeat('a', 64)],
                'correction' => CommercialChargeBreakdown::evaluate('supplier_bill', '1000', '50', '150', 'deduct', '50', '100', '20', '1170', 'net_settlement', 'expense_or_income')]];
        $review = view('preview.supplier-bill-review-result', [...$data, 'posting' => null])->render();
        foreach (['1170.00', 'VAT / Tax', 'AIT · deduct', 'Freight', 'Other charges', 'name="review_hash"', 'name="entry_key"', 'name="separate_discount_ledger"', 'name="_token"'] as $needle) {
            $this->assertStringContainsString($needle, $review);
        }
        $this->assertStringNotContainsString('name="payable_bdt"', $review);
        $posted = view('preview.supplier-bill-review-result', [...$data, 'posting' => (object) ['journal_entry_id' => 701, 'posting_date' => '2026-12-15', 'reversal_id' => null]])->render();
        $this->assertStringContainsString('Journal #701', $posted);
        $this->assertStringNotContainsString('name="entry_key"', $posted);
        $this->assertStringNotContainsString('name="reversal_key"', $posted);
        Gate::define('accounting.journals.reverse', static fn (?User $user): bool => true);
        $posting = (object) ['journal_entry_id' => 701, 'posting_date' => '2026-12-15', 'reversal_id' => null];
        $form = view('preview.supplier-bill-review-result', [...$data, 'posting' => $posting])->render();
        foreach (['name="journal_id" value="701"', 'name="reversal_key"', 'name="review_hash"', 'name="reason"', 'min="2026-12-15"', 'reverse-corrected'] as $field) {
            $this->assertStringContainsString($field, $form);
        }
        $posting->reversal_id = 702;
        $posting->reversal_date = '2026-12-16';
        $posting->reversal_reason = 'Duplicate posting';
        $reversed = view('preview.supplier-bill-review-result', [...$data, 'posting' => $posting])->render();
        $this->assertStringContainsString('Reversal journal #702', $reversed);
        $this->assertStringContainsString('Duplicate posting', $reversed);
        $this->assertStringNotContainsString('name="reversal_key"', $reversed);
    }

    public function test_commercial_workspace_gates_each_mutation_control_cleanly(): void
    {
        $this->withoutVite();

        require base_path('routes/commercial-settlements.php');
        app('router')->getRoutes()->refreshNameLookups();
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
            'data-bill-itemized-post',
            'data-invoice-charges-submit disabled',
            'data-invoice-itemized-post disabled',
            'data-delivery-rule-save disabled',
            'data-delivery-override-approve disabled',
        ] as $needle) {
            $this->assertStringContainsString($needle, $allGranted);
        }
    }
}
