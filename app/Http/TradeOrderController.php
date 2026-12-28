<?php

namespace App\Http;

use App\OpeningStockInput;
use App\TradeOrderInput;
use App\TradeOrderKind;
use App\TradeOrderService;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle. Permission checks precede validation and service resolution. */
final class TradeOrderController
{
    public function workspace(Request $request, string $kind): Response
    {
        $type = $this->authorize($kind, 'view');
        $permissions = [];
        foreach (['create', 'edit', 'submit', 'approve', 'return'] as $action) {
            $permissions[$action] = Gate::allows($type->value.'.orders.'.$action);
        }

        return response()->view('preview.trade-order-workspace', [
            'kind' => $type->value,
            'title' => $type === TradeOrderKind::Purchase ? 'Purchase Orders' : 'Sales Orders',
            'endpoint' => route('trade.orders.index', ['kind' => $type->value], false),
            'permissions' => $permissions,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        $type = $this->authorize($kind, 'view');
        $data = Validator::make(['filters' => $request->query()], TradeOrderInput::browseRules())->validate()['filters'];
        $warehouse = isset($data['warehouse_id']) ? OpeningStockInput::identity($data['warehouse_id']) : null;
        $party = isset($data['party_id']) ? OpeningStockInput::identity($data['party_id']) : null;
        try {
            $result = app(TradeOrderService::class)->browse($request, $type, (int) ($data['page'] ?? 1),
                $data['state'] ?? 'all', $warehouse, $party, $data['order_key'] ?? null);

            return new JsonResponse($result, 200, ['Cache-Control' => 'no-store']);
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Order search input or access is invalid.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Order list is unavailable.'], 503, ['Cache-Control' => 'no-store']);
        }
    }

    public function show(Request $request, string $kind, string $document): JsonResponse
    {
        $type = $this->authorize($kind, 'view');
        $this->key($document);

        return $this->respond(fn (TradeOrderService $service): array => ['document' => $service->load($request, $type, $document)]);
    }

    public function store(Request $request, string $kind): JsonResponse
    {
        $type = $this->authorize($kind, 'create');
        $data = $this->input($request, 'create');
        $party = OpeningStockInput::identity($data['party_id']);
        $warehouse = OpeningStockInput::identity($data['warehouse_id']);
        $lines = TradeOrderInput::lines($data['lines']);

        return $this->respond(fn (TradeOrderService $service): array => $service->create($request, $type, $data['order_key'], $party, $warehouse, $lines), true);
    }

    public function update(Request $request, string $kind, string $document): JsonResponse
    {
        $type = $this->authorize($kind, 'edit');
        $this->key($document);
        $data = $this->input($request, 'edit');
        $party = OpeningStockInput::identity($data['party_id']);
        $warehouse = OpeningStockInput::identity($data['warehouse_id']);
        $lines = TradeOrderInput::lines($data['lines']);

        return $this->respond(fn (TradeOrderService $service): array => ['document' => $service->revise($request, $type, $document, (int) $data['expected_version'], $party, $warehouse, $lines)]);
    }

    public function submit(Request $request, string $kind, string $document): JsonResponse
    {
        return $this->transition($request, $kind, $document, 'submit');
    }

    public function approve(Request $request, string $kind, string $document): JsonResponse
    {
        return $this->transition($request, $kind, $document, 'approve');
    }

    public function returnToDraft(Request $request, string $kind, string $document): JsonResponse
    {
        return $this->transition($request, $kind, $document, 'return');
    }

    private function transition(Request $request, string $kind, string $document, string $action): JsonResponse
    {
        $type = $this->authorize($kind, $action);
        $this->key($document);
        $data = $this->input($request, $action);

        return $this->respond(fn (TradeOrderService $service): array => ['document' => match ($action) {
            'submit' => $service->submit($request, $type, $document, (int) $data['expected_version']),
            'approve' => $service->approve($request, $type, $document, (int) $data['expected_version']),
            'return' => $service->returnToDraft($request, $type, $document, (int) $data['expected_version']),
        }]);
    }

    private function authorize(string $kind, string $action): TradeOrderKind
    {
        $type = TradeOrderKind::tryFrom($kind);
        abort_if($type === null, 404);
        Gate::authorize($type->value.'.orders.'.$action);

        return $type;
    }

    private function key(string $key): void
    {
        Validator::make(['document' => $key], ['document' => TradeOrderInput::keyRules()])->validate();
    }

    /** @return array<string, mixed> */
    private function input(Request $request, string $action): array
    {
        return Validator::make(['payload' => $request->except('_token')], TradeOrderInput::rules($action))->validate()['payload'];
    }

    private function respond(Closure $operation, bool $creating = false): JsonResponse
    {
        try {
            $result = $operation(app(TradeOrderService::class));
            $replayed = $result['replayed'] ?? false;

            return new JsonResponse(['data' => TradeOrderInput::present($result['document']), 'replayed' => $replayed],
                $creating && ! $replayed ? 201 : 200, ['Cache-Control' => 'no-store']);
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Order state or input is invalid. Reload before continuing.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Order operation not confirmed. Reconcile before retrying.'], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
