<?php

declare(strict_types=1);

namespace App\Http;

use App\CommercialSettlementService;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Commercial Bill/Invoice Charges (Discounts, VAT, +/- AIT, Freight)
 * and Q35 Sales Delivery Release Eligibility controller.
 */
final class CommercialSettlementController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function workspace(Request $request): Response
    {
        Gate::authorize('sales.deliveries.eligibility.view');

        return response()->view('preview.commercial-settlements', [
            'actorId' => (string) $request->user()?->getAuthIdentifier(),
            'endpoints' => [
                'advance' => route('commercial.settlements.advances.store', ['order' => '__ORDER__'], false),
                'billCharges' => route('commercial.settlements.bills.charges', ['bill' => '__BILL__'], false),
                'billPost' => route('commercial.settlements.bills.post-itemized', ['bill' => '__BILL__'], false),
                'invoiceCharges' => route('commercial.settlements.invoices.charges', ['invoice' => '__INVOICE__'], false),
                'invoicePost' => route('commercial.settlements.invoices.post-itemized', ['invoice' => '__INVOICE__'], false),
                'deliveryRule' => route('commercial.settlements.delivery-rules.store', ['order' => '__ORDER__'], false),
                'deliveryEligibility' => route('commercial.settlements.delivery-eligibility.evaluate', ['order' => '__ORDER__', 'delivery' => '__DELIVERY__'], false),
                'deliveryOverride' => route('commercial.settlements.delivery-overrides.store', ['delivery' => '__DELIVERY__'], false),
            ],
            'permissions' => [
                'recordAdvance' => Gate::allows('sales.advances.record'),
                'determineBillCharges' => Gate::allows('purchase.bills.determine_charges'),
                'postBillItemized' => Gate::allows('purchase.bills.post_itemized'),
                'determineInvoiceCharges' => Gate::allows('sales.invoices.determine_charges'),
                'postInvoiceItemized' => Gate::allows('sales.invoices.post_itemized'),
                'manageDeliveryRule' => Gate::allows('sales.deliveries.eligibility.manage'),
                'overrideDeliveryEligibility' => Gate::allows('sales.deliveries.eligibility.override'),
            ],
        ], 200, self::HEADERS);
    }

    public function determineSupplierBillCharges(Request $request, string $bill): JsonResponse
    {
        Gate::authorize('purchase.bills.determine_charges');
        $billKey = $this->uuid($bill, 'bill');
        $payload = $this->validateChargePayload($request, ['none', 'expense_or_income', 'capitalize_inventory']);

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->determineItemizedSupplierBillPayable(
                    $request,
                    $billKey,
                    $payload['discount_bdt'],
                    $payload['vat_tax_bdt'],
                    $payload['ait_sign'],
                    $payload['ait_bdt'],
                    $payload['freight_bdt'],
                    $payload['freight_treatment'],
                    $payload['other_charges_bdt'],
                    $payload['printed_total_bdt'],
                    $payload['printed_total_basis'],
                ),
            ],
        );
    }

    public function reviewCorrectedBill(Request $request): Response
    {
        Gate::authorize('purchase.bills.post_itemized');
        $billKey = $this->uuid($request->string('bill')->trim()->toString(), 'bill');
        try {
            $review = app(CommercialSettlementService::class)->reviewCorrectedBill($request, $billKey);
        } catch (DomainException) {
            abort(409, 'Check bill approval, receipt status, charges and warehouse access.');
        } catch (RuntimeException) {
            abort(503, 'Corrected bill review unavailable.');
        }

        return response()->view('preview.supplier-bill-review-result', [
            ...$review, 'state' => 'posting review', 'billKey' => $billKey,
        ], 200, self::HEADERS);
    }

    public function reverseCorrectedBill(Request $request, string $bill): RedirectResponse
    {
        Gate::authorize('accounting.journals.reverse');
        Gate::authorize('purchase.bills.post_itemized');
        $billKey = $this->uuid($bill, 'bill');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:journal_id,reversal_key,reversal_date,reason,review_hash'],
            'payload.journal_id' => ['required', 'integer', 'min:1'],
            'payload.reversal_key' => ['required', 'uuid:4'],
            'payload.reversal_date' => ['required', 'date_format:Y-m-d'],
            'payload.reason' => ['required', 'string', 'max:1000', 'not_regex:/[[:cntrl:]]/u'],
            'payload.review_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate()['payload'];
        $redirect = redirect()->route('commercial.settlements.bills.corrected', ['bill' => $billKey]);
        try {
            app(CommercialSettlementService::class)->reverseCorrectedBill($request, $billKey, (int) $data['journal_id'],
                $data['review_hash'], strtolower($data['reversal_key']), $data['reversal_date'], $data['reason']);
        } catch (DomainException|RuntimeException $error) {
            return $redirect->withInput($data)->withErrors(['reversal' => $error->getMessage()]);
        }

        return $redirect;
    }

    public function postCorrectedBill(Request $request, string $bill): RedirectResponse
    {
        Gate::authorize('purchase.bills.post_itemized');
        $billKey = $this->uuid($bill, 'bill');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:entry_key,posting_date,separate_discount_ledger,review_hash'],
            'payload.entry_key' => ['required', 'uuid:4'],
            'payload.posting_date' => ['required', 'date_format:Y-m-d'],
            'payload.separate_discount_ledger' => ['sometimes', 'boolean'],
            'payload.review_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate()['payload'];
        $redirect = redirect()->route('commercial.settlements.bills.corrected', ['bill' => $billKey]);
        try {
            app(CommercialSettlementService::class)->postItemizedSupplierBill($request, $billKey, strtolower($data['entry_key']),
                $data['posting_date'], (bool) ($data['separate_discount_ledger'] ?? false), $data['review_hash']);
        } catch (DomainException|RuntimeException $error) {
            return $redirect->withInput($data)->withErrors(['posting' => $error->getMessage()]);
        }

        return $redirect;
    }

    public function postItemizedSupplierBill(Request $request, string $bill): JsonResponse
    {
        Gate::authorize('purchase.bills.post_itemized');
        $billKey = $this->uuid($bill, 'bill');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:entry_key,posting_date,separate_discount_ledger'],
            'payload.entry_key' => ['required', 'uuid'],
            'payload.posting_date' => ['required', 'date_format:Y-m-d'],
            'payload.separate_discount_ledger' => ['sometimes', 'required', 'boolean'],
        ])->validate()['payload'];

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->postItemizedSupplierBill(
                    $request,
                    $billKey,
                    strtolower($data['entry_key']),
                    $data['posting_date'],
                    (bool) ($data['separate_discount_ledger'] ?? false),
                ),
            ],
        );
    }

    public function determineSalesInvoiceCharges(Request $request, string $invoice): JsonResponse
    {
        Gate::authorize('sales.invoices.determine_charges');
        $invoiceKey = $this->uuid($invoice, 'invoice');
        $payload = $this->validateChargePayload($request, ['none', 'expense_or_income']);

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->determineItemizedSalesInvoiceReceivable(
                    $request,
                    $invoiceKey,
                    $payload['discount_bdt'],
                    $payload['vat_tax_bdt'],
                    $payload['ait_sign'],
                    $payload['ait_bdt'],
                    $payload['freight_bdt'],
                    $payload['freight_treatment'],
                    $payload['other_charges_bdt'],
                    $payload['printed_total_bdt'],
                    $payload['printed_total_basis'],
                ),
            ],
        );
    }

    public function postItemizedSalesInvoice(Request $request, string $invoice): JsonResponse
    {
        Gate::authorize('sales.invoices.post_itemized');
        $invoiceKey = $this->uuid($invoice, 'invoice');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:entry_key,posting_date,separate_discount_ledger'],
            'payload.entry_key' => ['required', 'uuid'],
            'payload.posting_date' => ['required', 'date_format:Y-m-d'],
            'payload.separate_discount_ledger' => ['sometimes', 'required', 'boolean'],
        ])->validate()['payload'];

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->postItemizedSalesInvoice(
                    $request,
                    $invoiceKey,
                    strtolower($data['entry_key']),
                    $data['posting_date'],
                    (bool) ($data['separate_discount_ledger'] ?? false),
                ),
            ],
        );
    }

    public function recordAdvance(Request $request, string $order): JsonResponse
    {
        Gate::authorize('sales.advances.record');
        $orderKey = $this->uuid($order, 'order');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:voucher_key'],
            'payload.voucher_key' => ['required', 'string', 'size:36'],
        ])->validate()['payload'];
        $voucherKey = $this->uuid($data['voucher_key'], 'voucher');

        return $this->respond(fn (CommercialSettlementService $service): array => [
            'data' => $service->recordSalesOrderAdvance($request, $orderKey, $voucherKey),
        ]);
    }

    public function storeDeliveryPaymentRule(Request $request, string $order): JsonResponse
    {
        Gate::authorize('sales.deliveries.eligibility.manage');
        $orderKey = $this->uuid($order, 'order');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:order_commercial_value_bdt,minimum_collection_percent,denominator_basis,approved_credit_limit_bdt,approved_by'],
            'payload.order_commercial_value_bdt' => ['required', 'string', 'max:40'],
            'payload.minimum_collection_percent' => ['required', 'string', 'max:10'],
            'payload.denominator_basis' => ['required', 'string', 'in:cumulative_delivery_value,full_order_value'],
            'payload.approved_credit_limit_bdt' => ['required', 'string', 'max:40'],
            'payload.approved_by' => ['required', 'integer', 'min:1'],
        ])->validate()['payload'];

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->configureDeliveryPaymentRule(
                    $request,
                    $orderKey,
                    $data['order_commercial_value_bdt'],
                    $data['minimum_collection_percent'],
                    $data['denominator_basis'],
                    $data['approved_credit_limit_bdt'],
                    (int) $data['approved_by'],
                ),
            ],
        );
    }

    public function storeDeliveryOverride(Request $request, string $delivery): JsonResponse
    {
        Gate::authorize('sales.deliveries.eligibility.override');
        $deliveryKey = $this->uuid($delivery, 'delivery');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:override_key,expected_delivery_version,max_shortfall_bdt,requested_by,reason'],
            'payload.override_key' => ['required', 'uuid'],
            'payload.expected_delivery_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.max_shortfall_bdt' => ['required', 'string', 'max:40'],
            'payload.requested_by' => ['required', 'integer', 'min:1'],
            'payload.reason' => ['required', 'string', 'min:1', 'max:1000', 'not_regex:/[\x00-\x1f\x7f]/'],
        ])->validate()['payload'];

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->approveDeliveryEligibilityOverride(
                    $request,
                    strtolower($data['override_key']),
                    $deliveryKey,
                    (int) $data['expected_delivery_version'],
                    $data['max_shortfall_bdt'],
                    (int) $data['requested_by'],
                    $data['reason'],
                ),
            ],
        );
    }

    public function evaluateDeliveryEligibility(Request $request, string $order, string $delivery): JsonResponse
    {
        Gate::authorize('sales.deliveries.eligibility.view');
        $orderKey = $this->uuid($order, 'order');
        $deliveryKey = $this->uuid($delivery, 'delivery');
        $data = Validator::make(['filters' => $request->query()], [
            'filters' => ['required', 'array:candidate_delivery_value_bdt,already_delivered_value_bdt'],
            'filters.candidate_delivery_value_bdt' => ['required', 'string', 'max:40'],
            'filters.already_delivered_value_bdt' => ['sometimes', 'required', 'string', 'max:40'],
        ])->validate()['filters'];

        return $this->respond(
            fn (CommercialSettlementService $service): array => [
                'data' => $service->evaluateSalesDeliveryEligibility(
                    $request,
                    $orderKey,
                    $deliveryKey,
                    $data['candidate_delivery_value_bdt'],
                    (string) ($data['already_delivered_value_bdt'] ?? '0.00'),
                ),
            ],
        );
    }

    /**
     * @param  list<string>  $allowedFreightTreatments
     * @return array<string, string>
     */
    private function validateChargePayload(Request $request, array $allowedFreightTreatments): array
    {
        /** @var array<string, string> $data */
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => [
                'required',
                'array:discount_bdt,vat_tax_bdt,ait_sign,ait_bdt,freight_bdt,freight_treatment,other_charges_bdt,printed_total_bdt,printed_total_basis',
            ],
            'payload.discount_bdt' => ['required', 'string', 'max:40'],
            'payload.vat_tax_bdt' => ['required', 'string', 'max:40'],
            'payload.ait_sign' => ['required', 'string', 'in:none,add,deduct'],
            'payload.ait_bdt' => ['required', 'string', 'max:40'],
            'payload.freight_bdt' => ['required', 'string', 'max:40'],
            'payload.freight_treatment' => ['required', 'string', 'in:'.implode(',', $allowedFreightTreatments)],
            'payload.other_charges_bdt' => ['required', 'string', 'max:40'],
            'payload.printed_total_bdt' => ['required', 'string', 'max:40'],
            'payload.printed_total_basis' => ['required', 'string', 'in:net_settlement,gross_document'],
        ])->validate()['payload'];

        return $data;
    }

    private function uuid(string $value, string $field): string
    {
        $normalized = strtolower($value);
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $normalized) !== 1) {
            throw ValidationException::withMessages([$field => "Invalid {$field} UUID."]);
        }

        return $normalized;
    }

    /**
     * @param  Closure(CommercialSettlementService): array<string, mixed>  $operation
     */
    private function respond(Closure $operation, int $status = 200): JsonResponse
    {
        try {
            return new JsonResponse($operation(app(CommercialSettlementService::class)), $status, self::HEADERS);
        } catch (DomainException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 422, self::HEADERS);
        } catch (RuntimeException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 503, self::HEADERS);
        }
    }
}
