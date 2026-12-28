<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AuditEventStream;
use App\AuditHistoryService;
use App\Http\AuditHistoryController;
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
class AuditHistoryBoundaryTest extends TestCase
{
    private const TRANSFER = '11111111-1111-4111-8111-111111111111';

    public function test_browse_stream_enforces_permission_redacts_hashes_and_handles_pagination(): void
    {
        [$settingsService, $settingsRequest, $settingsTrace] = $this->auditFixture(AuditEventStream::CompanySettings);
        $settingsResult = $settingsService->browseStream(
            $settingsRequest,
            AuditEventStream::CompanySettings,
            1,
            '1',
            9,
            '2026-12-01',
            '2026-12-11',
        );
        $this->assertSame(['audit.history.view', 'audit.history.view'], $settingsTrace->abilities);
        $this->assertSame([], $settingsTrace->unexpected);
        $this->assertFalse($settingsResult['has_more']);
        $this->assertCount(1, $settingsResult['events']);
        $this->assertSame('1', $settingsResult['events'][0]['entity_key']);
        $this->assertSame('Amina Akter', $settingsResult['events'][0]['actor_name']);
        $this->assertNull($settingsResult['events'][0]['reason']);
        $this->assertSame(['legal_name', 'version'], $settingsResult['events'][0]['changed_fields']);

        [$transferService, $transferRequest, $transferTrace] = $this->auditFixture(AuditEventStream::StockTransfer);
        $transferResult = $transferService->browseStream(
            $transferRequest,
            AuditEventStream::StockTransfer,
            1,
            self::TRANSFER,
        );
        $this->assertSame(['audit.history.view', 'audit.history.view'], $transferTrace->abilities);
        $this->assertSame([], $transferTrace->unexpected);
        $this->assertTrue($transferResult['has_more']);
        $this->assertCount(25, $transferResult['events']);
        $this->assertSame('Adjust line quantity.', $transferResult['events'][0]['reason']);
        $this->assertSame(['state', 'version'], $transferResult['events'][0]['changed_fields']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_audit_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('audit.history.view')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(AuditHistoryService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new AuditHistoryController)->stream(new Request(['page' => 'bad']), 'company_settings');
    }

    /**
     * @return array{AuditHistoryService, Request, \stdClass}
     */
    private function auditFixture(AuditEventStream $stream): array
    {
        $trace = (object) ['abilities' => [], 'unexpected' => []];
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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($stream, $trace): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "users"')) {
                if (str_contains($sql, '"account_state"')) {
                    return [(object) $this->account()];
                }

                return [(object) ['id' => 9, 'name' => 'Amina Akter']];
            }
            if (str_contains($sql, 'from "company_settings_events"')) {
                if (str_contains($sql, '"reason"')) {
                    $trace->unexpected[] = 'selected non-existent reason column on company_settings_events';
                }

                return [(object) [
                    'id' => 2,
                    'company_settings_id' => 1,
                    'actor_id' => 9,
                    'action' => 'updated',
                    'after_version' => 2,
                    'before_values' => json_encode([
                        'company_name' => 'Shade Trading Ltd',
                        'legal_name' => 'Shade Trading Pvt',
                        'version' => 1,
                        'content_hash' => str_repeat('a', 64),
                    ], JSON_THROW_ON_ERROR),
                    'after_values' => json_encode([
                        'company_name' => 'Shade Trading Ltd',
                        'legal_name' => 'Shade Trading PLC',
                        'version' => 2,
                        'content_hash' => str_repeat('b', 64),
                    ], JSON_THROW_ON_ERROR),
                    'recorded_at' => '2026-12-11T10:00:00Z',
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_events"')) {
                $rows = [];
                for ($i = 26; $i >= 1; $i--) {
                    $rows[] = (object) [
                        'id' => $i,
                        'transfer_key' => self::TRANSFER,
                        'actor_id' => 9,
                        'action' => 'return',
                        'reason' => 'Adjust line quantity.',
                        'after_version' => $i + 1,
                        'before_values' => json_encode([
                            'state' => 'submitted',
                            'version' => $i,
                            'creation_hash' => str_repeat('1', 64),
                            'content_hash' => str_repeat('2', 64),
                        ], JSON_THROW_ON_ERROR),
                        'after_values' => json_encode([
                            'state' => 'draft',
                            'version' => $i + 1,
                            'creation_hash' => str_repeat('1', 64),
                            'content_hash' => str_repeat('2', 64),
                        ], JSON_THROW_ON_ERROR),
                        'recorded_at' => '2026-12-11T11:00:00Z',
                    ];
                }

                return $rows;
            }

            $trace->unexpected[] = $stream->value.': '.$sql;
            throw new RuntimeException('Unexpected audit SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        return [new AuditHistoryService($connection, $gate), $request, $trace];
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
