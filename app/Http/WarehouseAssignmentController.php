<?php

namespace App\Http;

use App\Models\User;
use App\WarehouseAssignmentChange;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Administrator permission must be explicitly defined before these inactive routes are enabled. */
final class WarehouseAssignmentController
{
    public function workspace(Request $request): Response
    {
        $this->authorize($request, 'view');

        return response()->view('preview.warehouse-assignments', [], 200, ['Cache-Control' => 'no-store']);
    }

    public function users(Request $request): JsonResponse
    {
        $this->authorize($request, 'view');

        return $this->directory($request, false);
    }

    public function warehouses(Request $request): JsonResponse
    {
        $this->authorize($request, 'manage');

        return $this->directory($request, true);
    }

    private function directory(Request $request, bool $warehouses): JsonResponse
    {
        $input = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        try {
            $query = DB::connection()->table($warehouses ? 'warehouses' : 'users')->useWritePdo();
            $fields = $warehouses ? ['id', 'code', 'name'] : ['id', 'name'];
            if ($warehouses) {
                $query->where('is_active', true);
            }
            if (is_string($input['search'] ?? null) && $input['search'] !== '') {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $input['search']).'%';
                $query->where(function (Builder $query) use ($pattern, $warehouses): void {
                    $query->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern]);
                    if ($warehouses) {
                        $query->orWhereRaw("code ILIKE ? ESCAPE '!'", [$pattern]);
                    }
                });
            }
            $results = $query->orderBy('id')->simplePaginate(25, $fields)
                ->appends(array_intersect_key($input, ['search' => true]))
                ->through(static function (object $row) use ($warehouses): array {
                    $result = ['id' => (string) $row->id, 'name' => $row->name];
                    if ($warehouses) {
                        $result['code'] = $row->code;
                    }

                    return $result;
                });

            return new JsonResponse($results->toArray(), 200, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            throw new HttpException(503, 'Assignment directory is unavailable.');
        }
    }

    public function show(Request $request, string $user): JsonResponse
    {
        $this->authorize($request, 'view');
        try {
            $connection = DB::connection();
            $result = $connection->transaction(function () use ($connection, $user): array {
                $subject = $connection->table('users')->where('id', $user)->lockForUpdate()
                    ->first(['id', 'name', 'warehouse_assignment_version']);
                if ($subject === null) {
                    throw new HttpException(404, 'User not found.');
                }

                return [
                    'user_id' => $subject->id, 'name' => $subject->name,
                    'version' => (int) $subject->warehouse_assignment_version,
                    'warehouse_ids' => $this->current($connection, $subject->id),
                ];
            }, 1);

            return $this->response($result);
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new HttpException(503, 'Warehouse assignments are unavailable.');
        }
    }

    public function replace(Request $request, string $user): JsonResponse
    {
        $actor = $this->authorize($request, 'manage');
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'warehouse_ids' => ['present', 'array', 'max:1000'],
        ]);
        try {
            $requested = WarehouseAssignmentChange::identities($input['warehouse_ids']);
        } catch (DomainException) {
            throw new HttpException(422, 'Invalid warehouse selection.');
        }
        try {
            $connection = DB::connection();
            $result = $connection->transaction(function () use ($connection, $user, $actor, $input, $requested): array {
                $subject = $connection->table('users')->where('id', $user)->lockForUpdate()
                    ->first(['id', 'warehouse_assignment_version']);
                if ($subject === null) {
                    throw new HttpException(404, 'User not found.');
                }
                $version = (int) $subject->warehouse_assignment_version;
                if ($version < 1 || $version !== (int) $input['expected_version']) {
                    throw new HttpException(409, 'Assignments changed. Reload before saving.');
                }
                $change = WarehouseAssignmentChange::between($this->current($connection, $subject->id), $requested);
                if (! $change->changed()) {
                    return ['user_id' => $subject->id, 'version' => $version, 'warehouse_ids' => $change->after];
                }
                if ($version >= 2147483647) {
                    throw new HttpException(409, 'Assignment version limit reached.');
                }
                if ($change->added !== []) {
                    $warehouses = $connection->table('warehouses')->whereIn('id', $change->added)
                        ->orderBy('id')->lockForUpdate()->get(['id', 'is_active']);
                    if ($warehouses->count() !== count($change->added)
                        || $warehouses->contains(static fn (object $warehouse): bool => $warehouse->is_active !== true)) {
                        throw new HttpException(422, 'Only existing active warehouses can be newly assigned.');
                    }
                }
                if ($change->removed !== []) {
                    $deleted = $connection->table('warehouse_assignments')->where('user_id', $subject->id)
                        ->whereIn('warehouse_id', $change->removed)->delete();
                    if ($deleted !== count($change->removed)) {
                        throw new RuntimeException('Assignment removal conflict.');
                    }
                }
                if ($change->added !== [] && ! $connection->table('warehouse_assignments')->insert(
                    array_map(static fn (int $warehouse): array => ['user_id' => $subject->id, 'warehouse_id' => $warehouse], $change->added),
                )) {
                    throw new RuntimeException('Assignment insertion failed.');
                }
                $next = $version + 1;
                if ($connection->table('users')->where('id', $subject->id)->where('warehouse_assignment_version', $version)
                    ->update(['warehouse_assignment_version' => $next]) !== 1) {
                    throw new RuntimeException('Assignment version conflict.');
                }
                if (! $connection->table('warehouse_assignment_audit_events')->insert([
                    'user_id' => $subject->id, 'actor_id' => $actor, 'after_version' => $next,
                    'before_warehouse_ids' => json_encode($change->before, JSON_THROW_ON_ERROR),
                    'after_warehouse_ids' => json_encode($change->after, JSON_THROW_ON_ERROR), 'occurred_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Assignment audit failed.');
                }

                return ['user_id' => $subject->id, 'version' => $next, 'warehouse_ids' => $change->after];
            }, 1);

            return $this->response($result);
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new HttpException(503, 'Warehouse assignments could not be saved.');
        }
    }

    private function authorize(Request $request, string $action): int
    {
        Gate::authorize('security.warehouse-assignments.'.$action);
        $user = $request->user('web');
        $actor = $user instanceof User ? filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (! is_int($actor)) {
            throw new HttpException(403, 'Authenticated administrator required.');
        }

        return $actor;
    }

    /** @return list<int> */
    private function current(Connection $connection, int|string $user): array
    {
        return WarehouseAssignmentChange::identities($connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $user)->orderBy('warehouse_id')->limit(1001)->pluck('warehouse_id')->all());
    }

    /** @param array<string, mixed> $data */
    private function response(array $data): JsonResponse
    {
        $data['user_id'] = (string) $data['user_id'];
        $data['warehouse_ids'] = array_map(static fn (int $id): string => (string) $id, $data['warehouse_ids']);

        return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'no-store']);
    }
}
