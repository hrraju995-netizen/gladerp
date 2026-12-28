<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FiscalPeriodControlAuthorization;
use App\FiscalPeriodLockAction;
use App\FiscalPeriodLockRequestDocument;
use App\FiscalPeriodLockService;
use App\Http\FiscalPeriodLockController;
use App\Models\User;
use App\OrderApprovalState;
use App\VerifiedMfaSession;
use DomainException;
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
class FiscalPeriodLockBoundaryTest extends TestCase
{
    private const LOCK_REQUEST = '11111111-1111-4111-8111-111111111111';

    private const REOPEN_REQUEST = '22222222-2222-4222-8222-222222222222';

    public function test_execution_remains_disabled_without_control_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('accounting.period-locks.execute')->willReturn(Response::allow());
        $service = new FiscalPeriodLockService($unwiredConnection, $gate);

        try {
            $service->executeRequest($request, self::LOCK_REQUEST, 3);
            $this->fail('Fiscal period lock executed without FiscalPeriodControlAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_lock_and_reopen_execution_and_replay_guards(): void
    {
        $lockDoc = $this->approvedLockRequest();
        [$lockService, $lockReq, $lockTrace] = $this->lockFixture($lockDoc, 'execute_lock_fresh');
        $lockResult = $lockService->executeRequest($lockReq, self::LOCK_REQUEST, 3);

        $this->assertFalse($lockResult['replayed']);
        $this->assertSame('lock', $lockResult['action']);
        $this->assertSame('FY2026-2027', $lockResult['fiscal_year_code']);
        $this->assertSame('71', $lockResult['lock_id']);
        $this->assertSame(['accounting.period-locks.execute', 'accounting.period-locks.execute'], $lockTrace->abilities);
        $this->assertSame([], $lockTrace->unexpected);
        $this->assertCount(2, $lockTrace->writes);
        $this->assertStringContainsString('insert into "fiscal_period_locks"', $lockTrace->writes[0]);
        $this->assertStringContainsString('insert into "fiscal_period_lock_executions"', $lockTrace->writes[1]);

        [$replayService, $replayReq, $replayTrace] = $this->lockFixture($lockDoc, 'execute_lock_replay');
        $replay = $replayService->executeRequest($replayReq, self::LOCK_REQUEST, 3);
        $this->assertTrue($replay['replayed']);
        $this->assertSame('71', $replay['lock_id']);
        $this->assertSame([], $replayTrace->writes);

        $reopenDoc = $this->approvedReopenRequest();
        [$reopenService, $reopenReq, $reopenTrace] = $this->lockFixture($reopenDoc, 'execute_reopen_fresh');
        $reopenResult = $reopenService->executeRequest($reopenReq, self::REOPEN_REQUEST, 3);

        $this->assertFalse($reopenResult['replayed']);
        $this->assertSame('reopen', $reopenResult['action']);
        $this->assertSame('71', $reopenResult['lock_id']);
        $this->assertCount(2, $reopenTrace->writes);
        $this->assertStringContainsString('delete from "fiscal_period_locks"', $reopenTrace->writes[0]);
        $this->assertStringContainsString('insert into "fiscal_period_lock_executions"', $reopenTrace->writes[1]);
    }

    public function test_execution_rejects_overlapping_lock_and_missing_reopen_target(): void
    {
        $lockDoc = $this->approvedLockRequest();
        [$overlapService, $overlapReq, $overlapTrace] = $this->lockFixture($lockDoc, 'execute_lock_overlap');
        $overlapRejected = false;
        try {
            $overlapService->executeRequest($overlapReq, self::LOCK_REQUEST, 3);
        } catch (DomainException $error) {
            $overlapRejected = str_contains($error->getMessage(), 'overlaps');
        }
        $this->assertTrue($overlapRejected);
        $this->assertSame([], $overlapTrace->writes);

        $reopenDoc = $this->approvedReopenRequest();
        [$missingService, $missingReq, $missingTrace] = $this->lockFixture($reopenDoc, 'execute_reopen_missing');
        $missingRejected = false;
        try {
            $missingService->executeRequest($missingReq, self::REOPEN_REQUEST, 3);
        } catch (DomainException $error) {
            $missingRejected = str_contains($error->getMessage(), 'unavailable');
        }
        $this->assertTrue($missingRejected);
        $this->assertSame([], $missingTrace->writes);
    }

    public function test_create_revise_blocked_return_and_register(): void
    {
        $lockDoc = $this->approvedLockRequest();

        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->lockFixture($lockDoc, $mode);
            $result = $service->createRequest(
                request: $request,
                requestKey: self::LOCK_REQUEST,
                action: FiscalPeriodLockAction::Lock,
                startDate: '2026-07-01',
                endDate: '2026-09-30',
                targetLockId: null,
                reason: 'FY2026-2027 Q1 books reconciled and closed',
            );

            $this->assertSame(['accounting.period-locks.create', 'accounting.period-locks.create'], $trace->abilities);
            $this->assertSame($mode === 'create_replay', $result['replayed']);
            $this->assertSame('FY2026-2027', $result['fiscal_year_code']);
        }

        [$reviseService, $reviseReq, $reviseTrace] = $this->lockFixture($lockDoc, 'revise');
        $revised = $reviseService->reviseRequest(
            request: $reviseReq,
            requestKey: self::LOCK_REQUEST,
            expectedVersion: 1,
            action: FiscalPeriodLockAction::Lock,
            startDate: '2026-07-01',
            endDate: '2026-09-30',
            targetLockId: null,
            reason: 'Updated Q1 close signoff note',
        );
        $this->assertSame(['accounting.period-locks.edit', 'accounting.period-locks.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame(2, $revised->workflow->version);

        [$blockedService, $blockedReq, $blockedTrace] = $this->lockFixture($lockDoc, 'return_blocked');
        try {
            $blockedService->reviewRequest($blockedReq, self::LOCK_REQUEST, 3, 'return', 'Attempt return after execution');
            $this->fail('Executed period lock request was allowed to return to draft.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Executed fiscal period lock request', $error->getMessage());
            $this->assertSame([], $blockedTrace->writes);
        }

        [$regService, $regReq, $regTrace] = $this->lockFixture($lockDoc, 'register');
        $register = $regService->register($regReq, 'FY2026-2027');
        $this->assertSame(['accounting.period-locks.view', 'accounting.period-locks.view'], $regTrace->abilities);
        $this->assertSame('FY2026-2027', $register['fiscal_year_code']);
        $this->assertSame(1, $register['active_lock_count']);
        $this->assertSame(2, $register['total_executions']);
        $this->assertSame(1, $register['lock_executions']);
        $this->assertSame(1, $register['reopen_executions']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_execute_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('accounting.period-locks.execute')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(FiscalPeriodLockService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new FiscalPeriodLockController)->executeRequest(new Request([], ['expected_version' => 'invalid']), 'bad-key');
    }

    private function approvedLockRequest(): FiscalPeriodLockRequestDocument
    {
        return FiscalPeriodLockRequestDocument::draft(
            creatorId: 9,
            requestKey: self::LOCK_REQUEST,
            action: FiscalPeriodLockAction::Lock,
            startDate: '2026-07-01',
            endDate: '2026-09-30',
            targetLockId: null,
            reason: 'FY2026-2027 Q1 books reconciled and closed',
        )->submit(8, 1)->approve(11, 2);
    }

    private function approvedReopenRequest(): FiscalPeriodLockRequestDocument
    {
        return FiscalPeriodLockRequestDocument::draft(
            creatorId: 9,
            requestKey: self::REOPEN_REQUEST,
            action: FiscalPeriodLockAction::Reopen,
            startDate: '2026-07-01',
            endDate: '2026-09-30',
            targetLockId: 71,
            reason: 'Approved audit adjustment window for Q1',
        )->submit(8, 1)->approve(11, 2);
    }

    /**
     * @return array{FiscalPeriodLockService, Request, \stdClass}
     */
    private function lockFixture(FiscalPeriodLockRequestDocument $approvedDoc, string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
        $draftDoc = FiscalPeriodLockRequestDocument::draft(
            creatorId: 9,
            requestKey: $approvedDoc->requestKey,
            action: $approvedDoc->action,
            startDate: $approvedDoc->startDate,
            endDate: $approvedDoc->endDate,
            targetLockId: $approvedDoc->targetLockId,
            reason: $approvedDoc->reason,
        );
        $currentDoc = in_array($mode, ['create_fresh', 'create_replay', 'revise'], true)
            ? $draftDoc
            : $approvedDoc;
        $workflowSnapshot = $currentDoc->snapshot()['workflow'];

        $executionHash = hash('sha256', json_encode([
            'fiscal_period_lock_execution',
            $currentDoc->requestKey,
            $currentDoc->workflow->version,
            $currentDoc->workflow->contentHash,
            $currentDoc->action->value,
            $currentDoc->fiscalYearCode,
            $currentDoc->startDate,
            $currentDoc->endDate,
            $currentDoc->targetLockId,
        ], JSON_THROW_ON_ERROR));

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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (
            $mode, $trace, $currentDoc, $workflowSnapshot, $executionHash
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "fiscal_period_locks"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                return [(object) ['id' => 71]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                if (str_contains($sql, '"id" = ?')) {
                    return $mode === 'execute_reopen_missing'
                        ? []
                        : [(object) [
                            'id' => 71,
                            'fiscal_year_code' => 'FY2026-2027',
                            'start_date' => '2026-07-01',
                            'end_date' => '2026-09-30',
                        ]];
                }
                if (str_contains($sql, '"start_date" <= ?')) {
                    return $mode === 'execute_lock_overlap'
                        ? [(object) ['id' => 65]]
                        : [];
                }

                return [(object) [
                    'id' => 71,
                    'fiscal_year_code' => 'FY2026-2027',
                    'start_date' => '2026-07-01',
                    'end_date' => '2026-09-30',
                    'reason' => 'FY2026-2027 Q1 books reconciled and closed',
                    'locked_by' => 11,
                    'locked_at' => '2026-10-05 10:00:00+00',
                ]];
            }
            if (str_contains($sql, 'from "fiscal_period_lock_executions"')) {
                if (str_contains($sql, 'inner join "fiscal_period_lock_requests"')) {
                    return [
                        (object) [
                            'request_key' => self::LOCK_REQUEST,
                            'action' => 'lock',
                            'start_date' => '2026-07-01',
                            'end_date' => '2026-09-30',
                            'lock_id' => 71,
                            'executed_by' => 12,
                            'executed_at' => '2026-10-05 10:00:00+00',
                            'reason' => 'FY2026-2027 Q1 books reconciled and closed',
                        ],
                        (object) [
                            'request_key' => self::REOPEN_REQUEST,
                            'action' => 'reopen',
                            'start_date' => '2026-07-01',
                            'end_date' => '2026-07-31',
                            'lock_id' => 70,
                            'executed_by' => 12,
                            'executed_at' => '2026-08-10 09:30:00+00',
                            'reason' => 'Approved July adjustment window',
                        ],
                    ];
                }

                return in_array($mode, ['execute_lock_replay', 'return_blocked'], true)
                    ? [(object) ['lock_id' => 71, 'execution_hash' => $executionHash]]
                    : [];
            }
            if (str_contains($sql, 'from "fiscal_period_lock_requests"')) {
                return [(object) [
                    'request_key' => $currentDoc->requestKey,
                    'action' => $currentDoc->action->value,
                    'fiscal_year_code' => $currentDoc->fiscalYearCode,
                    'start_date' => $currentDoc->startDate,
                    'end_date' => $currentDoc->endDate,
                    'target_lock_id' => $currentDoc->targetLockId,
                    'reason' => $currentDoc->reason,
                    'creation_hash' => $workflowSnapshot['content_hash'],
                    'content_hash' => $workflowSnapshot['content_hash'],
                    'approved_content_hash' => $workflowSnapshot['approved_content_hash'],
                    'state' => $workflowSnapshot['state'],
                    'version' => $workflowSnapshot['version'],
                    'creator_id' => $workflowSnapshot['creator_id'],
                    'last_editor_id' => $workflowSnapshot['last_editor_id'],
                    'submitted_by' => $workflowSnapshot['submitted_by'],
                    'approved_by' => $workflowSnapshot['approved_by'],
                ]];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected fiscal period lock SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return $mode === 'create_replay' ? 0 : 1;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('delete')->willReturnCallback(static function (string $sql) use ($trace): int {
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

        $policy = $this->createMock(FiscalPeriodControlAuthorization::class);

        return [new FiscalPeriodLockService($connection, $gate, $policy), $request, $trace];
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
