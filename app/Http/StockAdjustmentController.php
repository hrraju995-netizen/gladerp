<?php

declare(strict_types=1);

namespace App\Http;

use App\StockAdjustmentDocument;
use App\StockAdjustmentKind;
use App\StockAdjustmentService;
use App\SupplierPaymentDocument;
use App\TradeOrderInput;
use App\TradeReturnDocument;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class StockAdjustmentController
{
    public function register(Request $request, string $warehouse): Response
    {
        Gate::authorize('inventory.adjustments.view');
        $validated = Validator::make(['warehouse' => $warehouse], [
            'warehouse' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        try {
            $report = app(StockAdjustmentService::class)->warehouseAdjustmentRegister($request, (int) $validated['warehouse']);
        } catch (DomainException) {
            abort(404, 'Warehouse stock adjustment register unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Warehouse stock adjustment register could not be verified.');
        }

        return response()->view('preview.stock-adjustment-register', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeDraft(Request $request): JsonResponse
    {
        Gate::authorize('inventory.adjustments.create');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:adjustment_key,adjustment_kind,warehouse_id,adjustment_date,reason,evidence_reference,lines'],
            'payload.adjustment_key' => TradeOrderInput::keyRules(),
            'payload.adjustment_kind' => ['required', 'string', 'in:damage,shortage,surplus,count_correction_out,count_correction_in'],
            'payload.warehouse_id' => ['required', 'integer', 'min:1'],
            'payload.adjustment_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reason' => ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN],
            'payload.evidence_reference' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:line_key,product_id,quantity,note'],
            'payload.lines.*.line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.product_id' => ['required', 'integer', 'min:1', 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
            'payload.lines.*.note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (StockAdjustmentService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $lines = array_map(static fn (array $line): array => [
                'line_key' => $line['line_key'],
                'product_id' => (int) $line['product_id'],
                'quantity' => $line['quantity'],
                'note' => $line['note'],
            ], $payload['lines']);

            $result = $service->createAdjustmentDraft(
                $request,
                $payload['adjustment_key'],
                StockAdjustmentKind::from($payload['adjustment_kind']),
                (int) $payload['warehouse_id'],
                $payload['adjustment_date'],
                $payload['reason'],
                $payload['evidence_reference'],
                $lines,
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateDraft(Request $request, string $adjustment): JsonResponse
    {
        Gate::authorize('inventory.adjustments.edit');
        $data = Validator::make([
            'adjustment' => $adjustment,
            'payload' => $request->except('_token'),
        ], [
            'adjustment' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,adjustment_date,reason,evidence_reference,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.adjustment_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reason' => ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN],
            'payload.evidence_reference' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:line_key,product_id,quantity,note'],
            'payload.lines.*.line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.product_id' => ['required', 'integer', 'min:1', 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
            'payload.lines.*.note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (StockAdjustmentService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $lines = array_map(static fn (array $line): array => [
                'line_key' => $line['line_key'],
                'product_id' => (int) $line['product_id'],
                'quantity' => $line['quantity'],
                'note' => $line['note'],
            ], $payload['lines']);

            $document = $service->reviseAdjustmentDraft(
                $request,
                $data['adjustment'],
                (int) $payload['expected_version'],
                $payload['adjustment_date'],
                $payload['reason'],
                $payload['evidence_reference'],
                $lines,
            );

            return new JsonResponse(['data' => $this->presentAdjustment($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewDraft(Request $request, string $adjustment, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('inventory.adjustments.'.$action);

        $rules = [
            'adjustment' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['adjustment' => $adjustment, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (StockAdjustmentService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewAdjustmentDraft(
                $request,
                $data['adjustment'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->presentAdjustment($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postAdjustment(Request $request, string $adjustment): JsonResponse
    {
        Gate::authorize('inventory.adjustments.post');
        $data = Validator::make([
            'adjustment' => $adjustment,
            'payload' => $request->except('_token'),
        ], [
            'adjustment' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
        ])->validate();

        return $this->respond(function (StockAdjustmentService $service) use ($request, $data): JsonResponse {
            $plan = $service->postStockAdjustment(
                $request,
                $data['adjustment'],
                (int) $data['payload']['expected_version'],
            );

            return new JsonResponse([
                'data' => [
                    'adjustment_key' => $data['adjustment'],
                    'replayed' => $plan->replayed,
                    'entries_count' => count($plan->entries),
                ],
            ], $plan->replayed ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function presentAdjustment(StockAdjustmentDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['warehouse_id', 'creator_id', 'last_editor_id'] as $key) {
            $snapshot[$key] = (string) $snapshot[$key];
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            $snapshot[$key] = $snapshot[$key] === null ? null : (string) $snapshot[$key];
        }
        $snapshot['lines'] = array_map(
            static fn (array $line): array => [...$line, 'product_id' => (string) $line['product_id']],
            $snapshot['lines'],
        );

        return $snapshot;
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(StockAdjustmentService::class));
        } catch (DomainException) {
            return new JsonResponse(
                ['message' => 'Stock adjustment input, warehouse scope, approval state or balance is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Stock adjustment operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
