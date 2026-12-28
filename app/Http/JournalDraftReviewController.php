<?php

declare(strict_types=1);

namespace App\Http;

use App\JournalBalance;
use App\Models\User;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class JournalDraftReviewController
{
    public function workspace(): Response
    {
        Gate::authorize('accounting.accounts.view');
        Gate::authorize('accounting.journals.review');
        try {
            $accounts = DB::table('ledger_accounts')->useWritePdo()->where('kind', 'ledger')
                ->orderBy('code')->get(['id', 'code', 'name']);
        } catch (Throwable) {
            throw new HttpException(503, 'Journal accounts could not be loaded.');
        }

        return response()->view('preview.journal-entry', ['accounts' => $accounts], 200, ['Cache-Control' => 'no-store']);
    }

    public function __invoke(Request $request): JsonResponse
    {
        $snapshot = $this->review($request);

        return response()->json([...$snapshot, 'review_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))],
            200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('accounting.journals.create_draft');
        $actor = $request->user('web');
        abort_unless($actor instanceof User && (int) $actor->getKey() > 0, 403);
        $input = $request->validate(['draft_key' => ['required', 'uuid'], 'review_hash' => ['required', 'regex:/\A[a-f0-9]{64}\z/']]);
        $snapshot = $this->review($request);
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $encoded);
        abort_unless(hash_equals($hash, $input['review_hash']), 409, 'Journal details changed. Review the draft again.');
        $identity = ['created_by' => $actor->getKey(), 'draft_key' => strtolower($input['draft_key'])];
        try {
            $inserted = DB::table('journal_drafts')->insertOrIgnore([...$identity, 'review_snapshot' => $encoded,
                'review_hash' => $hash, 'created_at' => now('UTC')]);
            $saved = DB::table('journal_drafts')->useWritePdo()->where($identity)->first(['review_hash']);
        } catch (Throwable) {
            throw new HttpException(503, 'Draft storage could not be confirmed.');
        }
        abort_if($saved === null, 503, 'Draft storage could not be confirmed.');
        abort_unless(hash_equals($saved->review_hash, $hash), 409, 'Draft key already belongs to another review.');

        return response()->json(['draft_key' => $identity['draft_key'], 'review_hash' => $hash, 'state' => 'draft'],
            $inserted === 1 ? 201 : 200, ['Cache-Control' => 'no-store']);
    }

    private function ownDraftActor(Request $request): User
    {
        Gate::authorize('accounting.accounts.view');
        Gate::authorize('accounting.journals.review');
        Gate::authorize('accounting.journals.create_draft');
        $actor = $request->user('web');
        abort_unless($actor instanceof User && (int) $actor->getKey() > 0, 403);

        return $actor;
    }

    public function savedDrafts(Request $request): Response
    {
        $actor = $this->ownDraftActor($request);
        $filters = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        try {
            $drafts = DB::table('journal_drafts')->useWritePdo()->where('created_by', $actor->getKey())
                ->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(25, [
                    'draft_key', 'created_at', 'review_snapshot->balanced_total as balanced_total',
                ], 'page', (int) ($filters['page'] ?? 1));
        } catch (Throwable) {
            throw new HttpException(503, 'Saved journal drafts could not be loaded.');
        }

        return response()->view('preview.journal-drafts', ['drafts' => $drafts], 200, ['Cache-Control' => 'no-store']);
    }

    public function savedDraft(Request $request): Response
    {
        $actor = $this->ownDraftActor($request);
        $key = $request->query('draft_key');
        abort_unless(is_string($key) && Str::isUuid($key), 404);
        try {
            $saved = DB::table('journal_drafts')->useWritePdo()
                ->where('created_by', $actor->getKey())->where('draft_key', strtolower($key))
                ->first(['draft_key', 'created_at', 'review_snapshot']);
            $snapshot = $saved === null ? null : json_decode($saved->review_snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new HttpException(503, 'Saved journal draft could not be loaded.');
        }
        abort_if($saved === null, 404);

        return response()->view('preview.saved-journal-draft', ['key' => $saved->draft_key,
            'createdAt' => $saved->created_at, 'snapshot' => $snapshot], 200, ['Cache-Control' => 'no-store']);
    }

    private function review(Request $request): array
    {
        Gate::authorize('accounting.accounts.view');
        Gate::authorize('accounting.journals.review');
        $input = $request->validate([
            'lines' => ['required', 'array', 'list', 'min:2', 'max:500'],
            'lines.*' => ['required', 'array:account_id,side,amount'],
            'lines.*.account_id' => ['required', 'integer', 'min:1', 'regex:/\A[1-9][0-9]*\z/'],
            'lines.*.side' => ['required', 'string', 'in:debit,credit'],
            'lines.*.amount' => ['required', 'string', 'max:128'],
        ]);
        $lines = $input['lines'];
        try {
            $total = JournalBalance::balancedTotal($lines);
        } catch (DomainException $error) {
            throw ValidationException::withMessages(['lines' => $error->getMessage()]);
        }

        $ids = array_values(array_unique(array_column($lines, 'account_id')));
        try {
            $accounts = DB::table('ledger_accounts')->useWritePdo()->where('kind', 'ledger')
                ->whereIn('id', $ids)->get(['id', 'code', 'name', 'classification'])->keyBy('id');
        } catch (Throwable) {
            throw new HttpException(503, 'Journal accounts could not be checked.');
        }

        $review = [];
        foreach ($lines as $index => $line) {
            $account = $accounts->get($line['account_id']);
            if ($account === null) {
                throw ValidationException::withMessages(["lines.$index.account_id" => 'Choose an existing ledger account.']);
            }
            $review[] = [
                'account_id' => (string) $account->id, 'code' => $account->code, 'name' => $account->name,
                'classification' => $account->classification, 'side' => $line['side'], 'amount' => $line['amount'],
            ];
        }

        return ['currency' => 'BDT', 'balanced_total' => $total, 'lines' => $review];
    }
}
