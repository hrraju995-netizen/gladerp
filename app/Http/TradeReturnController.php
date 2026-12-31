<?php

declare(strict_types=1);

namespace App\Http;

use App\SupplierPaymentDocument;
use App\TradeOrderInput;
use App\TradeOrderKind;
use App\TradeReturnDocument;
use App\TradeReturnService;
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
final class TradeReturnController
{
    public function purchaseReport(Request $request, string $order, string $receipt): Response
    {
        Gate::authorize('purchase.returns.view');

        return $this->renderReport($request, TradeOrderKind::Purchase, $order, $receipt);
    }

    public function storePurchaseReturnDraft(Request $request, string $order, string $receipt): JsonResponse
    {
        Gate::authorize('purchase.returns.create');

        return $this->storeDraft($request, TradeOrderKind::Purchase, $order, $receipt);
    }

    public function updatePurchaseReturnDraft(Request $request, string $return): JsonResponse
    {
        Gate::authorize('purchase.returns.edit');

        return $this->updateDraft($request, TradeOrderKind::Purchase, $return);
    }

    public function reviewPurchaseReturnDraft(Request $request, string $return, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('purchase.returns.'.$action);

        return $this->reviewDraft($request, TradeOrderKind::Purchase, $return, $action);
    }

    public function postPurchaseReturn(Request $request, string $return): JsonResponse
    {
        Gate::authorize('purchase.returns.post');

        return $this->postReturn($request, TradeOrderKind::Purchase, $return);
    }

    public function salesReport(Request $request, string $order, string $delivery): Response
    {
        Gate::authorize('sales.returns.view');

        return $this->renderReport($request, TradeOrderKind::Sales, $order, $delivery);
    }

    public function storeSalesReturnDraft(Request $request, string $order, string $delivery): JsonResponse
    {
        Gate::authorize('sales.returns.create');

        return $this->storeDraft($request, TradeOrderKind::Sales, $order, $delivery);
    }

    public function updateSalesReturnDraft(Request $request, string $return): JsonResponse
    {
        Gate::authorize('sales.returns.edit');

        return $this->updateDraft($request, TradeOrderKind::Sales, $return);
    }

    public function reviewSalesReturnDraft(Request $request, string $return, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('sales.returns.'.$action);

        return $this->reviewDraft($request, TradeOrderKind::Sales, $return, $action);
    }

    public function postSalesReturn(Request $request, string $return): JsonResponse
    {
        Gate::authorize('sales.returns.post');

        return $this->postReturn($request, TradeOrderKind::Sales, $return);
    }

    public function reverseSalesReturn(Request $request, string $return): JsonResponse|RedirectResponse
    {
        return $this->reverseReturn($request, $return, TradeOrderKind::Sales);
    }

    public function reversePurchaseReturn(Request $request, string $return): JsonResponse|RedirectResponse
    {
        return $this->reverseReturn($request, $return, TradeOrderKind::Purchase);
    }

