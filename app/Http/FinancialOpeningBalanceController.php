<?php

declare(strict_types=1);

namespace App\Http;

use App\CompanySettingsProfile;
use App\FinancialOpeningBalanceDocument;
use App\FinancialOpeningBalanceService;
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
use InvalidArgumentException;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class FinancialOpeningBalanceController
{
    public function reconciliation(Request $request): Response
    {
        Gate::authorize('accounting.opening-balances.view');
        $data = Validator::make($request->query(), [
            'fiscal_year_code' => ['required', 'string', 'regex:'.FinancialOpeningBalanceService::FISCAL_YEAR_PATTERN],
        ])->validate();

        try {
            $report = app(FinancialOpeningBalanceService::class)->reconciliation(
                $request,
                $data['fiscal_year_code'],
            );
        } catch (DomainException|InvalidArgumentException) {
            abort(422, 'Financial opening balance reconciliation unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Financial opening balance reconciliation could not be verified.');
        }

        return response()->view('preview.opening-balances', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeDraft(Request $request): JsonResponse
    {
        Gate::authorize('accounting.opening-balances.create');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:opening_key,effective_date,reference,cutover_note,lines'],
            'payload.opening_key' => TradeOrderInput::keyRules(),
            'payload.effective_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reference' => ['bail', 'nullable', 'string', 'max:'.FinancialOpeningBalanceDocument::MAX_REFERENCE_LENGTH, 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.cutover_note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.lines' => ['required', 'array', 'min:'.FinancialOpeningBalanceDocument::MIN_LINES, 'max:'.FinancialOpeningBalanceDocument::MAX_LINES],
            'payload.lines.*' => ['required', 'array:line_key,account_id,side,amount_bdt,note'],
            'payload.lines.*.line_key' => TradeOrderInput::keyRules(),
            'payload.lines.*.account_id' => ['required', 'integer', 'min:1'],
            'payload.lines.*.side' => ['required', 'string', 'in:debit,credit'],
            'payload.lines.*.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.lines.*.note' => ['bail', 'nullable', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (FinancialOpeningBalanceService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createDraft(
                request: $request,
                openingKey: $payload['opening_key'],
                effectiveDate: $payload['effective_date'],
                reference: $payload['reference'] ?? null,
                cutoverNote: $payload['cutover_note'],
                lines: $this->castLines($payload['lines']),
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateDraft(Request $request, string $opening): JsonResponse
    {
        Gate::authorize('accounting.opening-balances.edit');
        $data = Validator::make([
            'opening' => $opening,
            'payload' => $request->except('_token'),
        ], [
            'opening' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,effective_date,reference,cutover_note,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.effective_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reference' => ['bail', 'nullable', 'string', 'max:'.FinancialOpeningBalanceDocument::MAX_REFERENCE_LENGTH, 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.cutover_note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.lines' => ['required', 'array', 'min:'.FinancialOpeningBalanceDocument::MIN_LINES, 'max:'.FinancialOpeningBalanceDocument::MAX_LINES],
            'payload.lines.*' => ['required', 'array:line_key,account_id,side,amount_bdt,note'],
            'payload.lines.*.line_key' => TradeOrderInput::keyRules(),
            'payload.lines.*.account_id' => ['required', 'integer', 'min:1'],
            'payload.lines.*.side' => ['required', 'string', 'in:debit,credit'],
            'payload.lines.*.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.lines.*.note' => ['bail', 'nullable', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (FinancialOpeningBalanceService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseDraft(
                request: $request,
                openingKey: $data['opening'],
                expectedVersion: (int) $payload['expected_version'],
                effectiveDate: $payload['effective_date'],
                reference: $payload['reference'] ?? null,
                cutoverNote: $payload['cutover_note'],
                lines: $this->castLines($payload['lines']),
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewDraft(Request $request, string $opening, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('accounting.opening-balances.'.$action);

        $rules = [
            'opening' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['opening' => $opening, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (FinancialOpeningBalanceService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewDraft(
                $request,
                $data['opening'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postOpeningBalance(Request $request, string $opening): JsonResponse
    {
        Gate::authorize('accounting.opening-balances.post');
        $data = Validator::make([
            'opening' => $opening,
            'payload' => $request->except('_token'),
        ], [
            'opening' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,entry_key'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
        ])->validate();

        return $this->respond(function (FinancialOpeningBalanceService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->postOpeningBalance(
                $request,
                $data['opening'],
                (int) $payload['expected_version'],
                $payload['entry_key'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @param  list<array{line_key: string, account_id: int|string, side: string, amount_bdt: string, note?: ?string}>  $lines
     * @return list<array{line_key: string, account_id: int, side: string, amount_bdt: string, note: ?string}>
     */
    private function castLines(array $lines): array
    {
        $cast = [];
        foreach ($lines as $line) {
            $cast[] = [
                'line_key' => $line['line_key'],
                'account_id' => (int) $line['account_id'],
                'side' => $line['side'],
                'amount_bdt' => $line['amount_bdt'],
                'note' => $line['note'] ?? null,
            ];
        }

        return $cast;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(FinancialOpeningBalanceDocument $document): array
    {
        $snapshot = $document->snapshot();

        $lines = [];
        foreach ($snapshot['lines'] as $line) {
            $line['account_id'] = (string) $line['account_id'];
            $lines[] = $line;
        }
        $snapshot['lines'] = $lines;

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
            return $operation(app(FinancialOpeningBalanceService::class));
        } catch (DomainException|InvalidArgumentException) {
            return new JsonResponse(
                ['message' => 'Financial opening balance input, balance equality, ledger accounts, approval state, policy or period lock is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Financial opening balance operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
