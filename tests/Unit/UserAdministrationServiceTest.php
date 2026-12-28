<?php

namespace Tests\Unit;

use App\Models\User;
use App\UserAccountWorkflow;
use App\UserAdministrationService;
use App\UserInvitationWorkflow;
use App\VerifiedMfaSession;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Memory-only query/transaction fixtures; no PostgreSQL locking or rollback is proven. */
class UserAdministrationServiceTest extends TestCase
{
    public function test_missing_mfa_stops_browsing_creation_and_invitations_before_database_work(): void
    {
        foreach (['browse', 'create', 'invite'] as $operation) {
            $connection = $this->createMock(Connection::class);
            $connection->method('getName')->willReturn('synthetic');
            $connection->method('getDriverName')->willReturn('pgsql');
            $connection->expects($this->never())->method('table');
            $connection->expects($this->never())->method('transaction');
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->never())->method('forUser');
            $request = $this->request();
            $request->session()->forget(VerifiedMfaSession::KEY);
            $service = $this->service($connection, $gate);
            try {
                if ($operation === 'browse') {
                    $service->browse($request);
                } elseif ($operation === 'create') {
                    $service->createPending($request, 'Synthetic Person', 'person@example.invalid');
                } else {
                    $service->invite($request, 2);
                }
                $this->fail('Missing MFA was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame($operation === 'browse' ? 'Account list is unavailable.' : 'Administrator MFA is required.', $exception->getMessage());
            }
        }
    }

    public function test_self_disable_and_invalid_state_actions_never_reach_a_transaction(): void
    {
        foreach ([[1, 'disable', 1], [2, 'activate', 1], [2, 'reactivate', 0]] as [$subject, $action, $version]) {
            $connection = $this->createMock(Connection::class);
            $connection->expects($this->never())->method('transaction');
            $connection->expects($this->never())->method('table');
            $request = $this->request();
            try {
                $this->service($connection, $this->createMock(Gate::class))->changeState($request, $subject, $action, $version);
                $this->fail('Invalid state action was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid account state change.', $exception->getMessage());
            }
        }
    }

