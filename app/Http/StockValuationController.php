<?php

declare(strict_types=1);

namespace App\Http;

use App\InventoryCostingMethod;
use App\StockValuationService;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Unrouted Inventory Costing & Stock Valuation workspace/controller (Q19).
 */
final class StockValuationController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function workspace(Request $request): Response
    {
        Gate::authorize('inventory.valuation.view');

        return response()->view('preview.stock-valuation', [
            'reportEndpoint' => route('inventory.valuation.report', ['warehouse' => '__WAREHOUSE__'], false),
            'baselineEndpoint' => route('inventory.valuation.baseline.store', [], false),
            'actorId' => (string) $request->user()?->getAuthIdentifier(),
            'permissions' => [
                'manage' => Gate::allows('inventory.valuation.manage'),
            ],
            'methods' => array_map(
                static fn (InventoryCostingMethod $method): array => ['value' => $method->value, 'label' => $method->label()],
                InventoryCostingMethod::cases(),
            ),
        ], 200, self::HEADERS);
    }

    public function report(Request $request, string $warehouse): JsonResponse
    {
        Gate::authorize('inventory.valuation.view');
        $warehouseId = filter_var($warehouse, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $data = Validator::make([
            'warehouse' => $warehouseId === false ? $warehouse : $warehouseId,
            'filters' => $request->query(),
        ], [
            'warehouse' => ['required', 'integer', 'min:1'],
            'filters' => ['present', 'array:method,as_of_date,strict'],
            'filters.method' => ['sometimes', 'required', 'string', Rule::in(InventoryCostingMethod::values())],
            'filters.as_of_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'filters.strict' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        $filters = $data['filters'];
        $method = InventoryCostingMethod::from((string) ($filters['method'] ?? InventoryCostingMethod::WeightedAverage->value));
        $asOfDate = isset($filters['as_of_date']) && is_string($filters['as_of_date']) ? $filters['as_of_date'] : null;
        $strict = (bool) ($filters['strict'] ?? false);

        return $this->respond(
            fn (StockValuationService $service): array => [
                'data' => $service->warehouseValuationReport($request, (int) $data['warehouse'], $method, $asOfDate, $strict),
            ],
        );
    }

    public function storeBaseline(Request $request): JsonResponse
    {
        Gate::authorize('inventory.valuation.manage');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:baseline_kind,stock_ledger_entry_id,unit_cost_bdt,evidence_reference'],
            'payload.baseline_kind' => ['required', 'string', 'in:opening,adjustment_in'],
            'payload.stock_ledger_entry_id' => ['required', 'integer', 'min:1'],
            'payload.unit_cost_bdt' => ['required', 'string', 'max:32'],
            'payload.evidence_reference' => ['required', 'string', 'min:1', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
        ])->validate()['payload'];

        return $this->respond(
            fn (StockValuationService $service): array => [
                'data' => $service->recordUnitCostBaseline(
                    $request,
                    $data['baseline_kind'],
                    (int) $data['stock_ledger_entry_id'],
                    $data['unit_cost_bdt'],
                    $data['evidence_reference'],
                ),
            ],
        );
    }

    /**
     * @param  Closure(StockValuationService): array<string, mixed>  $operation
     */
    private function respond(Closure $operation, int $status = 200): JsonResponse
    {
        try {
            return new JsonResponse($operation(app(StockValuationService::class)), $status, self::HEADERS);
        } catch (DomainException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 422, self::HEADERS);
        } catch (RuntimeException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 503, self::HEADERS);
        }
    }
}
