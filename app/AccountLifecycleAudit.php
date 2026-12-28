<?php

namespace App;

use App\Models\AccountState;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use RuntimeException;

/** Atomic lifecycle metadata only. Never records credentials, tokens or contact details. */
final class AccountLifecycleAudit
{
    public function __construct(private Connection $connection) {}

    public function record(int $userId, int $actorId, string $action, ?string $before, string $after, int $version): void
    {
        $transition = match ($action) {
            'created_pending' => $before === null && $after === AccountState::Pending->value,
            'invitation_prepared' => $before === AccountState::Pending->value && $after === AccountState::Pending->value,
            'invitation_activated' => $before === AccountState::Pending->value && $after === AccountState::Active->value,
            'disabled' => $before === AccountState::Active->value && $after === AccountState::Disabled->value,
            'reactivated' => $before === AccountState::Disabled->value && $after === AccountState::Active->value,
            default => false,
        };
        if ($this->connection->transactionLevel() < 1 || $userId < 1 || $actorId < 1
            || ! $transition
            || ! AccountAccessVersion::valid($version)
            || ! in_array($action, ['created_pending', 'invitation_prepared', 'invitation_activated', 'disabled', 'reactivated'], true)
            || ($before !== null && AccountState::tryFrom($before) === null) || AccountState::tryFrom($after) === null) {
            throw new RuntimeException('Account audit could not be recorded.');
        }

        if (! $this->connection->table('account_lifecycle_audit_events')->insert([
            'user_id' => $userId, 'actor_id' => $actorId, 'action' => $action,
            'before_state' => $before, 'after_state' => $after, 'after_access_version' => $version,
            'occurred_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:sP'),
        ])) {
            throw new RuntimeException('Account audit could not be recorded.');
        }
    }
}
