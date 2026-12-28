<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AdministratorAccess;
use App\Console\Commands\ProvisionAdministratorCommand;
use App\ErpPermissionCatalog;
use App\ErpRole;
use App\Http\UserPermissionController;
use App\Models\User;
use App\UserPermissionAccess;
use App\UserPermissionService;
use App\VerifiedMfaSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Auth\Access\Response;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Mocked PostgreSQL boundary tests for Q03 permissions and provisioning CLI. */
class UserPermissionBoundaryTest extends TestCase
{
    public function test_runtime_access_combines_roles_and_overrides_with_fail_closed_defaults(): void
    {
        $resolutions = 0;
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );
        $connection->method('select')->willReturnCallback(function (string $sql, array $bindings, bool $readPdo = false) use (&$resolutions): array {
            $resolutions++;
            if (str_contains($sql, 'from "users"')) {
                return [(object) ['exists' => true]];
            }
            if (str_contains($sql, 'from "administrator_access"')) {
                return [(object) ['exists' => false]];
            }
            if (str_contains($sql, 'from "user_role_assignments"')) {
                return [(object) ['role' => ErpRole::SalesOfficer->value]];
            }
            if (str_contains($sql, 'from "user_permission_overrides"')) {
                return [
                    (object) ['ability' => 'accounting.reports.view', 'effect' => 'grant'],
                    (object) ['ability' => 'sales.orders.submit', 'effect' => 'revoke'],
                ];
            }

            throw new RuntimeException('Unexpected SQL: '.$sql);
        });

        $access = new UserPermissionAccess($connection, new AdministratorAccess($connection));

        $activeUser = new User;
        $activeUser->setRawAttributes(['id' => 21]);

        $this->assertTrue($access->allows($activeUser, 'sales.orders.create'));
        $this->assertTrue($access->allows($activeUser, 'accounting.reports.view'));
        $this->assertFalse($access->allows($activeUser, 'sales.orders.submit'));
        $this->assertFalse($access->allows($activeUser, 'unknown.ability'));

        $container = new Container;
        $gate = new AccessGate($container, static fn () => null);
        $access->defineAbilities($gate);
        $callsBeforeGuest = $resolutions;
        $this->assertSame(ErpPermissionCatalog::all(), array_keys($gate->abilities()));
        $this->assertFalse($gate->allows('dashboard.view'));
        $this->assertSame($callsBeforeGuest, $resolutions);
    }

    public function test_permission_update_persists_profile_roles_overrides_access_bump_and_audit(): void
    {
        $writes = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (&$writes): array {
            if ($readPdo) {
                $writes[] = 'READ_REPLICA';
            }
            if (str_contains($sql, 'from "users"')) {
                $targetId = (int) ($bindings[0] ?? 9);

                return [(object) ($targetId === 21 ? $this->subjectAccount() : $this->actorAccount())];
            }
            if (str_contains($sql, 'from "user_permission_profiles"')
                || str_contains($sql, 'from "user_role_assignments"')
                || str_contains($sql, 'from "user_permission_overrides"')) {
                return [];
            }

            throw new RuntimeException('Unexpected SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('insert')->willReturnCallback(static function (string $sql) use (&$writes): bool {
            $writes[] = $sql;

            return true;
        });
        $connection->method('delete')->willReturnCallback(static function (string $sql) use (&$writes): int {
            $writes[] = $sql;

            return 0;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql) use (&$writes): int {
            $writes[] = $sql;

            return 1;
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $abilities = [];
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use (&$abilities): Response {
            $abilities[] = $ability;

            return Response::allow();
        });

        $service = new UserPermissionService($connection, $gate);
        $result = $service->updateProfile(
            $request,
            21,
            0,
            [ErpRole::Accountant->value],
            ['inventory.stock_ledger.view'],
            ['accounting.period-locks.execute'],
            'Initial Accountant assignment with period lock withheld',
        );

        $this->assertSame(['security.permissions.manage', 'security.permissions.manage'], $abilities);
        $this->assertSame('21', $result['user_id']);
        $this->assertSame(1, $result['profile']['version']);
        $this->assertContains('inventory.stock_ledger.view', $result['effective_abilities']);
        $this->assertNotContains('accounting.period-locks.execute', $result['effective_abilities']);
        $this->assertCount(7, $writes);
        $this->assertStringContainsString('insert into "user_permission_profiles"', $writes[0]);
        $this->assertStringContainsString('insert into "user_role_assignments"', $writes[2]);
        $this->assertStringContainsString('insert into "user_permission_overrides"', $writes[4]);
        $this->assertStringContainsString('update "users"', $writes[5]);
        $this->assertStringContainsString('insert into "user_permission_audit_events"', $writes[6]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_authorizes_permission_management_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('security.permissions.manage')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(UserPermissionService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new UserPermissionController)->update(new Request([], ['expected_version' => 'bad']), 'not-an-id');
    }

    public function test_provision_administrator_command_validates_arguments_before_connection_access(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transaction');
        $command = new ProvisionAdministratorCommand;
        $output = new BufferedOutput;
        $input = new ArrayInput([
            'action' => 'invalid-action',
            'user_id' => '7',
            '--operator-ref' => 'OP-1',
            '--approval-ref' => 'APP-1',
        ]);
        $input->bind($command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));

        $exitCode = $command->handle($connection);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('bootstrap, grant, revoke', $output->fetch());
    }

    /**
     * @return array<string, mixed>
     */
    private function actorAccount(): array
    {
        return [
            'id' => 9,
            'account_state' => 'active',
            'account_access_version' => 1,
            'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-ciphertext',
            'two_factor_confirmed_at' => '2026-01-01',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function subjectAccount(): array
    {
        return [
            'id' => 21,
            'name' => 'Rahim Accounts',
            'email' => 'rahim@example.com',
            'account_state' => 'active',
            'account_access_version' => 3,
        ];
    }

    private function request(): Request
    {
        $account = $this->actorAccount();
        $user = new User;
        $user->setRawAttributes($account);
        $request = new Request;
        $request->setUserResolver(static fn (): User => $user);
        $session = new Store('synthetic', new ArraySessionHandler(120), str_repeat('a', 40));
        $session->put(VerifiedMfaSession::KEY, [
            'user_id' => '9',
            'session_id' => $session->getId(),
            'fingerprint' => hash('sha256', serialize([
                '9',
                $account['account_access_version'],
                $account['password'],
                $account['two_factor_secret'],
                $account['two_factor_confirmed_at'],
            ])),
        ]);
        $request->setLaravelSession($session);

        return $request;
    }
}