    private function reverseReturn(Request $request, string $return, TradeOrderKind $kind): JsonResponse|RedirectResponse
    {
        Gate::authorize($kind === TradeOrderKind::Purchase ? 'purchase.returns.post' : 'sales.returns.post');
        Gate::authorize('accounting.journals.reverse');
        $data = Validator::make(['return' => $return, 'payload' => $request->except('_token')], [
            'return' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:reversal_key,reason'],
            'payload.reversal_key' => TradeOrderInput::keyRules(),
            'payload.reason' => ['required', 'string', 'max:1000', 'not_regex:/[[:cntrl:]]/u'],
        ])->validate();
        $payload = $data['payload'];
        $response = $this->respond(function (TradeReturnService $service) use ($request, $return, $payload, $kind): JsonResponse {
            $result = $kind === TradeOrderKind::Purchase
                ? $service->reversePurchaseReturn($request, $return, $payload['reversal_key'], $payload['reason'])
                : $service->reverseSalesReturn($request, $return, $payload['reversal_key'], $payload['reason']);

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
        if ($request->expectsJson()) {
            return $response;
        }
        if (! $response->isSuccessful()) {
            return back()->withErrors(['reversal' => 'Reversal not confirmed. Check stock movements, later returns, credit usage and the accounting period.'])
                ->with('return_retry', ['return' => $return, 'key' => $payload['reversal_key']]);
        }
        $result = $response->getData(true)['data'];

        if ($kind === TradeOrderKind::Purchase) {
            return back()->with('return_status', 'Purchase return reversed. Stock restored.'
                .($result['debit_note_reversal_id'] ? ' Debit note reversal journal #'.$result['debit_note_reversal_id'].': supplier payable restored.' : ' No debit note was posted.'));
        }

        return back()->with('return_status', 'Sales return reversed in COGS journal #'.$result['cogs_reversal_id']
            .($result['credit_note_reversal_id'] ? ' and credit note journal #'.$result['credit_note_reversal_id'] : '').'.');
    }

    private function renderReport(Request $request, TradeOrderKind $kind, string $order, string $fulfilment): Response
    {
        $data = Validator::make(['order' => $order, 'fulfilment' => $fulfilment], [
            'order' => TradeOrderInput::keyRules(),
            'fulfilment' => TradeOrderInput::keyRules(),
        ])->validate();

        try {
            $report = app(TradeReturnService::class)->fulfilmentReturnReport(
                $request,
                $kind,
                $data['order'],
                $data['fulfilment'],
            );
        } catch (DomainException) {
            abort(404, 'Trade return report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Trade return report could not be verified.');
        }

        return response()->view('preview.trade-return-summary', $report, 200, ['Cache-Control' => 'no-store']);
    }

    private function storeDraft(Request $request, TradeOrderKind $kind, string $order, string $fulfilment): JsonResponse
    {
        $data = Validator::make([
            'order' => $order,
            'fulfilment' => $fulfilment,
            'payload' => $request->except('_token'),
        ], [
            'order' => TradeOrderInput::keyRules(),
            'fulfilment' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:return_key,expected_fulfilment_version,return_date,reason,lines'],
            'payload.return_key' => TradeOrderInput::keyRules(),
            'payload.expected_fulfilment_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
            'payload.return_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reason' => ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:order_line_key,quantity,condition_note'],
            'payload.lines.*.order_line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
            'payload.lines.*.condition_note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (TradeReturnService $service) use ($request, $kind, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->createReturnDraft(
                $request,
                $kind,
                $payload['return_key'],
                $data['order'],
                $data['fulfilment'],
                (int) $payload['expected_fulfilment_version'],
                $payload['return_date'],
                $payload['reason'],
                $payload['lines'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    private function updateDraft(Request $request, TradeOrderKind $kind, string $return): JsonResponse
    {
        $data = Validator::make([
            'return' => $return,
            'payload' => $request->except('_token'),
        ], [
            'return' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version,return_date,reason,lines'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'payload.return_date' => ['required', 'string', 'date_format:Y-m-d'],
            'payload.reason' => ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:order_line_key,quantity,condition_note'],
            'payload.lines.*.order_line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
            'payload.lines.*.condition_note' => ['bail', 'required', 'string', 'max:250', 'regex:'.TradeReturnDocument::CONDITION_NOTE_PATTERN],
        ])->validate();

        return $this->respond(function (TradeReturnService $service) use ($request, $kind, $data): JsonResponse {
            $payload = $data['payload'];
            $document = $service->reviseReturnDraft(
                $request,
                $kind,
                $data['return'],
                (int) $payload['expected_version'],
                $payload['return_date'],
                $payload['reason'],
                $payload['lines'],
            );

            return new JsonResponse(['data' => $this->presentReturn($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    private function reviewDraft(Request $request, TradeOrderKind $kind, string $return, string $action): JsonResponse
    {
        $rules = [
            'return' => TradeOrderInput::keyRules(),
            'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['return' => $return, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (TradeReturnService $service) use ($request, $kind, $data, $action): JsonResponse {
            $document = $service->reviewReturnDraft(
                $request,
                $kind,
                $data['return'],
                (int) $data['payload']['expected_version'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $this->presentReturn($document)], 200, ['Cache-Control' => 'no-store']);
        });
    }

    private function postReturn(Request $request, TradeOrderKind $kind, string $return): JsonResponse
    {
        $data = Validator::make([
            'return' => $return,
            'payload' => $request->except('_token'),
        ], [
            'return' => TradeOrderInput::keyRules(),
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:3', 'max:2147483647'],
        ])->validate();

        return $this->respond(function (TradeReturnService $service) use ($request, $kind, $data): JsonResponse {
            $plan = $service->postTradeReturn(
                $request,
                $kind,
                $data['return'],
                (int) $data['payload']['expected_version'],
            );

            return new JsonResponse([
                'data' => [
                    'return_key' => $data['return'],
                    'order_kind' => $kind->value,
                    'replayed' => $plan->replayed,
                    'remaining_returnable_by_line' => $plan->remainingReturnableByLine,
                    ...($kind === TradeOrderKind::Sales ? [
                        'cogs_reversed_bdt' => $plan->cogsReversedBdt,
                        'credit_note' => $plan->creditNote,
                        'cogs_journal_entry_id' => $plan->journalEntryId === null ? null : (string) $plan->journalEntryId,
                    ] : ['debit_note' => $plan->debitNote]),
                ],
            ], $plan->replayed ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function presentReturn(TradeReturnDocument $document): array
    {
        $snapshot = $document->snapshot();
        unset($snapshot['creation_hash'], $snapshot['content_hash'], $snapshot['approved_content_hash']);
        foreach (['party_id', 'warehouse_id', 'creator_id', 'last_editor_id'] as $key) {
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
            return $operation(app(TradeReturnService::class));
        } catch (DomainException) {
            return new JsonResponse(
                ['message' => 'Trade return input, warehouse scope, approval state or returnable balance is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Trade return operation was not confirmed. Reconcile using the original key.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
