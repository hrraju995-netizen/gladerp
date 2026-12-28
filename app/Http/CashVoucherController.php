<?php

declare(strict_types=1);

namespace App\Http;

use App\CashVoucherDocument;
use App\CashVoucherKind;
use App\CashVoucherService;
use App\CompanySettingsProfile;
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
final class CashVoucherController
{
    public function register(Request $request): Response
    {
        Gate::authorize('accounting.vouchers.view');
        $data = Validator::make($request->query(), [
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'kind' => ['nullable', 'string', 'in:'.CashVoucherKind::DebitVoucher->value.','.CashVoucherKind::CreditVoucher->value],
        ])->validate();

        try {
            $report = app(CashVoucherService::class)->register(
                $request,
                $data['from_date'],
                $data['to_date'],
                $data['kind'] ?? null,
            );
        } catch (DomainException|InvalidArgumentException) {
            abort(422, 'Cash voucher register unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Cash voucher register could not be verified.');
        }

        return response()->view('preview.cash-voucher-register', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeDraft(Request $request): JsonResponse
    {
        Gate::authorize('accounting.vouchers.create');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:voucher_key,kind,voucher_date,cash_bank_account_id,payee_or_payer,reference,narration,lines'],
            'payload.voucher_key' => TradeOrderInput::keyRules(),
            'payload.kind' => ['required', 'string', 'in:'.CashVoucherKind::DebitVoucher->value.','.CashVoucherKind::CreditVoucher->value],
            'payload.voucher_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.cash_bank_account_id' => ['required', 'integer', 'min:1'],
            'payload.payee_or_payer' => ['bail', 'required', 'string', 'max:'.CashVoucherDocument::MAX_PARTY_LENGTH, 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.reference' => ['bail', 'nullable', 'string', 'max:'.CashVoucherDocument::MAX_REFERENCE_LENGTH, 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.narration' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.lines' => ['required', 'array', 'min:1', 'max:'.CashVoucherDocument::MAX_LINES],
            'payload.lines.*' => ['required', 'array:line_key,account_id,amount_bdt,memo'],
            'payload.lines.*.line_key' => TradeOrderInput::keyRules(),
            'payload.lines.*.account_id' => ['required', 'integer', 'min:1', 'different:payload.cash_bank_account_id'],
            'payload.lines.*.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.lines.*.memo' => ['bail', 'nullable', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (CashVoucherService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createDraft(
                request: $request,
                voucherKey: $payload['voucher_key'],
                kind: $payload['kind'],
                voucherDate: $payload['voucher_date'],
                cashBankAccountId: (int) $payload['cash_bank_account_id'],
                payeeOrPayer: $payload['payee_or_payer'],
                reference: $payload['reference'] ?? null,
                narration: $payload['narration'],
                lines: $this->castLines($payload['lines']),
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateDraft(Request $request, string $voucher): JsonResponse
    {
        Gate::authorize('accounting.vouchers.edit');
        $data = Validator::make([
            'voucher' => $voucher,
            'payload' => $request->except('_token'),
        ], [
            'voucher' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,kind,voucher_date,cash_bank_account_id,payee_or_payer,reference,narration,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.kind' => ['required', 'string', 'in:'.CashVoucherKind::DebitVoucher->value.','.CashVoucherKind::CreditVoucher->value],
            'payload.voucher_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.cash_bank_account_id' => ['required', 'integer', 'min:1'],
            'payload.payee_or_payer' => ['bail', 'required', 'string', 'max:'.CashVoucherDocument::MAX_PARTY_LENGTH, 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.reference' => ['bail', 'nullable', 'string', 'max:'.CashVoucherDocument::MAX_REFERENCE_LENGTH, 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.narration' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
            'payload.lines' => ['required', 'array', 'min:1', 'max:'.CashVoucherDocument::MAX_LINES],
            'payload.lines.*' => ['required', 'array:line_key,account_id,amount_bdt,memo'],
            'payload.lines.*.line_key' => TradeOrderInput::keyRules(),
            'payload.lines.*.account_id' => ['required', 'integer', 'min:1', 'different:payload.cash_bank_account_id'],
            'payload.lines.*.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.lines.*.memo' => ['bail', 'nullable', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (CashVoucherService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseDraft(
                request: $request,
                voucherKey: $data['voucher'],
                expectedVersion: (int) $payload['expected_version'],
                kind: $payload['kind'],
                voucherDate: $payload['voucher_date'],
                cashBankAccountId: (int) $payload['cash_bank_account_id'],
                payeeOrPayer: $payload['payee_or_payer'],
                reference: $payload['reference'] ?? null,
                narration: $payload['narration'],
                lines: $this->castLines($payload['lines']),
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewDraft(Request $request, string $voucher, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('accounting.vouchers.'.$action);

        $rules = [
            'voucher' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['voucher' => $voucher, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (CashVoucherService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewDraft(
                $request,
                $data['voucher'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->present($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postVoucher(Request $request, string $voucher): JsonResponse
    {
        Gate::authorize('accounting.vouchers.post');
        $data = Validator::make([
            'voucher' => $voucher,
            'payload' => $request->except('_token'),
        ], [
            'voucher' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,entry_key,posting_date'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (CashVoucherService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->postVoucher(
                $request,
                $data['voucher'],
                (int) $payload['expected_version'],
                $payload['entry_key'],
                $payload['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @param  list<array{line_key: string, account_id: int|string, amount_bdt: string, memo?: ?string}>  $lines
     * @return list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>
     */
    private function castLines(array $lines): array
    {
        $cast = [];
        foreach ($lines as $line) {
            $cast[] = [
                'line_key' => $line['line_key'],
                'account_id' => (int) $line['account_id'],
                'amount_bdt' => $line['amount_bdt'],
                'memo' => $line['memo'] ?? null,
            ];
        }

        return $cast;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CashVoucherDocument $document): array
    {
        $snapshot = $document->snapshot();
        $snapshot['cash_bank_account_id'] = (string) $snapshot['cash_bank_account_id'];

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
            return $operation(app(CashVoucherService::class));
        } catch (DomainException|InvalidArgumentException) {
            return new JsonResponse(
                ['message' => 'Cash voucher input, ledger accounts, approval state, policy or period lock is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Cash voucher operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
