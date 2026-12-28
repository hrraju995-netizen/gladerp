<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CashVoucherDocument;
use App\CashVoucherKind;
use App\CashVoucherPostingAuthorization;
use App\CashVoucherService;
use App\Http\CashVoucherController;
use App\Models\User;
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
class CashVoucherBoundaryTest extends TestCase
{
    private const VOUCHER_CREDIT = '11111111-1111-4111-8111-111111111111';

    private const VOUCHER_DEBIT = '22222222-2222-4222-8222-222222222222';

    private const ENTRY_CREDIT = '33333333-3333-4333-8333-333333333333';

    private const ENTRY_DEBIT = '44444444-4444-4444-8444-444444444444';

    private const LINE_1 = '55555555-5555-4555-8555-555555555551';

    private const LINE_2 = '55555555-5555-4555-8555-555555555552';

    public function test_cash_voucher_posting_remains_disabled_without_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('accounting.vouchers.post')->willReturn(Response::allow());
        $service = new CashVoucherService($unwiredConnection, $gate);

        try {
            $service->postVoucher($request, self::VOUCHER_CREDIT, 3, self::ENTRY_CREDIT, '2026-12-11');
            $this->fail('Cash voucher posted without CashVoucherPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_credit_and_debit_voucher_posting_writes_balanced_gl_with_null_subledgers_and_replays(): void
    {
        $creditDoc = $this->approvedCreditVoucher();
        [$creditService, $creditReq, $creditTrace] = $this->voucherFixture($creditDoc, 'post_fresh');
        $creditResult = $creditService->postVoucher($creditReq, self::VOUCHER_CREDIT, 3, self::ENTRY_CREDIT, '2026-12-11');

        $this->assertFalse($creditResult['replayed']);
        $this->assertSame('credit_voucher', $creditResult['kind']);
        $this->assertSame('951', $creditResult['journal_entry_id']);
        $this->assertSame('1000.00', $creditResult['total_amount_bdt']);
        $this->assertSame(['accounting.vouchers.post', 'accounting.vouchers.post'], $creditTrace->abilities);
        $this->assertSame([], $creditTrace->unexpected);
        $this->assertCount(3, $creditTrace->writes);
        $this->assertStringContainsString('insert into "journal_entries"', $creditTrace->writes[0]);
        $this->assertStringContainsString('insert into "journal_entry_lines"', $creditTrace->writes[1]);
        $this->assertStringContainsString('insert into "cash_voucher_postings"', $creditTrace->writes[2]);
        $this->assertJournalLinesHaveNullSubledgers($creditTrace->journalLineBindings, [
            ['account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00'],
            ['account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
        ]);

        $debitDoc = $this->approvedDebitVoucher();
        [$debitService, $debitReq, $debitTrace] = $this->voucherFixture($debitDoc, 'post_fresh_debit', self::ENTRY_DEBIT);
        $debitResult = $debitService->postVoucher($debitReq, self::VOUCHER_DEBIT, 3, self::ENTRY_DEBIT, '2026-12-11');

        $this->assertFalse($debitResult['replayed']);
        $this->assertSame('debit_voucher', $debitResult['kind']);
        $this->assertSame('250.50', $debitResult['total_amount_bdt']);
        $this->assertJournalLinesHaveNullSubledgers($debitTrace->journalLineBindings, [
            ['account_id' => 501, 'side' => 'debit', 'amount_bdt' => '200.00'],
            ['account_id' => 502, 'side' => 'debit', 'amount_bdt' => '50.50'],
            ['account_id' => 101, 'side' => 'credit', 'amount_bdt' => '250.50'],
        ]);

        [$replayService, $replayReq, $replayTrace] = $this->voucherFixture($creditDoc, 'post_replay');
        $replayResult = $replayService->postVoucher($replayReq, self::VOUCHER_CREDIT, 3, self::ENTRY_CREDIT, '2026-12-11');
        $this->assertTrue($replayResult['replayed']);
        $this->assertSame('951', $replayResult['journal_entry_id']);
        $this->assertSame([], $replayTrace->writes);
    }

    public function test_posting_rejects_locked_period_non_asset_cash_account_group_account_and_reversed_replay(): void
    {
        $creditDoc = $this->approvedCreditVoucher();

        foreach ([
            'post_locked_period',
            'post_non_asset_cash',
            'post_group_counter',
            'post_reversed_replay',
        ] as $mode) {
            [$service, $request, $trace] = $this->voucherFixture($creditDoc, $mode);

            $rejected = false;
            try {
                $service->postVoucher($request, self::VOUCHER_CREDIT, 3, self::ENTRY_CREDIT, '2026-12-11');
            } catch (DomainException) {
                $rejected = true;
            }

            $this->assertTrue($rejected, 'Expected DomainException for mode: '.$mode);
            $this->assertSame(['accounting.vouchers.post', 'accounting.vouchers.post'], $trace->abilities);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_draft_create_revise_blocked_return_and_register(): void
    {
        $creditDoc = $this->approvedCreditVoucher();

        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->voucherFixture($creditDoc, $mode);
            $result = $service->createDraft(
                request: $request,
                voucherKey: self::VOUCHER_CREDIT,
                kind: CashVoucherKind::CreditVoucher,
                voucherDate: '2026-12-11',
                cashBankAccountId: 101,
                payeeOrPayer: 'Synthetic Sundry Payer',
                reference: 'CRV-2026-001',
                narration: 'Cash receipt against miscellaneous income',
                lines: [['line_key' => self::LINE_1, 'account_id' => 401, 'amount_bdt' => '1000.00', 'memo' => null]],
            );

            $this->assertSame(['accounting.vouchers.create', 'accounting.vouchers.create'], $trace->abilities);
            $this->assertSame($mode === 'create_replay', $result['replayed']);
            $this->assertSame('1000.00', $result['total_amount_bdt']);
        }

        [$reviseService, $reviseReq, $reviseTrace] = $this->voucherFixture($creditDoc, 'revise');
        $revised = $reviseService->reviseDraft(
            request: $reviseReq,
            voucherKey: self::VOUCHER_CREDIT,
            expectedVersion: 1,
            kind: CashVoucherKind::CreditVoucher,
            voucherDate: '2026-12-11',
            cashBankAccountId: 101,
            payeeOrPayer: 'Synthetic Sundry Payer',
            reference: 'CRV-2026-001',
            narration: 'Updated receipt narration',
            lines: [['line_key' => self::LINE_1, 'account_id' => 401, 'amount_bdt' => '1250.00', 'memo' => null]],
        );
        $this->assertSame(['accounting.vouchers.edit', 'accounting.vouchers.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame('1250.00', $revised->totalAmountBdt);

        [$blockedService, $blockedReq, $blockedTrace] = $this->voucherFixture($creditDoc, 'return_blocked');
        try {
            $blockedService->reviewDraft($blockedReq, self::VOUCHER_CREDIT, 3, 'return', 'Attempt return after GL post');
            $this->fail('Posted cash voucher was allowed to return to draft.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Posted cash voucher', $error->getMessage());
            $this->assertSame([], $blockedTrace->writes);
        }

        [$regService, $regReq, $regTrace] = $this->voucherFixture($creditDoc, 'register');
        $register = $regService->register($regReq, '2026-12-01', '2026-12-31');
        $this->assertSame(['accounting.vouchers.view', 'accounting.vouchers.view'], $regTrace->abilities);
        $this->assertSame(3, $register['total_vouchers']);
        $this->assertSame(2, $register['active_vouchers']);
        $this->assertSame(1, $register['reversed_vouchers']);
        $this->assertSame('1000.00', $register['total_receipts_bdt']);
        $this->assertSame('250.50', $register['total_payments_bdt']);
        $this->assertSame('749.50', $register['net_cash_flow_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_post_permission_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('accounting.vouchers.post')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(CashVoucherService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new CashVoucherController)->postVoucher(new Request([], ['expected_version' => 'invalid']), 'bad-key');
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
            $this->assertNull($bindings[$offset + 2], 'bill_key must stay null on cash vouchers.');
            $this->assertNull($bindings[$offset + 3], 'customer_id must stay null on cash vouchers.');
            $this->assertNull($bindings[$offset + 4], 'invoice_key must stay null on cash vouchers.');
            $this->assertIsInt($bindings[$offset + 5]);
            $this->assertGreaterThanOrEqual(1, $bindings[$offset + 5]);
            $this->assertSame($index + 1, $bindings[$offset + 6]);
            $this->assertSame($expected['side'], $bindings[$offset + 7]);
            $this->assertNull($bindings[$offset + 8], 'supplier_id must stay null on cash vouchers.');
        }
    }

    private function approvedCreditVoucher(): CashVoucherDocument
    {
        return CashVoucherDocument::draft(
            creatorId: 9,
            voucherKey: self::VOUCHER_CREDIT,
            kind: CashVoucherKind::CreditVoucher,
            voucherDate: '2026-12-11',
            cashBankAccountId: 101,
            payeeOrPayer: 'Synthetic Sundry Payer',
            reference: 'CRV-2026-001',
            narration: 'Cash receipt against miscellaneous income',
            lines: [
                [
                    'line_key' => self::LINE_1,
                    'account_id' => 401,
                    'amount_bdt' => '1000.00',
                    'memo' => null,
                ],
            ],
        )->submit(8, 1)->approve(11, 2);
    }

    private function approvedDebitVoucher(): CashVoucherDocument
    {
        return CashVoucherDocument::draft(
            creatorId: 9,
            voucherKey: self::VOUCHER_DEBIT,
            kind: CashVoucherKind::DebitVoucher,
            voucherDate: '2026-12-11',
            cashBankAccountId: 101,
            payeeOrPayer: 'Synthetic Utility Desk',
            reference: null,
            narration: 'Petty cash office expense payment',
            lines: [
                [
                    'line_key' => self::LINE_1,
                    'account_id' => 501,
                    'amount_bdt' => '200.00',
                    'memo' => 'Courier dispatch',
                ],
                [
                    'line_key' => self::LINE_2,
                    'account_id' => 502,
                    'amount_bdt' => '50.50',
                    'memo' => 'Stationery',
                ],
            ],
        )->submit(8, 1)->approve(11, 2);
    }

    /**
     * @return array{CashVoucherService, Request, \stdClass}
     */
    private function voucherFixture(
        CashVoucherDocument $activeDoc,
        string $mode,
        string $entryKey = self::ENTRY_CREDIT,
    ): array {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => [], 'journalLineBindings' => []];
        $draftDoc = CashVoucherDocument::draft(
            creatorId: 9,
            voucherKey: $activeDoc->voucherKey,
            kind: $activeDoc->kind,
            voucherDate: $activeDoc->voucherDate,
            cashBankAccountId: $activeDoc->cashBankAccountId,
            payeeOrPayer: $activeDoc->payeeOrPayer,
            reference: $activeDoc->reference,
            narration: $activeDoc->narration,
            lines: $activeDoc->lines,
        );
        $currentDoc = in_array($mode, ['create_fresh', 'create_replay', 'revise'], true)
            ? $draftDoc
            : $activeDoc;
        $snapshot = $currentDoc->snapshot();
        $workflowSnapshot = $snapshot['workflow'];

        $rawLines = [];
        foreach ($currentDoc->lines as $line) {
            $rawLines[] = [
                'account_id' => $line['account_id'],
                'side' => $currentDoc->kind->counterSide(),
                'amount_bdt' => $line['amount_bdt'],
            ];
        }
        $rawLines[] = [
            'account_id' => $currentDoc->cashBankAccountId,
            'side' => $currentDoc->kind->cashSide(),
            'amount_bdt' => $currentDoc->totalAmountBdt,
        ];
        $validatedEntry = PostedJournalEntry::posting(
            1,
            $entryKey,
            'cash_voucher',
            $currentDoc->voucherKey,
            '2026-12-11',
            9,
            $rawLines,
        );
        $postingHash = hash('sha256', json_encode([
            'cash_voucher_posting',
            $currentDoc->voucherKey,
            $currentDoc->workflow->version,
            $currentDoc->workflow->contentHash,
            $entryKey,
            '2026-12-11',
            $currentDoc->kind->value,
            $currentDoc->cashBankAccountId,
            $currentDoc->totalAmountBdt,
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

                return [(object) ['id' => 951]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                if ($mode === 'register') {
                    return [
                        (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash in Hand'],
                    ];
                }
                $cashClass = $mode === 'post_non_asset_cash' ? 'liabilities' : 'assets';
                $counterKind = $mode === 'post_group_counter' ? 'group' : 'ledger';

                $accounts = [
                    (object) ['id' => 101, 'classification' => $cashClass, 'kind' => 'ledger'],
                ];
                foreach ($currentDoc->lines as $line) {
                    $accounts[] = (object) [
                        'id' => $line['account_id'],
                        'classification' => $currentDoc->kind === CashVoucherKind::CreditVoucher ? 'income' : 'expenses',
                        'kind' => $counterKind,
                    ];
                }

                return $accounts;
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $mode === 'post_locked_period'
                    ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']]
                    : [];
            }
            if (str_contains($sql, 'from "cash_voucher_postings"')) {
                if (str_contains($sql, 'inner join "cash_voucher_drafts"')) {
                    return [
                        (object) [
                            'voucher_key' => self::VOUCHER_CREDIT,
                            'kind' => 'credit_voucher',
                            'cash_bank_account_id' => 101,
                            'journal_entry_id' => 951,
                            'total_amount_bdt' => '1000.00',
                            'posting_date' => '2026-12-11',
                            'payee_or_payer' => 'Synthetic Sundry Payer',
                            'reference' => 'CRV-2026-001',
                            'narration' => 'Cash receipt against miscellaneous income',
                        ],
                        (object) [
                            'voucher_key' => self::VOUCHER_DEBIT,
                            'kind' => 'debit_voucher',
                            'cash_bank_account_id' => 101,
                            'journal_entry_id' => 952,
                            'total_amount_bdt' => '250.50',
                            'posting_date' => '2026-12-11',
                            'payee_or_payer' => 'Synthetic Utility Desk',
                            'reference' => null,
                            'narration' => 'Petty cash office expense payment',
                        ],
                        (object) [
                            'voucher_key' => '99999999-9999-4999-8999-999999999999',
                            'kind' => 'debit_voucher',
                            'cash_bank_account_id' => 101,
                            'journal_entry_id' => 953,
                            'total_amount_bdt' => '99.00',
                            'posting_date' => '2026-12-12',
                            'payee_or_payer' => 'Reversed Entry Party',
                            'reference' => 'DRV-REV-001',
                            'narration' => 'Reversed payment excluded from active totals',
                        ],
                    ];
                }

                return in_array($mode, ['post_replay', 'post_reversed_replay', 'return_blocked'], true)
                    ? [(object) [
                        'voucher_key' => $currentDoc->voucherKey,
                        'journal_entry_id' => 951,
                        'posting_hash' => $postingHash,
                        'posting_date' => '2026-12-11',
                    ]]
                    : [];
            }
            if (str_contains($sql, 'from "cash_voucher_drafts"')) {
                return [(object) [
                    'voucher_key' => $currentDoc->voucherKey,
                    'kind' => $currentDoc->kind->value,
                    'voucher_date' => $currentDoc->voucherDate,
                    'cash_bank_account_id' => $currentDoc->cashBankAccountId,
                    'payee_or_payer' => $currentDoc->payeeOrPayer,
                    'reference' => $currentDoc->reference,
                    'narration' => $currentDoc->narration,
                    'total_amount_bdt' => $currentDoc->totalAmountBdt,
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
            if (str_contains($sql, 'from "cash_voucher_draft_lines"')) {
                if ($mode === 'register') {
                    return [
                        (object) ['voucher_key' => self::VOUCHER_CREDIT],
                        (object) ['voucher_key' => self::VOUCHER_DEBIT],
                        (object) ['voucher_key' => self::VOUCHER_DEBIT],
                        (object) ['voucher_key' => '99999999-9999-4999-8999-999999999999'],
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
                    return [(object) ['reverses_entry_id' => 953]];
                }

                return $mode === 'post_reversed_replay' ? [(object) ['id' => 960]] : [];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected cash voucher SQL: '.$sql);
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

        $policy = $this->createMock(CashVoucherPostingAuthorization::class);

        return [new CashVoucherService($connection, $gate, $policy), $request, $trace];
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
