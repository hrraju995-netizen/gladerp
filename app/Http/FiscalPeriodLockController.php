<?php

declare(strict_types=1);

namespace App\Http;

use App\FiscalPeriodLockAction;
use App\FiscalPeriodLockRequestDocument;
use App\FiscalPeriodLockService;
use App\SupplierPaymentDocument;
use App\TradeOrderInput;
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
final class FiscalPeriodLockController
{
    public function register(Request $request): Response
    {
        Gate::authorize('accounting.period-locks.view');
        $data = Validator::make($request->query(), [
            'fiscal_year_code' => ['required', 'string', 'regex:'.FiscalPeriodLockService::FISCAL_YEAR_PATTERN],
        ])->validate();

        try {
            $report = app(FiscalPeriodLockService::class)->register(
                $request,
                $data['fiscal_year_code'],
            );
        } catch (DomainException|InvalidArgumentException) {
            abort(422, 'Fiscal period lock register unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Fiscal period lock register could not be verified.');
        }

        return response()->view('preview.fiscal-period-locks', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeRequest(Request $request): JsonResponse
    {
        Gate::authorize('accounting.period-locks.create');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:request_key,action,start_date,end_date,target_lock_id,reason'],
            'payload.request_key' => TradeOrderInput::keyRules(),
            'payload.action' => ['required', 'string', 'in:'.FiscalPeriodLockAction::Lock->value.','.FiscalPeriodLockAction::Reopen->value],
            'payload.start_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.end_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:payload.start_date'],
            'payload.target_lock_id' => ['nullable', 'integer', 'min:1'],
            'payload.reason' => ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN],
        ])->validate();

        return $this->respond(function (FiscalPeriodLockService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $targetLockId = isset($payload['target_lock_id']) ? (int) $payload['target_lock_id'] : null;

            $result = $service->createRequest(
                request: $request,
                requestKey: $payload['request_key'],
                action: $payload['action'],
                startDate: $payload['start_date'],
                endDate: $payload['end_date'],
                targetLockId: $targetLockId,
                reason: $payload['reason'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateRequest(Request $request, string $lockRequest): JsonResponse
    {
        Gate::authorize('accounting.period-locks.edit');
        $data = Validator::make([
            'lock_request' => $lockRequest,
            'payload' => $request->except('_token'),
        ], [
            'lock_request' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,action,start_date,end_date,target_lock_id,reason'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.action' => ['required', 'string', 'in:'.FiscalPeriodLockAction::Lock->value.','.FiscalPeriodLockAction::Reopen->value],
            'payload.start_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.end_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:payload.start_date'],
            'payload.target_lock_id' => ['nullable', 'integer', 'min:1'],
            'payload.reason' => ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN],
        ])->validate();

        return $this->respond(function (FiscalPeriodLockService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $targetLockId = isset($payload['target_lock_id']) ? (int) $payload['target_lock_id'] : null;

            $document = $service->reviseRequest(
                request: $request,
                requestKey: $data['lock_request'],
                expectedVersion: (int) $payload['expected_version'],
                action: $payload['action'],
                startDate: $payload['start_date'],
                endDate: $payload['end_date'],
                targetLockId: $targetLockId,
                reason: $payload['reason'],
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewRequest(Request $request, string $lockRequest, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('accounting.period-locks.'.$action);

        $rules = [
            'lock_request' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['lock_request' => $lockRequest, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (FiscalPeriodLockService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewRequest(
                $request,
                $data['lock_request'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function executeRequest(Request $request, string $lockRequest): JsonResponse
    {
        Gate::authorize('accounting.period-locks.execute');
        $data = Validator::make([
            'lock_request' => $lockRequest,
            'payload' => $request->except('_token'),
        ], [
            'lock_request' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
        ])->validate();

        return $this->respond(function (FiscalPeriodLockService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->executeRequest(
                $request,
                $data['lock_request'],
                (int) $payload['expected_version'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(FiscalPeriodLockRequestDocument $document): array
    {
        $snapshot = $document->snapshot();
        $snapshot['target_lock_id'] = $snapshot['target_lock_id'] === null ? null : (string) $snapshot['target_lock_id'];

        $workflow = $snapshot['workflow'];
        unset($workflow['content_hash'], $workflow['approved_content_hash']);
        $workflow['creator_id'] = (string) $workflow['creator_id'];
        $workflow['last_editor_id'] = (string) $workflow['last_editor_id'];
        $workflow['submitted_by'] = $workflow['submitted_by'] === null ? null : (string) $workflow['submitted_by'];
        $workflow['approved_by'] = $workflow['approved_by'] === null ? null : (string) $workflow['approved_by'];
        $snapshot['workflow'] = $workflow;

        return $snapshot;
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(FiscalPeriodLockService::class));
        } catch (DomainException|InvalidArgumentException) {
            return new JsonResponse(
                ['message' => 'Fiscal period lock window, approval state, target lock, or control policy is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Fiscal period lock operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
