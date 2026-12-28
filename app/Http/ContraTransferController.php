<?php

declare(strict_types=1);

namespace App\Http;

use App\ContraTransferDocument;
use App\ContraTransferService;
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
final class ContraTransferController
{
    public function register(Request $request): Response
    {
        Gate::authorize('accounting.contra.view');
        $data = Validator::make($request->query(), [
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ])->validate();

        try {
            $report = app(ContraTransferService::class)->register(
                $request,
                $data['from_date'],
                $data['to_date'],
            );
        } catch (DomainException) {
            abort(422, 'Contra transfer register unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Contra transfer register could not be verified.');
        }

        return response()->view('preview.contra-transfer-register', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeDraft(Request $request): JsonResponse
    {
        Gate::authorize('accounting.contra.create');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:transfer_key,source_account_id,destination_account_id,transfer_date,amount_bdt,reference_note'],
            'payload.transfer_key' => TradeOrderInput::keyRules(),
            'payload.source_account_id' => ['required', 'integer', 'min:1'],
            'payload.destination_account_id' => ['required', 'integer', 'min:1', 'different:payload.source_account_id'],
            'payload.transfer_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.reference_note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (ContraTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createDraft(
                $request,
                $payload['transfer_key'],
                (int) $payload['source_account_id'],
                (int) $payload['destination_account_id'],
                $payload['transfer_date'],
                $payload['amount_bdt'],
                $payload['reference_note'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateDraft(Request $request, string $transfer): JsonResponse
    {
        Gate::authorize('accounting.contra.edit');
        $data = Validator::make([
            'transfer' => $transfer,
            'payload' => $request->except('_token'),
        ], [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,source_account_id,destination_account_id,transfer_date,amount_bdt,reference_note'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.source_account_id' => ['required', 'integer', 'min:1'],
            'payload.destination_account_id' => ['required', 'integer', 'min:1', 'different:payload.source_account_id'],
            'payload.transfer_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.reference_note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (ContraTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseDraft(
                $request,
                $data['transfer'],
                (int) $payload['expected_version'],
                (int) $payload['source_account_id'],
                (int) $payload['destination_account_id'],
                $payload['transfer_date'],
                $payload['amount_bdt'],
                $payload['reference_note'],
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewDraft(Request $request, string $transfer, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('accounting.contra.'.$action);

        $rules = [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['transfer' => $transfer, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (ContraTransferService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewDraft(
                $request,
                $data['transfer'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postTransfer(Request $request, string $transfer): JsonResponse
    {
        Gate::authorize('accounting.contra.post');
        $data = Validator::make([
            'transfer' => $transfer,
            'payload' => $request->except('_token'),
        ], [
            'transfer' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,entry_key,posting_date'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (ContraTransferService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->postTransfer(
                $request,
                $data['transfer'],
                (int) $payload['expected_version'],
                $payload['entry_key'],
                $payload['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ContraTransferDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['source_account_id', 'destination_account_id', 'creator_id', 'last_editor_id'] as $key) {
            $snapshot[$key] = (string) $snapshot[$key];
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            $snapshot[$key] = $snapshot[$key] === null ? null : (string) $snapshot[$key];
        }

        return $snapshot;
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(ContraTransferService::class));
        } catch (DomainException) {
            return new JsonResponse(
                ['message' => 'Contra transfer input, asset accounts, approval state or period lock is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Contra transfer operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
