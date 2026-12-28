<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FinancialPostingAuthorization;
use App\Http\JournalVoucherController;
use App\JournalVoucherService;
use App\Models\User;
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
class JournalVoucherPersistenceBoundaryTest extends TestCase
{
    private const ENTRY_KEY = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private const REVIEW_HASH = '1111111111111111111111111111111111111111111111111111111111111111';

    public function test_manual_journal_draft_review_enforces_independent_approval_and_blocks_posted_edits(): void
    {
        foreach (['submit', 'approve', 'return', 'self_approve_blocked', 'posted_blocked'] as $mode) {
            [$service, $request, $trace] = $this->voucherFixture('review_'.$mode);
            $action = match ($mode) {
                'submit' => 'submit',
                'return' => 'return',
                default => 'approve',
            };
            $reason = $action === 'return' ? 'Verify narration before posting.' : null;
            $result = null;
            try {
                $result = $service->reviewJournalDraft($request, 12, self::REVIEW_HASH, $action, $reason);
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['self_approve_blocked', 'posted_blocked']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['accounting.journals.'.$action, 'accounting.journals.'.$action], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if (in_array($mode, ['submit', 'approve', 'return'], true)) {
                $expectedState = match ($mode) {
                    'submit' => 'submitted',
                    'approve' => 'approved',
                    'return' => 'draft',
                };
                $this->assertSame([
                    'draft_id' => '12',
                    'draft_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                    'state' => $expectedState,
                    'review_hash' => self::REVIEW_HASH,
                ], $result);
                $this->assertCount(1, $trace->writes);
                $this->assertStringContainsString('update "journal_drafts"', $trace->writes[0]);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_manual_journal_posting_enforces_policy_period_lock_idempotency_and_reversal_block(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $unwiredGate = $this->createMock(Gate::class);
        $unwiredService = new JournalVoucherService($unwiredConnection, $unwiredGate);

        try {
            $unwiredService->postApprovedJournalDraft($this->request(), 12, self::REVIEW_HASH, self::ENTRY_KEY, '2026-12-10');
            $this->fail('Manual journal posting ran without an approved posting policy.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('posting policy', $error->getMessage());
        }

        foreach (['fresh', 'replay', 'replay_reversed', 'locked_period'] as $mode) {
            [$service, $request, $trace] = $this->voucherFixture('post_'.$mode);
            $result = null;
            try {
                $result = $service->postApprovedJournalDraft($request, 12, self::REVIEW_HASH, self::ENTRY_KEY, '2026-12-10');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['locked_period', 'replay_reversed']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['accounting.journals.post', 'accounting.journals.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'fresh') {
                $this->assertSame([
                    'draft_id' => '12',
                    'journal_entry_id' => '201',
                    'balanced_total_bdt' => '4000.00',
                    'replayed' => false,
                ], $result);
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "journal_draft_postings"', $trace->writes[2]);
            } elseif ($mode === 'replay') {
                $this->assertSame([
                    'draft_id' => '12',
                    'journal_entry_id' => '201',
                    'balanced_total_bdt' => '4000.00',
                    'replayed' => true,
                ], $result);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_cash_flow_split_persistence_and_combined_report_reconcile(): void
    {
        [$allocService, $allocRequest, $allocTrace] = $this->voucherFixture('cash_flow_split');
        $entryResult = $allocService->allocateCashFlow(
            $allocRequest,
            201,
            [101, 102],
            ['operating' => '1000.50', 'investing' => '2000.00'],
        );
        $this->assertSame(['accounting.cash_flow.classify', 'accounting.cash_flow.classify'], $allocTrace->abilities);
        $this->assertSame([], $allocTrace->unexpected);
        $this->assertSame([
            'operating' => '-1000.50',
            'investing' => '-2000.00',
            'financing' => '0.00',
            'pending' => '-999.50',
        ], $entryResult['portions']);
        $this->assertCount(2, $allocTrace->writes);
        $this->assertStringContainsString('delete from "cash_flow_allocations"', $allocTrace->writes[0]);
        $this->assertStringContainsString('insert into "cash_flow_allocations"', $allocTrace->writes[1]);

        [$reportService, $reportRequest, $reportTrace] = $this->voucherFixture('cash_flow_aging_report');
        $report = $reportService->cashFlowAndAgingReport($reportRequest, [101, 102], '2026-12-11');
        $this->assertSame(['accounting.reports.view', 'accounting.reports.view'], $reportTrace->abilities);
        $this->assertSame([], $reportTrace->writes);
        $this->assertSame([], $reportTrace->unexpected);
        $this->assertSame('FY2026-2027', $report['fiscal_period']->fiscalYearCode);
        $this->assertSame('4000.00', $report['cash_flow']['outflow_bdt']);
        $this->assertSame('999.50', $report['cash_flow']['categories']['pending']['outflow_bdt']);
        $this->assertSame('1000.00', $report['payable_aging']['buckets']['0_30_bdt']);
        $this->assertSame('1000.00', $report['payable_aging']['total_outstanding_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_journal_voucher_controller_endpoint_denies_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(JournalVoucherService::class, static function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Journal voucher service must not resolve when unauthorized.');
        });

        foreach ([
            ['cashFlowAndAging', 'accounting.reports.view', []],
            ['reviewDraft', 'accounting.journals.approve', ['invalid-draft', 'approve']],
            ['postDraft', 'accounting.journals.post', ['invalid-draft']],
            ['allocateCashFlow', 'accounting.cash_flow.classify', ['invalid-entry']],
        ] as [$method, $ability, $arguments]) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with($ability)
                ->willThrowException(new AuthorizationException('Synthetic voucher denial.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);

            try {
                (new JournalVoucherController)->{$method}(new Request, ...$arguments);
                $this->fail('Unauthorized endpoint '.$method.' did not throw.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Synthetic voucher denial.', $exception->getMessage());
            }
        }

        $this->assertSame(0, $resolutions);
    }

    /** @return array{JournalVoucherService, Request, \stdClass} */
    private function voucherFixture(string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
        $snapshot = json_encode([
            'currency' => 'BDT',
            'balanced_total' => '4000.00',
            'lines' => [
                ['account_id' => '501', 'code' => 'SYN-EXP', 'name' => 'Expense', 'classification' => 'expenses', 'side' => 'debit', 'amount' => '4000.00'],
                ['account_id' => '101', 'code' => 'SYN-CASH', 'name' => 'Cash', 'classification' => 'assets', 'side' => 'credit', 'amount' => '4000.00'],
            ],
        ], JSON_THROW_ON_ERROR);
        $postingHash = hash('sha256', json_encode([
            'journal_voucher_posting', 12, self::REVIEW_HASH, self::ENTRY_KEY, '2026-12-10',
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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($mode, $trace, $snapshot, $postingHash): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "journal_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                return [(object) ['id' => 201]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $mode === 'post_locked_period'
                    ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']]
                    : [];
            }
            if (str_contains($sql, 'from "journal_drafts"')) {
                $state = match ($mode) {
                    'review_submit' => 'draft',
                    'review_approve', 'review_return', 'review_self_approve_blocked', 'review_posted_blocked' => 'submitted',
                    default => 'approved',
                };
                $submittedBy = match ($mode) {
                    'review_self_approve_blocked' => 9,
                    'review_submit' => null,
                    default => 10,
                };

                return [(object) [
                    'id' => 12,
                    'draft_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                    'created_by' => 8,
                    'review_hash' => self::REVIEW_HASH,
                    'review_snapshot' => $snapshot,
                    'state' => $state,
                    'submitted_by' => $submittedBy,
                    'approved_by' => $state === 'approved' ? 11 : null,
                ]];
            }
            if (str_contains($sql, 'from "journal_draft_postings"')) {
                if ($mode === 'review_posted_blocked') {
                    return [(object) ['journal_draft_id' => 12]];
                }

                return in_array($mode, ['post_replay', 'post_replay_reversed'], true)
                    ? [(object) ['journal_entry_id' => 201, 'posting_hash' => $postingHash]]
                    : [];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                if ($mode === 'cash_flow_aging_report' && count($bindings) > 1) {
                    return [
                        (object) ['id' => 101, 'code' => 'SYN-CASH', 'name' => 'Cash', 'classification' => 'assets'],
                        (object) ['id' => 201, 'code' => 'SYN-AP', 'name' => 'Payable', 'classification' => 'liabilities'],
                        (object) ['id' => 501, 'code' => 'SYN-EXP', 'name' => 'Expense', 'classification' => 'expenses'],
                    ];
                }
                $id = (int) $bindings[0];

                return [(object) [
                    'id' => $id,
                    'code' => match ($id) {
                        101 => 'SYN-CASH',
                        102 => 'SYN-BANK',
                        201 => 'SYN-AP',
                        default => 'SYN-EXP',
                    },
                    'name' => match ($id) {
                        101 => 'Cash',
                        102 => 'Bank',
                        201 => 'Payable',
                        default => 'Expense',
                    },
                    'classification' => match ($id) {
                        101, 102 => 'assets',
                        201 => 'liabilities',
                        default => 'expenses',
                    },
                ]];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if (str_contains($sql, '"reverses_entry_id" = ?')) {
                    return $mode === 'post_replay_reversed' ? [(object) ['id' => 202]] : [];
                }
                if ($mode === 'cash_flow_aging_report') {
                    if ($bindings === []) {
                        return [(object) ['id' => 201], (object) ['id' => 202]];
                    }

                    return [
                        (object) [
                            'id' => 201,
                            'entry_key' => '10000000-0000-4000-8000-000000000201',
                            'kind' => 'posting',
                            'reverses_entry_id' => null,
                            'reversal_reason' => null,
                            'source_type' => 'journal_voucher',
                            'source_id' => '12',
                            'posting_date' => '2026-12-10',
                            'posted_by' => 9,
                        ],
                        (object) [
                            'id' => 202,
                            'entry_key' => '10000000-0000-4000-8000-000000000202',
                            'kind' => 'posting',
                            'reverses_entry_id' => null,
                            'reversal_reason' => null,
                            'source_type' => 'supplier_bill',
                            'source_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                            'posting_date' => '2026-12-05',
                            'posted_by' => 9,
                        ],
                    ];
                }

                return [(object) [
                    'id' => 201,
                    'entry_key' => '10000000-0000-4000-8000-000000000201',
                    'kind' => 'posting',
                    'reverses_entry_id' => null,
                    'reversal_reason' => null,
                    'source_type' => 'journal_voucher',
                    'source_id' => '12',
                    'posting_date' => '2026-12-10',
                    'posted_by' => 9,
                ]];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                if ($mode === 'cash_flow_aging_report') {
                    return [
                        (object) ['journal_entry_id' => 201, 'line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '4000.00', 'supplier_id' => null, 'bill_key' => null],
                        (object) ['journal_entry_id' => 201, 'line_number' => 2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '4000.00', 'supplier_id' => null, 'bill_key' => null],
                        (object) ['journal_entry_id' => 202, 'line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null],
                        (object) ['journal_entry_id' => 202, 'line_number' => 2, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => 5, 'bill_key' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'],
                    ];
                }

                return [
                    (object) ['line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '4000.00', 'supplier_id' => null, 'bill_key' => null],
                    (object) ['line_number' => 2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '4000.00', 'supplier_id' => null, 'bill_key' => null],
                ];
            }
            if (str_contains($sql, 'from "cash_flow_allocations"')) {
                return [
                    (object) ['journal_entry_id' => 201, 'category' => 'operating', 'amount_bdt' => '1000.50'],
                    (object) ['journal_entry_id' => 201, 'category' => 'investing', 'amount_bdt' => '2000.00'],
                ];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected synthetic voucher SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('update')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('delete')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 0;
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

        $policy = $this->createMock(FinancialPostingAuthorization::class);

        return [new JournalVoucherService($connection, $gate, $policy), $request, $trace];
    }

    /** @return array<string, mixed> */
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
