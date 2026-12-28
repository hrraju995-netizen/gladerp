<?php

namespace Tests\Unit;

use App\Http\OpeningStockController;
use App\OpeningStockInput;
use App\OpeningStockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OpeningStockHttpBoundaryTest extends TestCase
{
    public function test_document_search_filters_require_canonical_identities_and_an_ordered_complete_date_range(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        foreach ([[], ['state' => 'all'], ['warehouse_id' => '9007199254740993'],
            ['date_from' => '2024-02-29', 'date_to' => '2024-02-29']] as $valid) {
            $this->assertTrue($factory->make($valid, OpeningStockInput::browseRules())->passes());
        }
        foreach ([['warehouse_id' => '0'], ['warehouse_id' => '02'], ['warehouse_id' => 2],
            ['before' => '-1'], ['state' => 'posted'], ['date_from' => '2026-07-01'], ['date_to' => '2026-07-01'],
            ['date_from' => '2026-07-02', 'date_to' => '2026-07-01'],
            ['date_from' => '2026-02-29', 'date_to' => '2026-03-01'],
            ['date_from' => '0000-01-01', 'date_to' => '2026-07-01'],
            ['date_from' => '2026-7-1', 'date_to' => '2026-07-01']] as $invalid) {
            $this->assertTrue($factory->make($invalid, OpeningStockInput::browseRules())->fails());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_all_http_actions_authorize_before_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(OpeningStockService::class, function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Service must not resolve.');
        });
        foreach (['workspace' => 'view', 'index' => 'view', 'show' => 'view', 'store' => 'create', 'update' => 'edit', 'submit' => 'submit', 'approve' => 'approve', 'returnToDraft' => 'return'] as $method => $action) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with('stock.openings.'.$action)
                ->willThrowException(new AuthorizationException('Synthetic denial.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);
            $controller = new OpeningStockController;
            try {
                match ($method) {
                    'workspace' => $controller->workspace(),
                    'index' => $controller->index(new Request),
                    'store' => $controller->store(new Request),
                    default => $controller->{$method}(new Request, '1'),
                };
                $this->fail('Denied HTTP action returned.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Synthetic denial.', $exception->getMessage());
            }
        }
        $this->assertSame(0, $resolutions);
    }

    public function test_input_rejects_spoofed_state_duplicate_ids_and_unsafe_quantities(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $base = ['warehouse_id' => '2', 'effective_date' => '2026-07-01', 'evidence_reference' => 'Synthetic',
            'lines' => [['product_id' => '9007199254740993', 'quantity' => '1.000001']]];
        $this->assertTrue($factory->make($base, OpeningStockInput::details())->passes());
        $this->assertSame(9007199254740993, OpeningStockInput::lines($base['lines'])[0]['product_id']);
        foreach (['actor_id', 'creator_id', 'approved_by', 'state', 'content_hash', 'approved_content_hash'] as $field) {
            $this->assertTrue($factory->make([...$base, $field => 'synthetic'], OpeningStockInput::details())->fails());
        }
        foreach ([[], [$base['lines'][0], $base['lines'][0]], [['product_id' => '7', 'quantity' => 1.2]],
            [['product_id' => '7', 'quantity' => '0']], [['product_id' => '7', 'quantity' => '0.000000']],
            [['product_id' => '7', 'quantity' => '1.0000001']], [['product_id' => '7', 'quantity' => '1', 'approved' => true]]] as $lines) {
            $this->assertTrue($factory->make([...$base, 'lines' => $lines], OpeningStockInput::details())->fails());
        }
    }
}
