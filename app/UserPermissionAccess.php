<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Resolves effective runtime permissions from active account status, bootstrapped
 * administrator eligibility, built-in ERP roles, and explicit per-user overrides.
 */
final class UserPermissionAccess
{
    public function __construct(
        private Connection $connection,
        private ?AdministratorAccess $administratorAccess = null,
    ) {}

    public function allows(User $user, string $ability): bool
    {
        if (! ErpPermissionCatalog::isKnown($ability)) {
            return false;
        }

        try {
            $id = filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! is_int($id) || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())) {
                return false;
            }

            $activeUser = $this->connection->table('users')->useWritePdo()
                ->where('id', $id)
                ->where('account_state', AccountState::Active->value)
                ->exists();
            if (! $activeUser) {
                return false;
            }

            if ($this->administratorAccess !== null && $this->administratorAccess->allows($user, $ability)) {
                return true;
            }

            $isAdmin = $this->connection->table('administrator_access')->useWritePdo()
                ->where('user_id', $id)
                ->where('is_enabled', true)
                ->exists();
            if ($isAdmin) {
                return true;
            }

            /** @var list<string> $roles */
            $roles = [];
            foreach ($this->connection->table('user_role_assignments')->useWritePdo()
                ->where('user_id', $id)
                ->pluck('role') as $role) {
                if (! is_string($role)) {
                    return false;
                }
                $roles[] = $role;
            }

            $grants = [];
            $revokes = [];
            foreach ($this->connection->table('user_permission_overrides')->useWritePdo()
                ->where('user_id', $id)
                ->get(['ability', 'effect']) as $row) {
                if (! is_string($row->ability ?? null) || ! is_string($row->effect ?? null)) {
                    return false;
                }
                if ($row->effect === 'grant') {
                    $grants[] = $row->ability;
                } elseif ($row->effect === 'revoke') {
                    $revokes[] = $row->ability;
                } else {
                    return false;
                }
            }

            $effective = ErpPermissionCatalog::resolveEffective($roles, $grants, $revokes);

            return in_array($ability, $effective, true);
        } catch (Throwable) {
            return false;
        }
    }

    public function defineAbilities(Gate $gate): void
    {
        foreach (ErpPermissionCatalog::all() as $ability) {
            $gate->define($ability, fn (User $user): bool => $this->allows($user, $ability));
        }
    }
}
