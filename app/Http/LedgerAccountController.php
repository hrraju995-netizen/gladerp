<?php

declare(strict_types=1);

namespace App\Http;

use App\LedgerAccountClass;
use App\Models\User;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class LedgerAccountController
{
    private function branchFilters(Request $request): array
    {
        return $request->validate([
            'classification' => ['required_with:parent_id', Rule::enum(LedgerAccountClass::class)],
            'parent_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ]);
    }

    private function branchRows(array $filters): Paginator
    {
        try {
            return DB::table('ledger_accounts')->useWritePdo()
                ->where('classification', $filters['classification'])->where('parent_id', $filters['parent_id'] ?? null)
                ->orderBy('code')->orderBy('id')->simplePaginate(50, ['id', 'parent_id', 'classification', 'code', 'name', 'kind'])
                ->appends($filters);
        } catch (Throwable) {
            throw new HttpException(503, 'Chart of accounts is unavailable.');
        }
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('accounting.accounts.view');
        $filters = $this->branchFilters($request);
        if (! isset($filters['classification'])) {
            return $this->response(['classifications' => array_column(LedgerAccountClass::cases(), 'value')]);
        }

        return $this->response($this->branchRows($filters)->toArray());
    }

    public function workspace(Request $request): Response
    {
        Gate::authorize('accounting.accounts.view');
        $filters = $this->branchFilters($request);
        $parent = null;
        if (isset($filters['parent_id'])) {
            $parent = DB::table('ledger_accounts')->useWritePdo()->where('classification', $filters['classification'])
                ->where('id', $filters['parent_id'])->where('kind', 'group')->first(['code', 'name', 'parent_id']);
            abort_if($parent === null, 404);
        }

        return response()->view('preview.ledger-accounts', [
            'classes' => LedgerAccountClass::cases(), 'classification' => $filters['classification'] ?? null,
            'parent' => $parent, 'parentId' => $filters['parent_id'] ?? null,
            'rows' => isset($filters['classification']) ? $this->branchRows($filters) : null,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function createFromWorkspace(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.accounts.view');
        $result = $this->store($request);
        $redirect = redirect()->route('accounting.accounts.workspace', $request->only('classification', 'parent_id'), 303);
        if ($result->getStatusCode() === 409) {
            return $redirect->withErrors(['code' => $result->getData(true)['message']])->withInput($request->only('code', 'name', 'kind'));
        }
        if ($result->getStatusCode() !== 201) {
            return redirect()->route('accounting.accounts.workspace', [], 303)->withErrors(['parent_id' => $result->getData(true)['message']]);
        }

        return $redirect->with('ledger_account_created', $result->getData(true)['data']['code']);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('accounting.accounts.create');
        $user = $request->user('web');
        if (! $user instanceof User || ! ctype_digit((string) $user->getKey()) || (int) $user->getKey() < 1) {
            throw new HttpException(403, 'Authenticated actor required.');
        }
        $input = $request->validate([
            'classification' => ['required', Rule::enum(LedgerAccountClass::class)],
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['group', 'ledger'])],
        ]);
        try {
            $connection = DB::connection();
            $result = $connection->transaction(function () use ($connection, $input, $user): ?array {
                $parent = $input['parent_id'] ?? null;
                if ($parent !== null && $connection->table('ledger_accounts')->where('id', $parent)
                    ->where('classification', $input['classification'])->where('kind', 'group')->sharedLock()->first(['id']) === null) {
                    return null;
                }
                $values = [...$input, 'parent_id' => $parent, 'created_by' => $user->getKey(), 'created_at' => now('UTC')];
                $id = $connection->table('ledger_accounts')->insertGetId($values);

                return ['id' => (string) $id, ...$values];
            });
        } catch (UniqueConstraintViolationException) {
            return $this->response(['message' => 'Account code is already reserved.'], 409);
        } catch (Throwable) {
            throw new HttpException(503, 'Account creation could not be confirmed.');
        }

        return $result === null
            ? $this->response(['message' => 'Choose a parent group in the same classification.'], 422)
            : $this->response(['data' => $result], 201);
    }

    private function response(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
