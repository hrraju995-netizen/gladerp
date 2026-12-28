<?php

declare(strict_types=1);

namespace App\Http;

use App\ErpPermissionCatalog;
use App\ErpRole;
use App\UserPermissionService;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Unrouted ERP Role & User-Wise Permission Matrix controller (Q03).
 */
final class UserPermissionController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function workspace(Request $request): Response
    {
        Gate::authorize('security.permissions.view');

        return response()->view('preview.user-permissions', [
            'endpoint' => route('security.permissions.index', [], false),
            'actorId' => (string) $request->user()?->getAuthIdentifier(),
            'permissions' => [
                'manage' => Gate::allows('security.permissions.manage'),
            ],
            'roles' => array_map(
                static fn (ErpRole $role): array => ['value' => $role->value, 'label' => $role->label()],
                ErpRole::cases(),
            ),
        ], 200, self::HEADERS);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('security.permissions.view');
        $data = Validator::make(['filters' => $request->query()], [
            'filters' => ['present', 'array:page'],
            'filters.page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
        ])->validate()['filters'];

        return $this->respond(
            fn (UserPermissionService $service): array => $service->browse($request, (int) ($data['page'] ?? 1)),
        );
    }

    public function show(Request $request, string $user): JsonResponse
    {
        Gate::authorize('security.permissions.view');
        $id = $this->identity($user);

        return $this->respond(
            fn (UserPermissionService $service): array => ['data' => $service->inspect($request, $id)],
        );
    }

    public function update(Request $request, string $user): JsonResponse
    {
        Gate::authorize('security.permissions.manage');
        $id = $this->identity($user);
        $knownAbilities = ErpPermissionCatalog::all();
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:expected_version,roles,granted_overrides,revoked_overrides,reason'],
            'payload.expected_version' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'payload.roles' => ['present', 'array', 'max:'.count(ErpRole::cases())],
            'payload.roles.*' => ['required', 'string', 'distinct:strict', Rule::in(ErpRole::values())],
            'payload.granted_overrides' => ['present', 'array', 'max:'.count($knownAbilities)],
            'payload.granted_overrides.*' => ['required', 'string', 'distinct:strict', Rule::in($knownAbilities)],
            'payload.revoked_overrides' => ['present', 'array', 'max:'.count($knownAbilities)],
            'payload.revoked_overrides.*' => ['required', 'string', 'distinct:strict', Rule::in($knownAbilities)],
            'payload.reason' => ['required', 'string', 'min:1', 'max:255', 'not_regex:/[\x00-\x1f\x7f]/'],
        ])->validate()['payload'];

        return $this->respond(
            fn (UserPermissionService $service): array => [
                'data' => $service->updateProfile(
                    $request,
                    $id,
                    (int) $data['expected_version'],
                    array_values($data['roles']),
                    array_values($data['granted_overrides']),
                    array_values($data['revoked_overrides']),
                    $data['reason'],
                ),
            ],
        );
    }

    private function identity(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1 || ! is_int($id)) {
            throw ValidationException::withMessages(['user' => 'Invalid user identity.']);
        }

        return $id;
    }

    /**
     * @param  Closure(UserPermissionService): array<string, mixed>  $operation
     */
    private function respond(Closure $operation, int $status = 200): JsonResponse
    {
        try {
            return new JsonResponse($operation(app(UserPermissionService::class)), $status, self::HEADERS);
        } catch (DomainException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 422, self::HEADERS);
        } catch (RuntimeException $error) {
            return new JsonResponse(['message' => $error->getMessage()], 503, self::HEADERS);
        }
    }
}