    public function test_account_creation_rechecks_mfa_after_locking_a_changed_actor(): void
    {
        $request = $this->request();
        $original = $request->user()->getAttributes();
        $changed = array_replace($original, ['account_access_version' => 2]);
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->once())->method('transaction')->willReturnCallback(function (Closure $callback, int $attempts): mixed {
            $this->assertSame(1, $attempts);

            return $callback();
        });
        $initialMfa = $this->query();
        $initialMfa->expects($this->once())->method('first')->willReturn((object) $original);
        $lockedActor = $this->query();
        $lockedActor->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $lockedActor->expects($this->once())->method('first')->willReturn((object) $changed);
        $currentMfa = $this->query();
        $currentMfa->expects($this->once())->method('first')->willReturn((object) $changed);
        $connection->expects($this->exactly(3))->method('table')->with('users')->willReturnOnConsecutiveCalls($initialMfa, $lockedActor, $currentMfa);
        foreach ([$initialMfa, $lockedActor, $currentMfa] as $query) {
            $query->expects($this->never())->method('insertGetId');
            $query->expects($this->never())->method('insert');
        }
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $abilities = [];
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(function (string $ability, mixed $arguments = []) use (&$abilities): Response {
            $abilities[] = $ability;

            return Response::allow();
        });
        $hashing = $this->createMock(HashManager::class);
        $hashing->method('getDefaultDriver')->willReturn('argon2id');
        $hashing->expects($this->never())->method('driver');
        $service = new UserAdministrationService($connection, $gate, new VerifiedMfaSession($connection),
            new UserAccountWorkflow($connection, $gate, $hashing), new UserInvitationWorkflow($connection, $gate, $hashing));
        try {
            $service->createPending($request, 'Synthetic Person', 'person@example.invalid');
            $this->fail('A changed actor access version was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Account could not be created.', $exception->getMessage());
        }
        $this->assertSame(['security.users.create', 'create'], $abilities);
        $this->assertFalse($request->session()->has(VerifiedMfaSession::KEY));
    }

    public function test_authorized_directory_projects_only_account_management_fields(): void
    {
        $request = $this->request();
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->expects($this->never())->method('transaction');
        $fresh = $this->query();
        $fresh->method('first')->willReturn((object) $request->user()->getAttributes());
        $listing = $this->query();
        $listing->expects($this->once())->method('orderBy')->with('id')->willReturnSelf();
        $listing->expects($this->once())->method('offset')->with(0)->willReturnSelf();
        $listing->expects($this->once())->method('limit')->with(26)->willReturnSelf();
        $listing->expects($this->once())->method('get')->with(['id', 'name', 'email', 'account_state', 'account_access_version'])
            ->willReturn(new Collection([(object) ['id' => 2, 'name' => 'Synthetic Person', 'email' => 'person@example.invalid',
                'account_state' => 'pending', 'account_access_version' => 1, 'password' => 'synthetic-private-hash',
                'two_factor_secret' => 'synthetic-private-secret']]));
        $connection->expects($this->exactly(2))->method('table')->with('users')->willReturnOnConsecutiveCalls($fresh, $listing);
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('security.users.view')->willReturn(Response::allow());

        $result = $this->service($connection, $gate)->browse($request);

        $this->assertSame(['data' => [['id' => '2', 'name' => 'Synthetic Person', 'email' => 'person@example.invalid',
            'account_state' => 'pending', 'access_version' => 1]], 'page' => 1, 'has_more' => false], $result);
    }

    public function test_invalid_search_filters_fail_before_any_database_or_permission_resolution(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $connection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->never())->method('forUser');
        $service = $this->service($connection, $gate);
        foreach ([[0, '', 'all'], [10001, '', 'all'], [1, '', 'unknown'], [1, str_repeat('a', 256), 'all'],
            [1, "synthetic\nname", 'all'], [1, "\xff", 'all']] as [$page, $search, $state]) {
            try {
                $service->browse($this->request(), $page, $search, $state);
                $this->fail('Invalid directory filter was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid account search.', $exception->getMessage());
            }
        }
    }

    public function test_search_groups_name_and_email_with_bound_literal_wildcards_and_state_filter(): void
    {
        $request = $this->request();
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->expects($this->never())->method('transaction');
        $fresh = $this->query();
        $fresh->method('first')->willReturn((object) $request->user()->getAttributes());
        $listing = $this->createMock(Builder::class);
        $listing->expects($this->once())->method('useWritePdo')->willReturnSelf();
        $group = $this->createMock(Builder::class);
        $group->expects($this->once())->method('whereRaw')->with("name ILIKE ? ESCAPE '!'", ['%50!%!_!!%'])->willReturnSelf();
        $group->expects($this->once())->method('orWhereRaw')->with("email ILIKE ? ESCAPE '!'", ['%50!%!_!!%'])->willReturnSelf();
        $calls = [];
        $listing->expects($this->exactly(2))->method('where')->willReturnCallback(function (mixed $column, mixed $value = null) use ($listing, $group, &$calls): Builder {
            if ($column instanceof Closure) {
                $calls[] = 'group';
                $column($group);
            } else {
                $calls[] = [$column, $value];
            }

            return $listing;
        });
        $listing->expects($this->once())->method('orderBy')->with('id')->willReturnSelf();
        $listing->expects($this->once())->method('offset')->with(25)->willReturnSelf();
        $listing->expects($this->once())->method('limit')->with(26)->willReturnSelf();
        $listing->expects($this->once())->method('get')->with(['id', 'name', 'email', 'account_state', 'account_access_version'])->willReturn(new Collection);
        $connection->expects($this->exactly(2))->method('table')->with('users')->willReturnOnConsecutiveCalls($fresh, $listing);
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('security.users.view')->willReturn(Response::allow());

        $this->assertSame(['data' => [], 'page' => 2, 'has_more' => false], $this->service($connection, $gate)->browse($request, 2, '50%_!', 'pending'));
        $this->assertSame([['account_state', 'pending'], 'group'], $calls);
    }

    public function test_disable_updates_the_version_clears_sessions_and_audits_before_commit(): void
    {
        $this->exercise('disable', 'success');
    }

    public function test_reactivation_preserves_credentials_and_grants_no_permissions(): void
    {
        $this->exercise('reactivate', 'success');
    }

    public function test_last_active_administrator_is_rejected_without_writes(): void
    {
        $this->exercise('disable', 'last-administrator');
    }

    public function test_stale_versions_and_pending_reactivation_are_rejected_without_writes(): void
    {
        $this->exercise('disable', 'stale');
        $this->exercise('reactivate', 'pending');
    }

    public function test_missing_permission_and_revoked_mfa_never_reach_writes(): void
    {
        $this->exercise('disable', 'denied');
        $this->exercise('disable', 'revoked-mfa');
    }

    public function test_audit_failure_escapes_the_transaction_and_is_sanitized(): void
    {
        $this->exercise('disable', 'audit-failure');
    }

    public function test_zero_row_state_update_never_cleans_sessions_or_writes_an_audit(): void
    {
        $this->exercise('disable', 'update-conflict');
    }

    private function exercise(string $action, string $scenario): void
    {
        $request = $this->request();
        $actor = $request->user();
        $actorRow = (object) $actor->getAttributes();
        $version = $action === 'disable' ? 1 : 2;
        $before = $action === 'disable' ? 'active' : 'disabled';
        $after = $action === 'disable' ? 'disabled' : 'active';
        $subject = (object) ['id' => 2, 'account_state' => $scenario === 'pending' ? 'pending' : $before,
            'account_access_version' => $scenario === 'stale' ? $version + 1 : $version];
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('synthetic');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturnOnConsecutiveCalls(0, 1);
        $events = [];
        $inside = false;
        $connection->expects($this->once())->method('transaction')->willReturnCallback(function (Closure $callback, int $attempts) use (&$inside, &$events): mixed {
            $this->assertSame(1, $attempts);
            $inside = true;
            $events[] = 'begin';
            try {
                $result = $callback();
                $events[] = 'commit';

                return $result;
            } catch (\Throwable $exception) {
                $events[] = 'rollback-requested';

                throw $exception;
            } finally {
                $inside = false;
            }
        });
        $coordination = $this->query();
        $coordination->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $coordination->method('first')->willReturn((object) ['bootstrapped_user_id' => 1]);
        $locked = $this->query();
        $locked->expects($this->once())->method('orderBy')->with('id')->willReturnSelf();
        $locked->expects($this->once())->method('lockForUpdate')->willReturnSelf();
        $locked->method('get')->willReturn(new Collection([$actorRow, $subject]));
        $mfaRead = $this->query();
        $freshActor = clone $actorRow;
        if ($scenario === 'revoked-mfa') {
            $freshActor->account_access_version = 2;
        }
        $mfaRead->method('first')->willReturn($freshActor);
        $administrator = $this->query();
        $administrator->method('exists')->willReturn(true);
        $count = $this->query();
        $count->method('count')->willReturn($scenario === 'last-administrator' ? 1 : 2);
        $writes = [];
        $auditValues = null;
        $write = $this->query();
        $write->method('update')->willReturnCallback(function (array $values) use (&$writes, &$events, &$inside, $scenario): int {
            $writes[] = ['inside' => $inside, 'values' => $values];
            $events[] = 'user-write';

            return $scenario === 'update-conflict' ? 0 : 1;
        });
        $sessions = $this->query();
        $sessions->method('delete')->willReturnCallback(function () use (&$events): int {
            $events[] = 'sessions';

            return 0;
        });
        $invitations = $this->query();
        $invitations->method('update')->willReturnCallback(function (array $values) use (&$events): int {
            $events[] = 'invitations';

            return 0;
        });
        $audit = $this->query();
        $audit->method('insert')->willReturnCallback(function (array $values) use (&$auditValues, &$events, $scenario): bool {
            $auditValues = $values;
            $events[] = 'audit';

            return $scenario !== 'audit-failure';
        });
        $tables = [['administrator_provisioning_state', $coordination], ['users', $locked], ['users', $mfaRead]];
        if (! in_array($scenario, ['stale', 'pending', 'denied', 'revoked-mfa'], true)) {
            $tables[] = ['administrator_access', $administrator];
            if ($action === 'disable') {
                $tables[] = ['users', $count];
            }
            if ($scenario !== 'last-administrator') {
                $tables[] = ['users', $write];
                if ($scenario !== 'update-conflict') {
                    $tables = [...$tables, ['sessions', $sessions], ['user_invitations', $invitations], ['account_lifecycle_audit_events', $audit]];
                }
            }
        }
        $actualTables = [];
        $connection->expects($this->exactly(count($tables)))->method('table')->willReturnCallback(function (string $table) use (&$actualTables, $tables): Builder {
            $index = count($actualTables);
            $actualTables[] = $table;

            return $tables[$index][1];
        });
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $authorization = $gate->expects($scenario === 'revoked-mfa' ? $this->never() : $this->once())->method('authorize')->with('security.users.'.$action);
        if ($scenario === 'denied') {
            $authorization->willThrowException(new RuntimeException('Synthetic private denial.'));
        } else {
            $authorization->willReturn(Response::allow());
        }

        try {
            $result = $this->service($connection, $gate)->changeState($request, 2, $action, $version);
            $this->assertSame('success', $scenario);
            $this->assertSame(['user_id' => '2', 'account_state' => $after, 'access_version' => $version + 1], $result);
        } catch (RuntimeException $exception) {
            $this->assertNotSame('success', $scenario);
            $this->assertSame('Account state change was not confirmed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertSame(array_column($tables, 0), $actualTables);
        $shouldWrite = in_array($scenario, ['success', 'audit-failure', 'update-conflict'], true);
        $this->assertCount($shouldWrite ? 1 : 0, $writes);
        if ($shouldWrite) {
            $this->assertTrue($writes[0]['inside']);
            $this->assertSame(['account_state', 'account_access_version', 'remember_token', 'updated_at'], array_keys($writes[0]['values']));
            $this->assertSame($after, $writes[0]['values']['account_state']);
            $this->assertSame($version + 1, $writes[0]['values']['account_access_version']);
            $this->assertNull($writes[0]['values']['remember_token']);
        }
        $expectedEvents = ['begin'];
        if ($shouldWrite) {
            $expectedEvents[] = 'user-write';
            if ($scenario !== 'update-conflict') {
                $expectedEvents = [...$expectedEvents, 'sessions', 'invitations', 'audit'];
                $this->assertSame(2, $auditValues['user_id']);
                $this->assertSame(1, $auditValues['actor_id']);
                $this->assertSame($before, $auditValues['before_state']);
                $this->assertSame($after, $auditValues['after_state']);
                $this->assertSame([], array_intersect(['password', 'token', 'email', 'two_factor_secret'], array_keys($auditValues)));
            }
        }
        $expectedEvents[] = $scenario === 'success' ? 'commit' : 'rollback-requested';
        $this->assertSame($expectedEvents, $events);
    }

    private function service(Connection $connection, Gate $gate): UserAdministrationService
    {
        $hashing = $this->createMock(HashManager::class);

        return new UserAdministrationService($connection, $gate, new VerifiedMfaSession($connection),
            new UserAccountWorkflow($connection, $gate, $hashing), new UserInvitationWorkflow($connection, $gate, $hashing));
    }

    private function request(): Request
    {
        $user = new User;
        $user->setConnection('synthetic');
        $user->setRawAttributes(['id' => 1, 'account_state' => 'active', 'account_access_version' => 1,
            'password' => 'synthetic-hash', 'two_factor_secret' => 'synthetic-ciphertext', 'two_factor_confirmed_at' => '2026-12-04']);
        $request = Request::create('/synthetic-admin');
        $request->setUserResolver(static fn (): User => $user);
        $request->setLaravelSession(new Store('synthetic', new ArraySessionHandler(60), str_repeat('a', 40)));
        $request->session()->put(VerifiedMfaSession::KEY, ['user_id' => '1', 'session_id' => $request->session()->getId(),
            'fingerprint' => hash('sha256', serialize(['1', 1, 'synthetic-hash', 'synthetic-ciphertext', '2026-12-04']))]);

        return $request;
    }

    private function query(): Builder
    {
        $query = $this->createMock(Builder::class);
        foreach (['where', 'whereIn', 'whereNull', 'useWritePdo', 'join'] as $method) {
            $query->method($method)->willReturnSelf();
        }

        return $query;
    }
}
