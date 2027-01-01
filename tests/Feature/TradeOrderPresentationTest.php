<?php

namespace Tests\Feature;

use App\CommercialChargeBreakdown;
use App\Http\TradeFulfilmentDraftController;
use App\Models\User;
use App\SupplierBillPayable;
use App\TradeFulfilmentDraftService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/** Controlled Blade rendering only, not a browser test or authenticated order workflow. */
class TradeOrderPresentationTest extends TestCase
{
    public function test_supplier_bill_save_rejects_invalid_review_before_resolving_persistence(): void
    {
        $order = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $bill = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $user = new User;
        $user->setAttribute('id', 9);
        Gate::define('purchase.fulfilments.allocate_bill', static fn (?User $actor): bool => true);
        Crypt::swap(new Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
        $serviceResolutions = 0;
        app()->bind(TradeFulfilmentDraftService::class, static function () use (&$serviceResolutions): never {
            $serviceResolutions++;
            throw new \LogicException('Rejected review reached persistence.');
        });
        $review = ['purpose' => 'supplier-bill-draft', 'order' => $order, 'actor' => '9', 'bill' => $bill,
            'allocations' => ['cccccccc-cccc-4ccc-8ccc-cccccccccccc']];
        $seal = static fn (array $fields): string => Crypt::encryptString(json_encode($fields, JSON_THROW_ON_ERROR));
        $envelope = json_decode(base64_decode($seal($review), true), true, flags: JSON_THROW_ON_ERROR);
        $envelope['value'][0] = $envelope['value'][0] === 'A' ? 'B' : 'A';
        foreach ([
            'changed ciphertext' => base64_encode(json_encode($envelope, JSON_THROW_ON_ERROR)),
            'another user' => $seal([...$review, 'actor' => '10']),
            'another order' => $seal([...$review, 'order' => $bill]),
            'another purpose' => $seal([...$review, 'purpose' => 'other']),
            'missing token' => '',
        ] as $case => $token) {
            $request = Request::create('/synthetic-bill', 'POST', ['review_token' => $token]);
            $request->setUserResolver(static fn () => $user);
            try {
                (new TradeFulfilmentDraftController)->saveReviewedBill($request, 'purchase', $order);
                $this->fail('Accepted '.$case);
            } catch (HttpExceptionInterface $error) {
                $this->assertSame(422, $error->getStatusCode(), $case);
            }
        }
        $this->assertSame(0, $serviceResolutions);
    }

    public function test_supplier_bill_result_offers_an_identical_retry_only_for_an_unconfirmed_save(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('trade.fulfilment-drafts.bill-draft-store'));
        require base_path('routes/trade-fulfilment-drafts.php');
        app('router')->getRoutes()->refreshNameLookups();
        $order = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $bill = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $token = 'synthetic-review-token';
        foreach (['created' => 'Draft saved', 'replayed' => 'Previously saved draft confirmed', 'unknown' => 'Save unconfirmed'] as $case => $heading) {
            $result = $case === 'unknown' ? null : ['bill_key' => $bill, 'allocation_keys' => ['first', 'second'], 'replayed' => $case === 'replayed'];
            $html = view('preview.supplier-bill-draft-result', ['result' => $result, 'orderKey' => $order,
                'billKey' => $bill, 'reviewToken' => $token])->render();
            $this->assertStringContainsString('<h2>'.$heading.'</h2>', $html);
            $this->assertStringContainsString('<code>'.$bill.'</code>', $html);
            if ($case === 'unknown') {
                $this->assertStringContainsString('method="post" action="/trade/purchase/orders/'.$order.'/fulfilment-drafts/supplier-bill-drafts"', $html);
                $this->assertStringContainsString('name="review_token" value="'.$token.'"', $html);
                $this->assertStringContainsString('name="_token"', $html);
            } else {
                $this->assertStringContainsString('Receipt allocations included: 2', $html);
                $this->assertStringNotContainsString('name="review_token"', $html);
            }
        }
    }

    public function test_saved_supplier_bill_presents_exact_match_mismatch_unknown_charges_and_unpopulated_approved_state(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('trade.fulfilment-drafts.bill-payable'));
        require base_path('routes/trade-fulfilment-drafts.php');
        app('router')->getRoutes()->refreshNameLookups();
        Gate::define('purchase.fulfilments.determine_bill_payable', static fn (?User $actor): bool => true);

