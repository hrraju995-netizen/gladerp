<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CompanySettingsProfile;
use App\CompanySettingsService;
use App\Http\CompanySettingsController;
use App\Models\User;
use App\VerifiedMfaSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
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

/** Mocked PostgreSQL connection only: no PDO, live SQL, environment access or migrations. */
class CompanySettingsBoundaryTest extends TestCase
{
    public function test_load_initialize_replay_and_optimistic_update(): void
    {
        [$emptyService, $emptyRequest, $emptyTrace] = $this->settingsFixture('load_empty');
        $empty = $emptyService->load($emptyRequest);
        $this->assertSame(['company.settings.view', 'company.settings.view'], $emptyTrace->abilities);
        $this->assertNull($empty['profile']);
        $this->assertSame([], $empty['events']);

        [$initService, $initRequest, $initTrace] = $this->settingsFixture('init_fresh');
        $created = $initService->initialize($initRequest, 'Shade Trading Ltd', null, null, null, null, null);
        $this->assertSame(['company.settings.manage', 'company.settings.manage'], $initTrace->abilities);
        $this->assertFalse($created['replayed']);
        $this->assertCount(2, $initTrace->writes);

        [$replayService, $replayRequest, $replayTrace] = $this->settingsFixture('init_replay');
        $replayed = $replayService->initialize($replayRequest, 'Shade Trading Ltd', null, null, null, null, null);
        $this->assertTrue($replayed['replayed']);
        $this->assertCount(1, $replayTrace->writes);

        [$loadService, $loadRequest, $loadTrace] = $this->settingsFixture('load_ready');
        $loaded = $loadService->load($loadRequest);
        $this->assertSame(['company.settings.view', 'company.settings.view'], $loadTrace->abilities);
        $this->assertSame('Shade Trading Ltd', $loaded['profile']->companyName);
        $this->assertCount(1, $loaded['events']);

        [$updService, $updRequest, $updTrace] = $this->settingsFixture('update_fresh');
        $updated = $updService->update($updRequest, 1, 'Shade Trading Ltd', 'Shade Trading PLC', null, null, null, null);
        $this->assertSame(2, $updated->version);
        $this->assertCount(2, $updTrace->writes);

        [$staleService, $staleRequest, $staleTrace] = $this->settingsFixture('update_stale');
        try {
            $staleService->update($staleRequest, 2, 'Shade Trading Ltd', 'Stale', null, null, null, null);
            $this->fail('Stale version update succeeded.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('not confirmed', $error->getMessage());
            $this->assertSame([], $staleTrace->writes);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_manage_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('company.settings.manage')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(CompanySettingsService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new CompanySettingsController)->update(new Request([], ['expected_version' => 'bad']));
    }

    /**
     * @return array{CompanySettingsService, Request, \stdClass}
     */
    private function settingsFixture(string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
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

        $v1 = CompanySettingsProfile::initialize('Shade Trading Ltd', null, null, null, null, null, 9);
        $v1Row = (object) ['id' => 1, ...$v1->snapshot()];

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($mode, $trace, $v1Row): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "company_settings"')) {
                return $mode === 'load_empty' ? [] : [$v1Row];
            }
            if (str_contains($sql, 'from "company_settings_events"')) {
                return [(object) ['action' => 'initialized', 'actor_id' => 9, 'after_version' => 1, 'recorded_at' => '2026-12-11T10:00:00Z']];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected company settings SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return $mode === 'init_replay' ? 0 : 1;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql) use ($trace): bool {
            $trace->writes[] = $sql;

            return true;
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        return [new CompanySettingsService($connection, $gate), $request, $trace];
    }

    /**
     * @return array<string, mixed>
     */
    private function account(): array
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

    private function request(): Request
    {
        $account = $this->account();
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
