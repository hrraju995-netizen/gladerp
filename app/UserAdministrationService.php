<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/** Unrouted administration source. No default administrator or invitation transport is enabled. */
final class UserAdministrationService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private VerifiedMfaSession $mfa,
        private UserAccountWorkflow $accounts,
        private UserInvitationWorkflow $invitations,
    ) {}

    /** @return array{data: list<array<string, mixed>>, page: int, has_more: bool} */
    public function browse(Request $request, int $page = 1, string $search = '', string $state = 'all'): array
    {
        if ($page < 1 || $page > 10000 || preg_match('//u', $search) !== 1 || mb_strlen($search) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $search) === 1 || ! in_array($state, ['all', 'pending', 'active', 'disabled'], true)) {
            throw new RuntimeException('Invalid account search.');
        }

        try {
            $this->operator($request, 'view');
            $query = $this->connection->table('users')->useWritePdo();
            if ($state !== 'all') {
                $query->where('account_state', $state);
            }
            if ($search !== '') {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $query->where(function (Builder $query) use ($pattern): void {
                    $query->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email ILIKE ? ESCAPE '!'", [$pattern]);
                });
            }
            $rows = $query->orderBy('id')->offset(($page - 1) * 25)
                ->limit(26)->get(['id', 'name', 'email', 'account_state', 'account_access_version']);
            $data = [];
            foreach ($rows->take(25) as $row) {
                if (AccountState::tryFrom($row->account_state ?? '') === null || ! AccountAccessVersion::valid($row->account_access_version ?? null)) {
                    throw new RuntimeException('Invalid stored account state.');
                }
                $data[] = ['id' => (string) $row->id, 'name' => $row->name, 'email' => $row->email,
                    'account_state' => $row->account_state, 'access_version' => $row->account_access_version];
            }

            return ['data' => $data, 'page' => $page, 'has_more' => $rows->count() > 25];
        } catch (Throwable) {
            throw new RuntimeException('Account list is unavailable.');
        }
    }

    public function createPending(Request $request, string $name, string $email): int
    {
        $actor = $this->operator($request, 'create');

        return $this->accounts->createPending((int) $actor->getKey(), $name, $email, function (User $lockedActor) use ($request): void {
            $this->operator($request, 'create', $lockedActor);
        });
    }

    public function invite(Request $request, int $recipientId): void
    {
        $actor = $this->operator($request, 'invite');
        $this->invitations->issue((int) $actor->getKey(), $recipientId);
    }

    /** @return array{user_id: string, account_state: string, access_version: int} */
    public function changeState(Request $request, int $userId, string $action, int $expectedVersion): array
    {
        $requestActor = $request->user();
        if (! $requestActor instanceof User || $userId < 1 || ! in_array($action, ['disable', 'reactivate'], true)
            || (! is_int($requestActor->getKey()) && ! is_string($requestActor->getKey()))
            || filter_var($requestActor->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || ! AccountAccessVersion::valid($expectedVersion)
            || ($action === 'disable' && (string) $requestActor->getKey() === (string) $userId)) {
            throw new RuntimeException('Invalid account state change.');
        }

        try {
            if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
                throw new RuntimeException('Account administration requires its own PostgreSQL transaction.');
            }

            return $this->connection->transaction(function () use ($request, $requestActor, $userId, $action, $expectedVersion): array {
                $coordination = $this->connection->table('administrator_provisioning_state')->where('id', 1)->lockForUpdate()->first();
                if ($coordination === null || $coordination->bootstrapped_user_id === null) {
                    throw new RuntimeException('Administrator provisioning is incomplete.');
                }
                $ids = [(int) $requestActor->getKey(), $userId];
                sort($ids, SORT_NUMERIC);
                $rows = $this->connection->table('users')->whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $actorRow = $rows->get((int) $requestActor->getKey());
                $subject = $rows->get($userId);
                if ($actorRow === null || $subject === null) {
                    throw new RuntimeException('Account unavailable.');
                }
                $actor = new User;
                $actor->setConnection($this->connection->getName());
                $actor->setRawAttributes((array) $actorRow, true);
                $actor->exists = true;
                $this->operator($request, $action, $actor);

                $before = $action === 'disable' ? AccountState::Active->value : AccountState::Disabled->value;
                $after = $action === 'disable' ? AccountState::Disabled->value : AccountState::Active->value;
                if (($subject->account_state ?? null) !== $before || ($subject->account_access_version ?? null) !== $expectedVersion
                    || $expectedVersion === 2147483647) {
                    throw new RuntimeException('Stale or invalid account state.');
                }
                $subjectIsAdministrator = $this->connection->table('administrator_access')->useWritePdo()
                    ->where('user_id', $userId)->where('is_enabled', true)->exists();
                if ($action === 'disable' && $subjectIsAdministrator
                    && $this->connection->table('users')->useWritePdo()
                        ->join('administrator_access', 'administrator_access.user_id', '=', 'users.id')
                        ->where('users.account_state', AccountState::Active->value)->where('administrator_access.is_enabled', true)->count() <= 1) {
                    throw new RuntimeException('Last active administrator cannot be disabled.');
                }

                $version = $expectedVersion + 1;
                $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:sP');
                if ($this->connection->table('users')->where('id', $userId)->where('account_state', $before)
                    ->where('account_access_version', $expectedVersion)->update([
                        'account_state' => $after, 'account_access_version' => $version,
                        'remember_token' => null, 'updated_at' => $timestamp,
                    ]) !== 1) {
                    throw new RuntimeException('Account state update conflicted.');
                }
                $this->connection->table('sessions')->where('user_id', $userId)->delete();
                $this->connection->table('user_invitations')->where('user_id', $userId)
                    ->whereNull('consumed_at')->whereNull('revoked_at')->update(['revoked_at' => $timestamp]);
                (new AccountLifecycleAudit($this->connection))->record($userId, (int) $actor->getKey(),
                    $action === 'disable' ? 'disabled' : 'reactivated', $before, $after, $version);

                return ['user_id' => (string) $userId, 'account_state' => $after, 'access_version' => $version];
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Account state change was not confirmed.');
        }
    }

    private function operator(Request $request, string $action, ?User $lockedActor = null): User
    {
        $user = $request->user();
        $name = $this->connection->getName();
        if (! $user instanceof User || (! is_int($user->getKey()) && ! is_string($user->getKey()))
            || preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $user->getKey()) !== 1
            || filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || $this->connection->getDriverName() !== 'pgsql'
            || ! is_string($name) || $name === ''
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $name)
            || ($lockedActor !== null && (string) $lockedActor->getKey() !== (string) $user->getKey())
            || ! $this->mfa->allows($request)) {
            throw new RuntimeException('Administrator MFA is required.');
        }

        $actor = $lockedActor ?? $user;
        $this->gate->forUser($actor)->authorize('security.users.'.$action);

        return $actor;
    }
}
