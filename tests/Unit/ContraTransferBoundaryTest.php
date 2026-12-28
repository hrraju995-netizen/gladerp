<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\ContraTransferDocument;
use App\ContraTransferPostingAuthorization;
use App\ContraTransferService;
use App\Http\ContraTransferController;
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
class ContraTransferBoundaryTest extends TestCase
{
    private const TRANSFER = '11111111-1111-4111-8111-111111111111';

    private const ENTRY = '22222222-2222-4222-8222-222222222222';

    public function test_contra_posting_remains_disabled_without_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('accounting.contra.post')->willReturn(Response::allow());
        $service = new ContraTransferService($unwiredConnection, $gate);

        try {
            $service->postTransfer($request, self::TRANSFER, 3, self::ENTRY, '2026-12-11');
            $this->fail('Contra transfer posted without ContraTransferPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_contra_posting_replays_enforces_period_locks_and_asset_ledger_guards(): void
    {
        $doc = $this->approvedTransfer();

        foreach ([
            'post_fresh',
            'post_replay',
            'post_locked_period',
            'post_non_asset',
            'post_group_account',
            'post_reversed_replay',
        ] as $mode) {
            [$service, $request, $trace] = $this->contraFixture($doc, $mode);
            $result = null;
            try {
                $result = $service->postTransfer($request, self::TRANSFER, 3, self::ENTRY, '2026-12-11');
            } catch (RuntimeException $error) {
                $this->assertContains(
                    $mode,
                    ['post_locked_period', 'post_non_asset', 'post_group_account', 'post_reversed_replay'],
                );
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['accounting.contra.post', 'accounting.contra.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'post_fresh') {
                $this->assertNotNull($result);
                $this->assertFalse($result['replayed']);
                $this->assertSame('901', $result['journal_entry_id']);
                $this->assertSame('300.50', $result['amount_bdt']);
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "contra_transfer_postings"', $trace->writes[2]);
            } elseif ($mode === 'post_replay') {
                $this->assertNotNull($result);
                $this->assertTrue($result['replayed']);
                $this->assertSame('901', $result['journal_entry_id']);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_draft_create_revise_blocked_return_and_register(): void
    {
        $doc = $this->approvedTransfer();

        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->contraFixture($doc, $mode);
            $result = $service->createDraft(
                $request,
                self::TRANSFER,
                101,
                102,
                '2026-12-11',
                '300.50',
                'Cash deposit slip #CD-01',
            );
            $this->assertSame(['accounting.contra.create', 'accounting.contra.create'], $trace->abilities);
            $this->assertSame($mode === 'create_replay', $result['replayed']);
        }

        [$reviseService, $reviseRequest, $reviseTrace] = $this->contraFixture($doc, 'revise');
        $revised = $reviseService->reviseDraft(
            $reviseRequest,
            self::TRANSFER,
            1,
            101,
            102,
            '2026-12-11',
            '450.00',
            'Updated deposit amount',
        );
        $this->assertSame(['accounting.contra.edit', 'accounting.contra.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame('450.00', $revised->amountBdt);

        [$blockedService, $blockedRequest, $blockedTrace] = $this->contraFixture($doc, 'return_blocked');
        try {
            $blockedService->reviewDraft($blockedRequest, self::TRANSFER, 3, 'return', 'Reopen after posting.');
            $this->fail('Posted contra transfer was allowed to return to draft.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('not confirmed', $error->getMessage());
            $this->assertSame([], $blockedTrace->writes);
        }

        [$regService, $regRequest, $regTrace] = $this->contraFixture($doc, 'register');
        $register = $regService->register($regRequest, '2026-12-01', '2026-12-31');
        $this->assertSame(['accounting.contra.view', 'accounting.contra.view'], $regTrace->abilities);
        $this->assertSame(1, $register['active_transfers']);
        $this->assertSame('300.50', $register['total_transferred_bdt']);
        $this->assertSame('0.00', $register['combined_liquidity_impact_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_post_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('accounting.contra.post')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(ContraTransferService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new ContraTransferController)->postTransfer(new Request([], ['expected_version' => 'invalid']), 'bad-key');
    }

    private function approvedTransfer(): ContraTransferDocument
    {
        return ContraTransferDocument::draft(
            self::TRANSFER,
            101,
            102,
            '2026-12-11',
            '300.50',
            'Cash deposit slip #CD-01',
            9,
        )->submit(8, 1)->approve(11, 2);
    }

    /**
     * @return array{ContraTransferService, Request, \stdClass}
     */
    private function contraFixture(ContraTransferDocument $approvedDoc, string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
        $draftDoc = ContraTransferDocument::draft(
            self::TRANSFER,
            101,
            102,
            '2026-12-11',
            '300.50',
            'Cash deposit slip #CD-01',
            9,
        );
        $activeDoc = in_array($mode, ['create_fresh', 'create_replay', 'revise'], true)
            ? $draftDoc
            : $approvedDoc;
        $snapshot = $activeDoc->snapshot();

        $postingHash = hash('sha256', json_encode([
            'contra_transfer_posting',
            self::TRANSFER,
            3,
            $approvedDoc->workflow->contentHash,
            self::ENTRY,
            '2026-12-11',
            101,
            102,
            '300.50',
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
            $mode, $trace, $activeDoc, $snapshot, $postingHash
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "journal_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                return [(object) ['id' => 901]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                if ($mode === 'register') {
                    return [
                        (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash in Hand'],
                        (object) ['id' => 102, 'code' => 'SYN-BANK', 'name' => 'Bank Account'],
                    ];
                }
                $destClass = $mode === 'post_non_asset' ? 'liabilities' : 'assets';
                $destKind = $mode === 'post_group_account' ? 'group' : 'ledger';

                return [
                    (object) ['id' => 101, 'classification' => 'assets', 'kind' => 'ledger'],
                    (object) ['id' => 102, 'classification' => $destClass, 'kind' => $destKind],
                ];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $mode === 'post_locked_period'
                    ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']]
                    : [];
            }
            if (str_contains($sql, 'from "contra_transfer_postings"')) {
                if (str_contains($sql, 'inner join "contra_transfer_drafts"')) {
                    return [(object) [
                        'transfer_key' => self::TRANSFER,
                        'source_account_id' => 101,
                        'destination_account_id' => 102,
                        'journal_entry_id' => 901,
                        'amount_bdt' => '300.50',
                        'posting_date' => '2026-12-11',
                        'reference_note' => 'Cash deposit slip #CD-01',
                    ]];
                }

                return in_array($mode, ['post_replay', 'post_reversed_replay', 'return_blocked'], true)
                    ? [(object) [
                        'journal_entry_id' => 901,
                        'posting_hash' => $postingHash,
                        'posting_date' => '2026-12-11',
                    ]]
                    : [];
            }
            if (str_contains($sql, 'from "contra_transfer_drafts"')) {
                return [(object) [
                    'transfer_key' => $activeDoc->transferKey,
                    'source_account_id' => $activeDoc->sourceAccountId,
                    'destination_account_id' => $activeDoc->destinationAccountId,
                    'transfer_date' => $activeDoc->transferDate,
                    'amount_bdt' => $activeDoc->amountBdt,
                    'reference_note' => $activeDoc->referenceNote,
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
            if (str_contains($sql, 'from "journal_entries"')) {
                return $mode === 'post_reversed_replay' ? [(object) ['id' => 905]] : [];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected contra SQL: '.$sql);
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

        $policy = $this->createMock(ContraTransferPostingAuthorization::class);

        return [new ContraTransferService($connection, $gate, $policy), $request, $trace];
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
