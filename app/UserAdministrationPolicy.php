<?php

namespace App;

use App\Models\User;

/** Bridges the existing account/invitation workflows to the five approved abilities. */
final class UserAdministrationPolicy
{
    public function __construct(private AdministratorAccess $access) {}

    public function create(User $actor): bool
    {
        return $this->access->allows($actor, 'security.users.create');
    }

    public function issueUserInvitation(User $actor, User $recipient): bool
    {
        return (string) $actor->getKey() !== (string) $recipient->getKey()
            && $this->access->allows($actor, 'security.users.invite');
    }
}
