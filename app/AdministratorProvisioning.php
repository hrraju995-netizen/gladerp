<?php

namespace App;

use App\Models\AccountState;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * Unbound private provisioning core, not a runnable command or a web service.
 * A future approved operator-only entry point must supply independently verified references.
 * CLI detection and reference strings do not establish operator authorization.
 */
final class AdministratorProvisioning
{
    public function __construct(private Connection $connection) {}

    /** @return array{user_id: string, is_enabled: bool, version: int, changed: bool} */
    public function apply(mixed $userId, string $action, mixed $expectedVersion, string $operatorReference, string $approvalReference): array
    {
        if (PHP_SAPI !== 'cli' || ! is_int($userId) || ! is_int($expectedVersion)
            || $userId < 1 || $expectedVersion < 0 || $expectedVersion > 2147483647
            || ! in_array($action, ['bootstrap', 'grant', 'revoke'], true)
            || ! $this->validReference($operatorReference) || ! $this->validReference($approvalReference)) {
            throw new RuntimeException('Invalid private provisioning request.');
        }
        try {
            if ($this->connection->transactionLevel() !== 0) {
                throw new RuntimeException('Provisioning requires its own transaction.');
            }

            return $this->connection->transaction(function () use ($userId, $action, $expectedVersion, $operatorReference, $approvalReference): array {
                $state = $this->connection->table('administrator_provisioning_state')->where('id', 1)->lockForUpdate()->first();
                if ($state === null) {
                    throw new RuntimeException('Provisioning state missing.');
                }
                if ($action === 'bootstrap') {
                    if ($state->bootstrapped_user_id !== null
                        || $this->connection->table('administrator_access')->useWritePdo()->where('is_enabled', true)->exists()) {
                        throw new RuntimeException('Bootstrap already used or access already exists.');
                    }
                } elseif ($state->bootstrapped_user_id === null) {
                    throw new RuntimeException('Initial provisioning incomplete.');
                }
                $user = $this->connection->table('users')->where('id', $userId)->lockForUpdate()->first(['id', 'account_state']);
                if ($user === null) {
                    throw new RuntimeException('Provisioning subject missing.');
                }
                $requested = $action !== 'revoke';
                if ($requested && (! AccountState::permitsAuthenticationForStoredValue($user->account_state)
                    || ! $this->connection->table('users')->useWritePdo()->where('id', $userId)
                        ->whereNotNull('two_factor_confirmed_at')->whereNotNull('two_factor_secret')
                        ->where('two_factor_secret', '<>', '')->exists())) {
                    throw new RuntimeException('Active account and confirmed MFA enrollment required.');
                }
                $current = $this->connection->table('administrator_access')->where('user_id', $userId)->lockForUpdate()->first(['is_enabled', 'version']);
                if ($current !== null && (! is_bool($current->is_enabled) || ! is_int($current->version))) {
                    throw new RuntimeException('Invalid stored administrator state.');
                }
                $change = AdministratorAccessChange::plan($current?->is_enabled ?? false, $current?->version ?? 0, $requested, $expectedVersion);
                if (! $change->changed) {
                    return ['user_id' => (string) $userId, 'is_enabled' => $change->after, 'version' => $change->version, 'changed' => false];
                }
                $timestamp = now('UTC');
                if ($current === null) {
                    if (! $this->connection->table('administrator_access')->insert([
                        'user_id' => $userId, 'is_enabled' => $change->after, 'version' => $change->version,
                        'created_at' => $timestamp, 'updated_at' => $timestamp,
                    ])) {
                        throw new RuntimeException('Access insertion failed.');
                    }
                } elseif ($this->connection->table('administrator_access')->where('user_id', $userId)->where('version', $expectedVersion)
                    ->update(['is_enabled' => $change->after, 'version' => $change->version, 'updated_at' => $timestamp]) !== 1) {
                    throw new RuntimeException('Access update conflict.');
                }
                if (! $this->connection->table('administrator_access_audit_events')->insert([
                    'user_id' => $userId, 'action' => $action, 'before_enabled' => $change->before,
                    'after_enabled' => $change->after, 'after_version' => $change->version,
                    'operator_reference' => $operatorReference, 'approval_reference' => $approvalReference, 'occurred_at' => $timestamp,
                ])) {
                    throw new RuntimeException('Access audit failed.');
                }
                if ($action === 'bootstrap' && $this->connection->table('administrator_provisioning_state')->where('id', 1)
                    ->whereNull('bootstrapped_user_id')->update(['bootstrapped_user_id' => $userId]) !== 1) {
                    throw new RuntimeException('Bootstrap marker conflict.');
                }

                return ['user_id' => (string) $userId, 'is_enabled' => $change->after, 'version' => $change->version, 'changed' => true];
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Administrator access change was not confirmed.');
        }
    }

    private function validReference(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.\/-]{0,99}\z/', $value) === 1;
    }
}
