<?php

namespace App\Http;

use App\MasterDataKind;
use App\MasterDataRules;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Inactive route source. All queries follow action authorization. */
final class MasterDataController
{
    private const FIELDS = ['id', 'code', 'name', 'phone', 'address', 'is_active', 'version'];

    /** @var list<string> */
    private const CUSTOMER_EXTRA_FIELDS = [
        'company_name',
        'contact_person',
        'alt_phone',
        'email',
        'customer_group',
        'tax_id',
        'district',
        'area',
        'shipping_address',
        'credit_limit_bdt',
        'credit_days',
        'salesperson',
        'opening_advance_bdt',
        'notes',
    ];

    public function workspace(Request $request): Response
    {
        [$kind] = $this->authorize($request, 'view');

        return response()->view('preview.master-catalog', ['kind' => $kind], 200, ['Cache-Control' => 'no-store']);
    }

    public function index(Request $request): JsonResponse
    {
        [$kind, $actor] = $this->authorize($request, 'view');
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'state' => ['sometimes', 'in:active,inactive,all'],
        ]);
        try {
            $connection = DB::connection();
            $query = $this->scoped($connection, $kind, $actor);
            if (($input['state'] ?? 'active') !== 'all') {
                $query->where('is_active', ($input['state'] ?? 'active') === 'active');
            }
            if (is_string($input['search'] ?? null) && $input['search'] !== '') {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $input['search']).'%';
                $query->where(function (Builder $query) use ($pattern, $kind): void {
                    $query->whereRaw("code ILIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("name ILIKE ? ESCAPE '!'", [$pattern]);
                    if ($kind === MasterDataKind::Customers) {
                        foreach ([
                            'company_name', 'contact_person', 'phone', 'alt_phone', 'email',
                            'customer_group', 'tax_id', 'district', 'area', 'salesperson',
                        ] as $col) {
                            $query->orWhereRaw("{$col} ILIKE ? ESCAPE '!'", [$pattern]);
                        }
                    }
                });
            }
            $records = $query->orderBy('id')->simplePaginate(25, $this->fields($kind))->appends($input);

            $receivablesByCustomer = [];
            if ($kind === MasterDataKind::Customers) {
                $customerIds = [];
                foreach ($records->items() as $record) {
                    $customerIds[] = (int) $record->id;
                }
                if ($customerIds !== []) {
                    $rows = $connection->table('journal_entry_lines as jel')->useWritePdo()
                        ->join('ledger_accounts as la', 'la.id', '=', 'jel.account_id')
                        ->where('la.classification', 'assets')
                        ->whereIn('jel.customer_id', $customerIds)
                        ->groupBy('jel.customer_id')
                        ->selectRaw("jel.customer_id, SUM(CASE WHEN jel.side = 'debit' THEN jel.amount_bdt ELSE -jel.amount_bdt END)::numeric(18,2)::text AS balance_bdt")
                        ->get();
                    foreach ($rows as $row) {
                        $receivablesByCustomer[(int) $row->customer_id] = (string) BigDecimal::of((string) $row->balance_bdt)->toScale(2);
                    }
                }
            }

            $records->through(fn (object $record): array => $this->presentRecord($kind, (array) $record, $receivablesByCustomer));

            return $this->response($records->toArray());
        } catch (Throwable) {
            throw new HttpException(503, 'Master data is unavailable.');
        }
    }

    public function store(Request $request): JsonResponse
    {
        [$kind, $actor] = $this->authorize($request, 'create');
        $input = $request->validate((new MasterDataRules($kind))->create());
        try {
            $connection = DB::connection();
            $result = $connection->transaction(function () use ($connection, $kind, $actor, $input): array {
                $values = [
                    'code' => $input['code'],
                    'name' => $input['name'],
                    ...($kind->hasContacts() ? ['phone' => $input['phone'] ?? null, 'address' => $input['address'] ?? null] : []),
                    ...($kind === MasterDataKind::Customers ? $this->customerExtraValuesFromInput($input, true) : []),
                    'is_active' => true,
                    'version' => 1,
                ];
                $id = $connection->table($kind->value)->insertGetId([
                    ...$values, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                if (! is_int($id) || $id < 1) {
                    throw new RuntimeException('Invalid persisted identity.');
                }
                $after = ['id' => $id, ...$values];
                $this->audit($connection, $kind, $actor, 'created', null, $after);

                return $after;
            }, 1);

            return $this->response(['data' => $this->presentRecord($kind, $result, [])], 201);
        } catch (UniqueConstraintViolationException) {
            return $this->response(['message' => 'Code is already reserved.'], 422);
        } catch (Throwable) {
            throw new HttpException(503, 'Master record could not be created.');
        }
    }

    public function update(Request $request, string $record): JsonResponse
    {
        return $this->mutate($request, $record, false);
    }

    public function deactivate(Request $request, string $record): JsonResponse
    {
        return $this->mutate($request, $record, true);
    }

    private function mutate(Request $request, string $record, bool $deactivate): JsonResponse
    {
        [$kind, $actor] = $this->authorize($request, $deactivate ? 'deactivate' : 'edit');
        $rules = new MasterDataRules($kind);
        $input = $request->validate($deactivate ? $rules->version() : $rules->update());
        try {
            $connection = DB::connection();
            $result = $connection->transaction(function () use ($connection, $kind, $actor, $record, $deactivate, $input): array|false|null {
                $current = $this->scoped($connection, $kind, $actor)->where('id', $record)->lockForUpdate()->first($this->fields($kind));
                if ($current === null) {
                    return null;
                }
                $before = (array) $current;
                if (! is_bool($before['is_active'])) {
                    throw new RuntimeException('Unexpected stored master state.');
                }
                $before['version'] = (int) $before['version'];
                if ($kind === MasterDataKind::Customers) {
                    $before = $this->normalizeCustomerFields($before);
                }
                if ((int) $before['version'] !== (int) $input['expected_version']) {
                    return false;
                }
                $after = $before;
                if ($deactivate) {
                    $after['is_active'] = false;
                } else {
                    if (! $before['is_active']) {
                        return false;
                    }
                    $editable = $kind === MasterDataKind::Customers
                        ? ['name', 'phone', 'address', ...self::CUSTOMER_EXTRA_FIELDS]
                        : ($kind->hasContacts() ? ['name', 'phone', 'address'] : ['name']);
                    foreach ($editable as $field) {
                        if (array_key_exists($field, $input)) {
                            $after[$field] = $this->normalizeFieldValue($field, $input[$field]);
                        }
                    }
                }
                if ($after === $before) {
                    return $after;
                }
                if ((int) $before['version'] >= 2147483647) {
                    return false;
                }
                $after['version'] = (int) $before['version'] + 1;
                $updatableKeys = $kind === MasterDataKind::Customers
                    ? ['name', 'phone', 'address', ...self::CUSTOMER_EXTRA_FIELDS, 'is_active', 'version']
                    : ['name', 'phone', 'address', 'is_active', 'version'];
                $values = array_intersect_key($after, array_flip($updatableKeys));
                if ($connection->table($kind->value)->where('id', $record)->where('version', $before['version'])
                    ->update([...$values, 'updated_at' => now('UTC')]) !== 1) {
                    throw new RuntimeException('Master update conflict.');
                }
                $this->audit($connection, $kind, $actor, $deactivate ? 'deactivated' : 'updated', $before, $after);

                return $after;
            }, 1);
        } catch (Throwable) {
            throw new HttpException(503, 'Master record could not be updated.');
        }
        if ($result === null) {
            return $this->response(['message' => 'Record not found.'], 404);
        }
        if ($result === false) {
            return $this->response(['message' => 'Record changed or cannot be edited. Reload before continuing.'], 409);
        }

        $receivables = [];
        if ($kind === MasterDataKind::Customers) {
            $row = $connection->table('journal_entry_lines as jel')->useWritePdo()
                ->join('ledger_accounts as la', 'la.id', '=', 'jel.account_id')
                ->where('la.classification', 'assets')
                ->where('jel.customer_id', (int) $result['id'])
                ->selectRaw("COALESCE(SUM(CASE WHEN jel.side = 'debit' THEN jel.amount_bdt ELSE -jel.amount_bdt END), 0)::numeric(18,2)::text AS balance_bdt")
                ->first();
            $receivables[(int) $result['id']] = $row !== null
                ? (string) BigDecimal::of((string) $row->balance_bdt)->toScale(2)
                : '0.00';
        }

        return $this->response(['data' => $this->presentRecord($kind, $result, $receivables)]);
    }

    /** @return array{MasterDataKind, int} */
    private function authorize(Request $request, string $action): array
    {
        $value = $request->route('masterKind');
        $kind = is_string($value) ? MasterDataKind::tryFrom($value) : null;
        if ($kind === null) {
            throw new HttpException(404, 'Unknown master type.');
        }
        Gate::authorize($kind->permission($action));
        $user = $request->user('web');
        $actor = $user instanceof User ? filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (! is_int($actor)) {
            throw new HttpException(403, 'Authenticated actor required.');
        }

        return [$kind, $actor];
    }

    private function scoped(Connection $connection, MasterDataKind $kind, int $actor): Builder
    {
        $query = $connection->table($kind->value)->useWritePdo();
        if ($kind === MasterDataKind::Warehouses) {
            $query->whereExists(function (Builder $assignments) use ($actor): void {
                $assignments->selectRaw('1')->from('warehouse_assignments')
                    ->whereColumn('warehouse_assignments.warehouse_id', 'warehouses.id')->where('user_id', $actor);
            });
        }

        return $query;
    }

    /** @return list<string> */
    private function fields(MasterDataKind $kind): array
    {
        if ($kind === MasterDataKind::Customers) {
            return [...self::FIELDS, ...self::CUSTOMER_EXTRA_FIELDS];
        }

        return $kind->hasContacts() ? self::FIELDS : ['id', 'code', 'name', 'is_active', 'version'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function customerExtraValuesFromInput(array $input, bool $isCreate): array
    {
        $values = [];
        foreach (self::CUSTOMER_EXTRA_FIELDS as $field) {
            if ($isCreate && ! array_key_exists($field, $input)) {
                $values[$field] = $field === 'opening_advance_bdt' ? '0.00' : null;

                continue;
            }
            $values[$field] = $this->normalizeFieldValue($field, $input[$field] ?? null);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function normalizeCustomerFields(array $record): array
    {
        foreach (self::CUSTOMER_EXTRA_FIELDS as $field) {
            $record[$field] = $this->normalizeFieldValue($field, $record[$field] ?? null);
        }

        return $record;
    }

    private function normalizeFieldValue(string $field, mixed $value): mixed
    {
        if ($field === 'opening_advance_bdt') {
            if ($value === null || $value === '') {
                return '0.00';
            }

            return (string) BigDecimal::of((string) $value)->toScale(2);
        }
        if ($field === 'credit_limit_bdt') {
            if ($value === null || $value === '') {
                return null;
            }

            return (string) BigDecimal::of((string) $value)->toScale(2);
        }
        if ($field === 'credit_days') {
            if ($value === null || $value === '') {
                return null;
            }

            return (int) $value;
        }
        if ($value === '') {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<int, string>  $receivablesByCustomer
     * @return array<string, mixed>
     */
    private function presentRecord(MasterDataKind $kind, array $record, array $receivablesByCustomer): array
    {
        $idInt = (int) $record['id'];
        $presented = [...$record, 'id' => (string) $record['id']];
        if ($kind === MasterDataKind::Customers) {
            $presented = $this->normalizeCustomerFields($presented);
            $presented['closing_receivable_bdt'] = $receivablesByCustomer[$idInt] ?? '0.00';
        }

        return $presented;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(Connection $connection, MasterDataKind $kind, int $actor, string $action, ?array $before, array $after): void
    {
        try {
            if ($connection->transactionLevel() < 1 || ! $connection->table($kind->value.'_audit_events')->insert([
                'record_id' => $after['id'], 'actor_id' => $actor, 'action' => $action, 'after_version' => $after['version'],
                'before_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                'after_values' => json_encode($after, JSON_THROW_ON_ERROR), 'occurred_at' => now('UTC'),
            ])) {
                throw new RuntimeException('Audit insertion failed.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Master audit could not be recorded.');
        }
    }

    /** @param array<string, mixed> $data */
    private function response(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
