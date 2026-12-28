<?php

namespace Tests\Unit;

use App\Http\TradeFulfilmentDraftController;
use App\Http\TradeOrderController;
use App\TradeFulfilmentDraft;
use App\TradeFulfilmentDraftService;
use App\TradeFulfilmentInput;
use App\TradeOrderDocument;
use App\TradeOrderInput;
use App\TradeOrderKind;
use App\TradeOrderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TradeOrderHttpBoundaryTest extends TestCase
{
    private const KEY = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const LINE = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    public function test_supplier_bill_review_requires_the_end_of_the_selection_form(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $rules = TradeFulfilmentInput::billSelectionRules();
        $this->assertTrue($factory->make(['filters' => []], $rules)->passes());
        $keys = [self::KEY, self::LINE];
        $this->assertTrue($factory->make(['filters' => ['allocations' => $keys, 'review' => '1']], $rules)->passes());
        foreach ([['allocations' => [self::KEY]], ['review' => '1'], ['allocations' => $keys, 'review' => '0'],
            ['allocations' => [self::KEY, self::KEY], 'review' => '1']] as $invalid) {
            $this->assertTrue($factory->make(['filters' => $invalid], $rules)->fails());
        }
    }

    public function test_fulfilment_payloads_reject_server_owned_fields_and_invalid_quantities(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $create = ['draft_key' => self::LINE, 'expected_order_version' => 3,
            'lines' => [['order_line_key' => self::LINE, 'quantity' => '0.000001']]];
        $edit = ['expected_version' => 1, 'lines' => $create['lines']];
        foreach (['create' => $create, 'edit' => $edit] as $action => $base) {
            $this->assertTrue($factory->make(['payload' => $base], TradeFulfilmentInput::rules($action))->passes());
            foreach (['actor_id', 'creator_id', 'warehouse_id', 'state', 'posted', 'order_key', 'order_kind', 'creation_hash', 'product_id'] as $field) {
                $this->assertTrue($factory->make(['payload' => [...$base, $field => 'synthetic']], TradeFulfilmentInput::rules($action))->fails(), $field);
            }
            foreach ([[], [$base['lines'][0], $base['lines'][0]],
                [['order_line_key' => self::LINE, 'quantity' => '0']],
                [['order_line_key' => self::LINE, 'quantity' => '1.0000001']],
                [['order_line_key' => self::LINE, 'quantity' => 1.5]],
                [['order_line_key' => self::LINE, 'quantity' => '1', 'product_id' => '7']]] as $lines) {
                $this->assertTrue($factory->make(['payload' => [...$base, 'lines' => $lines]], TradeFulfilmentInput::rules($action))->fails());
            }
            $version = $action === 'create' ? 'expected_order_version' : 'expected_version';
            foreach ([0, 2147483648, 'invalid'] as $value) {
                $this->assertTrue($factory->make(['payload' => [...$base, $version => $value]], TradeFulfilmentInput::rules($action))->fails());
            }
        }
        $this->assertTrue($factory->make(['payload' => [...$edit, 'draft_key' => self::KEY]], TradeFulfilmentInput::rules('edit'))->fails());
    }

    public function test_fulfilment_response_omits_fingerprints_and_preserves_bigint_identities(): void
    {
        $order = TradeOrderDocument::draft(TradeOrderKind::Purchase, self::KEY, 1, 5,
            [['line_key' => self::LINE, 'product_id' => 9007199254740993, 'quantity' => '2']], 9007199254740993)
            ->submit(2, 1)->approve(3, 2);
        $draft = TradeFulfilmentDraft::create(self::LINE, $order, 9007199254740993,
            [['order_line_key' => self::LINE, 'quantity' => '1']]);
        $data = TradeFulfilmentInput::present($draft);
        $this->assertArrayNotHasKey('creation_hash', $data);
        $this->assertArrayNotHasKey('order_content_hash', $data);
        $this->assertSame('9007199254740993', $data['creator_id']);
        $this->assertSame('9007199254740993', $data['last_editor_id']);
        $this->assertSame('9007199254740993', $data['warehouse_id']);
        $this->assertSame('9007199254740993', $data['lines'][0]['product_id']);
        $this->assertSame(1, $data['version']);
        $this->assertSame(3, $data['order_version']);
        $this->assertSame('1.000000', $data['lines'][0]['quantity']);
    }

    public function test_document_review_accepts_only_the_version_and_a_reason_for_return(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        foreach (['submit', 'approve', 'return'] as $action) {
            $rules = TradeFulfilmentInput::rules($action);
            $valid = ['expected_version' => 2];
            if ($action === 'return') {
                $valid['reason'] = 'পরিমাণ সংশোধন করুন';
            }
            $this->assertTrue($factory->make(['payload' => $valid], $rules)->passes());
            foreach (['actor_id', 'approved_by', 'submitted_by', 'state', 'warehouse_id', 'lines'] as $field) {
                $this->assertTrue($factory->make(['payload' => [...$valid, $field => 1]], $rules)->fails());
            }
            foreach ([0, 2147483648, 'invalid'] as $version) {
                $this->assertTrue($factory->make(['payload' => [...$valid, 'expected_version' => $version]], $rules)->fails());
            }
            if ($action === 'return') {
                foreach ([null, "\u{200B}", '   ', "edit\nquantity", str_repeat('a', 1001)] as $reason) {
                    $this->assertTrue($factory->make(['payload' => [...$valid, 'reason' => $reason]], $rules)->fails());
                }
            } else {
                $this->assertTrue($factory->make(['payload' => [...$valid, 'reason' => 'unexpected']], $rules)->fails());
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_fulfilment_http_denies_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(TradeFulfilmentDraftService::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Denied request resolved a service.');
        });
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['workspace' => 'view', 'index' => 'view', 'store' => 'create', 'show' => 'view', 'update' => 'edit',
                'submit' => 'submit', 'approve' => 'approve', 'return' => 'return'] as $method => $action) {
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->once())->method('authorize')->with($kind->value.'.fulfilments.'.$action)
                    ->willThrowException(new AuthorizationException('Synthetic denial.'));
                $container->instance(Gate::class, $gate);
                Facade::clearResolvedInstance(Gate::class);
                try {
                    $controller = new TradeFulfilmentDraftController;
                    if (in_array($method, ['submit', 'approve', 'return'], true)) {
                        $controller->review(new Request, $kind->value, 'invalid-order', 'invalid-draft', $action);
                    } elseif (in_array($method, ['workspace', 'index', 'store'], true)) {
                        $controller->{$method}(new Request, $kind->value, 'invalid-order');
                    } else {
                        $controller->{$method}(new Request, $kind->value, 'invalid-order', 'invalid-draft');
                    }
                    $this->fail('Unauthorized fulfilment request accepted.');
                } catch (AuthorizationException $exception) {
                    $this->assertSame('Synthetic denial.', $exception->getMessage());
                }
                $this->assertSame(0, $resolutions);
            }
        }
    }

    public function test_exact_input_keys_and_line_identities_reject_spoofed_workflow_and_invalid_quantities(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $base = ['order_key' => self::KEY, 'party_id' => '5', 'warehouse_id' => '2',
            'lines' => [['line_key' => self::LINE, 'product_id' => '9007199254740993', 'quantity' => '1.000001']]];
        $this->assertTrue($factory->make(['payload' => $base], TradeOrderInput::rules('create'))->passes());
        $this->assertSame(9007199254740993, TradeOrderInput::lines($base['lines'])[0]['product_id']);
        foreach (['actor_id', 'creator_id', 'approved_by', 'state', 'workflow', 'kind', 'content_hash', 'price', 'unexpected'] as $field) {
            $this->assertTrue($factory->make(['payload' => [...$base, $field => null]], TradeOrderInput::rules('create'))->fails());
        }
        foreach ([[], [$base['lines'][0], $base['lines'][0]],
            [['line_key' => self::LINE, 'product_id' => '7', 'quantity' => 1.5]],
            [['line_key' => self::LINE, 'product_id' => '7', 'quantity' => '0']],
            [['line_key' => self::LINE, 'product_id' => '7', 'quantity' => '1.0000001']],
            [['line_key' => self::LINE, 'product_id' => '7', 'quantity' => '1', 'warehouse_id' => '3']]] as $lines) {
            $this->assertTrue($factory->make(['payload' => [...$base, 'lines' => $lines]], TradeOrderInput::rules('create'))->fails());
        }
        $repeatedProduct = [...$base['lines'], [...$base['lines'][0], 'line_key' => self::KEY]];
        $this->assertTrue($factory->make(['payload' => [...$base, 'lines' => $repeatedProduct]], TradeOrderInput::rules('create'))->passes());
        foreach (['submit', 'approve', 'return'] as $action) {
            $this->assertTrue($factory->make(['payload' => ['expected_version' => 1]], TradeOrderInput::rules($action))->passes());
            $this->assertTrue($factory->make(['payload' => ['expected_version' => 1, 'warehouse_id' => '3']], TradeOrderInput::rules($action))->fails());
            foreach ([0, 2147483648, 'one'] as $version) {
                $this->assertTrue($factory->make(['payload' => ['expected_version' => $version]], TradeOrderInput::rules($action))->fails());
            }
        }
        $edit = $base;
        unset($edit['order_key']);
        $edit['expected_version'] = 1;
        $this->assertTrue($factory->make(['payload' => $edit], TradeOrderInput::rules('edit'))->passes());
        $this->assertTrue($factory->make(['payload' => [...$edit, 'order_key' => self::KEY]], TradeOrderInput::rules('edit'))->fails());
    }

    public function test_supplier_bill_unit_price_accepts_only_positive_exact_bdt_decimals(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $payload = ['allocation_key' => self::KEY, 'expected_version' => 3,
            'lines' => [['order_line_key' => self::KEY, 'quantity' => '1']]];
        $rules = TradeFulfilmentInput::rules('allocate_bill');
        foreach (['0.000001', '1', '999999999999.999999'] as $price) {
            $payload['lines'][0]['unit_price_bdt'] = $price;
            $this->assertTrue($factory->make(['payload' => $payload], $rules)->passes());
        }
        foreach (['0', '0.000000', '-1', '1.2345678', '1000000000000', '1e2', 1.25] as $price) {
            $payload['lines'][0]['unit_price_bdt'] = $price;
            $this->assertTrue($factory->make(['payload' => $payload], $rules)->fails());
        }
    }

    public function test_supplier_bill_payable_rules_require_explicit_charge_states_and_reject_forged_fields(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $rules = TradeFulfilmentInput::billPayableRules();
        $validCharges = [
            'discount' => 'none',
            'vat_tax' => 'none',
            'ait' => 'unknown',
            'freight' => 'present',
            'other_charges' => null,
        ];
        $this->assertTrue($factory->make(['payload' => ['printed_total_bdt' => '1000.00', 'charges' => $validCharges]], $rules)->passes());
        $this->assertTrue($factory->make(['payload' => ['printed_total_bdt' => null]], $rules)->passes());

        foreach ([
            ['printed_total_bdt' => '0.00', 'charges' => $validCharges],
            ['printed_total_bdt' => '-10.00', 'charges' => $validCharges],
            ['printed_total_bdt' => '1000.005', 'charges' => $validCharges],
            ['printed_total_bdt' => '1000.00', 'payable_bdt' => '1000.00', 'charges' => $validCharges],
            ['printed_total_bdt' => '1000.00', 'auto_adjust' => '0.01', 'charges' => $validCharges],
            ['printed_total_bdt' => '1000.00', 'charges' => [...$validCharges, 'discount' => '0']],
            ['printed_total_bdt' => '1000.00', 'charges' => [...$validCharges, 'vat_tax' => false]],
            ['printed_total_bdt' => '1000.00', 'charges' => [...$validCharges, 'ledger_account' => 'none']],
        ] as $invalid) {
            $this->assertTrue($factory->make(['payload' => $invalid], $rules)->fails());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_supplier_bill_payable_endpoint_denies_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(TradeFulfilmentDraftService::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Payable service must not resolve when unauthorized.');
        });
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('purchase.fulfilments.determine_bill_payable')
            ->willThrowException(new AuthorizationException('Synthetic payable denial.'));
        $container->instance(Gate::class, $gate);
        Facade::clearResolvedInstance(Gate::class);

        try {
            (new TradeFulfilmentDraftController)->determineSupplierBillPayable(new Request, 'purchase', 'invalid-order', 'invalid-bill');
            $this->fail('Unauthorized payable determination returned.');
        } catch (AuthorizationException $exception) {
            $this->assertSame('Synthetic payable denial.', $exception->getMessage());
        }
        $this->assertSame(0, $resolutions);
    }

    public function test_search_rejects_scope_overrides_and_unbounded_pages(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $posted = ['filters' => ['state' => 'posted']];
        $this->assertTrue($factory->make($posted, TradeFulfilmentInput::browseRules(TradeOrderKind::Purchase))->passes());
        $this->assertTrue($factory->make($posted, TradeFulfilmentInput::browseRules(TradeOrderKind::Sales))->fails());
        foreach ([[], ['page' => '2'], ['state' => 'draft'], ['page' => '2', 'state' => 'submitted'], ['state' => 'approved']] as $filters) {
            $this->assertTrue($factory->make(['filters' => $filters], TradeFulfilmentInput::browseRules())->passes());
        }
        foreach ([['page' => 0], ['page' => 10001], ['state' => 'posted'], ['state' => ['draft']], ['state' => ''],
            ['warehouse_id' => '2'], ['order_key' => self::KEY], ['kind' => 'sales'], ['actor_id' => '9']] as $filters) {
            $this->assertTrue($factory->make(['filters' => $filters], TradeFulfilmentInput::browseRules())->fails());
        }
        foreach ([[], ['page' => '1'], ['state' => 'approved', 'warehouse_id' => '2', 'party_id' => '5', 'order_key' => self::KEY]] as $filters) {
            $this->assertTrue($factory->make(['filters' => $filters], TradeOrderInput::browseRules())->passes());
        }
        foreach ([['page' => 0], ['page' => 10001], ['state' => 'posted'], ['warehouse_id' => '02'],
            ['warehouse_id' => 2], ['party_id' => '0'], ['order_key' => 'invalid'], ['actor_id' => '9'], ['kind' => 'sales']] as $filters) {
            $this->assertTrue($factory->make(['filters' => $filters], TradeOrderInput::browseRules())->fails());
        }
    }

    public function test_response_projection_omits_hashes_and_preserves_bigint_identities_as_strings(): void
    {
        $document = TradeOrderDocument::draft(TradeOrderKind::Sales, self::KEY, 1, 9007199254740993,
            [['line_key' => self::LINE, 'product_id' => 9007199254740993, 'quantity' => '1']], 2)->submit(2, 1)->approve(3, 2);
        $response = TradeOrderInput::present($document);
        $this->assertSame('9007199254740993', $response['party_id']);
        $this->assertSame('9007199254740993', $response['lines'][0]['product_id']);
        $this->assertSame('2', $response['warehouse_id']);
        $this->assertSame('3', $response['workflow']['approved_by']);
        $this->assertSame(3, $response['workflow']['version']);
        $this->assertArrayNotHasKey('content_hash', $response['workflow']);
        $this->assertArrayNotHasKey('approved_content_hash', $response['workflow']);
        $this->assertSame('1.000000', $response['lines'][0]['quantity']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_return_rejects_invalid_payloads_before_resolving_the_service(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en')));
        $resolutions = 0;
        $container->bind(TradeOrderService::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Invalid return must not resolve a service.');
        });
        foreach (TradeOrderKind::cases() as $kind) {
            foreach ([
                ['document' => 'invalid-key', 'payload' => ['expected_version' => 2]],
                ['document' => self::KEY, 'payload' => []],
                ['document' => self::KEY, 'payload' => ['expected_version' => 0]],
                ['document' => self::KEY, 'payload' => ['expected_version' => 2, 'actor_id' => '9']],
                ['document' => self::KEY, 'payload' => ['expected_version' => 2, 'warehouse_id' => '3']],
                ['document' => self::KEY, 'payload' => ['expected_version' => 2, 'state' => 'draft']],
            ] as $case) {
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->once())->method('authorize')->with($kind->value.'.orders.return');
                $container->instance(Gate::class, $gate);
                Facade::clearResolvedInstance(Gate::class);
                $request = new Request([], $case['payload']);
                $request->setMethod('POST');
                try {
                    (new TradeOrderController)->returnToDraft($request, $kind->value, $case['document']);
                    $this->fail('Invalid return payload accepted.');
                } catch (ValidationException $exception) {
                    $this->assertNotEmpty($exception->errors());
                }
                $this->assertSame(0, $resolutions);
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_action_denies_before_validation_or_service_resolution_for_both_order_kinds(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(TradeOrderService::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Service must not resolve.');
        });
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['workspace' => 'view', 'index' => 'view', 'store' => 'create', 'show' => 'view', 'update' => 'edit', 'submit' => 'submit', 'approve' => 'approve', 'returnToDraft' => 'return'] as $method => $action) {
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->never())->method('allows');
                $gate->expects($this->once())->method('authorize')->with($kind->value.'.orders.'.$action)
                    ->willThrowException(new AuthorizationException('Synthetic denial.'));
                $container->instance(Gate::class, $gate);
                Facade::clearResolvedInstance(Gate::class);
                try {
                    $controller = new TradeOrderController;
                    if (in_array($method, ['workspace', 'index', 'store'], true)) {
                        $controller->{$method}(new Request, $kind->value);
                    } else {
                        $controller->{$method}(new Request, $kind->value, 'invalid-key');
                    }
                    $this->fail('Denied HTTP action returned.');
                } catch (AuthorizationException $exception) {
                    $this->assertSame('Synthetic denial.', $exception->getMessage());
                }
            }
        }
        $this->assertSame(0, $resolutions);
    }
}