        $orderKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $billKey = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $receiptKey = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        $allocationKey = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $lines = [
            ['quantity' => '1.500000', 'unit_price_bdt' => '101.250000'],
            ['quantity' => '2.500000', 'unit_price_bdt' => '199.250000'],
            ['quantity' => '1.200000', 'unit_price_bdt' => '291.670000'],
        ];
        $base = [
            'header' => (object) [
                'bill_key' => $billKey,
                'state' => 'approved',
                'recorded_at' => '2026-12-10 09:00:00+06',
                'submitted_by' => 8,
                'submitted_at' => '2026-12-10 10:00:00+06',
                'approved_by' => 12,
                'approved_at' => '2026-12-10 11:00:00+06',
            ],
            'invoice' => (object) ['invoice_number' => 'INV-2026-0101', 'invoice_date' => '2026-12-10'],
            'order' => (object) ['orderKey' => $orderKey, 'partyId' => 5, 'warehouseId' => 2],
            'rows' => collect([(object) [
                'receipt_key' => $receiptKey,
                'order_key' => $orderKey,
                'allocation_key' => $allocationKey,
                'unrounded_amount_bdt' => '1000.004',
            ]]),
            'items' => collect(array_map(static fn (array $line, int $index): object => (object) [
                'product_id' => 7 + $index,
                'receipt_key' => $receiptKey,
                'order_line_key' => sprintf('00000000-0000-4000-8000-%012d', $index + 1),
                ...$line,
            ], $lines, array_keys($lines))),
            'unrounded_subtotal_bdt' => '1000.004',
            'goods_subtotal_bdt' => '1000.00',
            'payable' => null,
        ];

        $charges = CommercialChargeBreakdown::evaluate('supplier_bill', '1000.00', '10', '4', 'deduct', '2', '0', '0', '992');
        $proposed = view('preview.saved-supplier-bill-draft', [...$base, 'correction' => $charges,
            'header' => (object) [...(array) $base['header'], 'state' => 'submitted', 'approved_by' => null]])->render();
        $this->assertStringContainsString('Proposed payable · 992.00 BDT', $proposed);
        $active = view('preview.saved-supplier-bill-draft', [...$base, 'correction' => $charges, 'payable' => (object) $charges->supplierPayableFields()])->render();
        $this->assertStringContainsString('Active payable · 992.00 BDT', $active);
        $this->assertStringNotContainsString('no discount, VAT/tax', $active);
        $previouslyApprovedHtml = view('preview.saved-supplier-bill-draft', $base)->render();
        $this->assertStringContainsString('Payable not yet determined.', $previouslyApprovedHtml);
        $this->assertStringNotContainsString('Payable determined:', $previouslyApprovedHtml);
        $corrected = view('preview.saved-supplier-bill-draft', [...$base, 'receiptCorrections' => [$receiptKey => '2026-12-30']])->render();
        $this->assertStringContainsString('Receipt reversed on 2026-12-30', $corrected);
        $this->assertStringContainsString('current outstanding amounts', $corrected);
        $this->assertStringNotContainsString('Round each line before adding', $previouslyApprovedHtml);
        $this->assertStringContainsString('action="/trade/purchase/orders/'.$orderKey.'/fulfilment-drafts/supplier-bill-drafts/'.$billKey.'/payable"', $previouslyApprovedHtml);

        $noCharges = ['discount' => 'none', 'vat_tax' => 'none', 'ait' => 'none', 'freight' => 'none', 'other_charges' => 'none'];
        $mismatchHtml = view('preview.saved-supplier-bill-draft', [
            ...$base,
            'payableEvaluation' => SupplierBillPayable::evaluate($lines, '1000.01', $noCharges),
        ])->render();
        $this->assertStringContainsString('Payable is not finalized.', $mismatchHtml);
        $this->assertStringContainsString('No automatic adjustment was applied.', $mismatchHtml);
        $this->assertStringContainsString('Printed supplier invoice total (1000.01 BDT) differs from the rounded goods subtotal (1000.00 BDT) by <strong>0.01 BDT</strong>.', $mismatchHtml);

        $unknownChargesHtml = view('preview.saved-supplier-bill-draft', [
            ...$base,
            'payableEvaluation' => SupplierBillPayable::evaluate($lines, '1000.00', [...$noCharges, 'ait' => 'unknown']),
        ])->render();
        $this->assertStringContainsString('Payable is not finalized.', $unknownChargesHtml);
        $this->assertStringContainsString('Unconfirmed charge categories cannot be assumed zero: ait.', $unknownChargesHtml);

