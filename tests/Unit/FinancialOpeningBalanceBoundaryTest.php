<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FinancialOpeningBalanceDocument;
use App\FinancialOpeningBalanceService;
use App\Http\FinancialOpeningBalanceController;
use App\Models\User;
use App\OpeningBalancePostingAuthorization;
use App\OrderApprovalState;
use App\PostedJournalEntry;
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
class FinancialOpeningBalanceBoundaryTest extends TestCase
{
    private const OPENING = '11111111-1111-4111-8111-111111111111';

    private const OPENING_REVERSED = '99999999-9999-4999-8999-999999999999';

    private const ENTRY = '33333333-3333-4333-8333-333333333333';

    private const LINE_1 = '22222222-2222-4222-8222-222222222221';

    private const LINE_2 = '22222222-2222-4222-8222-222222222222';

    private const LINE_3 = '22222222-2222-4222-8222-222222222223';

    private const LINE_4 = '22222222-2222-4222-8222-222222222224';

    public function test_opening_balance_posting_remains_disabled_without_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('accounting.opening-balances.post')->willReturn(Response::allow());
        $service = new FinancialOpeningBalanceService($unwiredConnection, $gate);

        try {
            $service->postOpeningBalance($request, self::OPENING, 3, self::ENTRY);
            $this->fail('Opening balance posted without OpeningBalancePostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_opening_balance_posting_writes_balanced_gl_with_null_subledgers_and_replays(): void
    {
        $doc = $this->approvedOpeningBalance();
        [$service, $request, $trace] = $this->openingFixture($doc, 'post_fresh');
        $result = $service->postOpeningBalance($request, self::OPENING, 3, self::ENTRY);

        $this->assertFalse($result['replayed']);
        $this->assertSame('FY2026-2027', $result['fiscal_year_code']);
        $this->assertSame('2026-07-01', $result['effective_date']);
        $this->assertSame('961', $result['journal_entry_id']);
        $this->assertSame('25000.00', $result['balanced_total_bdt']);
        $this->assertSame(['accounting.opening-balances.post', 'accounting.opening-balances.post'], $trace->abilities);
        $this->assertSame([], $trace->unexpected);
        $this->assertCount(3, $trace->writes);
        $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
        $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
        $this->assertStringContainsString('insert into "financial_opening_balance_postings"', $trace->writes[2]);
        $this->assertJournalLinesHaveNullSubledgers($trace->journalLineBindings, [
            ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '15000.00'],
            ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '10000.00'],
            ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '5000.00'],
            ['account_id' => 301, 'side' => 'credit', 'amount_bdt' => '20000.00'],
        ]);

