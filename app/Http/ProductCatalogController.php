<?php

namespace App\Http;

use App\Models\Product;
use App\Models\User;
use App\ProductAuditRecorder;
use App\ProductIdentityRules;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Unrouted catalog source. Requires separately granted catalog permissions. */
final class ProductCatalogController
{
    private const FIELDS = ['id', 'code', 'name', 'unit', 'version', 'is_active', 'category_id', 'brand_id'];

    private const SNAPSHOT = ['code', 'name', 'unit', 'version', 'is_active', 'category_id', 'brand_id'];

    public function workspace(): Response
    {
        Gate::authorize('catalog.products.view');

        return response()->view('preview.product-catalog', [], 200, ['Cache-Control' => 'no-store']);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('catalog.products.view');
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'in:active,inactive,all'],
        ]);

        try {
            $query = Product::query()->useWritePdo()->select(self::FIELDS);
            if (($input['state'] ?? 'active') !== 'all') {
                $query->where('is_active', ($input['state'] ?? 'active') === 'active');
            }
            if (is_string($input['search'] ?? null) && $input['search'] !== '') {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $input['search']).'%';
                $query->where(function (Builder $query) use ($pattern): void {
                    $query->whereRaw("code ILIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("name ILIKE ? ESCAPE '!'", [$pattern]);
                });
            }
            if (is_string($input['unit'] ?? null) && $input['unit'] !== '') {
                $query->where('unit', $input['unit']);
            }
            $products = $query->orderBy('id')->simplePaginate(25)
                ->appends(array_intersect_key($input, array_flip(['search', 'unit', 'state'])));

            return new JsonResponse($products->toArray(), 200, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            throw new HttpException(503, 'Product catalog is unavailable.');
        }
    }

    public function show(string $product): JsonResponse
    {
        Gate::authorize('catalog.products.view');

        try {
            $current = Product::query()->useWritePdo()->select(self::FIELDS)->whereKey($product)->first();
        } catch (Throwable) {
            throw new HttpException(503, 'Product catalog is unavailable.');
        }

        return $current === null
            ? new JsonResponse(['message' => 'Product not found.'], 404, ['Cache-Control' => 'no-store'])
            : new JsonResponse(['data' => $current->only(self::FIELDS)], 200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, ProductIdentityRules $rules): JsonResponse
    {
        Gate::authorize('catalog.products.create');
        $actorId = $this->actorId($request);
        $input = $request->validate($rules->rules());
        $this->authorizeClassifications($input);

        try {
            $product = new Product;
            $connection = $product->getConnection();
            $connection->transaction(function () use ($product, $input, $connection, $actorId): void {
                $this->lockClassifications($connection, $input);
                $product->code = $input['code'];
                $product->name = $input['name'];
                $product->unit = $input['unit'];
                $product->version = 1;
                $product->is_active = true;
                $product->category_id = $input['category_id'] ?? null;
                $product->brand_id = $input['brand_id'] ?? null;
                if (! $product->save() || ! $product->exists) {
                    throw new RuntimeException('Product was not persisted.');
                }
                (new ProductAuditRecorder($connection))->record(
                    (int) $product->getKey(), $actorId, 'created', null,
                    $product->only(self::SNAPSHOT),
                );
            }, 1);

            return new JsonResponse(['data' => $product->only(self::FIELDS)], 201, ['Cache-Control' => 'no-store']);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (UniqueConstraintViolationException) {
            return new JsonResponse(['message' => 'Product code is already reserved.', 'errors' => ['code' => ['Choose another product code.']]], 422, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            throw new HttpException(503, 'Product could not be created.');
        }
    }

    public function updateName(Request $request, string $product): JsonResponse
    {
        return $this->mutate($request, $product, false);
    }

    public function deactivate(Request $request, string $product): JsonResponse
    {
        return $this->mutate($request, $product, true);
    }

    private function mutate(Request $request, string $product, bool $deactivate): JsonResponse
    {
        Gate::authorize($deactivate ? 'catalog.products.deactivate' : 'catalog.products.edit');
        $actorId = $this->actorId($request);
        $input = $request->validate($deactivate
            ? ['expected_version' => ['required', 'integer', 'min:1', 'max:2147483647']]
            : (new ProductIdentityRules)->nameUpdateRules());
        $this->authorizeClassifications($input);

        try {
            $model = new Product;
            $connection = $model->getConnection();
            $updated = $connection->transaction(function () use ($model, $product, $input, $connection, $actorId, $deactivate): Product|false|null {
                $current = $model->newQuery()->whereKey($product)->lockForUpdate()->first();
                if ($current === null) {
                    return null;
                }
                $before = $current->only(self::SNAPSHOT);
                if ($current->version !== (int) $input['expected_version'] || (! $deactivate && $current->is_active !== true)) {
                    return false;
                }
                if (! $deactivate) {
                    $this->lockClassifications($connection, $input, $before);
                }
                $accepted = $deactivate
                    ? $current->deactivateForVersion((int) $input['expected_version'])
                    : $current->editDetailsForVersion($input['name'],
                        array_key_exists('category_id', $input) ? $input['category_id'] : $current->category_id,
                        array_key_exists('brand_id', $input) ? $input['brand_id'] : $current->brand_id,
                        (int) $input['expected_version']);
                if (! $accepted) {
                    return false;
                }
                if ($current->version === $before['version']) {
                    return $current;
                }
                if (! $current->save()) {
                    throw new RuntimeException('Product was not updated.');
                }
                $classificationChanged = $current->category_id !== $before['category_id'] || $current->brand_id !== $before['brand_id'];
                (new ProductAuditRecorder($connection))->record(
                    (int) $current->getKey(), $actorId, $deactivate ? 'deactivated' : ($classificationChanged ? 'details_updated' : 'name_updated'), $before,
                    $current->only(self::SNAPSHOT),
                );

                return $current;
            }, 1);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new HttpException(503, 'Product could not be updated.');
        }

        if ($updated === false) {
            return new JsonResponse(['message' => 'Product changed or cannot be edited. Reload its details before continuing.'], 409, ['Cache-Control' => 'no-store']);
        }

        return $updated === null
            ? new JsonResponse(['message' => 'Product not found.'], 404, ['Cache-Control' => 'no-store'])
            : new JsonResponse(['data' => $updated->only(self::FIELDS)], 200, ['Cache-Control' => 'no-store']);
    }

    /** @param array<string, mixed> $input */
    private function authorizeClassifications(array $input): void
    {
        foreach (['category_id' => 'categories', 'brand_id' => 'brands'] as $field => $table) {
            if (isset($input[$field])) {
                Gate::authorize('catalog.'.$table.'.view');
                if (strlen($input[$field]) === 19 && strcmp($input[$field], '9223372036854775807') > 0) {
                    throw ValidationException::withMessages([$field => 'Invalid classification identity.']);
                }
            }
        }
    }

    /** New selections must be active. Unchanged historical links survive inactivation.
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $before
     */
    private function lockClassifications(Connection $connection, array $input, array $before = []): void
    {
        foreach (['category_id' => 'categories', 'brand_id' => 'brands'] as $field => $table) {
            if (! isset($input[$field]) || $input[$field] === ($before[$field] ?? null)) {
                continue;
            }
            $target = $connection->table($table)->useWritePdo()->where('id', $input[$field])->lockForUpdate()->first(['id', 'is_active']);
            if ($target === null || $target->is_active !== true) {
                throw ValidationException::withMessages([$field => 'Choose an available active classification.']);
            }
        }
    }

    private function actorId(Request $request): int
    {
        $user = $request->user('web');
        $identity = $user instanceof User ? filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (! is_int($identity)) {
            throw new HttpException(403, 'Authenticated actor required.');
        }

        return $identity;
    }
}