        $exactMatchHtml = view('preview.saved-supplier-bill-draft', [
            ...$base,
            'payable' => (object) ['payable_bdt' => '1000.00', 'printed_total_bdt' => '1000.00'],
        ])->render();
        $this->assertStringContainsString('Payable determined: <strong>1000.00 BDT</strong>', $exactMatchHtml);
        $this->assertStringContainsString('Ledger posting is pending chart-of-accounts mapping and posting authorization.', $exactMatchHtml);
        $this->assertStringNotContainsString('Determine payable amount (first-stage bill without charges)', $exactMatchHtml);
    }

    public function test_order_directories_require_each_separate_catalog_view_permission(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('catalog.products.index'));
        require base_path('routes/catalog.php');
        app('router')->getRoutes()->refreshNameLookups();

        foreach (['purchase', 'sales'] as $kind) {
            $party = $kind === 'purchase' ? 'suppliers' : 'customers';
            $otherParty = $kind === 'purchase' ? 'customers' : 'suppliers';
            for ($mask = 0; $mask < 8; $mask++) {
                $allowed = [$party => (bool) ($mask & 1), 'warehouses' => (bool) ($mask & 2), 'products' => (bool) ($mask & 4)];
                foreach ([...$allowed, $otherParty => false] as $module => $permitted) {
                    Gate::define('catalog.'.$module.'.view', static fn (?User $user): bool => $permitted);
                }

                $html = view('preview.trade-order-workspace', [
                    'kind' => $kind, 'title' => 'Synthetic Order workspace',
                    'endpoint' => '/trade/'.$kind.'/orders',
                    'permissions' => array_fill_keys(['create', 'edit', 'submit', 'approve', 'return'], false),
                ])->render();

                foreach (['party' => $party, 'warehouse' => 'warehouses', 'product' => 'products'] as $target => $module) {
                    if ($allowed[$module]) {
                        $this->assertStringContainsString('data-directory-target="'.$target.'"', $html);
                        $this->assertStringContainsString('data-directory-endpoint="/catalog/'.$module.'"', $html);
                    } else {
                        $this->assertStringNotContainsString('data-directory-target="'.$target.'"', $html);
                        $this->assertStringNotContainsString('data-directory-endpoint="/catalog/'.$module.'"', $html);
                    }
                }
                $this->assertStringNotContainsString('data-directory-endpoint="/catalog/'.$otherParty.'"', $html);
                $this->assertStringContainsString('data-work-details disabled', $html);
                $this->assertStringNotContainsString('data-work-action="create"', $html);
                $this->assertStringNotContainsString('data-work-action="approve"', $html);
                $this->assertStringNotContainsString('<form', $html);
            }
        }
    }

    public function test_optional_order_navigation_and_directories_render_without_registered_destinations(): void
    {
        $this->withoutVite();
        foreach (['suppliers', 'customers', 'warehouses', 'products'] as $module) {
            Gate::define('catalog.'.$module.'.view', static fn (?User $user): bool => true);
            $this->assertNull(app('router')->getRoutes()->getByName('catalog.'.$module.'.index'));
        }
        $this->assertNull(app('router')->getRoutes()->getByName('trade.orders.show'));
        $this->assertNull(app('router')->getRoutes()->getByName('trade.fulfilment-drafts.workspace'));

        foreach (['purchase', 'sales'] as $kind) {
            Gate::define($kind.'.orders.view', static fn (?User $user): bool => true);
            Gate::define($kind.'.fulfilments.view', static fn (?User $user): bool => true);
            $orderKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
            $order = view('preview.trade-order-workspace', [
                'kind' => $kind, 'title' => 'Synthetic Order workspace', 'endpoint' => '/trade/'.$kind.'/orders',
                'permissions' => array_fill_keys(['create', 'edit', 'submit', 'approve', 'return'], false),
            ])->render();
            $fulfilment = view('preview.trade-fulfilment-workspace', [
                'kind' => $kind, 'orderKey' => $orderKey, 'title' => 'Synthetic fulfilment workspace',
                'endpoint' => '/trade/'.$kind.'/orders/'.$orderKey.'/fulfilment-drafts', 'permissions' => [],
            ])->render();

            $this->assertStringContainsString('data-trade-order-workspace', $order);
            $this->assertStringNotContainsString('data-order-directory', $order);
            $this->assertStringNotContainsString('data-work-fulfilment-link', $order);
            $this->assertStringContainsString('data-fulfilment-workspace', $fulfilment);
            $this->assertStringNotContainsString('data-fulfil-order-source', $fulfilment);
        }
    }

    public function test_order_and_fulfilment_navigation_requires_each_destination_view_permission(): void
    {
        $this->withoutVite();
        require base_path('routes/trade-orders.php');
        require base_path('routes/trade-fulfilment-drafts.php');
        app('router')->getRoutes()->refreshNameLookups();
        $orderKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $receiptData = ['kind' => 'purchase', 'orderKey' => $orderKey, 'title' => 'Goods Receipt', 'endpoint' => '/trade/purchase/orders/'.$orderKey.'/fulfilment-drafts', 'permissions' => []];
        Gate::define('purchase.fulfilments.post', static fn (?User $user): bool => true);
        $this->assertStringNotContainsString('data-reverse-receipt', view('preview.trade-fulfilment-workspace', $receiptData)->render());
        Gate::define('accounting.journals.reverse', static fn (?User $user): bool => true);
        $this->assertStringNotContainsString('data-replacement-picker', view('preview.trade-fulfilment-workspace', $receiptData)->render());
        foreach (['allocate_bill', 'submit_bill', 'return_bill'] as $ability) {
            Gate::define('purchase.fulfilments.'.$ability, static fn (?User $user): bool => true);
        }
        $billKey = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $this->assertStringNotContainsString('data-save-correction', view('preview.trade-fulfilment-workspace', $receiptData)->render());
        Gate::define('purchase.bills.determine_charges', static fn (?User $user): bool => true);
        $remainingOrder = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        session(['receipt_status' => 'Reversed', 'receipt_review_orders' => [$billKey => $remainingOrder]]);
        $receiptHtml = view('preview.trade-fulfilment-workspace', $receiptData)->render();
        session()->forget(['receipt_status', 'receipt_review_orders']);
        $this->assertStringContainsString(route('trade.fulfilment-drafts.bill-review', ['kind' => 'purchase',
            'order' => $remainingOrder, 'bill' => $billKey, 'action' => 'submit'], false), $receiptHtml);
        $this->assertStringContainsString('data-reverse-receipt hidden', $receiptHtml);
        $this->assertStringContainsString('<select name="replacement_allocation_key"', $receiptHtml);
        $this->assertStringNotContainsString('<input name="replacement_allocation_key"', $receiptHtml);
        $this->assertStringContainsString('data-refresh-replacements', $receiptHtml);
        $this->assertStringContainsString('data-replacement-preview hidden', $receiptHtml);
        $this->assertStringContainsString('data-preview-items', $receiptHtml);
        $this->assertStringContainsString('data-preview-totals', $receiptHtml);
        $this->assertStringContainsString('data-preview-settlement hidden', $receiptHtml);
        $this->assertStringContainsString('After replacement (estimate)', $receiptHtml);
        $this->assertStringContainsString('data-preview-amounts', $receiptHtml);
        $this->assertStringContainsString('data-save-correction', $receiptHtml);
        $this->assertStringContainsString('data-printed-total', $receiptHtml);
        $this->assertStringContainsString('type="button" data-reset-charges', $receiptHtml);
        foreach (['discount_bdt', 'vat_tax_bdt', 'freight_bdt', 'other_charges_bdt', 'ait_sign', 'ait_bdt'] as $field) {
            $this->assertStringContainsString('data-charge="'.$field.'"', $receiptHtml);
            $this->assertStringNotContainsString('name="'.$field.'"', $receiptHtml);
        }
        $this->assertStringContainsString('Resubmit the corrected draft for independent approval', $receiptHtml);
        $this->assertStringContainsString(route('purchase.receipts.reverse', [$orderKey, '__receipt__'], false), $receiptHtml);
        $this->assertStringContainsString('name="reversal_key"', $receiptHtml);
        $this->assertSame(app('router')->getRoutes()->getByName('sales.deliveries.reverse')->middleware(), app('router')->getRoutes()->getByName('purchase.receipts.reverse')->middleware());

        foreach (['purchase', 'sales'] as $kind) {
            foreach ([false, true] as $orderView) {
                foreach ([false, true] as $fulfilmentView) {
                    Gate::define($kind.'.orders.view', static fn (?User $user): bool => $orderView);
                    Gate::define($kind.'.fulfilments.view', static fn (?User $user): bool => $fulfilmentView);
                    $order = view('preview.trade-order-workspace', [
                        'kind' => $kind, 'title' => 'Synthetic Order workspace', 'endpoint' => '/trade/'.$kind.'/orders',
                        'permissions' => array_fill_keys(['create', 'edit', 'submit', 'approve', 'return'], false),
                    ])->render();
                    $fulfilment = view('preview.trade-fulfilment-workspace', [
                        'kind' => $kind, 'orderKey' => $orderKey, 'title' => 'Synthetic fulfilment workspace',
                        'endpoint' => '/trade/'.$kind.'/orders/'.$orderKey.'/fulfilment-drafts', 'permissions' => [],
                    ])->render();

                    if ($fulfilmentView) {
                        $this->assertStringContainsString('<a data-work-fulfilment-link hidden', $order);
                        $this->assertStringContainsString('data-work-fulfilment-template="/trade/'.$kind.'/orders/00000000-0000-4000-8000-000000000000/fulfilment-drafts/workspace"', $order);
                    } else {
                        $this->assertStringNotContainsString('data-work-fulfilment-link', $order);
                    }
                    if ($orderView) {
                        $this->assertStringContainsString('data-order-source-endpoint="/trade/'.$kind.'/orders/'.$orderKey.'"', $fulfilment);
                        $this->assertStringContainsString('data-fulfil-order-load disabled', $fulfilment);
                        $this->assertStringContainsString('href="/trade/'.$kind.'/orders/workspace?order='.$orderKey.'"', $fulfilment);
                        $this->assertStringContainsString('Ordered quantity is not remaining capacity or available stock.', $fulfilment);
                    } else {
                        $this->assertStringNotContainsString('data-fulfil-order-source', $fulfilment);
                        $this->assertStringNotContainsString('Return to Order workspace', $fulfilment);
                    }
                    $this->assertStringNotContainsString('data-fulfil-action="create"', $fulfilment);
                    $this->assertStringNotContainsString('data-fulfil-action="edit"', $fulfilment);
                }
            }
        }
    }

    public function test_fulfilment_workspace_renders_only_permitted_draft_controls_and_stays_inactive(): void
    {
        $this->withoutVite();
        $orderKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        foreach (['purchase', 'sales'] as $kind) {
            foreach ([['create' => true, 'edit' => true], ['submit' => true], ['approve' => true], ['return' => true], []] as $permissions) {
                $html = view('preview.trade-fulfilment-workspace', [
                    'kind' => $kind, 'orderKey' => $orderKey, 'title' => $kind === 'purchase' ? 'Goods Receipt drafts' : 'Delivery drafts',
                    'endpoint' => '/trade/'.$kind.'/orders/'.$orderKey.'/fulfilment-drafts', 'permissions' => $permissions,
                ])->render();
                $this->assertStringContainsString('data-fulfilment-workspace', $html);
                $this->assertStringContainsString('data-fulfil-controls disabled', $html);
                $this->assertStringContainsString('data-fulfil-details disabled', $html);
                $this->assertStringContainsString('This protected route is not activated.', $html);
                $this->assertStringContainsString('Drafts do not reserve or move stock', $html);
                $this->assertStringContainsString('data-fulfil-pending hidden', $html);
                $this->assertStringContainsString('data-fulfil-list-controls disabled', $html);
                $this->assertStringContainsString('data-fulfil-list-previous disabled', $html);
                $this->assertStringContainsString('data-fulfil-list-next disabled', $html);
                $this->assertStringContainsString('data-fulfil-list-rows', $html);
                $this->assertStringContainsString('data-fulfil-review-panel hidden', $html);
                $this->assertStringContainsString('class="quantity-document-review" data-fulfil-review-text', $html);
                $this->assertStringContainsString('Review reflects the editor contents.', $html);
                $this->assertStringContainsString('Reviewing does not reserve or move stock.', $html);
                $this->assertStringNotContainsString('<pre data-fulfil-review-text', $html);
                foreach (['create', 'edit', 'submit', 'approve', 'return'] as $action) {
                    if ($permissions[$action] ?? false) {
                        $this->assertStringContainsString('data-fulfil-action="'.$action.'" disabled', $html);
                    } else {
                        $this->assertStringNotContainsString('data-fulfil-action="'.$action.'"', $html);
                    }
                }
                $this->assertStringNotContainsString('<form', $html);
            }
        }
        foreach (['workspace', 'index', 'store', 'show', 'update', 'review'] as $action) {
            $this->assertNull(app('router')->getRoutes()->getByName('trade.fulfilment-drafts.'.$action));
        }
    }

    public function test_workspace_return_control_requires_an_explicit_presentation_permission(): void
    {
        $this->withoutVite();
        foreach (['purchase', 'sales'] as $kind) {
            foreach ([true, false, null] as $allowed) {
                $permissions = ['create' => false, 'edit' => false, 'submit' => false, 'approve' => false];
                if ($allowed !== null) {
                    $permissions['return'] = $allowed;
                }
                $html = view('preview.trade-order-workspace', [
                    'kind' => $kind, 'title' => 'Synthetic Order workspace',
                    'endpoint' => '/trade/'.$kind.'/orders', 'permissions' => $permissions,
                ])->render();

                $this->assertStringContainsString('data-work-controls disabled', $html);
                $this->assertStringContainsString('This protected route is not activated.', $html);
                $this->assertStringContainsString('Approved Orders cannot be reopened here.', $html);
                $this->assertStringContainsString('data-work-review-panel hidden', $html);
                $this->assertStringContainsString('class="quantity-document-review" data-work-review-text', $html);
                $this->assertStringContainsString('IDs are internal references; names and current availability are not verified here.', $html);
                $this->assertStringNotContainsString('<pre data-work-review-text', $html);
                $this->assertStringNotContainsString('data-work-action="approve"', $html);
                if ($allowed === true) {
                    $this->assertStringContainsString('data-can-return="true"', $html);
                    $this->assertStringContainsString('data-work-action="return" disabled>Return submitted Order to draft</button>', $html);
                } else {
                    $this->assertStringNotContainsString('data-work-action="return"', $html);
                    $this->assertStringNotContainsString('data-can-return="true"', $html);
                }
            }
        }
        $this->assertNull(app('router')->getRoutes()->getByName('trade.orders.return'));
    }

    public function test_order_previews_are_get_only_and_protected_order_routes_remain_inactive(): void
    {
        $routes = app('router')->getRoutes();
        foreach (['purchase', 'sales'] as $kind) {
            $route = $routes->getByName('preview.orders.'.$kind);
            $this->assertNotNull($route);
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->assertSame('preview/orders/'.$kind, $route->uri());
        }
        foreach (['workspace', 'index', 'store', 'show', 'update', 'submit', 'approve', 'return'] as $action) {
            $this->assertNull($routes->getByName('trade.orders.'.$action));
        }
    }

    public function test_both_order_screens_render_with_preview_assets_and_disabled_server_actions(): void
    {
        $hotFile = storage_path('framework/testing-trade-order-preview.hot');
        $this->assertFileDoesNotExist($hotFile);
        $manifestPath = public_path('preview-build/manifest.json');
        $this->assertFileExists($manifestPath);
        $manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        app()->instance(Vite::class, (new Vite)->useBuildDirectory('preview-build')->useHotFile($hotFile));
        foreach (['purchase' => 'Purchase Order', 'sales' => 'Sales Order'] as $kind => $title) {
            $html = view('preview.trade-order', compact('kind', 'title'))->render();
            foreach (['resources/css/app.css', 'resources/js/app.js'] as $entry) {
                $file = $manifest[$entry]['file'];
                $this->assertMatchesRegularExpression('/\Aassets\/app-[A-Za-z0-9_-]+\.(?:css|js)\z/', $file);
                $this->assertFileExists(public_path('preview-build/'.$file));
                $this->assertStringContainsString('/preview-build/'.$file, $html);
            }
            $this->assertStringContainsString($title.' draft', $html);
            $this->assertStringContainsString($kind === 'purchase' ? 'Supplier ID' : 'Customer ID', $html);
            $this->assertStringContainsString('data-order-controls disabled', $html);
            $this->assertStringContainsString('data-trade-order-list', $html);
            $this->assertStringContainsString('data-list-controls disabled', $html);
            $this->assertStringContainsString('data-list-previous disabled', $html);
            $this->assertStringContainsString('data-list-next disabled', $html);
            $this->assertStringNotContainsString('data-order-list-url', $html);
            $this->assertStringContainsString('type="button" disabled>Save draft', $html);
            $this->assertStringContainsString('type="button" disabled>Submit', $html);
            $this->assertStringContainsString('type="button" disabled>Approve', $html);
            $this->assertStringContainsString('Unsaved draft review', $html);
            $this->assertStringContainsString('data-order-error role="alert" hidden', $html);
            $this->assertStringNotContainsString('<form', $html);
            $this->assertStringNotContainsString('data-endpoint', $html);
            $this->assertStringNotContainsString('/@vite/client', $html);
            $this->assertStringNotContainsString('/build/assets/', $html);
        }
    }
}