        [$replayService, $replayReq, $replayTrace] = $this->openingFixture($doc, 'post_replay');
        $replay = $replayService->postOpeningBalance($replayReq, self::OPENING, 3, self::ENTRY);
        $this->assertTrue($replay['replayed']);
        $this->assertSame('961', $replay['journal_entry_id']);
        $this->assertSame([], $replayTrace->writes);
    }

    public function test_posting_rejects_locked_period_group_account_duplicate_fiscal_year_and_reversed_replay(): void
    {
        $doc = $this->approvedOpeningBalance();

        foreach ([
            'post_locked_period',
            'post_group_account',
            'post_duplicate_fiscal_year',
            'post_reversed_replay',
        ] as $mode) {
            [$service, $request, $trace] = $this->openingFixture($doc, $mode);

            $rejected = false;
            try {
                $service->postOpeningBalance($request, self::OPENING, 3, self::ENTRY);
            } catch (DomainException) {
                $rejected = true;
            }

            $this->assertTrue($rejected, 'Expected DomainException for mode: '.$mode);
            $this->assertSame(['accounting.opening-balances.post', 'accounting.opening-balances.post'], $trace->abilities);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_draft_create_revise_blocked_return_and_reconciliation(): void
    {
        $doc = $this->approvedOpeningBalance();

        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->openingFixture($doc, $mode);
            $result = $service->createDraft(
                request: $request,
                openingKey: self::OPENING,
                effectiveDate: '2026-07-01',
                reference: 'CUTOVER-FY26-27',
                cutoverNote: 'Initial COA cutover trial balance',
                lines: $doc->lines,
            );

            $this->assertSame(['accounting.opening-balances.create', 'accounting.opening-balances.create'], $trace->abilities);
            $this->assertSame($mode === 'create_replay', $result['replayed']);
            $this->assertSame('FY2026-2027', $result['fiscal_year_code']);
            $this->assertSame('25000.00', $result['balanced_total_bdt']);
        }

        [$reviseService, $reviseReq, $reviseTrace] = $this->openingFixture($doc, 'revise');
        $revised = $reviseService->reviseDraft(
            request: $reviseReq,
            openingKey: self::OPENING,
            expectedVersion: 1,
            effectiveDate: '2026-07-01',
            reference: 'CUTOVER-FY26-27-REV',
            cutoverNote: 'Revised cutover note',
            lines: [
                ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '16000.00', 'note' => 'Cash in hand'],
                ['line_key' => self::LINE_2, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '10000.00', 'note' => 'Opening stock GL control'],
                ['line_key' => self::LINE_3, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '6000.00', 'note' => 'Trade payables control'],
                ['line_key' => self::LINE_4, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '20000.00', 'note' => 'Owner equity'],
            ],
        );
        $this->assertSame(['accounting.opening-balances.edit', 'accounting.opening-balances.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame('26000.00', $revised->balancedTotalBdt);

        [$blockedService, $blockedReq, $blockedTrace] = $this->openingFixture($doc, 'return_blocked');
        try {
            $blockedService->reviewDraft($blockedReq, self::OPENING, 3, 'return', 'Attempt return after GL post');
            $this->fail('Posted opening balance was allowed to return to draft.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Posted opening balance', $error->getMessage());
            $this->assertSame([], $blockedTrace->writes);
        }

        [$recService, $recReq, $recTrace] = $this->openingFixture($doc, 'register');
        $reconciliation = $recService->reconciliation($recReq, 'FY2026-2027');
        $this->assertSame(['accounting.opening-balances.view', 'accounting.opening-balances.view'], $recTrace->abilities);
        $this->assertSame('FY2026-2027', $reconciliation['fiscal_year_code']);
        $this->assertSame(2, $reconciliation['total_batches']);
        $this->assertSame(1, $reconciliation['active_batches']);
        $this->assertSame(1, $reconciliation['reversed_batches']);
        $this->assertSame('25000.00', $reconciliation['total_debit_bdt']);
        $this->assertSame('25000.00', $reconciliation['total_credit_bdt']);
        $this->assertTrue($reconciliation['is_balanced']);
        $this->assertSame(['debit_bdt' => '25000.00', 'credit_bdt' => '0.00'], $reconciliation['class_totals']['assets']);
        $this->assertSame(['debit_bdt' => '0.00', 'credit_bdt' => '5000.00'], $reconciliation['class_totals']['liabilities']);
        $this->assertSame(['debit_bdt' => '0.00', 'credit_bdt' => '20000.00'], $reconciliation['class_totals']['equity']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_post_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('accounting.opening-balances.post')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(FinancialOpeningBalanceService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new FinancialOpeningBalanceController)->postOpeningBalance(new Request([], ['expected_version' => 'invalid']), 'bad-key');
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<array{account_id: int, side: string, amount_bdt: string}>  $expectedLines
     */
    private function assertJournalLinesHaveNullSubledgers(array $bindings, array $expectedLines): void
    {
        $this->assertCount(count($expectedLines) * 9, $bindings);
        foreach ($expectedLines as $index => $expected) {
            $offset = $index * 9;
            $this->assertSame($expected['account_id'], $bindings[$offset]);
            $this->assertSame($expected['amount_bdt'], $bindings[$offset + 1]);
            $this->assertNull($bindings[$offset + 2], 'bill_key must stay null on opening balances.');
            $this->assertNull($bindings[$offset + 3], 'customer_id must stay null on opening balances.');
            $this->assertNull($bindings[$offset + 4], 'invoice_key must stay null on opening balances.');
            $this->assertIsInt($bindings[$offset + 5]);
            $this->assertGreaterThanOrEqual(1, $bindings[$offset + 5]);
            $this->assertSame($index + 1, $bindings[$offset + 6]);
            $this->assertSame($expected['side'], $bindings[$offset + 7]);
            $this->assertNull($bindings[$offset + 8], 'supplier_id must stay null on opening balances.');
        }
    }

    private function approvedOpeningBalance(): FinancialOpeningBalanceDocument
    {
        return FinancialOpeningBalanceDocument::draft(
            creatorId: 9,
            openingKey: self::OPENING,
            effectiveDate: '2026-07-01',
            reference: 'CUTOVER-FY26-27',
            cutoverNote: 'Initial COA cutover trial balance',
            lines: [
                ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '15000.00', 'note' => 'Cash in hand'],
                ['line_key' => self::LINE_2, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '10000.00', 'note' => 'Opening stock GL control'],
                ['line_key' => self::LINE_3, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '5000.00', 'note' => 'Trade payables control'],
                ['line_key' => self::LINE_4, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '20000.00', 'note' => 'Owner equity'],
            ],
        )->submit(8, 1)->approve(11, 2);
    }

    /**
     * @return array{FinancialOpeningBalanceService, Request, \stdClass}
     */
    private function openingFixture(FinancialOpeningBalanceDocument $approvedDoc, string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => [], 'journalLineBindings' => []];
        $draftDoc = FinancialOpeningBalanceDocument::draft(
            creatorId: 9,
            openingKey: $approvedDoc->openingKey,
            effectiveDate: $approvedDoc->effectiveDate,
            reference: $approvedDoc->reference,
            cutoverNote: $approvedDoc->cutoverNote,
            lines: $approvedDoc->lines,
        );
        $currentDoc = in_array($mode, ['create_fresh', 'create_replay', 'revise'], true)
            ? $draftDoc
            : $approvedDoc;
        $snapshot = $currentDoc->snapshot();
        $workflowSnapshot = $snapshot['workflow'];

        $rawLines = [];
        foreach ($currentDoc->lines as $line) {
            $rawLines[] = [
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount_bdt' => $line['amount_bdt'],
            ];
        }
        $validatedEntry = PostedJournalEntry::posting(
            1,
            self::ENTRY,
            'opening_balance',
            $currentDoc->openingKey,
            $currentDoc->effectiveDate,
            9,
            $rawLines,
        );
        $postingHash = hash('sha256', json_encode([
            'financial_opening_balance_posting',
            $currentDoc->openingKey,
            $currentDoc->workflow->version,
            $currentDoc->workflow->contentHash,
            self::ENTRY,
            $currentDoc->effectiveDate,
            $currentDoc->fiscalYearCode,
            $currentDoc->balancedTotalBdt,
            $validatedEntry->fingerprint(),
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
            $mode, $trace, $currentDoc, $workflowSnapshot, $postingHash
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "journal_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                return [(object) ['id' => 961]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                if ($mode === 'register') {
                    return [
                        (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash in Hand', 'classification' => 'assets'],
                        (object) ['id' => 102, 'code' => 'SYN-INV', 'name' => 'Inventory Control', 'classification' => 'assets'],
                        (object) ['id' => 201, 'code' => 'SYN-AP', 'name' => 'Accounts Payable', 'classification' => 'liabilities'],
                        (object) ['id' => 301, 'code' => 'SYN-EQ', 'name' => 'Owner Equity', 'classification' => 'equity'],
                    ];
                }

                $kind201 = $mode === 'post_group_account' ? 'group' : 'ledger';

                return [
                    (object) ['id' => 101, 'classification' => 'assets', 'kind' => 'ledger'],
                    (object) ['id' => 102, 'classification' => 'assets', 'kind' => 'ledger'],
                    (object) ['id' => 201, 'classification' => 'liabilities', 'kind' => $kind201],
                    (object) ['id' => 301, 'classification' => 'equity', 'kind' => 'ledger'],
                ];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $mode === 'post_locked_period'
                    ? [(object) ['start_date' => '2026-07-01', 'end_date' => '2026-07-31']]
                    : [];
            }
            if (str_contains($sql, 'from "financial_opening_balance_postings"')) {
                if (str_contains($sql, 'inner join "financial_opening_balance_drafts"')) {
                    return [
                        (object) [
                            'opening_key' => self::OPENING,
                            'effective_date' => '2026-07-01',
                            'journal_entry_id' => 961,
                            'balanced_total_bdt' => '25000.00',
                            'reference' => 'CUTOVER-FY26-27',
                            'cutover_note' => 'Initial COA cutover trial balance',
                        ],
                        (object) [
                            'opening_key' => self::OPENING_REVERSED,
                            'effective_date' => '2026-07-01',
                            'journal_entry_id' => 962,
                            'balanced_total_bdt' => '3000.00',
                            'reference' => 'CUTOVER-REV',
                            'cutover_note' => 'Reversed cutover excluded from active totals',
                        ],
                    ];
                }

                if (str_contains($sql, '"fiscal_year_code"')) {
                    return $mode === 'post_duplicate_fiscal_year'
                        ? [(object) ['opening_key' => '88888888-8888-4888-8888-888888888888', 'journal_entry_id' => 960]]
                        : [];
                }

                return in_array($mode, ['post_replay', 'post_reversed_replay', 'return_blocked'], true)
                    ? [(object) [
                        'opening_key' => $currentDoc->openingKey,
                        'journal_entry_id' => 961,
                        'posting_hash' => $postingHash,
                        'effective_date' => '2026-07-01',
                    ]]
                    : [];
            }
            if (str_contains($sql, 'from "financial_opening_balance_drafts"')) {
                return [(object) [
                    'opening_key' => $currentDoc->openingKey,
                    'effective_date' => $currentDoc->effectiveDate,
                    'fiscal_year_code' => $currentDoc->fiscalYearCode,
                    'reference' => $currentDoc->reference,
                    'cutover_note' => $currentDoc->cutoverNote,
                    'balanced_total_bdt' => $currentDoc->balancedTotalBdt,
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
            if (str_contains($sql, 'from "financial_opening_balance_draft_lines"')) {
                if ($mode === 'register') {
                    return [
                        (object) ['opening_key' => self::OPENING, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '15000.00', 'note' => 'Cash in hand'],
                        (object) ['opening_key' => self::OPENING, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '10000.00', 'note' => 'Opening stock GL control'],
                        (object) ['opening_key' => self::OPENING, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '5000.00', 'note' => 'Trade payables control'],
                        (object) ['opening_key' => self::OPENING, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '20000.00', 'note' => 'Owner equity'],
                        (object) ['opening_key' => self::OPENING_REVERSED, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '3000.00', 'note' => 'Reversed cash'],
                        (object) ['opening_key' => self::OPENING_REVERSED, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '3000.00', 'note' => 'Reversed equity'],
                    ];
                }

                $rows = [];
                foreach ($currentDoc->lines as $line) {
                    $rows[] = (object) $line;
                }

                return $rows;
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if ($mode === 'register') {
                    return [(object) ['reverses_entry_id' => 962]];
                }

                return $mode === 'post_reversed_replay' ? [(object) ['id' => 969]] : [];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected opening balance SQL: '.$sql);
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
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings = []) use ($trace): bool {
            $trace->writes[] = $sql;
            if (str_contains($sql, 'insert into "journal_entry_lines"')) {
                $trace->journalLineBindings = $bindings;
            }

            return true;
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createMock(OpeningBalancePostingAuthorization::class);

        return [new FinancialOpeningBalanceService($connection, $gate, $policy), $request, $trace];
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
