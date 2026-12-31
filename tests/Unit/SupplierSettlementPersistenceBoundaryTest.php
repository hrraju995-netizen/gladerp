<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FinancialPostingAuthorization;
use App\Http\SupplierSettlementController;
use App\Models\User;
use App\OrderApprovalState;
use App\PostedJournalEntry;
use App\SupplierPaymentDocument;
use App\SupplierSettlementService;
use App\VerifiedMfaSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Mocked PostgreSQL connection only: no PDO, live SQL, environment access or migrations. */
class SupplierSettlementPersistenceBoundaryTest extends TestCase
{
    private const BILL = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const PAYMENT = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const TARGET = '11111111-1111-4111-8111-111111111111';

    private const ENTRY = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_supplier_application_locks_both_bills_checks_unused_credit_and_replays_once(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');
        foreach (['fresh', 'replay', 'conflict', 'wrong_supplier', 'same', 'unassigned', 'short', 'spent', 'applied', 'note_limit', 'locked', 'failure'] as $case) {
            [$service, $request, $trace] = $this->settlementFixture('apply_'.$case);
            try {
                $result = $service->applyDebitNote($request, self::BILL, $case === 'same' ? self::BILL : self::TARGET,
                    self::PAYMENT, self::ENTRY, '150.00', '2026-12-15');
                $this->assertContains($case, ['fresh', 'replay']);
                $this->assertSame([self::TARGET, self::BILL], $trace->locks);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case === 'fresh') {
                    $this->assertSame(['posting', 'supplier_credit_application', self::PAYMENT.':'.self::ENTRY], $trace->header);
                    $this->assertSame([201, '150.00', 'debit', 201, '150.00', self::BILL, 'credit', 5], $trace->credit);
                    $this->assertSame([self::TARGET, 5], $trace->target);
                }
            } catch (RuntimeException) {
                $this->assertNotContains($case, ['fresh', 'replay'], $case);
                $this->assertCount($case === 'failure' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['purchase.debit-notes.apply', 'purchase.debit-notes.apply'], $trace->abilities);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_supplier_refund_uses_only_unused_debit_note_credit_and_cash_or_bank(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');
        $container = new Container;
        $container->instance('config', new Repository(['business' => require dirname(__DIR__, 2).'/config/business.php']));
        Container::setInstance($container);
        foreach (['fresh', 'cash', 'replay', 'conflict', 'spent', 'applied', 'note_limit', 'wrong_note', 'no_payment', 'locked', 'bad_account', 'failure', 'late'] as $case) {
            [$service, $request, $trace] = $this->settlementFixture('refund_'.$case);
            try {
                $result = $service->refundDebitNote($request, self::BILL, self::PAYMENT, self::ENTRY,
                    $case === 'cash' ? 'cash' : 'bank', '150.00', $case === 'late' ? '2026-12-14' : '2026-12-15');
                $this->assertContains($case, ['fresh', 'cash', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame(['posting', 'supplier_credit_refund', self::PAYMENT.':'.self::ENTRY], $trace->header);
                    $this->assertSame([$case === 'cash' ? 101 : 102, '150.00', 'debit', 201, '150.00', self::BILL, 'credit', 5], $trace->credit);
                }
            } catch (RuntimeException) {
                $this->assertNotContains($case, ['fresh', 'cash', 'replay'], $case);
                $this->assertCount($case === 'failure' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['purchase.refunds.post', 'purchase.refunds.post'], $trace->abilities);
        }
    }

    private const UNDO = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_supplier_credit_reversal_requires_the_original_link_and_posts_once(): void
    {
        Carbon::setTestNow('2026-12-16 12:00:00');
        $container = new Container;
        $container->instance('config', new Repository(['business' => require dirname(__DIR__, 2).'/config/business.php']));
        Container::setInstance($container);
        foreach (['fresh', 'cash', 'replay', 'conflict', 'generic', 'mismatch', 'locked', 'early', 'future', 'tampered', 'wrong_note', 'unassigned', 'bad_account', 'failure'] as $case) {
            [$service,$request,$trace] = $this->settlementFixture('undo_'.$case);
            try {
                $date = match ($case) {
                    'early' => '2026-12-15','future' => '2026-12-17',default => '2026-12-16'
                };
                $key = match ($case) {
                    'generic' => null,'mismatch' => self::PAYMENT,default => self::ENTRY
                };
                $result = $service->reversePostedJournalEntry($request, 102, self::UNDO, $date, 'Incorrect refund.', $key, null, $case !== 'generic');
                $this->assertContains($case, ['fresh', 'cash', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame(['reversal', 102, 'Incorrect refund.', 'supplier_credit_refund', self::PAYMENT.':'.self::ENTRY], $trace->reversal);
                    $this->assertSame([$case === 'cash' ? 101 : 102, '150.00', 'credit', 201, '150.00', self::BILL, 'debit', 5], $trace->credit);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'cash', 'replay'], $case.$error->getMessage());
                $this->assertCount($case === 'failure' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['accounting.journals.reverse', 'accounting.journals.reverse'], $trace->abilities);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_supplier_application_reversal_checks_both_bills_and_dependent_credit(): void
    {
        Carbon::setTestNow('2026-12-16 12:00:00');
        foreach (['fresh', 'replay', 'wrong_supplier', 'unassigned', 'spent', 'refunded', 'wrong_route', 'generic', 'failure'] as $case) {
            [$service, $request, $trace] = $this->settlementFixture('undo_apply_'.$case);
            try {
                $result = $service->reversePostedJournalEntry($request, 102, self::UNDO, '2026-12-16', 'Incorrect application.',
                    $case === 'wrong_route' ? self::ENTRY : null, in_array($case, ['wrong_route', 'generic'], true) ? null : self::ENTRY, $case !== 'generic');
                $this->assertContains($case, ['fresh', 'replay']);
                $this->assertSame([self::TARGET, self::BILL], $trace->locks);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case === 'fresh') {
                    $this->assertSame(['reversal', 102, 'Incorrect application.', 'supplier_credit_application', self::PAYMENT.':'.self::ENTRY], $trace->reversal);
                    $this->assertSame([201, '150.00', 'credit', 201, '150.00', self::BILL, 'debit', 5], $trace->credit);
                    $this->assertSame([self::TARGET, 5], $trace->target);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'replay'], $case.$error->getMessage());
                $this->assertCount($case === 'failure' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['accounting.journals.reverse', 'accounting.journals.reverse'], $trace->abilities);
        }
    }

    public function test_bill_posting_remains_disabled_without_policy_and_posts_or_replays_atomically_with_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $unwiredGate = $this->createStub(Gate::class);
        $unwiredService = new SupplierSettlementService($unwiredConnection, $unwiredGate);

        try {
            $unwiredService->postSupplierBill($this->request(), self::BILL, self::ENTRY, '2026-12-10');
            $this->fail('Bill posting ran without an approved COA mapping policy.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('COA mapping', $error->getMessage());
        }

        foreach (['fresh', 'replay', 'replay_reversed', 'locked_period', 'unfinalized_payable', 'wrong_inventory_class', 'wrong_inventory_code', 'wrong_payable_code'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture('bill_post_'.$mode);
            $result = null;
            try {
                $result = $service->postSupplierBill($request, self::BILL, self::ENTRY, '2026-12-10');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['unfinalized_payable', 'replay_reversed', 'locked_period', 'wrong_inventory_class', 'wrong_inventory_code', 'wrong_payable_code']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['purchase.bills.post', 'purchase.bills.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'fresh') {
                $this->assertSame([
                    'bill_key' => self::BILL,
                    'journal_entry_id' => '101',
                    'payable_bdt' => '1000.00',
                    'replayed' => false,
                ], $result);
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "supplier_bill_postings"', $trace->writes[2]);
            } elseif ($mode === 'replay') {
                $this->assertSame([
                    'bill_key' => self::BILL,
                    'journal_entry_id' => '101',
                    'payable_bdt' => '1000.00',
                    'replayed' => true,
                ], $result);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_payment_draft_creation_revision_and_review_enforce_lock_order_outstanding_and_audit(): void
    {
        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture('payment_'.$mode);
            $result = $service->createPaymentDraft($request, self::PAYMENT, self::BILL, 102, '2026-12-11', '250');

            $this->assertSame(['purchase.payments.create', 'purchase.payments.create'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame([
                'payment_key' => self::PAYMENT,
                'bill_key' => self::BILL,
                'amount_bdt' => '250.00',
                'projected_outstanding_bdt' => '750.00',
                'replayed' => $mode === 'create_replay',
            ], $result);
            if ($mode === 'create_fresh') {
                $this->assertCount(2, $trace->writes);
                $this->assertStringContainsString('insert into "supplier_payment_drafts"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "supplier_payment_events"', $trace->writes[1]);
            } else {
                $this->assertCount(1, $trace->writes);
                $this->assertStringContainsString('insert into "supplier_payment_drafts"', $trace->writes[0]);
            }
        }

        [$reviseService, $reviseRequest, $reviseTrace] = $this->settlementFixture('payment_revise_fresh');
        $revised = $reviseService->revisePaymentDraft($reviseRequest, self::PAYMENT, 1, 101, '2026-12-12', '300.00');
        $this->assertSame(['purchase.payments.edit', 'purchase.payments.edit'], $reviseTrace->abilities);
        $this->assertSame([], $reviseTrace->unexpected);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame(2, $revised->workflow->version);
        $this->assertSame(101, $revised->cashBankAccountId);
        $this->assertSame('300.00', $revised->amountBdt);
        $this->assertCount(2, $reviseTrace->writes);
        $this->assertStringContainsString('update "supplier_payment_drafts"', $reviseTrace->writes[0]);
        $this->assertStringContainsString('insert into "supplier_payment_events"', $reviseTrace->writes[1]);

        foreach (['submit', 'approve', 'return', 'return_approved_blocked', 'return_posted_blocked'] as $mode) {
            [$reviewService, $reviewRequest, $reviewTrace] = $this->settlementFixture('payment_review_'.$mode);
            $action = str_starts_with($mode, 'return') ? 'return' : $mode;
            $expectedVersion = match ($mode) {
                'submit' => 1,
                'approve', 'return' => 2,
                default => 3,
            };
            $reason = $action === 'return' ? 'Check cash/bank account before approving.' : null;
            $reviewed = null;
            try {
                $reviewed = $reviewService->reviewPaymentDraft($reviewRequest, self::PAYMENT, $expectedVersion, $action, $reason);
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['return_approved_blocked', 'return_posted_blocked']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['purchase.payments.'.$action, 'purchase.payments.'.$action], $reviewTrace->abilities);
            $this->assertSame([], $reviewTrace->unexpected);
            if ($mode === 'submit') {
                $this->assertSame(OrderApprovalState::Submitted, $reviewed?->workflow->state);
                $this->assertSame(2, $reviewed?->workflow->version);
                $this->assertCount(2, $reviewTrace->writes);
            } elseif ($mode === 'approve') {
                $this->assertSame(OrderApprovalState::Approved, $reviewed?->workflow->state);
                $this->assertSame(3, $reviewed?->workflow->version);
                $this->assertCount(2, $reviewTrace->writes);
            } elseif ($mode === 'return') {
                $this->assertSame(OrderApprovalState::Draft, $reviewed?->workflow->state);
                $this->assertSame(3, $reviewed?->workflow->version);
                $this->assertCount(2, $reviewTrace->writes);
            } else {
                $this->assertNull($reviewed);
                $this->assertSame([], $reviewTrace->writes);
            }
        }
    }

    public function test_payment_posting_reduces_bill_outstanding_to_750_ignores_duplicate_retry_and_blocks_overpayment(): void
    {
        foreach (['partial_fresh', 'partial_replay', 'partial_replay_reversed', 'overpayment', 'after_debit', 'after_application', 'other_asset'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture('payment_post_'.$mode);
            $result = null;
            try {
                $result = $service->postSupplierPayment($request, self::PAYMENT, 3, self::ENTRY, '2026-12-11');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['overpayment', 'after_debit', 'after_application', 'partial_replay_reversed', 'other_asset']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['purchase.payments.post', 'purchase.payments.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'partial_fresh') {
                $this->assertSame([
                    'payment_key' => self::PAYMENT,
                    'bill_key' => self::BILL,
                    'journal_entry_id' => '102',
                    'amount_bdt' => '250.00',
                    'bill_outstanding_bdt' => '750.00',
                    'replayed' => false,
                ], $result);
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "supplier_payment_postings"', $trace->writes[2]);
            } elseif ($mode === 'partial_replay') {
                $this->assertSame([
                    'payment_key' => self::PAYMENT,
                    'bill_key' => self::BILL,
                    'journal_entry_id' => '102',
                    'amount_bdt' => '250.00',
                    'bill_outstanding_bdt' => '750.00',
                    'replayed' => true,
                ], $result);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_linked_reversal_blocks_bill_with_active_payment_and_reverses_payment_without_editing_history(): void
    {
        foreach (['payment_reverse_fresh', 'payment_reverse_replay', 'bill_reverse_blocked_by_payment', 'bill_reverse_blocked_by_note', 'bill_reverse_blocked_by_credit', 'payment_reverse_blocked_by_refund'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture($mode);
            $entryId = str_starts_with($mode, 'bill_reverse_blocked') ? 101 : 102;
            $result = null;
            try {
                $result = $service->reversePostedJournalEntry($request, $entryId, self::ENTRY, '2026-12-12', 'Correct voucher posting.');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['bill_reverse_blocked_by_payment', 'bill_reverse_blocked_by_note', 'bill_reverse_blocked_by_credit', 'payment_reverse_blocked_by_refund']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['accounting.journals.reverse', 'accounting.journals.reverse'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'payment_reverse_fresh') {
                $this->assertSame([
                    'original_entry_id' => '102',
                    'reversal_entry_id' => '103',
                    'balanced_total_bdt' => '250.00',
                    'replayed' => false,
                ], $result);
                $this->assertCount(2, $trace->writes);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
            } elseif ($mode === 'payment_reverse_replay') {
                $this->assertSame([
                    'original_entry_id' => '102',
                    'reversal_entry_id' => '103',
                    'balanced_total_bdt' => '250.00',
                    'replayed' => true,
                ], $result);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_read_only_statements_and_financial_reports_derive_reconciled_totals_from_posted_gl(): void
    {
        [$supplierService, $supplierRequest, $supplierTrace] = $this->settlementFixture('report_supplier_statement');
        $supplierStatement = $supplierService->supplierStatement($supplierRequest, 5);
        $this->assertSame(['accounting.payables.view', 'accounting.payables.view'], $supplierTrace->abilities);
        $this->assertSame([], $supplierTrace->writes);
        $this->assertSame([], $supplierTrace->unexpected);
        $this->assertSame('1000.00', $supplierStatement['total_billed_bdt']);
        $this->assertSame('250.00', $supplierStatement['total_settled_bdt']);
        $this->assertSame('750.00', $supplierStatement['closing_payable_bdt']);
        $this->assertSame('750.00', $supplierStatement['bills'][self::BILL]['outstanding_bdt']);

        [$hiddenService, $hiddenRequest, $hiddenTrace] = $this->settlementFixture('report_no_assigned_bills');
        $this->assertSame([], $hiddenService->supplierStatement($hiddenRequest, 5));
        $this->assertSame([], $hiddenTrace->writes);
        $this->assertSame([], $hiddenTrace->unexpected);

        [$accountService, $accountRequest, $accountTrace] = $this->settlementFixture('report_account_statement');
        $accountStatement = $accountService->accountStatement($accountRequest, 201);
        $this->assertSame(['accounting.ledger.view', 'accounting.ledger.view'], $accountTrace->abilities);
        $this->assertSame([], $accountTrace->writes);
        $this->assertSame([], $accountTrace->unexpected);
        $this->assertSame('250.00', $accountStatement['debit_movement_bdt']);
        $this->assertSame('1000.00', $accountStatement['credit_movement_bdt']);
        $this->assertSame('credit', $accountStatement['closing_side']);
        $this->assertSame('750.00', $accountStatement['closing_balance_bdt']);
        $this->assertSame($accountStatement['debit_movement_bdt'], $supplierStatement['control_debit_bdt']);
        $this->assertSame($accountStatement['credit_movement_bdt'], $supplierStatement['control_credit_bdt']);
        $this->assertSame($accountStatement['closing_balance_bdt'], $supplierStatement['control_balance_bdt']);
        $this->assertSame($supplierStatement['bills'][self::BILL]['outstanding_bdt'], $supplierStatement['control_balance_bdt']);

        [$reportService, $reportRequest, $reportTrace] = $this->settlementFixture('report_financial_statements');
        $statements = $reportService->financialStatements($reportRequest);
        $this->assertSame(['accounting.reports.view', 'accounting.reports.view'], $reportTrace->abilities);
        $this->assertSame([], $reportTrace->writes);
        $this->assertSame([], $reportTrace->unexpected);
        $this->assertSame('1250.00', $statements['trial_balance']['movement_debit_bdt']);
        $this->assertSame('1250.00', $statements['trial_balance']['movement_credit_bdt']);
        $this->assertSame('0.00', $statements['profit_and_loss']['total_expense_bdt']);
        $this->assertSame('0.00', $statements['profit_and_loss']['net_earnings_bdt']);
        $this->assertSame('0.00', $statements['balance_sheet']['difference_bdt']);
    }

    public function test_read_only_statements_reject_a_different_liability_account(): void
    {
        [$service, $request] = $this->settlementFixture('report_wrong_control');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Supplier statement is unavailable.');
        $service->supplierStatement($request, 5);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_settlement_controller_endpoint_denies_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(SupplierSettlementService::class, static function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Settlement service must not resolve when unauthorized.');
        });

        foreach ([
            ['applyDebitNote', 'purchase.debit-notes.apply', ['invalid', 'invalid']],
            ['refundDebitNote', 'purchase.refunds.post', ['invalid', 'invalid']],
            ['statement', 'accounting.payables.view', ['invalid-supplier']],
            ['accountStatement', 'accounting.ledger.view', ['invalid-account']],
            ['financialStatements', 'accounting.reports.view', []],
            ['postBill', 'purchase.bills.post', ['invalid-bill']],
            ['storePaymentDraft', 'purchase.payments.create', ['invalid-bill']],
            ['updatePaymentDraft', 'purchase.payments.edit', ['invalid-payment']],
            ['reviewPaymentDraft', 'purchase.payments.approve', ['invalid-payment', 'approve']],
            ['postPayment', 'purchase.payments.post', ['invalid-payment']],
            ['reverseSupplierRefund', 'accounting.journals.reverse', ['bad', 'bad']],
            ['reverseSupplierApplication', 'accounting.journals.reverse', ['bad', 'bad']],
            ['reverseJournalEntry', 'accounting.journals.reverse', ['invalid-entry']],
            ['reverseCreditApplication', 'accounting.journals.reverse', ['invalid-entry', 'invalid-application']],
        ] as [$method, $ability, $arguments]) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with($ability)
                ->willThrowException(new AuthorizationException('Synthetic settlement denial.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);

            try {
                (new SupplierSettlementController)->{$method}(new Request, ...$arguments);
                $this->fail('Unauthorized endpoint '.$method.' did not throw.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Synthetic settlement denial.', $exception->getMessage());
            }
        }

        $this->assertSame(0, $resolutions);
    }

    /** @return array{SupplierSettlementService, Request, \stdClass} */
    private function settlementFixture(string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
        $approvedBillHash = str_repeat('a', 64);
        $paymentAmount = $mode === 'payment_post_overpayment' ? '750.01' : '250.00';

        $creator = str_starts_with($mode, 'payment_create_') ? 9 : 8;
        $draftPayment = SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 102, '2026-12-11', $paymentAmount, $creator);
        $submittedPayment = $draftPayment->submit(10, 1);
        $approvedPayment = $submittedPayment->approve(12, 2);

        $storedPayment = match ($mode) {
            'payment_create_fresh', 'payment_create_replay', 'payment_revise_fresh', 'payment_review_submit' => $draftPayment,
            'payment_review_approve', 'payment_review_return' => $submittedPayment,
            default => $approvedPayment,
        };
        $paymentSnapshot = $storedPayment->snapshot();

        $billPostingHash = hash('sha256', json_encode([
            'supplier_bill_posting', self::BILL, self::ENTRY, 5, 2, 501, 201, '1000.00', '2026-12-10', $approvedBillHash,
        ], JSON_THROW_ON_ERROR));
        $paymentPostingHash = hash('sha256', json_encode([
            'supplier_payment_posting', self::PAYMENT, 3, $approvedPayment->workflow->approvedContentHash,
            self::ENTRY, self::BILL, 5, 2, 201, 102, $paymentAmount, '2026-12-11',
        ], JSON_THROW_ON_ERROR));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0, 1, 1, 1);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (
            $mode, $trace, $approvedBillHash, $billPostingHash, $paymentSnapshot, $paymentPostingHash
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_starts_with($mode, 'undo_')) {
                $application = str_starts_with($mode, 'undo_apply_');
                $original = PostedJournalEntry::posting(102, self::ENTRY, $application ? 'supplier_credit_application' : 'supplier_credit_refund', self::PAYMENT.':'.self::ENTRY, '2026-12-15', 9, [
                    $application ? ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '150.00', 'supplier_id' => 5, 'bill_key' => self::TARGET]
                        : ['account_id' => $mode === 'undo_cash' ? 101 : 102, 'side' => 'debit', 'amount_bdt' => '150.00'],
                    ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '150.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                ]);
                if (str_contains($sql, 'from "journal_entries" as "note"')) {
                    return $mode === 'undo_wrong_note' ? [] : [(object) ['id' => 100]];
                }
                if (str_contains($sql, 'from "journal_entry_lines" where')) {
                    return [(object) ($original->lines[0] + ['line_number' => 1]), (object) ($original->lines[1] + ['line_number' => 2])];
                }
                if (str_contains($sql, 'from "journal_entries"')) {
                    if (str_contains($sql, '"reverses_entry_id" = ?')) {
                        return $bindings[0] === 102 && in_array($mode, ['undo_replay', 'undo_conflict', 'undo_apply_replay'], true) ? [(object) ['id' => 103, 'posted_by' => 9, 'entry_key' => self::UNDO, 'reversal_reason' => $mode === 'undo_conflict' ? 'Other' : ($application ? 'Incorrect application.' : 'Incorrect refund.'), 'posting_date' => '2026-12-16', 'balanced_total_bdt' => '150.00']] : [];
                    }

                    return [(object) ['id' => 102, 'kind' => 'posting', 'source_type' => $original->sourceType, 'entry_key' => self::ENTRY, 'source_id' => $original->sourceId, 'posting_date' => '2026-12-15', 'posted_by' => 9, 'balanced_total_bdt' => '150.00', 'request_hash' => $mode === 'undo_tampered' ? 'bad' : $original->fingerprint()]];
                }
                if ($mode === 'undo_unassigned' && str_contains($sql, 'from "warehouse_assignments"')) {
                    return [];
                }
                if (str_contains($sql, 'from "ledger_accounts"')) {
                    return [(object) ['id' => $bindings[0], 'code' => $mode === 'undo_bad_account' ? '9999' : ($bindings[0] === 101 ? '1110' : '1120'), 'classification' => 'assets']];
                }
                if (str_contains($sql, 'insert into "journal_entries"')) {
                    $trace->reversal = array_slice($bindings, 1, 5);
                }
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "sc"')) {
                if (str_starts_with($mode, 'undo_apply_') && in_array(self::TARGET, $bindings, true)) {
                    if (in_array('supplier_credit_application', $bindings, true)) {
                        return [(object) ['bill_key' => self::TARGET, 'amount' => $mode === 'undo_apply_spent' ? '-149.99' : '-150.00']];
                    }

                    return $mode === 'undo_apply_refunded' ? [(object) ['bill_key' => self::TARGET, 'amount' => '0.01']] : [];
                }
                if (in_array('supplier_credit_application', $bindings, true) && in_array($mode, ['payment_post_after_application', 'bill_reverse_blocked_by_credit'], true)) {
                    return [(object) ['bill_key' => self::BILL, 'amount' => '-800.00']];
                }
                if ($mode === 'payment_reverse_blocked_by_refund' && in_array('supplier_credit_refund', $bindings, true)) {
                    return [(object) ['bill_key' => self::BILL, 'amount' => '50.00']];
                }

                return [];
            }
            if (str_starts_with($mode, 'refund_') || str_starts_with($mode, 'apply_')) {
                if (str_contains($sql, 'from "ledger_accounts"')) {
                    return [(object) ['id' => $bindings[0] === '1110' ? 101 : 102, 'classification' => $mode === 'refund_bad_account' ? 'income' : 'assets']];
                }
                if (str_contains($sql, 'from "journal_entries"') && str_contains($sql, '"entry_key" =')) {
                    $apply = str_starts_with($mode, 'apply_');
                    $expected = PostedJournalEntry::posting(103, self::ENTRY, $apply ? 'supplier_credit_application' : 'supplier_credit_refund', self::PAYMENT.':'.self::ENTRY, '2026-12-15', 9, [
                        $apply ? ['account_id' => 201, 'side' => 'debit', 'amount_bdt' => '150.00', 'supplier_id' => 5, 'bill_key' => self::TARGET]
                            : ['account_id' => 102, 'side' => 'debit', 'amount_bdt' => '150.00'],
                        ['account_id' => 201, 'side' => 'credit', 'amount_bdt' => '150.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                    ]);

                    return in_array($mode, ['refund_replay', 'refund_conflict', 'apply_replay', 'apply_conflict'], true)
                        ? [(object) ['id' => 103, 'posted_by' => 9, 'request_hash' => str_ends_with($mode, '_conflict') ? 'bad' : $expected->fingerprint()]] : [];
                }
                if (str_contains($sql, 'from "journal_entry_lines" as "ap"')) {
                    $base = ['account_id' => 201, 'posting_date' => '2026-12-11'];
                    if ($bindings[1] === self::TARGET) {
                        return [(object) ($base + ['id' => 110, 'source_type' => 'supplier_bill', 'source_id' => self::TARGET,
                            'amount_bdt' => $mode === 'apply_short' ? '149.99' : '200.00', 'side' => 'credit'])];
                    }

                    return [
                        (object) ($base + ['id' => 101, 'source_type' => 'supplier_bill', 'source_id' => self::BILL, 'amount_bdt' => '1000.00', 'side' => 'credit']),
                        (object) ($base + ['source_type' => 'supplier_payment', 'amount_bdt' => $mode === 'refund_no_payment' ? '0.00' : '250.00', 'side' => 'debit']),
                        (object) ($base + ['source_type' => 'supplier_debit_note', 'entry_key' => $mode === 'refund_wrong_note' ? self::ENTRY : self::PAYMENT, 'amount_bdt' => str_ends_with($mode, '_note_limit') ? '100.00' : '900.00', 'side' => 'debit']),
                        ...(str_ends_with($mode, '_note_limit') ? [(object) ($base + ['source_type' => 'supplier_debit_note', 'entry_key' => self::BILL, 'amount_bdt' => '800.00', 'side' => 'debit'])] : []),
                        ...(str_ends_with($mode, '_applied') ? [(object) ($base + ['source_type' => 'supplier_credit_application', 'source_id' => self::PAYMENT.':'.self::BILL, 'amount_bdt' => '0.01', 'side' => 'credit'])] : []),
                        ...(str_ends_with($mode, '_spent') ? [(object) ($base + ['source_type' => 'supplier_credit_refund', 'source_id' => self::PAYMENT.':'.self::BILL, 'amount_bdt' => '0.01', 'side' => 'credit'])] : []),
                    ];
                }
            }
            if (str_contains($sql, 'insert into "journal_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->header = array_slice($bindings, 1, 3);
                $trace->writes[] = $sql;
                $id = match ($mode) {
                    'bill_post_fresh' => 101,
                    'payment_post_partial_fresh' => 102,
                    default => 103,
                };

                return [(object) ['id' => $id]];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return in_array($mode, ['bill_post_locked_period', 'refund_locked', 'apply_locked', 'undo_locked'], true)
                    ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']]
                    : [];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                if (in_array($mode, ['apply_unassigned', 'undo_apply_unassigned'], true) && $bindings[1] === 3) {
                    return [];
                }

                return [(object) ['warehouse_id' => 2]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['is_active' => true]];
            }
            if (str_contains($sql, 'from "suppliers"')) {
                return [(object) ['id' => 5, 'code' => 'SUP-001', 'name' => 'Shapla Traders', 'is_active' => true]];
            }
            if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                return [(object) ['supplier_id' => 5, 'warehouse_id' => 2, 'state' => 'approved', 'submitted_hash' => $approvedBillHash]];
            }
            if (str_contains($sql, 'from "supplier_bill_payables"')) {
                return $mode === 'bill_post_unfinalized_payable' ? [] : [(object) [
                    'payable_bdt' => '1000.00',
                    'printed_total_bdt' => '1000.00',
                    'goods_subtotal_bdt' => '1000.00',
                    'approved_bill_hash' => $approvedBillHash,
                    'no_discount_confirmed' => true,
                    'no_vat_tax_confirmed' => true,
                    'no_ait_confirmed' => true,
                    'no_freight_confirmed' => true,
                    'no_other_charges_confirmed' => true,
                ]];
            }
            if (str_contains($sql, 'from "supplier_bill_postings"')) {
                if (str_starts_with($mode, 'apply_') || str_starts_with($mode, 'undo_apply_')) {
                    $trace->locks[] = $bindings[0];
                    if ($bindings[0] === self::TARGET) {
                        return [(object) ['bill_key' => self::TARGET, 'supplier_id' => in_array($mode, ['apply_wrong_supplier', 'undo_apply_wrong_supplier'], true) ? 6 : 5, 'warehouse_id' => 3,
                            'payable_account_id' => 201, 'payable_bdt' => $mode === 'apply_short' ? '149.99' : '200.00', 'journal_entry_id' => 110]];
                    }
                }
                if (str_starts_with($mode, 'bill_post_')) {
                    return in_array($mode, ['bill_post_replay', 'bill_post_replay_reversed'], true) ? [(object) [
                        'journal_entry_id' => 101,
                        'posting_hash' => $billPostingHash,
                        'payable_bdt' => '1000.00',
                    ]] : [];
                }

                return [(object) [
                    'bill_key' => self::BILL,
                    'supplier_id' => 5,
                    'warehouse_id' => 2,
                    'payable_account_id' => 201,
                    'payable_bdt' => '1000.00',
                    'journal_entry_id' => 101,
                ]];
            }
            if (str_contains($sql, 'from "supplier_payment_drafts"')) {
                return [(object) $paymentSnapshot];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "dn"')) {
                return in_array($mode, ['payment_post_after_debit', 'bill_reverse_blocked_by_note'], true)
                    ? [(object) ['bill_key' => self::BILL, 'debited' => '800.00']] : [];
            }
            if (str_contains($sql, 'from "supplier_payment_postings" as "p"')) {
                return in_array($mode, ['payment_post_partial_replay', 'payment_post_overpayment', 'bill_reverse_blocked_by_payment'], true)
                    ? [(object) ['amount_bdt' => '250.00']]
                    : [];
            }
            if (str_contains($sql, 'from "supplier_payment_postings"')) {
                if ($mode === 'payment_review_return_posted_blocked') {
                    return [(object) ['payment_key' => self::PAYMENT]];
                }
                if (in_array($mode, ['payment_post_partial_replay', 'payment_post_partial_replay_reversed'], true)) {
                    return [(object) ['journal_entry_id' => 102, 'posting_hash' => $paymentPostingHash]];
                }
                if (str_starts_with($mode, 'payment_reverse_')) {
                    return [(object) ['bill_key' => self::BILL, 'warehouse_id' => 2]];
                }

                return [];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                if (str_starts_with($mode, 'report_') && count($bindings) > 1) {
                    return [
                        (object) ['id' => 102, 'code' => '1120', 'name' => 'Bank Current Account 1', 'classification' => 'assets'],
                        (object) ['id' => 201, 'code' => $mode === 'report_wrong_control' ? '2199' : '2100', 'name' => 'Accounts Payable Control', 'classification' => 'liabilities'],
                        (object) ['id' => 501, 'code' => '1210', 'name' => 'Merchandise Inventory', 'classification' => 'assets'],
                    ];
                }
                $id = (int) $bindings[0];

                return [(object) [
                    'id' => $id,
                    'code' => match ($id) {
                        201 => $mode === 'bill_post_wrong_payable_code' ? '2199' : '2100',
                        501 => $mode === 'bill_post_wrong_inventory_code' ? '1110' : '1210',
                        101 => '1110',
                        102 => $mode === 'payment_post_other_asset' ? '1210' : '1120',
                        default => '9999',
                    },
                    'name' => match ($id) {
                        201 => 'Synthetic AP',
                        501 => 'Synthetic Inventory',
                        default => 'Synthetic Bank',
                    },
                    'classification' => match ($id) {
                        201 => 'liabilities',
                        501 => $mode === 'bill_post_wrong_inventory_class' ? 'expenses' : 'assets',
                        default => 'assets',
                    },
                ]];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if (str_contains($sql, '"reverses_entry_id" = ?')) {
                    if ($mode === 'bill_post_replay_reversed' && (int) $bindings[0] === 101) {
                        return [(object) ['id' => 104]];
                    }
                    if ($mode === 'payment_post_partial_replay_reversed' && (int) $bindings[0] === 102) {
                        return [(object) ['id' => 104]];
                    }

                    return $mode === 'payment_reverse_replay' && (int) $bindings[0] === 102
                        ? [(object) [
                            'id' => 103,
                            'entry_key' => self::ENTRY,
                            'posting_date' => '2026-12-12',
                            'reversal_reason' => 'Correct voucher posting.',
                            'balanced_total_bdt' => '250.00',
                        ]]
                        : [];
                }

                if (str_starts_with($mode, 'report_')) {
                    if ($bindings === []) {
                        return [(object) ['id' => 101], (object) ['id' => 102]];
                    }

                    return [
                        (object) [
                            'id' => 101,
                            'entry_key' => '10000000-0000-4000-8000-000000000101',
                            'kind' => 'posting',
                            'reverses_entry_id' => null,
                            'reversal_reason' => null,
                            'source_type' => 'supplier_bill',
                            'source_id' => self::BILL,
                            'posting_date' => '2026-12-10',
                            'posted_by' => 9,
                        ],
                        (object) [
                            'id' => 102,
                            'entry_key' => '10000000-0000-4000-8000-000000000102',
                            'kind' => 'posting',
                            'reverses_entry_id' => null,
                            'reversal_reason' => null,
                            'source_type' => 'supplier_payment',
                            'source_id' => self::PAYMENT,
                            'posting_date' => '2026-12-11',
                            'posted_by' => 9,
                        ],
                    ];
                }

                $entryId = (int) $bindings[0];

                return [(object) [
                    'id' => $entryId,
                    'entry_key' => '10000000-0000-4000-8000-000000000'.$entryId,
                    'kind' => 'posting',
                    'source_type' => $entryId === 101 ? 'supplier_bill' : 'supplier_payment',
                    'source_id' => $entryId === 101 ? self::BILL : self::PAYMENT,
                    'posting_date' => '2026-12-11',
                    'posted_by' => 9,
                ]];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                if (str_starts_with($mode, 'report_')) {
                    if (str_contains($sql, 'select distinct "journal_entry_lines"."journal_entry_id"')) {
                        $this->assertStringContainsString('"bill"."bill_key" = "journal_entry_lines"."bill_key"', $sql);
                        $this->assertStringContainsString('"assignment"."warehouse_id" = "bill"."warehouse_id"', $sql);
                        $this->assertStringContainsString('"bill"."supplier_id" = "journal_entry_lines"."supplier_id"', $sql);
                        $this->assertStringContainsString('"assignment"."user_id" = ?', $sql);
                        $this->assertSame([5, 9], $bindings);
                        if ($mode === 'report_no_assigned_bills') {
                            return [];
                        }

                        return [(object) ['journal_entry_id' => 101], (object) ['journal_entry_id' => 102]];
                    }
                    if (str_contains($sql, 'select distinct "journal_entry_id"')) {
                        return [(object) ['journal_entry_id' => 101], (object) ['journal_entry_id' => 102]];
                    }

                    return [
                        (object) ['journal_entry_id' => 101, 'line_number' => 1, 'account_id' => 501, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null],
                        (object) ['journal_entry_id' => 101, 'line_number' => 2, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                        (object) ['journal_entry_id' => 102, 'line_number' => 1, 'account_id' => 201, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                        (object) ['journal_entry_id' => 102, 'line_number' => 2, 'account_id' => 102, 'side' => 'credit', 'amount_bdt' => '250.00', 'supplier_id' => null, 'bill_key' => null],
                    ];
                }

                return [
                    (object) ['line_number' => 1, 'account_id' => 201, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => 5, 'bill_key' => self::BILL],
                    (object) ['line_number' => 2, 'account_id' => 102, 'side' => 'credit', 'amount_bdt' => '250.00', 'supplier_id' => null, 'bill_key' => null],
                ];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected synthetic settlement SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return $mode === 'payment_create_replay' ? 0 : 1;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): bool {
            $trace->writes[] = $sql;
            if (str_starts_with($mode, 'refund_') || str_starts_with($mode, 'apply_') || str_starts_with($mode, 'undo_')) {
                $trace->target = [$bindings[2], $bindings[8]];
                $trace->credit = [$bindings[0], $bindings[1], $bindings[7], $bindings[9], $bindings[10], $bindings[11], $bindings[16], $bindings[17]];
            }

            return ! in_array($mode, ['refund_failure', 'apply_failure', 'undo_failure', 'undo_apply_failure'], true);
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createStub(FinancialPostingAuthorization::class);
        $policy->method('resolveSupplierBillPosting')->willReturn([
            'debit_account_id' => 501,
            'payable_account_id' => 201,
        ]);

        return [new SupplierSettlementService($connection, $gate, $policy), $request, $trace];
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
