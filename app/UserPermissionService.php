<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Transactional service for browsing, inspecting, and updating role assignments
 * and per-user permission overrides under MFA and READ COMMITTED isolation.
 */
final class UserPermissionService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, page: int, has_more: bool}
     */
    public function browse(Request $request, int $page = 1): array
    {
        $this->authorizeGateOnly($request, 'security.permissions.view');
        if ($page < 1 || $page > 10000) {
            throw new DomainException('Invalid permission directory page.');
        }

        return $this->inTransaction(
            $request,
            'security.permissions.view',
            'User permission directory is unavailable.',
            true,
            function () use ($page): array {
                $rows = $this->connection->table('users')->useWritePdo()
                    ->orderBy('id')
                    ->offset(($page - 1) * 25)
                    ->limit(26)
                    ->get(['id', 'name', 'email', 'account_state', 'account_access_version']);

                $pageRows = $rows->take(25);
                $userIds = [];
                foreach ($pageRows as $row) {
                    $userIds[] = $this->identity($row->id);
                }

                $profilesByUser = [];
                $rolesByUser = [];
                $overrideCountsByUser = [];
                $admins = [];

                if ($userIds !== []) {
                    foreach ($this->connection->table('user_permission_profiles')->useWritePdo()
                        ->whereIn('user_id', $userIds)->get(['user_id', 'version']) as $profile) {
                        $profilesByUser[$this->identity($profile->user_id)] = $this->identity($profile->version);
                    }
                    foreach ($this->connection->table('user_role_assignments')->useWritePdo()
                        ->whereIn('user_id', $userIds)->orderBy('role')->get(['user_id', 'role']) as $assignment) {
                        if (is_string($assignment->role)) {
                            $rolesByUser[$this->identity($assignment->user_id)][] = $assignment->role;
                        }
                    }
                    foreach ($this->connection->table('user_permission_overrides')->useWritePdo()
                        ->whereIn('user_id', $userIds)->get(['user_id', 'effect']) as $override) {
                        $uid = $this->identity($override->user_id);
                        $overrideCountsByUser[$uid] = ($overrideCountsByUser[$uid] ?? 0) + 1;
                    }
                    foreach ($this->connection->table('administrator_access')->useWritePdo()
                        ->whereIn('user_id', $userIds)->where('is_enabled', true)->pluck('user_id') as $adminId) {
                        $admins[$this->identity($adminId)] = true;
                    }
                }

                $data = [];
                foreach ($pageRows as $row) {
                    $uid = $this->identity($row->id);
                    if (AccountState::tryFrom((string) ($row->account_state ?? '')) === null) {
                        throw new DomainException('Invalid stored account state.');
                    }
                    $data[] = [
                        'id' => (string) $uid,
                        'name' => $row->name,
                        'email' => $row->email,
                        'account_state' => $row->account_state,
                        'is_bootstrapped_admin' => isset($admins[$uid]),
                        'roles' => $rolesByUser[$uid] ?? [],
                        'override_count' => $overrideCountsByUser[$uid] ?? 0,
                        'permission_version' => $profilesByUser[$uid] ?? 0,
                    ];
                }

                return ['data' => $data, 'page' => $page, 'has_more' => $rows->count() > 25];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function inspect(Request $request, int $subjectUserId): array
    {
        $this->authorizeGateOnly($request, 'security.permissions.view');
        if ($subjectUserId < 1) {
            throw new DomainException('Invalid target user identity.');
        }

        return $this->inTransaction(
            $request,
            'security.permissions.view',
            'User permission profile could not be loaded.',
            true,
            function () use ($subjectUserId): array {
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $subjectUserId)
                    ->first(['id', 'name', 'email', 'account_state', 'account_access_version']);
                if ($user === null) {
                    throw new DomainException('Target user account was not found.');
                }

                $isAdmin = $this->connection->table('administrator_access')->useWritePdo()
                    ->where('user_id', $subjectUserId)
                    ->where('is_enabled', true)
                    ->exists();

                $profile = $this->loadProfileDocument($subjectUserId, false);
                $effective = ($isAdmin && $user->account_state === AccountState::Active->value)
                    ? ErpPermissionCatalog::all()
                    : $profile->effectiveAbilities();

                return [
                    'user' => [
                        'id' => (string) $this->identity($user->id),
                        'name' => $user->name,
                        'email' => $user->email,
                        'account_state' => $user->account_state,
                        'access_version' => $this->identity($user->account_access_version),
                    ],
                    'is_bootstrapped_admin' => $isAdmin,
                    'profile' => $profile->snapshot(),
                    'effective_abilities' => $effective,
                    'available_roles' => array_map(
                        static fn (ErpRole $role): array => ['value' => $role->value, 'label' => $role->label()],
                        ErpRole::cases(),
                    ),
                    'catalog_abilities' => ErpPermissionCatalog::all(),
                ];
            },
        );
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $grantedOverrides
     * @param  list<string>  $revokedOverrides
     * @return array<string, mixed>
     */
    public function updateProfile(
        Request $request,
        int $subjectUserId,
        int $expectedVersion,
        array $roles,
        array $grantedOverrides,
        array $revokedOverrides,
        string $reason,
    ): array {
        $actor = $this->authorizeGateOnly($request, 'security.permissions.manage');
        if ($subjectUserId < 1 || $expectedVersion < 0 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid permission update request.');
        }
        if ($actor === $subjectUserId) {
            throw new DomainException('Users cannot modify their own ERP permissions.');
        }

        return $this->inTransaction(
            $request,
            'security.permissions.manage',
            'User permission update was not confirmed.',
            true,
            function (int $confirmedActor) use (
                $subjectUserId,
                $expectedVersion,
                $roles,
                $grantedOverrides,
                $revokedOverrides,
                $reason,
            ): array {
                $subject = $this->connection->table('users')
                    ->where('id', $subjectUserId)
                    ->lockForUpdate()
                    ->first(['id', 'name', 'email', 'account_state', 'account_access_version']);
                if ($subject === null) {
                    throw new DomainException('Target user account was not found.');
                }

                $currentAccessVersion = $this->identity($subject->account_access_version);
                if (! AccountAccessVersion::valid($currentAccessVersion) || $currentAccessVersion >= 2147483647) {
                    throw new DomainException('Target account access version limit reached.');
                }

                $currentProfile = $this->loadProfileDocument($subjectUserId, true);
                $beforeSnapshot = $currentProfile->version === 0 ? null : $currentProfile->snapshot();
                $nextProfile = $currentProfile->assign(
                    $confirmedActor,
                    $expectedVersion,
                    $roles,
                    $grantedOverrides,
                    $revokedOverrides,
                    $reason,
                );

                $now = now('UTC');
                $nextHash = $nextProfile->fingerprint();
                $profilesTable = $this->connection->table('user_permission_profiles');

                if ($currentProfile->version === 0) {
                    if (! $profilesTable->insert([
                        'user_id' => $subjectUserId,
                        'version' => $nextProfile->version,
                        'updated_by' => $confirmedActor,
                        'reason' => $nextProfile->reason,
                        'content_hash' => $nextHash,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])) {
                        throw new RuntimeException('Permission profile insert failed.');
                    }
                } elseif ((clone $profilesTable)
                    ->where('user_id', $subjectUserId)
                    ->where('version', $currentProfile->version)
                    ->update([
                        'version' => $nextProfile->version,
                        'updated_by' => $confirmedActor,
                        'reason' => $nextProfile->reason,
                        'content_hash' => $nextHash,
                        'updated_at' => $now,
                    ]) !== 1) {
                    throw new RuntimeException('Permission profile update conflict.');
                }

                $this->connection->table('user_role_assignments')
                    ->where('user_id', $subjectUserId)
                    ->delete();

                $roleRows = [];
                foreach ($nextProfile->roles as $role) {
                    $roleRows[] = [
                        'user_id' => $subjectUserId,
                        'role' => $role->value,
                        'assigned_by' => $confirmedActor,
                        'assigned_at' => $now,
                    ];
                }
                if ($roleRows !== [] && ! $this->connection->table('user_role_assignments')->insert($roleRows)) {
                    throw new RuntimeException('Role assignment update failed.');
                }

                $this->connection->table('user_permission_overrides')
                    ->where('user_id', $subjectUserId)
                    ->delete();

                $overrideRows = [];
                foreach ($nextProfile->grantedOverrides as $ability) {
                    $overrideRows[] = [
                        'user_id' => $subjectUserId,
                        'ability' => $ability,
                        'effect' => 'grant',
                        'updated_by' => $confirmedActor,
                        'updated_at' => $now,
                    ];
                }
                foreach ($nextProfile->revokedOverrides as $ability) {
                    $overrideRows[] = [
                        'user_id' => $subjectUserId,
                        'ability' => $ability,
                        'effect' => 'revoke',
                        'updated_by' => $confirmedActor,
                        'updated_at' => $now,
                    ];
                }
                if ($overrideRows !== [] && ! $this->connection->table('user_permission_overrides')->insert($overrideRows)) {
                    throw new RuntimeException('Permission override update failed.');
                }

                if ($this->connection->table('users')
                    ->where('id', $subjectUserId)
                    ->where('account_access_version', $currentAccessVersion)
                    ->update([
                        'account_access_version' => $currentAccessVersion + 1,
                        'updated_at' => $now,
                    ]) !== 1) {
                    throw new RuntimeException('Account access version update conflict.');
                }

                if (! $this->connection->table('user_permission_audit_events')->insert([
                    'user_id' => $subjectUserId,
                    'actor_id' => $confirmedActor,
                    'after_version' => $nextProfile->version,
                    'reason' => $nextProfile->reason,
                    'before_snapshot' => $beforeSnapshot === null ? null : json_encode($beforeSnapshot, JSON_THROW_ON_ERROR),
                    'after_snapshot' => json_encode($nextProfile->snapshot(), JSON_THROW_ON_ERROR),
                    'occurred_at' => $now,
                ])) {
                    throw new RuntimeException('Permission audit log persistence failed.');
                }

                return [
                    'user_id' => (string) $subjectUserId,
                    'profile' => $nextProfile->snapshot(),
                    'effective_abilities' => $nextProfile->effectiveAbilities(),
                    'content_hash' => $nextHash,
                ];
            },
        );
    }

    private function loadProfileDocument(int $subjectUserId, bool $forUpdate): UserPermissionProfileDocument
    {
        $profileQuery = $this->connection->table('user_permission_profiles')->useWritePdo()
            ->where('user_id', $subjectUserId);
        if ($forUpdate) {
            $profileQuery->lockForUpdate();
        }
        $row = $profileQuery->first(['user_id', 'version', 'updated_by', 'reason']);

        $roleQuery = $this->connection->table('user_role_assignments')->useWritePdo()
            ->where('user_id', $subjectUserId)
            ->orderBy('role');
        if ($forUpdate) {
            $roleQuery->lockForUpdate();
        }
        $roles = [];
        foreach ($roleQuery->pluck('role') as $role) {
            if (! is_string($role)) {
                throw new DomainException('Invalid stored role assignment.');
            }
            $roles[] = $role;
        }

        $overrideQuery = $this->connection->table('user_permission_overrides')->useWritePdo()
            ->where('user_id', $subjectUserId)
            ->orderBy('ability');
        if ($forUpdate) {
            $overrideQuery->lockForUpdate();
        }
        $grants = [];
        $revokes = [];
        foreach ($overrideQuery->get(['ability', 'effect']) as $override) {
            if (! is_string($override->ability ?? null) || ! is_string($override->effect ?? null)) {
                throw new DomainException('Invalid stored permission override.');
            }
            if ($override->effect === 'grant') {
                $grants[] = $override->ability;
            } elseif ($override->effect === 'revoke') {
                $revokes[] = $override->ability;
            } else {
                throw new DomainException('Unknown stored permission override effect.');
            }
        }

        if ($row === null) {
            if ($roles !== [] || $grants !== [] || $revokes !== []) {
                throw new DomainException('Orphaned role or override records detected.');
            }

            return UserPermissionProfileDocument::empty($subjectUserId);
        }

        return UserPermissionProfileDocument::restore([
            'user_id' => $this->identity($row->user_id),
            'roles' => $roles,
            'granted_overrides' => $grants,
            'revoked_overrides' => $revokes,
            'version' => $this->identity($row->version),
            'updated_by' => $row->updated_by === null ? null : $this->identity($row->updated_by),
            'reason' => $row->reason,
        ]);
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(
        Request $request,
        string $ability,
        string $failureMessage,
        bool $preAuthorizedGate,
        Closure $operation,
    ): mixed {
        $actor = $preAuthorizedGate
            ? $this->authorizeMfaOnly($request)
            : $this->authorize($request, $ability);

        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('User permission service requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('User permission service requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)
                    ->where('account_state', AccountState::Active->value)
                    ->sharedLock()
                    ->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('User permission authorization changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (DomainException|AuthorizationException $error) {
            throw $error;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated permission administrator required.');
        }

        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated permission administrator required.');
        }

        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('User permission management requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);
        if (! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('User permission management requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid user permission identity.');
        }

        return $id;
    }
}
