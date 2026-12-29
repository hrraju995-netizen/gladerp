<?php

declare(strict_types=1);

namespace App\Http;

use App\CustomerReceiptDocument;
use App\CustomerSettlementService;
use App\SalesInvoiceDocument;
use App\SupplierBillUnitPrice;
use App\SupplierPaymentDocument;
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
final class CustomerSettlementController
{
    public function statement(Request $request, string $customer): Response
    {
        Gate::authorize('accounting.receivables.view');
        $validated = Validator::make(['customer' => $customer], [
            'customer' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        try {
            $statement = app(CustomerSettlementService::class)->customerStatement($request, (int) $validated['customer']);
        } catch (DomainException) {
            abort(404, 'Customer statement unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Customer statement could not be verified.');
        }

        return response()->view('preview.customer-statement', $statement, 200, ['Cache-Control' => 'no-store']);
    }

    public function receivableAging(Request $request): Response
    {
        Gate::authorize('accounting.receivables.view');
        $data = Validator::make($request->query(), [
            'as_of_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        try {
            $report = app(CustomerSettlementService::class)->receivableAgingReport($request, $data['as_of_date']);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Customer receivable aging report could not be verified.');
        }

        return response()->view('preview.receivable-aging', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function storeInvoiceDraft(Request $request, string $order, string $delivery): JsonResponse
    {
        Gate::authorize('sales.invoices.create');
        $data = Validator::make([
            'order' => $order,
            'delivery' => $delivery,
            'payload' => $request->except('_token'),
        ], [
            'order' => TradeOrderInput::keyRules(),
            'delivery' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:invoice_key,expected_delivery_version,invoice_date,lines'],
            'payload.invoice_key' => TradeOrderInput::keyRules(),
            'payload.expected_delivery_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.invoice_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.lines' => ['required', 'array', 'min:1', 'max:1000'],
            'payload.lines.*.order_line_key' => TradeOrderInput::keyRules(),
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(0|[1-9][0-9]{0,17})(?:\.([0-9]{1,6}))?\z/'],
            'payload.lines.*.unit_price_bdt' => ['required', 'string', 'regex:'.SupplierBillUnitPrice::PATTERN],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createSalesInvoiceDraft(
                $request,
                $payload['invoice_key'],
                $data['order'],
                $data['delivery'],
                (int) $payload['expected_delivery_version'],
                $payload['invoice_date'],
                $payload['lines'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateInvoiceDraft(Request $request, string $invoice): JsonResponse
    {
        Gate::authorize('sales.invoices.edit');
        $data = Validator::make([
            'invoice' => $invoice,
            'payload' => $request->except('_token'),
        ], [
            'invoice' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,invoice_date,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.invoice_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.lines' => ['required', 'array', 'min:1', 'max:1000'],
            'payload.lines.*.order_line_key' => TradeOrderInput::keyRules(),
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(0|[1-9][0-9]{0,17})(?:\.([0-9]{1,6}))?\z/'],
            'payload.lines.*.unit_price_bdt' => ['required', 'string', 'regex:'.SupplierBillUnitPrice::PATTERN],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseSalesInvoiceDraft(
                $request,
                $data['invoice'],
                (int) $payload['expected_version'],
                $payload['invoice_date'],
                $payload['lines'],
            );

            return new JsonResponse(['data' => $this->presentInvoice($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewInvoiceDraft(Request $request, string $invoice, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('sales.invoices.'.$action);

        $rules = [
            'invoice' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['invoice' => $invoice, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data, $action): JsonResponse {
            $document = $service->reviewSalesInvoiceDraft(
                $request,
                $data['invoice'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->presentInvoice($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function determineReceivable(Request $request, string $invoice): JsonResponse
    {
        Gate::authorize('sales.invoices.determine_receivable');
        $data = Validator::make([
            'invoice' => $invoice,
            'payload' => $request->except('_token'),
        ], [
            'invoice' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:printed_total_bdt,discount,vat_tax,ait,freight,other_charges'],
            'payload.printed_total_bdt' => ['nullable', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.discount' => ['nullable', 'string', 'in:none,present,unknown'],
            'payload.vat_tax' => ['nullable', 'string', 'in:none,present,unknown'],
            'payload.ait' => ['nullable', 'string', 'in:none,present,unknown'],
            'payload.freight' => ['nullable', 'string', 'in:none,present,unknown'],
            'payload.other_charges' => ['nullable', 'string', 'in:none,present,unknown'],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->determineSalesInvoiceReceivable(
                $request,
                $data['invoice'],
                $payload['printed_total_bdt'] ?? null,
                [
                    'discount' => $payload['discount'] ?? null,
                    'vat_tax' => $payload['vat_tax'] ?? null,
                    'ait' => $payload['ait'] ?? null,
                    'freight' => $payload['freight'] ?? null,
                    'other_charges' => $payload['other_charges'] ?? null,
                ],
            );

            $evaluation = $result['receivable_evaluation'];

            return new JsonResponse([
                'data' => [
                    'invoice_key' => $result['invoice_key'],
                    'status' => $evaluation->status->value,
                    'goods_subtotal_bdt' => $evaluation->goodsSubtotalBdt,
                    'printed_total_bdt' => $evaluation->printedTotalBdt,
                    'receivable_bdt' => $evaluation->payableBdt,
                    'replayed' => $result['replayed'],
                ],
            ], $result['status'], ['Cache-Control' => 'no-store']);
        });
    }

    public function postInvoice(Request $request, string $invoice): JsonResponse
    {
        Gate::authorize('sales.invoices.post');
        $data = Validator::make([
            'invoice' => $invoice,
            'payload' => $request->except('_token'),
        ], [
            'invoice' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:entry_key,posting_date'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $result = $service->postSalesInvoice(
                $request,
                $data['invoice'],
                $data['payload']['entry_key'],
                $data['payload']['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function storeReceiptDraft(Request $request, string $invoice): JsonResponse
    {
        Gate::authorize('sales.receipts.create');
        $data = Validator::make([
            'invoice' => $invoice,
            'payload' => $request->except('_token'),
        ], [
            'invoice' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:receipt_key,cash_bank_account_id,receipt_date,amount_bdt'],
            'payload.receipt_key' => TradeOrderInput::keyRules(),
            'payload.cash_bank_account_id' => ['required', 'integer', 'min:1'],
            'payload.receipt_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createReceiptDraft(
                $request,
                $payload['receipt_key'],
                $data['invoice'],
                (int) $payload['cash_bank_account_id'],
                $payload['receipt_date'],
                $payload['amount_bdt'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function updateReceiptDraft(Request $request, string $receipt): JsonResponse
    {
        Gate::authorize('sales.receipts.edit');
        $data = Validator::make([
            'receipt' => $receipt,
            'payload' => $request->except('_token'),
        ], [
            'receipt' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,cash_bank_account_id,receipt_date,amount_bdt'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.cash_bank_account_id' => ['required', 'integer', 'min:1'],
            'payload.receipt_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseReceiptDraft(
                $request,
                $data['receipt'],
                (int) $payload['expected_version'],
                (int) $payload['cash_bank_account_id'],
                $payload['receipt_date'],
                $payload['amount_bdt'],
            );

            return new JsonResponse(['data' => $this->presentReceipt($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function reviewReceiptDraft(Request $request, string $receipt, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('sales.receipts.'.$action);

        $rules = [
            'receipt' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['receipt' => $receipt, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data, $action): JsonResponse {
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

    public function applyCreditNote(Request $request, string $invoice, string $note): JsonResponse|RedirectResponse
    {
        Gate::authorize('sales.credit-notes.apply');
        $data = Validator::make(['invoice' => $invoice, 'note' => $note, 'payload' => $request->except('_token')], [
            'invoice' => TradeOrderInput::keyRules(),
            'note' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:application_key,target_invoice_key,amount_bdt,posting_date'],
            'payload.application_key' => TradeOrderInput::keyRules(),
            'payload.target_invoice_key' => [...TradeOrderInput::keyRules(), 'different:invoice'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate()['payload'];

        $response = $this->respond(function (CustomerSettlementService $service) use ($request, $invoice, $note, $data): JsonResponse {
            $result = $service->applyCreditNote($request, $invoice, $data['target_invoice_key'], $note,
                $data['application_key'], $data['amount_bdt'], $data['posting_date']);

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
        if ($request->expectsJson()) {
            return $response;
        }
        if (! $response->isSuccessful()) {
            return back()->withErrors(['application' => 'Credit application not confirmed. Check both balances and the journal before retrying.'])
                ->with('application_retry', ['invoice' => $invoice, 'note' => $note, 'key' => $data['application_key']]);
        }
        $result = $response->getData(true)['data'];

        return redirect()->route('accounting.customers.statement', ['customer' => $result['customer_id']])
            ->with('application_status', 'Applied '.$result['amount_bdt'].' BDT to invoice '.$result['target_invoice_key'].'. Journal #'.$result['journal_entry_id']);
    }

    public function refundCreditNote(Request $request, string $invoice, string $note): JsonResponse|RedirectResponse
    {
        Gate::authorize('sales.refunds.post');
        $data = Validator::make(['invoice' => $invoice, 'note' => $note, 'payload' => $request->except('_token')], [
            'invoice' => TradeOrderInput::keyRules(),
            'note' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:refund_key,method,amount_bdt,posting_date'],
            'payload.refund_key' => TradeOrderInput::keyRules(),
            'payload.method' => ['required', 'string', 'in:cash,bank'],
            'payload.amount_bdt' => ['required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN],
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate()['payload'];

        $response = $this->respond(function (CustomerSettlementService $service) use ($request, $invoice, $note, $data): JsonResponse {
            $result = $service->refundCreditNote($request, $invoice, $note, $data['refund_key'], $data['method'], $data['amount_bdt'], $data['posting_date']);

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
        if ($request->expectsJson()) {
            return $response;
        }
        if (! $response->isSuccessful()) {
            return back()->withErrors(['refund' => 'Refund not confirmed. Check the balance and journal before retrying.'])
                ->with('refund_retry', ['invoice' => $invoice, 'note' => $note, 'key' => $data['refund_key']]);
        }
        $result = $response->getData(true)['data'];

        return redirect()->route('accounting.customers.statement', ['customer' => $result['customer_id']])
            ->with('refund_status', 'Refund recorded for '.$result['amount_bdt'].' BDT. Journal #'.$result['journal_entry_id']);
    }

    public function postReceipt(Request $request, string $receipt): JsonResponse
    {
        Gate::authorize('sales.receipts.post');
        $data = Validator::make([
            'receipt' => $receipt,
            'payload' => $request->except('_token'),
        ], [
            'receipt' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,entry_key,posting_date'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (CustomerSettlementService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->postCustomerReceipt(
                $request,
                $data['receipt'],
                (int) $payload['expected_version'],
                $payload['entry_key'],
                $payload['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /** @return array<string, mixed> */
    private function presentInvoice(SalesInvoiceDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['customer_id', 'warehouse_id', 'creator_id', 'last_editor_id'] as $key) {
            $snapshot[$key] = (string) $snapshot[$key];
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            $snapshot[$key] = $snapshot[$key] === null ? null : (string) $snapshot[$key];
        }

        return $snapshot;
    }

    /** @return array<string, mixed> */
    private function presentReceipt(CustomerReceiptDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['customer_id', 'warehouse_id', 'cash_bank_account_id', 'creator_id', 'last_editor_id'] as $key) {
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
            return $operation(app(CustomerSettlementService::class));
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Customer settlement input, approval state or posting balance is invalid.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Customer settlement operation was not confirmed. Reconcile using the original key.'], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
