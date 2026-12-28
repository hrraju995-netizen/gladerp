<?php

declare(strict_types=1);

namespace App\Http;

use App\GeneralLedgerReport;
use App\JournalVoucherService;
use App\SupplierPaymentDocument;
use App\TradeOrderInput;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class JournalVoucherController
{
    public function workbench(Request $request): Response
    {
        Gate::authorize('accounting.journals.review');

        $rows = DB::table('journal_drafts as jd')->useWritePdo()
            ->leftJoin('journal_draft_postings as jdp', 'jdp.journal_draft_id', '=', 'jd.id')
            ->orderByDesc('jd.id')
            ->limit(50)
            ->get([
                'jd.id',
                'jd.draft_key',
                'jd.created_by',
                'jd.review_hash',
                'jd.review_snapshot',
                'jd.state',
                'jd.submitted_by',
                'jd.approved_by',
                'jd.return_reason',
                'jd.created_at',
                'jdp.journal_entry_id',
                'jdp.posting_date',
            ]);

        $drafts = [];
        foreach ($rows as $row) {
            $snapshot = json_decode((string) ($row->review_snapshot ?? '{}'), true);
            $drafts[] = [
                'id' => (string) $row->id,
                'draft_key' => (string) $row->draft_key,
                'created_by' => (string) $row->created_by,
                'submitted_by' => $row->submitted_by === null ? null : (string) $row->submitted_by,
                'approved_by' => $row->approved_by === null ? null : (string) $row->approved_by,
                'review_hash' => (string) $row->review_hash,
                'state' => $row->journal_entry_id !== null ? 'posted' : (string) ($row->state ?? 'draft'),
                'return_reason' => $row->return_reason === null ? null : (string) $row->return_reason,
                'created_at' => (string) $row->created_at,
                'journal_entry_id' => $row->journal_entry_id === null ? null : (string) $row->journal_entry_id,
                'posting_date' => $row->posting_date === null ? null : (string) $row->posting_date,
                'balanced_total' => is_array($snapshot) ? (string) ($snapshot['balanced_total'] ?? '0.00') : '0.00',
                'lines' => is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [],
            ];
        }

        return response()->view('preview.journal-voucher-workbench', [
            'drafts' => $drafts,
            'actorId' => (string) ($request->user('web')?->getKey() ?? ''),
            'today' => now('Asia/Dhaka')->format('Y-m-d'),
            'permissions' => [
                'submit' => Gate::allows('accounting.journals.submit'),
                'approve' => Gate::allows('accounting.journals.approve'),
                'return' => Gate::allows('accounting.journals.return'),
                'post' => Gate::allows('accounting.journals.post'),
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function cashFlowAndAging(Request $request): Response
    {
        Gate::authorize('accounting.reports.view');
        $validated = Validator::make($request->query(), [
            'as_of_date' => ['required', 'string', 'date_format:Y-m-d'],
            'cash_bank_accounts' => ['required', 'array', 'list', 'min:1'],
            'cash_bank_accounts.*' => ['required', 'integer', 'min:1', 'distinct:strict'],
        ])->validate();

        $accounts = array_map(static fn (mixed $id): int => (int) $id, $validated['cash_bank_accounts']);

        try {
            $report = app(JournalVoucherService::class)->cashFlowAndAgingReport($request, $accounts, $validated['as_of_date']);
        } catch (DomainException) {
            abort(422, 'Cash flow and payable aging report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Cash flow and payable aging report could not be verified.');
        }

        return response()->view('preview.cash-flow-aging', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function reviewDraft(Request $request, string $draft, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'return'], true), 404);
        Gate::authorize('accounting.journals.'.$action);

        $rules = [
            'draft' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
            'payload' => ['required', $action === 'return' ? 'array:review_hash,reason' : 'array:review_hash'],
            'payload.review_hash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ];
        if ($action === 'return') {
            $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.SupplierPaymentDocument::RETURN_REASON_PATTERN];
        }
        $data = Validator::make(['draft' => $draft, 'payload' => $request->except('_token')], $rules)->validate();

        return $this->respond(function (JournalVoucherService $service) use ($request, $data, $action): JsonResponse {
            $result = $service->reviewJournalDraft(
                $request,
                (int) $data['draft'],
                $data['payload']['review_hash'],
                $action,
                $data['payload']['reason'] ?? null,
            );

            return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
        });
    }

    public function postDraft(Request $request, string $draft): JsonResponse
    {
        Gate::authorize('accounting.journals.post');
        $data = Validator::make([
            'draft' => $draft,
            'payload' => $request->except('_token'),
        ], [
            'draft' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
            'payload' => ['required', 'array:review_hash,entry_key,posting_date'],
            'payload.review_hash' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'payload.entry_key' => TradeOrderInput::keyRules(),
            'payload.posting_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        return $this->respond(function (JournalVoucherService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->postApprovedJournalDraft(
                $request,
                (int) $data['draft'],
                $payload['review_hash'],
                $payload['entry_key'],
                $payload['posting_date'],
            );

            return new JsonResponse(['data' => $result], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function allocateCashFlow(Request $request, string $entry): JsonResponse
    {
        Gate::authorize('accounting.cash_flow.classify');
        $rules = [
            'entry' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
            'payload' => ['required', 'array:cash_bank_accounts,allocations'],
            'payload.cash_bank_accounts' => ['required', 'array', 'list', 'min:1'],
            'payload.cash_bank_accounts.*' => ['required', 'integer', 'min:1', 'distinct:strict'],
            'payload.allocations' => ['present', 'array:'.implode(',', GeneralLedgerReport::EXPLICIT_CASH_FLOW_CATEGORIES)],
        ];
        foreach (GeneralLedgerReport::EXPLICIT_CASH_FLOW_CATEGORIES as $category) {
            $rules['payload.allocations.'.$category] = ['sometimes', 'required', 'string', 'regex:'.SupplierPaymentDocument::AMOUNT_PATTERN];
        }
        $data = Validator::make(['entry' => $entry, 'payload' => $request->except('_token')], $rules)->validate();

        $accounts = array_map(static fn (mixed $id): int => (int) $id, $data['payload']['cash_bank_accounts']);

        return $this->respond(function (JournalVoucherService $service) use ($request, $data, $accounts): JsonResponse {
            $result = $service->allocateCashFlow(
                $request,
                (int) $data['entry'],
                $accounts,
                $data['payload']['allocations'],
            );

            return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
        });
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(JournalVoucherService::class));
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Journal voucher input, period lock or classification is invalid.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Journal voucher operation was not confirmed. Reconcile using the original key.'], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
