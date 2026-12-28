<?php

namespace App\Http;

use App\InAppInvitationDelivery;
use App\InvitationDelivery;
use App\UserAdministrationService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Inactive administration boundary. No invitation transport or permission-administration action. */
final class UserAdministrationController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'];

    public function workspace(Request $request): Response
    {
        Gate::authorize('security.users.view');
        $permissions = [];
        foreach (['create', 'invite', 'disable', 'reactivate'] as $action) {
            $permissions[$action] = Gate::allows('security.users.'.$action);
        }

        $invitationAvailable = app()->bound(InvitationDelivery::class) && app(InvitationDelivery::class)->isAvailable();

        return response()->view('preview.user-administration', [
            'endpoint' => route('security.users.index', [], false),
            'actorId' => (string) $request->user()?->getAuthIdentifier(),
            'permissions' => $permissions,
            'invitationAvailable' => $invitationAvailable,
        ], 200, self::HEADERS);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('security.users.view');
        $data = Validator::make(['filters' => $request->query()], [
            'filters' => ['present', 'array:page'], 'filters.page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
        ])->validate()['filters'];

        return $this->respond(fn (UserAdministrationService $service): array => $service->browse($request, (int) ($data['page'] ?? 1)));
    }

    public function search(Request $request): JsonResponse
    {
        Gate::authorize('security.users.view');
        $data = Validator::make(['query' => $request->query(), 'payload' => $request->except('_token')], [
            'query' => ['present', 'array', 'max:0'],
            'payload' => ['required', 'array:page,search,state'],
            'payload.page' => ['required', 'integer', 'min:1', 'max:10000'],
            'payload.search' => ['present', 'nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1f\x7f]/'],
            'payload.state' => ['required', 'in:all,pending,active,disabled'],
        ])->validate()['payload'];

        return $this->respond(fn (UserAdministrationService $service): array => $service->browse(
            $request, (int) $data['page'], $data['search'] ?? '', $data['state'],
        ));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('security.users.create');
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:name,email'],
            'payload.name' => ['required', 'string', 'max:255'],
            'payload.email' => ['required', 'string', 'max:255', 'email:rfc'],
        ])->validate()['payload'];

        return $this->respond(fn (UserAdministrationService $service): array => [
            'data' => ['id' => (string) $service->createPending($request, $data['name'], $data['email'])],
        ], 201);
    }

    public function disable(Request $request, string $user): JsonResponse
    {
        return $this->change($request, $user, 'disable');
    }

    public function reactivate(Request $request, string $user): JsonResponse
    {
        return $this->change($request, $user, 'reactivate');
    }

    public function invite(Request $request, string $user): JsonResponse
    {
        Gate::authorize('security.users.invite');
        $id = $this->identity($user);
        Validator::make(['payload' => $request->except('_token')], ['payload' => ['present', 'array', 'max:0']])->validate();

        if (! app()->bound(InvitationDelivery::class) || ! app(InvitationDelivery::class)->isAvailable()) {
            return new JsonResponse(['message' => 'Invitation delivery is not enabled. No invitation was issued.'], 503, self::HEADERS);
        }

        return $this->respond(function (UserAdministrationService $service) use ($request, $id): array {
            $service->invite($request, $id);
            $issued = app()->bound(InAppInvitationDelivery::class)
                ? app(InAppInvitationDelivery::class)->consumeIssuedFor($id)
                : null;

            return [
                'data' => [
                    'user_id' => (string) $id,
                    'account_state' => 'pending',
                    'activation_path' => $issued['activation_path'] ?? null,
                    'expires_at' => $issued['expires_at'] ?? null,
                ],
            ];
        }, 201);
    }

    private function change(Request $request, string $user, string $action): JsonResponse
    {
        Gate::authorize('security.users.'.$action);
        $id = $this->identity($user);
        $data = Validator::make(['payload' => $request->except('_token')], [
            'payload' => ['required', 'array:expected_version'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ])->validate()['payload'];

        return $this->respond(fn (UserAdministrationService $service): array => [
            'data' => $service->changeState($request, $id, $action, (int) $data['expected_version']),
        ]);
    }

    private function identity(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1 || ! is_int($id)) {
            throw ValidationException::withMessages(['user' => 'Invalid account identity.']);
        }

        return $id;
    }

    private function respond(Closure $operation, int $status = 200): JsonResponse
    {
        try {
            return new JsonResponse($operation(app(UserAdministrationService::class)), $status, self::HEADERS);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Account operation was not confirmed. Reload current accounts before another action.'], 503, self::HEADERS);
        }
    }
}
