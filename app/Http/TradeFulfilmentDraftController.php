<?php

namespace App\Http;

use App\OrderApprovalState;
use App\TradeFulfilmentDraftService;
use App\TradeFulfilmentInput;
use App\TradeFulfilmentVersionConflict;
use App\TradeOrderInput;
use App\TradeOrderKind;
use Closure;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class TradeFulfilmentDraftController
{
    public function index(Request $request, string $kind, string $order): JsonResponse
    {
        $type = $this->authorize($kind, 'view');
        $this->keys($order);
        $data = Validator::make(['filters' => $request->query()], TradeFulfilmentInput::browseRules($type))->validate()['filters'];
        $postedOnly = ($data['state'] ?? null) === 'posted';
        $state = $postedOnly ? OrderApprovalState::Approved : OrderApprovalState::tryFrom($data['state'] ?? '');

        return $this->respond(fn (TradeFulfilmentDraftService $service): JsonResponse => new JsonResponse(
            $service->browse($request, $type, $order, (int) ($data['page'] ?? 1),
                $state, $postedOnly), 200, ['Cache-Control' => 'no-store'],
        ));
    }

    public function receiptReplacements(Request $request, string $kind, string $order, string $receipt): JsonResponse
    {
        Gate::authorize('purchase.fulfilments.post');
        Gate::authorize('accounting.journals.reverse');
        Gate::authorize('purchase.fulfilments.allocate_bill');
        Gate::authorize('purchase.fulfilments.submit_bill');
        Gate::authorize('purchase.fulfilments.return_bill');
        $this->keys($order, $receipt);

        return $this->respond(fn (TradeFulfilmentDraftService $service): JsonResponse => new JsonResponse(
            $service->receiptReplacements($request, $order, $receipt), 200, ['Cache-Control' => 'no-store'],
        ));
    }

    public function reverseReceipt(Request $request, string $order, string $receipt): JsonResponse|RedirectResponse
    {
        Gate::authorize('purchase.fulfilments.post');
        Gate::authorize('accounting.journals.reverse');
        $this->keys($order, $receipt);
        $money = ['required_with:correction', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,33})(?:\.[0-9]{1,2})?\z/'];
        $payload = $request->validate([
            'reversal_key' => TradeOrderInput::keyRules(), 'replacement_allocation_key' => ['required_with:correction', 'nullable', 'uuid:4'],
            'reason' => ['required', 'string', 'max:1000', 'not_regex:/[[:cntrl:]]/u'],
            'correction' => ['sometimes', 'required', 'array:bill_key,goods_subtotal_bdt,discount_bdt,vat_tax_bdt,ait_sign,ait_bdt,freight_bdt,freight_treatment,other_charges_bdt,printed_total_bdt,printed_total_basis'],
            'correction.bill_key' => ['required_with:correction', 'uuid:4'],
            'correction.goods_subtotal_bdt' => $money, 'correction.discount_bdt' => $money, 'correction.vat_tax_bdt' => $money,
            'correction.ait_bdt' => $money, 'correction.freight_bdt' => $money, 'correction.other_charges_bdt' => $money,
            'correction.printed_total_bdt' => $money, 'correction.ait_sign' => ['required_with:correction', 'in:none,add,deduct'],
            'correction.freight_treatment' => ['required_with:correction', 'in:none,expense_or_income,capitalize_inventory'],
            'correction.printed_total_basis' => ['required_with:correction', 'in:gross_document,net_settlement'],
        ]);
        try {
            $result = app(TradeFulfilmentDraftService::class)->reverseGoodsReceipt($request, $order, $receipt, $payload['reversal_key'], $payload['reason'], $payload['replacement_allocation_key'] ?? null, $payload['correction'] ?? null);
        } catch (DomainException|RuntimeException) {
            $message = 'Receipt reversal not confirmed. Check charges, corrected invoice total, shared bill pricing, draft ownership, replacement allocation, approval status, payments, returns, stock usage and the accounting period.';

            return $request->expectsJson() ? response()->json(['message' => $message], 409)
                : back()->withErrors(['reversal' => $message])->with('receipt_retry', ['receipt' => $receipt, 'key' => $payload['reversal_key']]);
        }
        $ids = array_values($result['journal_ids']);
        $drafts = $result['detached_bill_keys'];

        return $request->expectsJson() ? response()->json(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store'])
            : back()->with('receipt_review_orders', $result['review_orders'])->with('receipt_status', 'Goods Receipt '.$receipt.' reversed. Stock removed.'.($ids ? ' Supplier bill correction journals #'.implode(', #', $ids) : ' No active posted bill.')
                .($drafts ? (isset($payload['correction']) ? ' Corrected charges saved. Resubmit for independent approval to activate the payable: ' : ' Review the receipts and resubmit these drafts: ').implode(', ', $drafts) : ''));
    }

    public function reverseDelivery(Request $request, string $order, string $delivery): JsonResponse|RedirectResponse
    {
        Gate::authorize('sales.fulfilments.post');
        Gate::authorize('accounting.journals.reverse');
        $this->keys($order, $delivery);
        $payload = $request->validate(['reversal_key' => ['required', 'uuid:4'], 'reason' => ['required', 'string', 'max:1000', 'not_regex:/[[:cntrl:]]/u']]);
        try {
            $result = app(TradeFulfilmentDraftService::class)->reverseSalesDelivery($request, $order, $delivery, $payload['reversal_key'], $payload['reason']);
        } catch (DomainException|RuntimeException) {
            $message = 'Delivery reversal not confirmed. Check invoices, returns, later stock movements and the accounting period.';

            return $request->expectsJson() ? response()->json(['message' => $message], 409)
                : back()->withErrors(['reversal' => $message])->with('delivery_retry', ['delivery' => $delivery, 'key' => $payload['reversal_key']]);
        }

        return $request->expectsJson() ? response()->json(['data' => $result], $result['replayed'] ? 200 : 201)
            : back()->with('delivery_status', 'Delivery reversed in journal #'.$result['journal_entry_id']);
    }

    public function deliveryBalances(Request $request, string $kind, string $order, ?string $draft = null): Response
    {
        abort_unless($kind === 'sales', 404);
        $this->authorize($kind, 'view');
        Gate::authorize('sales.orders.view');
        $this->keys($order, $draft);
        $query = $request->query();
        $expectedVersion = null;
        if (array_key_exists('expected_version', $query)) {
            abort_if($draft === null || Validator::make($query, [
                'expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            ])->fails(), 422, 'Invalid Delivery draft version.');
            $expectedVersion = (int) $query['expected_version'];
        }
        try {
            $result = app(TradeFulfilmentDraftService::class)->salesDeliveryBalances($request, $order, $draft, $expectedVersion);
        } catch (TradeFulfilmentVersionConflict $conflict) {
            abort(409, $conflict->getMessage(), ['Cache-Control' => 'no-store']);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Delivery history could not be verified. Remaining quantities are unavailable.');
        }

        return response()->view('preview.sales-delivery-balances', $result, 200, ['Cache-Control' => 'no-store']);
    }

    public function workspace(Request $request, string $kind, string $order): Response
    {
        $type = $this->authorize($kind, 'view');
        $this->keys($order);

        return response()->view('preview.trade-fulfilment-workspace', [
            'kind' => $type->value, 'orderKey' => $order,
            'reviewerId' => (string) $request->user('web')->getAuthIdentifier(),
            'title' => $type === TradeOrderKind::Purchase ? 'Goods Receipt drafts' : 'Delivery drafts',
            'endpoint' => route('trade.fulfilment-drafts.store', ['kind' => $type->value, 'order' => $order], false),
            'permissions' => [
                'create' => Gate::allows($type->value.'.fulfilments.create'),
                'submit' => Gate::allows($type->value.'.fulfilments.submit'),
                'approve' => Gate::allows($type->value.'.fulfilments.approve'),
                'return' => Gate::allows($type->value.'.fulfilments.return'),
                'edit' => Gate::allows($type->value.'.fulfilments.edit'),
                'post' => Gate::allows($type->value.'.fulfilments.post'),
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, string $kind, string $order): JsonResponse
    {
        $type = $this->authorize($kind, 'create');
        $this->keys($order);
        $data = $this->input($request, 'create');

        return $this->respond(function (TradeFulfilmentDraftService $service) use ($request, $type, $order, $data): JsonResponse {
            $result = $service->create($request, $type, $order, (int) $data['expected_order_version'], $data['draft_key'], $data['lines']);

            return new JsonResponse(['data' => ['draft_key' => $result['draft_key']], 'replayed' => $result['replayed']],
                $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function show(Request $request, string $kind, string $order, string $draft): JsonResponse
    {
        $type = $this->authorize($kind, 'view');
        $this->keys($order, $draft);

        return $this->respond(function (TradeFulfilmentDraftService $service) use ($request, $type, $order, $draft): JsonResponse {
            $details = $service->loadDetails($request, $type, $order, $draft);

            return new JsonResponse(['data' => TradeFulfilmentInput::present($details['document']),
                'last_return' => $details['last_return'], 'posting_recorded' => $details['posting_recorded'], 'receipt_reversal' => $details['receipt_reversal'] ?? null],
                200, ['Cache-Control' => 'no-store']);
        });
    }

    public function update(Request $request, string $kind, string $order, string $draft): JsonResponse
    {
        $type = $this->authorize($kind, 'edit');
        $this->keys($order, $draft);
        $data = $this->input($request, 'edit');

        return $this->respond(fn (TradeFulfilmentDraftService $service): JsonResponse => new JsonResponse([
            'data' => TradeFulfilmentInput::present($service->revise($request, $type, $order, $draft, (int) $data['expected_version'], $data['lines'])),
        ], 200, ['Cache-Control' => 'no-store']));
    }

    public function review(Request $request, string $kind, string $order, string $draft, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        $type = $this->authorize($kind, $action);
        $this->keys($order, $draft);
        $data = $this->input($request, $action);

        return $this->respond(fn (TradeFulfilmentDraftService $service): JsonResponse => new JsonResponse([
            'data' => TradeFulfilmentInput::present($service->review($request, $type, $order, $draft,
                (int) $data['expected_version'], $action, $data['reason'] ?? null)),
        ], 200, ['Cache-Control' => 'no-store']));
    }

    public function post(Request $request, string $kind, string $order, string $draft): JsonResponse
    {
        $type = $this->authorize($kind, 'post');
        $this->keys($order, $draft);
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
        ])->validate()['payload'];

        return $this->respond(function (TradeFulfilmentDraftService $service) use ($request, $type, $order, $draft, $data): JsonResponse {
            $plan = $type === TradeOrderKind::Purchase
                ? $service->postGoodsReceipt($request, $order, $draft, (int) $data['expected_version'])
                : $service->postSalesDelivery($request, $order, $draft, (int) $data['expected_version']);
            $details = $service->loadDetails($request, $type, $order, $draft);

            return new JsonResponse([
                'data' => TradeFulfilmentInput::present($details['document']),
                'posting_recorded' => true,
                'entries_count' => count($plan->entries),
                ...($type === TradeOrderKind::Sales ? [
                    'cogs_bdt' => $plan->cogsBdt,
                    'cogs_journal_entry_id' => $plan->journalEntryId === null ? null : (string) $plan->journalEntryId,
                ] : []),
                'replayed' => $plan->replayed,
            ], $plan->replayed ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function billAvailability(Request $request, string $kind, string $order, string $draft): JsonResponse
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order, $draft);

        return $this->respond(fn (TradeFulfilmentDraftService $service): JsonResponse => new JsonResponse([
            'data' => $service->supplierBillAvailability($request, $order, $draft),
        ], 200, ['Cache-Control' => 'no-store']));
    }

    public function billWorkspace(Request $request, string $kind, string $order, string $draft): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order, $draft);
        try {
            $receipt = app(TradeFulfilmentDraftService::class)->supplierBillAvailability($request, $order, $draft);
        } catch (DomainException|RuntimeException) {
            abort(409, 'Supplier bill quantities are unavailable. Reload the receipt.');
        }

        return response()->view('preview.supplier-bill-quantities', ['receipt' => $receipt],
            200, ['Cache-Control' => 'no-store']);
    }

    public function billSelection(Request $request, string $kind, string $order): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order);
        $filters = Validator::make(['filters' => $request->query()], TradeFulfilmentInput::billSelectionRules())->validate()['filters'];
        try {
            $selection = app(TradeFulfilmentDraftService::class)->billSelection($request, $order, $filters['allocations'] ?? []);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Supplier bill selection is unavailable.');
        }

        if ($selection['valid']) {
            $selection['reviewToken'] = Crypt::encryptString(json_encode([
                'purpose' => 'supplier-bill-draft', 'order' => $order, 'actor' => (string) $request->user('web')->getAuthIdentifier(),
                'bill' => (string) Str::uuid(), 'allocations' => $selection['rows']->pluck('allocation_key')->all(),
            ], JSON_THROW_ON_ERROR));
        }

        return response()->view('preview.supplier-bill-selection', $selection, $selection['review'] && ! $selection['valid'] ? 409 : 200,
            ['Cache-Control' => 'no-store']);
    }

    public function savedBillDrafts(Request $request, string $kind, string $order): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order);
        $filters = $this->billListFilters($request->query());
        try {
            $listing = app(TradeFulfilmentDraftService::class)->listOwnSupplierBillDrafts(
                $request, $order, (int) ($filters['page'] ?? 1), $filters['invoice_number'] ?? null
            );
        } catch (DomainException|RuntimeException) {
            abort(503, 'Saved supplier bill drafts are unavailable.');
        }

        return response()->view('preview.supplier-bill-drafts', $listing, 200, ['Cache-Control' => 'no-store']);
    }

    private function billListFilters(array $query): array
    {
        return Validator::make(['filters' => $query], [
            'filters' => ['present', 'array:page,invoice_number'],
            'filters.invoice_number' => ['nullable', 'string', 'max:255', 'not_regex:/[[:cntrl:]]/u'],
            'filters.page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
        ])->validate()['filters'];
    }

    public function savedBillDraft(Request $request, string $kind, string $order): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order);
        $key = Validator::make($request->query(), ['bill_key' => TradeOrderInput::keyRules()])->validate()['bill_key'];
        $listFilters = $this->billListFilters(array_intersect_key($request->query(), array_flip(['page', 'invoice_number'])));
        try {
            $saved = app(TradeFulfilmentDraftService::class)->findOwnSupplierBillDraft($request, $order, $key);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Saved bill draft is unavailable.');
        }
        abort_if($saved === null, 404);

        return response()->view('preview.saved-supplier-bill-draft', [...$saved, 'listFilters' => $listFilters], 200, ['Cache-Control' => 'no-store']);
    }

    public function reviewSupplierBill(Request $request, string $kind, string $order, string $bill, string $action): Response
    {
        abort_unless($kind === 'purchase' && in_array($action, ['submit', 'approve'], true), 404);
        $this->authorize($kind, $action.'_bill');
        $this->keys($order, $bill);
        $expected = $request->isMethod('post') ? Validator::make($request->post(), [
            'review_hash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ])->validate()['review_hash'] : null;
        try {
            $result = app(TradeFulfilmentDraftService::class)->reviewSupplierBill($request, $order, $bill, $action, $expected);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Bill review unavailable. Check the current state before retrying.');
        }
        abort_unless($result['status'] === 200, $result['status']);
        if ($expected === null) {
            return response()->view('preview.saved-supplier-bill-draft', [...$result['saved'], 'reviewAction' => $action,
                'reviewHash' => $result['hash']], 200, ['Cache-Control' => 'no-store']);
        }

        return response()->view('preview.supplier-bill-review-result', ['state' => $result['state'], 'orderKey' => $order,
            'billKey' => $bill, 'correctedPayable' => $result['corrected_payable'] ?? null], 200, ['Cache-Control' => 'no-store']);
    }

    public function determineSupplierBillPayable(Request $request, string $kind, string $order, string $bill): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'determine_bill_payable');
        $this->keys($order, $bill);
        $payload = $request->except('_token');
        if (($payload['printed_total_bdt'] ?? null) === '') {
            $payload['printed_total_bdt'] = null;
        }
        if (isset($payload['charges']) && is_array($payload['charges'])) {
            foreach ($payload['charges'] as $chargeKey => $chargeValue) {
                if ($chargeValue === '') {
                    $payload['charges'][$chargeKey] = null;
                }
            }
        }
        $data = Validator::make(['payload' => $payload], TradeFulfilmentInput::billPayableRules())->validate()['payload'];

        try {
            $result = app(TradeFulfilmentDraftService::class)->determineSupplierBillPayable(
                $request,
                $order,
                $bill,
                $data['printed_total_bdt'] ?? null,
                $data['charges'] ?? [],
            );
        } catch (DomainException) {
            abort(422, 'Invalid supplier bill payable declaration.');
        } catch (RuntimeException) {
            abort(503, 'Supplier bill payable determination was not confirmed. Check the saved bill before retrying.');
        }

        abort_if($result['status'] === 404, 404);
        if ($result['status'] === 409 && ! isset($result['saved'], $result['payable_evaluation'])) {
            abort(409, 'Supplier bill must be approved and unchanged before determining payable.');
        }

        return response()->view('preview.saved-supplier-bill-draft', [
            ...$result['saved'],
            'payableEvaluation' => $result['payable_evaluation'],
        ], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function recordSupplierInvoice(Request $request, string $kind, string $order, string $bill): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order, $bill);
        $data = Validator::make($request->post(), [
            'invoice_number' => ['required', 'string', 'max:255', 'not_regex:/[[:cntrl:]]/u'],
            'invoice_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();
        $service = app(TradeFulfilmentDraftService::class);
        try {
            $result = $service->recordSupplierInvoice($request, $order, $bill, $data['invoice_number'], $data['invoice_date']);
        } catch (DomainException) {
            abort(422, 'Invalid supplier invoice number or date.');
        } catch (RuntimeException) {
            abort(503, 'Save unconfirmed. Reopen the bill before retrying.');
        }
        abort_if($result['status'] === 404, 404);
        abort_if($result['status'] === 409, 409, 'Invoice number already used or this draft already has a different invoice reference.');
        try {
            $saved = $service->findOwnSupplierBillDraft($request, $order, $bill);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Invoice reference saved. Reopen the draft to view it.');
        }
        abort_if($saved === null, 404);

        return response()->view('preview.saved-supplier-bill-draft', $saved, $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function saveReviewedBill(Request $request, string $kind, string $order): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order);
        $token = $request->post('review_token');
        abort_unless(is_string($token) && $token !== '', 422);
        try {
            $review = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(422, 'Invalid Supplier Bill review. Review the selection again.');
        }
        abort_unless(is_array($review) && ($review['purpose'] ?? null) === 'supplier-bill-draft'
            && ($review['order'] ?? null) === $order && ($review['actor'] ?? null) === (string) $request->user('web')->getAuthIdentifier()
            && is_string($review['bill'] ?? null) && is_array($review['allocations'] ?? null), 422);

        try {
            $result = app(TradeFulfilmentDraftService::class)->assembleSupplierBillDraft($request, $order, $review['bill'], $review['allocations']);
        } catch (DomainException|RuntimeException) {
            $result = null;
        }

        return response()->view('preview.supplier-bill-draft-result', [
            'result' => $result, 'billKey' => $review['bill'], 'orderKey' => $order, 'reviewToken' => $token,
        ], $result === null ? 503 : ($result['replayed'] ? 200 : 201), ['Cache-Control' => 'no-store']);
    }

    public function billAllocations(Request $request, string $kind, string $order, string $draft): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order, $draft);
        $filters = Validator::make(['filters' => $request->query()], [
            'filters' => ['present', 'array:page,missing_price'],
            'filters.missing_price' => ['sometimes', 'required', 'string', 'in:1'],
            'filters.page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
        ])->validate()['filters'];
        try {
            $listing = app(TradeFulfilmentDraftService::class)->listOwnBillAllocations($request, $order, $draft,
                (int) ($filters['page'] ?? 1), isset($filters['missing_price']));
        } catch (DomainException|RuntimeException) {
            abort(503, 'Saved allocations are unavailable.');
        }

        return response()->view('preview.supplier-bill-allocations', [
            'priceFilter' => isset($filters['missing_price']) ? ['missing_price' => '1'] : [],
            'listing' => $listing, 'scope' => ['kind' => $kind, 'order' => $order, 'draft' => $draft],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function savedBillAllocation(Request $request, string $kind, string $order, string $draft): Response
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order, $draft);
        $key = Validator::make($request->query(), ['allocation_key' => TradeOrderInput::keyRules()])
            ->validate()['allocation_key'];
        try {
            $allocation = app(TradeFulfilmentDraftService::class)->findOwnBillAllocation($request, $order, $draft, $key);
        } catch (DomainException|RuntimeException) {
            abort(503, 'Lookup unavailable. Keep the allocation key and try again later.');
        }
        abort_if($allocation === null, 404, 'No matching allocation is available for this receipt and account.');

        return response()->view('preview.saved-bill-allocation', ['allocation' => $allocation],
            200, ['Cache-Control' => 'no-store']);
    }

    public function storeBillAllocation(Request $request, string $kind, string $order, string $draft): JsonResponse
    {
        abort_unless($kind === 'purchase', 404);
        $this->authorize($kind, 'allocate_bill');
        $this->keys($order, $draft);
        abort_unless($request->isJson(), 415);
        $data = $this->input($request, 'allocate_bill');

        try {
            $result = app(TradeFulfilmentDraftService::class)->allocateSupplierBill($request, $order, $draft,
                (int) $data['expected_version'], $data['allocation_key'], $data['lines']);
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Invalid receipt or allocation.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Allocation unconfirmed. Keep the original allocation key.'],
                503, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
    }

    private function authorize(string $kind, string $action): TradeOrderKind
    {
        $type = TradeOrderKind::tryFrom($kind);
        abort_if($type === null, 404);
        Gate::authorize($type->value.'.fulfilments.'.$action);

        return $type;
    }

    private function keys(string $order, ?string $draft = null): void
    {
        $data = ['order' => $order];
        $rules = ['order' => TradeOrderInput::keyRules()];
        if ($draft !== null) {
            $data['draft'] = $draft;
            $rules['draft'] = TradeOrderInput::keyRules();
        }
        Validator::make($data, $rules)->validate();
    }

    /** @return array<string, mixed> */
    private function input(Request $request, string $action): array
    {
        return Validator::make(['payload' => $request->except('_token')], TradeFulfilmentInput::rules($action))->validate()['payload'];
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(TradeFulfilmentDraftService::class));
        } catch (TradeFulfilmentVersionConflict $conflict) {
            return new JsonResponse(['code' => 'fulfilment_version_changed', 'message' => $conflict->getMessage()],
                409, ['Cache-Control' => 'no-store']);
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Fulfilment draft input or access is invalid.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Fulfilment draft operation was not confirmed. Reload using the original draft key.'], 503,
                ['Cache-Control' => 'no-store']);
        }
    }
}
