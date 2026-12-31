<?php

declare(strict_types=1);

namespace App\Http;

use App\SupplierPaymentDocument;
use App\SupplierSettlementService;
use App\TradeOrderInput;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class SupplierSettlementController
{
    public function statement(Request $request, string $supplier): Response
    {
        Gate::authorize('accounting.payables.view');
        $validated = Validator::make(['supplier' => $supplier], [
            'supplier' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        try {
            $statement = app(SupplierSettlementService::class)->supplierStatement($request, (int) $validated['supplier']);
        } catch (DomainException) {
            abort(404, 'Supplier statement unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Supplier statement could not be verified.');
        }

        abort_if($statement === [], 404, 'Supplier statement unavailable.');

        return response()->view('preview.supplier-statement', $statement, 200, ['Cache-Control' => 'no-store']);
    }

    public function accountStatement(Request $request, string $account): Response
    {
        Gate::authorize('accounting.ledger.view');
        $validated = Validator::make(['account' => $account], [
            'account' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        try {
            $statement = app(SupplierSettlementService::class)->accountStatement($request, (int) $validated['account']);
        } catch (DomainException) {
            abort(404, 'Account statement unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Account statement could not be verified.');
        }

        return response()->view('preview.account-statement', $statement, 200, ['Cache-Control' => 'no-store']);
    }

    public function financialStatements(Request $request): Response
    {
        Gate::authorize('accounting.reports.view');

        try {
            $statements = app(SupplierSettlementService::class)->financialStatements($request);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Financial statements could not be verified.');
        }

        return response()->view('preview.financial-statements', $statements, 200, ['Cache-Control' => 'no-store']);
    }

    public function postBill(Request $request, string $bill): JsonResponse
    {
        Gate::authorize('purchase.bills.post');
        $data = Validator::make([
            'bill' => $bill,
            'payload' => $request->except('_token'),
        ], [
            'bill' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:entry_key,posting_date'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (SupplierSettlementService $service) use ($request, $data): JsonResponse {
            $result = $service->postSupplierBill(
                $request,
                $data['bill'],
                $data['payload']['entry_key'],
                $data['payload']['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function storePaymentDraft(Request $request, string $bill): JsonResponse
    {
        Gate::authorize('purchase.payments.create');
        $data = Validator::make([
            'bill' => $bill,
            'payload' => $request->except('_token'),
        ], [
            'bill' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:payment_key,cash_bank_account_id,payment_date,amount_bdt'],
            'payload.payment_key' => TradeOrderInput::keyRules(),
            'payload.cash_bank_account_id' => ['required', 'integer', 'min:1'],
            'payload.payment_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
        ])->validate();

        return $this->respond(function (SupplierSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createPaymentDraft(
                $request,
                $payload['payment_key'],
                $data['bill'],
                (int) $payload['cash_bank_account_id'],
                $payload['payment_date'],
                $payload['amount_bdt'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updatePaymentDraft(Request $request, string $payment): JsonResponse
    {
        Gate::authorize('purchase.payments.edit');
        $data = Validator::make([
            'payment' => $payment,
            'payload' => $request->except('_token'),
        ], [
            'payment' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,cash_bank_account_id,payment_date,amount_bdt'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.cash_bank_account_id' => ['required', 'integer', 'min:1'],
            'payload.payment_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
        ])->validate();

        return $this->respond(function (SupplierSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->revisePaymentDraft(
                $request,
                $data['payment'],
                (int) $payload['expected_version'],
                (int) $payload['cash_bank_account_id'],
                $payload['payment_date'],
                $payload['amount_bdt'],
            );

            return new JsonResponse(['data' => $this->presentPayment($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewPaymentDraft(Request $request, string $payment, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('purchase.payments.'.$action);

        $rules = [
            'payment' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['payment' => $payment, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (SupplierSettlementService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewPaymentDraft(
                $request,
                $data['payment'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->presentPayment($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postPayment(Request $request, string $payment): JsonResponse
    {
        Gate::authorize('purchase.payments.post');
        $data = Validator::make([
            'payment' => $payment,
            'payload' => $request->except('_token'),
        ], [
            'payment' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,entry_key,posting_date'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (SupplierSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->postSupplierPayment(
                $request,
                $data['payment'],
                (int) $payload['expected_version'],
                $payload['entry_key'],
                $payload['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function applyDebitNote(Request $request, string $bill, string $note): JsonResponse|RedirectResponse
    {
        Gate::authorize('purchase.debit-notes.apply');

        return $this->postSupplierCredit($request, $bill, $note, true);
    }

    public function refundDebitNote(Request $request, string $bill, string $note): JsonResponse|RedirectResponse
    {
        Gate::authorize('purchase.refunds.post');

        return $this->postSupplierCredit($request, $bill, $note, false);
    }

    private function postSupplierCredit(Request $request, string $bill, string $note, bool $apply): JsonResponse|RedirectResponse
    {
        $key = $apply ? 'application_key' : 'refund_key';
        $data = Validator::make(['bill' => $bill, 'note' => $note, 'payload' => $request->except('_token')], [
            'bill' => TradeOrderInput::keyRules(),
            'note' => TradeOrderInput::keyRules(),
            'payload' => ['required', $apply ? 'array:application_key,target_bill_key,amount_bdt,posting_date' : 'array:refund_key,method,amount_bdt,posting_date'],
            'payload.'.$key => TradeOrderInput::keyRules(),
            ...($apply ? ['payload.target_bill_key' => TradeOrderInput::keyRules()] : ['payload.method' => ['required', 'string', 'in:cash,bank']]),
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate()['payload'];

        $response = $this->respond(function (SupplierSettlementService $service) use ($request, $bill, $note, $data, $apply): JsonResponse {
            $result = $apply
                ? $service->applyDebitNote($request, $bill, $data['target_bill_key'], $note, $data['application_key'], $data['amount_bdt'], $data['posting_date'])
                : $service->refundDebitNote($request, $bill, $note, $data['refund_key'], $data['method'], $data['amount_bdt'], $data['posting_date']);

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
        if ($request->expectsJson()) {
            return $response;
        }
        if (! $response->isSuccessful()) {
            return back()->withErrors(['credit' => 'Supplier credit posting not confirmed. Check the journal and bill balances before retrying.'])
                ->with($apply ? 'supplier_application_retry' : 'supplier_refund_retry', ['bill' => $bill, 'note' => $note, 'key' => $data[$key]]);
        }

        return back()->with('supplier_credit_status', ($apply ? 'Credit applied in journal #' : 'Refund received in journal #').$response->getData(true)['data']['journal_entry_id']);
    }

    public function reverseSupplierApplication(Request $request, string $entry, string $application): JsonResponse|RedirectResponse
    {
        return $this->reverse($request, $entry, null, $application, true);
    }

    public function reverseSupplierRefund(Request $request, string $entry, string $refund): JsonResponse|RedirectResponse
    {
        return $this->reverse($request, $entry, $refund, null, true);
    }

    public function reverseCreditApplication(Request $request, string $entry, string $application): JsonResponse|RedirectResponse
    {
        return $this->reverse($request, $entry, null, $application);
    }

    public function reverseJournalEntry(Request $request, string $entry, ?string $refund = null): JsonResponse|RedirectResponse
    {
        return $this->reverse($request, $entry, $refund, null);
    }

    private function reverse(Request $request, string $entry, ?string $refund, ?string $application, bool $supplierCredit = false): JsonResponse|RedirectResponse
    {
        Gate::authorize('accounting.journals.reverse');
        $data = Validator::make([
            'entry' => $entry,
            'payload' => $request->except('_token'),
        ], [
            'entry' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
            'payload' => ['required', 'array:reversal_entry_key,reversal_date,reason'],
            'payload.reversal_entry_key' => TradeOrderInput::keyRules(),
            'payload.reversal_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reason' => ['required', 'string', 'max:1000', 'not_regex:/[[:cntrl:]]/u', 'regex:/\S/u'],
        ])->validate();

        $response = $this->respond(function (SupplierSettlementService $service) use ($request, $data, $refund, $application, $supplierCredit): JsonResponse {
            $payload = $data['payload'];
            $result = $service->reversePostedJournalEntry(
                $request,
                (int) $data['entry'],
                $payload['reversal_entry_key'],
                $payload['reversal_date'],
                $payload['reason'],
                $refund,
                $application,
                $supplierCredit,
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
        if (($refund === null && $application === null) || $request->expectsJson()) {
            return $response;
        }
        if (! $response->isSuccessful()) {
            return back()->withErrors(['reversal' => 'Reversal not confirmed. Check the original journal before retrying.'])
                ->with($supplierCredit ? 'supplier_reversal_retry' : 'reversal_retry', ['refund' => $refund, 'application' => $application, 'key' => $data['payload']['reversal_entry_key']]);
        }

        $label = $application === null ? 'Refund' : 'Credit application';

        $status = $supplierCredit ? 'supplier_credit_status' : ($application === null ? 'refund_status' : 'application_status');

        return back()->with($status, $label.' reversed in journal #'.$response->getData(true)['data']['reversal_entry_id']);
    }

    /** @return array<string, mixed> */
    private function presentPayment(SupplierPaymentDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['supplier_id', 'warehouse_id', 'cash_bank_account_id', 'creator_id', 'last_editor_id'] as $key) {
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
            return $operation(app(SupplierSettlementService::class));
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Settlement input, approval state or posting balance is invalid.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Settlement operation was not confirmed. Reconcile using the original key.'], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
