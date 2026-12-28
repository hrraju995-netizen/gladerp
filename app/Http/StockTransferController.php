<?php

declare(strict_types=1);

namespace App\Http;

use App\StockTransferDocument;
use App\StockTransferReceiptDocument;
use App\StockTransferService;
use App\SupplierPaymentDocument;
use App\TradeOrderInput;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class StockTransferController
{
    public function warehouseStockLedger(Request $request, string $warehouse): Response
    {
        Gate::authorize('inventory.stock_ledger.view');
        $validated = Validator::make(['warehouse' => $warehouse], [
            'warehouse' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        try {
            $report = app(StockTransferService::class)->warehouseStockLedger($request, (int) $validated['warehouse']);
        } catch (DomainException) {
            abort(404, 'Warehouse stock ledger unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Warehouse stock ledger could not be verified.');
        }

        return response()->view('preview.warehouse-stock-ledger', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function inTransitReport(Request $request, string $warehouse): Response
    {
        Gate::authorize('inventory.transfers.view');
        $validated = Validator::make(['warehouse' => $warehouse], [
            'warehouse' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        try {
            $report = app(StockTransferService::class)->inTransitTransfers($request, (int) $validated['warehouse']);
        } catch (DomainException) {
            abort(404, 'In-transit transfer report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'In-transit transfer report could not be verified.');
        }

        return response()->view('preview.stock-transfer-in-transit', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeTransferDraft(Request $request): JsonResponse
    {
        Gate::authorize('inventory.transfers.create');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:transfer_key,source_warehouse_id,destination_warehouse_id,transfer_date,lines'],
            'payload.transfer_key' => TradeOrderInput::keyRules(),
            'payload.source_warehouse_id' => ['required', 'integer', 'min:1'],
            'payload.destination_warehouse_id' => ['required', 'integer', 'min:1', 'different:payload.source_warehouse_id'],
            'payload.transfer_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:line_key,product_id,quantity'],
            'payload.lines.*.line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.product_id' => ['required', 'integer', 'min:1', 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
        ])->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $lines = array_map(static fn (array $line): array => [
                'line_key' => $line['line_key'],
                'product_id' => (int) $line['product_id'],
                'quantity' => $line['quantity'],
            ], $payload['lines']);
            $result = $service->createTransferDraft(
                $request,
                $payload['transfer_key'],
                (int) $payload['source_warehouse_id'],
                (int) $payload['destination_warehouse_id'],
                $payload['transfer_date'],
                $lines,
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateTransferDraft(Request $request, string $transfer): JsonResponse
    {
        Gate::authorize('inventory.transfers.edit');
        $data = Validator::make([
            'transfer' => $transfer,
            'payload' => $request->except('_token'),
        ], [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,transfer_date,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.transfer_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:line_key,product_id,quantity'],
            'payload.lines.*.line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.product_id' => ['required', 'integer', 'min:1', 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
        ])->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $lines = array_map(static fn (array $line): array => [
                'line_key' => $line['line_key'],
                'product_id' => (int) $line['product_id'],
                'quantity' => $line['quantity'],
            ], $payload['lines']);
            $document = $service->reviseTransferDraft(
                $request,
                $data['transfer'],
                (int) $payload['expected_version'],
                $payload['transfer_date'],
                $lines,
            );

            return new JsonResponse(['data' => $this->presentTransfer($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewTransferDraft(Request $request, string $transfer, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('inventory.transfers.'.$action);

        $rules = [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['transfer' => $transfer, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewTransferDraft(
                $request,
                $data['transfer'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->presentTransfer($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postTransferDispatch(Request $request, string $transfer): JsonResponse
    {
        Gate::authorize('inventory.transfers.dispatch_post');
        $data = Validator::make([
            'transfer' => $transfer,
            'payload' => $request->except('_token'),
        ], [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
        ])->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data): JsonResponse {
            $plan = $service->postTransferDispatch(
                $request,
                $data['transfer'],
                (int) $data['payload']['expected_version'],
            );

            return new JsonResponse([
                'data' => [
                    'transfer_key' => $data['transfer'],
                    'replayed' => $plan->replayed,
                    'entries_count' => count($plan->entries),
                ],
            ], $plan->replayed ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function storeReceiptDraft(Request $request, string $transfer): JsonResponse
    {
        Gate::authorize('inventory.transfers.receipts.create');
        $data = Validator::make([
            'transfer' => $transfer,
            'payload' => $request->except('_token'),
        ], [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:receipt_key,expected_transfer_version,receipt_date,lines'],
            'payload.receipt_key' => TradeOrderInput::keyRules(),
            'payload.expected_transfer_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.receipt_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:transfer_line_key,quantity'],
            'payload.lines.*.transfer_line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
        ])->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createReceiptDraft(
                $request,
                $payload['receipt_key'],
                $data['transfer'],
                (int) $payload['expected_transfer_version'],
                $payload['receipt_date'],
                $payload['lines'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateReceiptDraft(Request $request, string $receipt): JsonResponse
    {
        Gate::authorize('inventory.transfers.receipts.edit');
        $data = Validator::make([
            'receipt' => $receipt,
            'payload' => $request->except('_token'),
        ], [
            'receipt' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,receipt_date,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.receipt_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:transfer_line_key,quantity'],
            'payload.lines.*.transfer_line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
        ])->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseReceiptDraft(
                $request,
                $data['receipt'],
                (int) $payload['expected_version'],
                $payload['receipt_date'],
                $payload['lines'],
            );

            return new JsonResponse(['data' => $this->presentReceipt($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewReceiptDraft(Request $request, string $receipt, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('inventory.transfers.receipts.'.$action);

        $rules = [
            'receipt' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['receipt' => $receipt, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewReceiptDraft(
                $request,
                $data['receipt'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->presentReceipt($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postTransferReceipt(Request $request, string $receipt): JsonResponse
    {
        Gate::authorize('inventory.transfers.receipts.post');
        $data = Validator::make([
            'receipt' => $receipt,
            'payload' => $request->except('_token'),
        ], [
            'receipt' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
        ])->validate();

        return $this->respond(function (StockTransferService $service) use ($request, $data): JsonResponse {
            $plan = $service->postTransferReceipt(
                $request,
                $data['receipt'],
                (int) $data['payload']['expected_version'],
            );

            return new JsonResponse([
                'data' => [
                    'receipt_key' => $data['receipt'],
                    'replayed' => $plan->replayed,
                    'remaining_in_transit_by_line' => $plan->remainingInTransitByLine,
                ],
            ], $plan->replayed ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTransfer(StockTransferDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['source_warehouse_id', 'destination_warehouse_id', 'creator_id', 'last_editor_id'] as $key) {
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

    /**
     * @return array<string, mixed>
     */
    private function presentReceipt(StockTransferReceiptDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['source_warehouse_id', 'destination_warehouse_id', 'creator_id', 'last_editor_id'] as $key) {
            $snapshot[$key] = (string) $snapshot[$key];
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            $snapshot[$key] = $snapshot[$key] === null ? null : (string) $snapshot[$key];
        }
        $snapshot['lines'] = array_map(
            static fn (array $line): array => [
                ...$line,
                'product_id' => (string) $line['product_id'],
                'dispatch_ledger_entry_id' => (string) $line['dispatch_ledger_entry_id'],
            ],
            $snapshot['lines'],
        );

        return $snapshot;
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(StockTransferService::class));
        } catch (DomainException) {
            return new JsonResponse(
                ['message' => 'Stock transfer input, warehouse scope, approval state or balance is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Stock transfer operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
