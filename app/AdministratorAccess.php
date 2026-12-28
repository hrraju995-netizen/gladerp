<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Database\Connection;
use Throwable;

/** Fresh action eligibility; MFA middleware and warehouse scope remain independent requirements. */
final class AdministratorAccess
{
    public function __construct(private Connection $connection) {}

    public function allows(User $user, string $ability): bool
    {
        if (! AdministratorPermissions::contains($ability)) {
            return false;
        }
        try {
            $id = filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! is_int($id) || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())) {
                return false;
            }

            return $this->connection->table('users')->useWritePdo()
                ->join('administrator_access', 'administrator_access.user_id', '=', 'users.id')
                ->where('users.id', $id)
                ->where('users.account_state', AccountState::Active->value)
                ->where('administrator_access.is_enabled', true)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
