<?php

declare(strict_types=1);

namespace App\Http;

use App\LowStockAlertService;
use App\TradeOrderInput;
use App\TradeReturnDocument;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class LowStockAlertController
{
    private const string QUANTITY_PATTERN = '/\A(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/';

    public function register(Request $request, string $warehouse): Response
    {
        Gate::authorize('inventory.alerts.view');
        $data = Validator::make([
            'warehouse' => $warehouse,
        ], [
            'warehouse' => ['required', 'integer', 'min:1'],
        ])->validate();

        try {
            $report = app(LowStockAlertService::class)->evaluateWarehouseAlerts(
                $request,
                (int) $data['warehouse'],
            );
        } catch (DomainException|InvalidArgumentException) {
            abort(422, 'Warehouse low-stock alerts unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Warehouse low-stock alerts could not be verified.');
        }

        return response()->view('preview.low-stock-alerts', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function saveThreshold(Request $request, string $warehouse): JsonResponse
    {
        Gate::authorize('inventory.alerts.configure');
        $data = Validator::make([
            'warehouse' => $warehouse,
            'payload' => $request->except('_token'),
        ], [
            'warehouse' => ['required', 'integer', 'min:1'],
            'payload' => ['required', 'array:product_id,expected_version,minimum_quantity,reorder_target_quantity,note,is_active'],
            'payload.product_id' => ['required', 'integer', 'min:1'],
            'payload.expected_version' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'payload.minimum_quantity' => ['required', 'string', 'regex:'.self::QUANTITY_PATTERN],
            'payload.reorder_target_quantity' => ['nullable', 'string', 'regex:'.self::QUANTITY_PATTERN],
            'payload.note' => ['bail', 'nullable', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.is_active' => ['sometimes', 'boolean'],
        ])->validate();

        return $this->respond(function (LowStockAlertService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $expectedVersion = isset($payload['expected_version']) ? (int) $payload['expected_version'] : null;
            $isActive = array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true;

            $result = $service->saveThreshold(
                request: $request,
                warehouseId: (int) $data['warehouse'],
                productId: (int) $payload['product_id'],
                expectedVersion: $expectedVersion,
                minimumQuantity: $payload['minimum_quantity'],
                reorderTargetQuantity: $payload['reorder_target_quantity'] ?? null,
                note: $payload['note'] ?? null,
                isActive: $isActive,
            );

            return new JsonResponse(
                ['data' => $result],
                $expectedVersion === null ? 201 : 200,
                ['Cache-Control' => 'no-store'],
            );
        });
    }

    public function acknowledgeAlert(Request $request, string $warehouse): JsonResponse
    {
        Gate::authorize('inventory.alerts.acknowledge');
        $data = Validator::make([
            'warehouse' => $warehouse,
            'payload' => $request->except('_token'),
        ], [
            'warehouse' => ['required', 'integer', 'min:1'],
            'payload' => ['required', 'array:acknowledgment_key,product_id,note'],
            'payload.acknowledgment_key' => TradeOrderInput::keyRules(),
            'payload.product_id' => ['required', 'integer', 'min:1'],
            'payload.note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (LowStockAlertService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->acknowledgeAlert(
                request: $request,
                acknowledgmentKey: $payload['acknowledgment_key'],
                warehouseId: (int) $data['warehouse'],
                productId: (int) $payload['product_id'],
                note: $payload['note'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function dispatchAlerts(Request $request, string $warehouse): JsonResponse
    {
        Gate::authorize('inventory.alerts.dispatch');
        $data = Validator::make([
            'warehouse' => $warehouse,
        ], [
            'warehouse' => ['required', 'integer', 'min:1'],
        ])->validate();

        return $this->respond(function (LowStockAlertService $service) use ($request, $data): JsonResponse {
            $result = $service->dispatchAlerts($request, (int) $data['warehouse']);

            return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
        });
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(LowStockAlertService::class));
        } catch (DomainException|InvalidArgumentException) {
            return new JsonResponse(
                ['message' => 'Low-stock threshold, warehouse access, product state, or Q36 delivery policy is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Low-stock alert operation was not confirmed. Check warehouse state before retrying.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
