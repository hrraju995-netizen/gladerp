<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\StockAdjustmentController;
use App\Models\User;
use App\OrderApprovalState;
use App\StockAdjustmentDocument;
use App\StockAdjustmentKind;
use App\StockAdjustmentService;
use App\StockMovementKind;
use App\StockPostingAuthorization;
use App\StockPostingRequest;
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
class StockAdjustmentPersistenceBoundaryTest extends TestCase
{
    private const ADJUSTMENT = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    public function test_adjustment_posting_remains_disabled_without_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('inventory.adjustments.post')->willReturn(Response::allow());
        $service = new StockAdjustmentService($unwiredConnection, $gate);

        try {
            $service->postStockAdjustment($request, self::ADJUSTMENT, 3);
            $this->fail('Stock adjustment posted without StockPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_damage_posting_replays_and_enforces_no_negative_stock(): void
    {
        $doc = $this->approvedAdjustment(StockAdjustmentKind::Damage, '1.250000');

        foreach (['damage_fresh', 'damage_replay', 'damage_negative_stock'] as $mode) {
            [$service, $request, $trace] = $this->adjustmentFixture($doc, $mode);
            $plan = null;
            try {
                $plan = $service->postStockAdjustment($request, self::ADJUSTMENT, 3);
            } catch (RuntimeException $error) {
                $this->assertSame('damage_negative_stock', $mode);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['inventory.adjustments.post', 'inventory.adjustments.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'damage_fresh') {
                $this->assertNotNull($plan);
                $this->assertFalse($plan->replayed);
                $this->assertSame(['10.000000', '8.750000'], $trace->beforeAfter);
                $this->assertCount(2, $trace->writes);
                $this->assertStringContainsString('insert into "stock_ledger_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "stock_adjustment_postings"', $trace->writes[1]);
            } elseif ($mode === 'damage_replay') {
                $this->assertNotNull($plan);
                $this->assertTrue($plan->replayed);
                $this->assertSame([], $plan->entries);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_surplus_posting_increases_balance_and_replays_cleanly(): void
    {
        $doc = $this->approvedAdjustment(StockAdjustmentKind::Surplus, '0.500000');

        foreach (['surplus_fresh', 'surplus_replay'] as $mode) {
            [$service, $request, $trace] = $this->adjustmentFixture($doc, $mode);
            $plan = $service->postStockAdjustment($request, self::ADJUSTMENT, 3);
            $this->assertSame(['inventory.adjustments.post', 'inventory.adjustments.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'surplus_fresh') {
                $this->assertFalse($plan->replayed);
                $this->assertSame(['8.750000', '9.250000'], $trace->beforeAfter);
                $this->assertCount(2, $trace->writes);
            } else {
                $this->assertTrue($plan->replayed);
                $this->assertSame([], $plan->entries);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_draft_create_revise_and_blocked_return_after_posting(): void
    {
        $doc = $this->approvedAdjustment(StockAdjustmentKind::Damage, '1.250000');

        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->adjustmentFixture($doc, $mode);
            $result = $service->createAdjustmentDraft(
                $request,
                self::ADJUSTMENT,
                StockAdjustmentKind::Damage,
                1,
                '2026-12-11',
                'Rainwater leakage in rack B.',
                'DMG-RPT-01',
                [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1.250000', 'note' => 'Wet bag']],
            );
            $this->assertSame(['inventory.adjustments.create', 'inventory.adjustments.create'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame($mode === 'create_replay', $result['replayed']);
        }

        [$reviseService, $reviseRequest, $reviseTrace] = $this->adjustmentFixture($doc, 'revise');
        $revised = $reviseService->reviseAdjustmentDraft(
            $reviseRequest,
            self::ADJUSTMENT,
            1,
            '2026-12-11',
            'Updated damaged count.',
            'DMG-RPT-01A',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1.500000', 'note' => 'Wet bag']],
        );
        $this->assertSame(['inventory.adjustments.edit', 'inventory.adjustments.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame('1.500000', $revised->lines[0]['quantity']);

        [$blockedService, $blockedRequest, $blockedTrace] = $this->adjustmentFixture($doc, 'return_blocked');
        try {
            $blockedService->reviewAdjustmentDraft(
                $blockedRequest,
                self::ADJUSTMENT,
                3,
                'return',
                'Attempt reopen after posting.',
            );
            $this->fail('Posted stock adjustment was allowed to return to draft.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('not confirmed', $error->getMessage());
            $this->assertSame([], $blockedTrace->writes);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('inventory.adjustments.create')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(StockAdjustmentService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new StockAdjustmentController)->storeDraft(new Request([], ['adjustment_key' => 'invalid']));
    }

    private function approvedAdjustment(StockAdjustmentKind $kind, string $quantity): StockAdjustmentDocument
    {
        return StockAdjustmentDocument::draft(
            self::ADJUSTMENT,
            $kind,
            1,
            '2026-12-11',
            'Rainwater leakage in rack B.',
            'DMG-RPT-01',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => $quantity, 'note' => 'Wet bag']],
            9,
        )->submit(8, 1)->approve(11, 2);
    }

    /**
     * @return array{StockAdjustmentService, Request, \stdClass}
     */
    private function adjustmentFixture(StockAdjustmentDocument $approvedDoc, string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => [], 'beforeAfter' => []];
        $kind = $approvedDoc->adjustmentKind;
        $draftDoc = StockAdjustmentDocument::draft(
            self::ADJUSTMENT,
            $kind,
            1,
            '2026-12-11',
            'Rainwater leakage in rack B.',
            'DMG-RPT-01',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1.250000', 'note' => 'Wet bag']],
            9,
        );
        $activeDoc = in_array($mode, ['create_fresh', 'create_replay', 'revise'], true)
            ? $draftDoc
            : $approvedDoc;
        $snapshot = $activeDoc->snapshot();

        $postingRequest = new StockPostingRequest(
            $kind === StockAdjustmentKind::Surplus ? StockMovementKind::Receipt : StockMovementKind::Issue,
            9,
            10,
            1,
            $kind->sourceType(),
            self::ADJUSTMENT,
            self::LINE_1,
            $activeDoc->lines[0]['quantity'],
            null,
            null,
        );
        $postingFingerprint = $postingRequest->fingerprint();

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
            $mode, $trace, $activeDoc, $snapshot, $postingFingerprint
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "stock_ledger_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;
                $trace->beforeAfter = [$bindings[11], $bindings[12]];

                return [(object) ['id' => 801]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return [(object) ['warehouse_id' => 1]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['id' => 1, 'is_active' => true]];
            }
            if (str_contains($sql, 'from "products"')) {
                return [(object) ['id' => 10, 'is_active' => true]];
            }
            if (str_contains($sql, 'from "stock_adjustment_drafts"')) {
                return [(object) [
                    'adjustment_key' => $activeDoc->adjustmentKey,
                    'adjustment_kind' => $activeDoc->adjustmentKind->value,
                    'warehouse_id' => $activeDoc->warehouseId,
                    'adjustment_date' => $activeDoc->adjustmentDate,
                    'reason' => $activeDoc->reason,
                    'evidence_reference' => $activeDoc->evidenceReference,
                    'creation_hash' => $snapshot['creation_hash'],
                    'content_hash' => $snapshot['content_hash'],
                    'approved_content_hash' => $snapshot['approved_content_hash'],
                    'state' => $snapshot['state'],
                    'version' => $snapshot['version'],
                    'creator_id' => $snapshot['creator_id'],
                    'last_editor_id' => $snapshot['last_editor_id'],
                    'submitted_by' => $snapshot['submitted_by'],
                    'approved_by' => $snapshot['approved_by'],
                ]];
            }
            if (str_contains($sql, 'from "stock_adjustment_draft_lines"')) {
                return [(object) [
                    'line_key' => self::LINE_1,
                    'product_id' => 10,
                    'quantity' => $activeDoc->lines[0]['quantity'],
                    'note' => 'Wet bag',
                    'position' => 1,
                ]];
            }
            if (str_contains($sql, 'from "stock_adjustment_postings"')) {
                if (in_array($mode, ['damage_replay', 'surplus_replay', 'return_blocked'], true)) {
                    return [(object) [
                        'adjustment_key' => self::ADJUSTMENT,
                        'adjustment_version' => 3,
                        'adjustment_hash' => $activeDoc->workflow->contentHash,
                    ]];
                }

                return [];
            }
            if (str_contains($sql, 'from "stock_ledger_entries"')) {
                if (str_contains($sql, 'group by "product_id"')) {
                    $balance = match ($mode) {
                        'damage_negative_stock' => '0.500000',
                        'surplus_fresh' => '8.750000',
                        default => '10.000000',
                    };

                    return [(object) ['product_id' => 10, 'balance' => $balance]];
                }
                if (in_array($mode, ['damage_replay', 'surplus_replay'], true)) {
                    return [(object) ['id' => 801, 'source_line' => self::LINE_1, 'request_hash' => $postingFingerprint]];
                }

                return [];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected adjustment SQL: '.$sql);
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

        $policy = $this->createMock(StockPostingAuthorization::class);

        return [new StockAdjustmentService($connection, $gate, $policy), $request, $trace];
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
