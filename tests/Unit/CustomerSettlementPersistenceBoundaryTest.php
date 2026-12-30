<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CustomerReceiptDocument;
use App\CustomerSettlementService;
use App\FinancialPostingAuthorization;
use App\Http\CustomerSettlementController;
use App\Models\User;
use App\OrderApprovalState;
use App\PostedJournalEntry;
use App\SalesInvoiceDocument;
use App\SupplierBillPayableStatus;
use App\SupplierSettlementService;
use App\TradeOrderKind;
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
class CustomerSettlementPersistenceBoundaryTest extends TestCase
{
    private const ORDER = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const DELIVERY = '33333333-3333-4333-8333-333333333333';

    private const INVOICE = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const RECEIPT = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const ENTRY = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_refund_is_limited_to_unspent_note_and_excess_after_receipts_and_prior_refunds(): void
    {
        $container = new Container;
        $container->instance('config', new Repository(['business' => require dirname(__DIR__, 2).'/config/business.php']));
        Container::setInstance($container);
        $today = now('Asia/Dhaka')->format('Y-m-d');
        foreach (['bank', 'cash', 'replay', 'conflict', 'excess', 'wrong_note', 'applied', 'depleted', 'locked', 'failed', 'no_payment', 'wrong_account'] as $case) {
            [$service, $request, $trace] = $this->settlementFixture('refund_'.$case);
            $amount = $case === 'excess' ? '100.01' : '100.00';
            try {
                $result = $service->refundCreditNote($request, self::INVOICE, self::DELIVERY, self::ENTRY,
                    $case === 'cash' ? 'cash' : 'bank', $amount, $today);
                $this->assertContains($case, ['bank', 'cash', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame('100.00', $result['amount_bdt']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame([104, '100.00', 7, self::INVOICE, 'debit', $case === 'cash' ? 101 : 102, '100.00', 'credit'], $trace->refund);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['bank', 'cash', 'replay'], $case);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
                $this->assertCount($case === 'failed' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['sales.refunds.post', 'sales.refunds.post'], $trace->abilities);
        }
    }

    public function test_credit_application_locks_two_invoices_and_limits_the_posting_to_both_balances(): void
    {
        $today = now('Asia/Dhaka')->format('Y-m-d');
        foreach (['fresh', 'full', 'same', 'customer', 'over_credit', 'over_due', 'wrong_note', 'unassigned', 'reversed', 'replay', 'conflict', 'spent', 'locked', 'failed'] as $case) {
            [$service, $request, $trace] = $this->settlementFixture('apply_'.$case);
            $amount = match ($case) {
                'full' => '100.00',
                'over_credit' => '100.01',
                default => '60.00',
            };
            try {
                $result = $service->applyCreditNote($request, self::INVOICE, $case === 'same' ? self::INVOICE : self::ORDER,
                    self::DELIVERY, self::ENTRY, $amount, $today);
                $this->assertContains($case, ['fresh', 'full', 'replay']);
                $this->assertSame([self::ORDER, self::INVOICE], $trace->locks);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame([104, $amount, 7, self::INVOICE, 'debit', 104, $amount, 7, self::ORDER, 'credit'], $trace->application);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'full', 'replay'], $case);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
                $this->assertCount($case === 'failed' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['sales.credit-notes.apply', 'sales.credit-notes.apply'], $trace->abilities);
        }
    }

    public function test_invoice_draft_creation_revision_review_and_receivable_determination(): void
    {
        foreach (['invoice_create_fresh', 'invoice_create_replay'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture($mode);
            $result = $service->createSalesInvoiceDraft(
                $request,
                self::INVOICE,
                self::ORDER,
                self::DELIVERY,
                3,
                '2026-12-10',
                [['order_line_key' => self::LINE_1, 'quantity' => '4.000000', 'unit_price_bdt' => '250.000000']],
            );

            $this->assertSame(['sales.invoices.create', 'sales.invoices.create'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame('1000.00', $result['goods_subtotal_bdt']);
            $this->assertSame('1000', $result['unrounded_subtotal_bdt']);
            $this->assertSame([self::LINE_1 => '0.500000'], $result['remaining_by_line']);
            $this->assertSame($mode === 'invoice_create_replay', $result['replayed']);
            if ($mode === 'invoice_create_fresh') {
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "sales_invoice_drafts"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "sales_invoice_draft_lines"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "sales_invoice_events"', $trace->writes[2]);
            } else {
                $this->assertCount(1, $trace->writes);
            }
        }

        [$reviseService, $reviseRequest, $reviseTrace] = $this->settlementFixture('invoice_revise_fresh');
        $revised = $reviseService->reviseSalesInvoiceDraft(
            $reviseRequest,
            self::INVOICE,
            1,
            '2026-12-10',
            [['order_line_key' => self::LINE_1, 'quantity' => '3.000000', 'unit_price_bdt' => '300.000000']],
        );
        $this->assertSame(['sales.invoices.edit', 'sales.invoices.edit'], $reviseTrace->abilities);
        $this->assertSame([], $reviseTrace->unexpected);
        $this->assertSame('900.00', $revised->goodsSubtotalBdt);
        $this->assertSame(2, $revised->workflow->version);
        $this->assertCount(4, $reviseTrace->writes);

        foreach (['submit', 'approve', 'return'] as $action) {
            [$reviewService, $reviewRequest, $reviewTrace] = $this->settlementFixture('invoice_review_'.$action);
            $expectedVersion = $action === 'submit' ? 1 : 2;
            $reason = $action === 'return' ? 'Check unit price on invoice draft.' : null;
            $reviewed = $reviewService->reviewSalesInvoiceDraft($reviewRequest, self::INVOICE, $expectedVersion, $action, $reason);

            $this->assertSame(['sales.invoices.'.$action, 'sales.invoices.'.$action], $reviewTrace->abilities);
            $this->assertSame([], $reviewTrace->unexpected);
            $expectedState = match ($action) {
                'submit' => OrderApprovalState::Submitted,
                'approve' => OrderApprovalState::Approved,
                'return' => OrderApprovalState::Draft,
            };
            $this->assertSame($expectedState, $reviewed->workflow->state);
            $this->assertCount(2, $reviewTrace->writes);
        }

        foreach (['deferred', 'fresh', 'replay'] as $mode) {
            [$recService, $recRequest, $recTrace] = $this->settlementFixture('receivable_'.$mode);
            $charges = [
                'discount' => $mode === 'deferred' ? 'present' : 'none',
                'vat_tax' => 'none',
                'ait' => 'none',
                'freight' => 'none',
                'other_charges' => 'none',
            ];
            $recResult = $recService->determineSalesInvoiceReceivable($recRequest, self::INVOICE, '1000.00', $charges);

            $this->assertSame(['sales.invoices.determine_receivable', 'sales.invoices.determine_receivable'], $recTrace->abilities);
            $this->assertSame([], $recTrace->unexpected);
            if ($mode === 'deferred') {
                $this->assertSame(409, $recResult['status']);
                $this->assertSame(SupplierBillPayableStatus::ChargesDeferred, $recResult['receivable_evaluation']->status);
                $this->assertSame([], $recTrace->writes);
            } elseif ($mode === 'fresh') {
                $this->assertSame(201, $recResult['status']);
                $this->assertFalse($recResult['replayed']);
                $this->assertSame('1000.00', $recResult['receivable_evaluation']->payableBdt);
                $this->assertCount(1, $recTrace->writes);
                $this->assertStringContainsString('insert into "sales_invoice_receivables"', $recTrace->writes[0]);
            } else {
                $this->assertSame(200, $recResult['status']);
                $this->assertTrue($recResult['replayed']);
                $this->assertCount(1, $recTrace->writes);
            }
        }
    }

    public function test_invoice_posting_remains_disabled_without_policy_and_posts_or_replays_atomically_with_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $unwiredGate = $this->createMock(Gate::class);
        $unwiredService = new CustomerSettlementService($unwiredConnection, $unwiredGate);

        try {
            $unwiredService->postSalesInvoice($this->request(), self::INVOICE, self::ENTRY, '2026-12-10');
            $this->fail('Sales Invoice posted without COA mapping policy.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('COA mapping', $error->getMessage());
        }

        foreach (['fresh', 'replay', 'replay_reversed', 'locked_period', 'unfinalized_receivable'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture('invoice_post_'.$mode);
            $result = null;
            try {
                $result = $service->postSalesInvoice($request, self::INVOICE, self::ENTRY, '2026-12-10');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['unfinalized_receivable', 'replay_reversed', 'locked_period']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['sales.invoices.post', 'sales.invoices.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'fresh') {
                $this->assertSame([
                    'invoice_key' => self::INVOICE,
                    'journal_entry_id' => '301',
                    'receivable_bdt' => '1000.00',
                    'replayed' => false,
                ], $result);
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "sales_invoice_postings"', $trace->writes[2]);
            } elseif ($mode === 'replay') {
                $this->assertSame([
                    'invoice_key' => self::INVOICE,
                    'journal_entry_id' => '301',
                    'receivable_bdt' => '1000.00',
                    'replayed' => true,
                ], $result);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_receipt_lifecycle_posting_reduces_invoice_due_to_750_ignores_retry_and_blocks_over_receipt_and_ar_self_account(): void
    {
        foreach (['receipt_create_fresh', 'receipt_create_credit', 'receipt_create_replay'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture($mode);
            $result = $service->createReceiptDraft($request, self::RECEIPT, self::INVOICE, 102, '2026-12-11', '250');
            $this->assertSame([
                'receipt_key' => self::RECEIPT,
                'invoice_key' => self::INVOICE,
                'amount_bdt' => '250.00',
                'projected_outstanding_bdt' => $mode === 'receipt_create_credit' ? '600.00' : '750.00',
                'replayed' => $mode === 'receipt_create_replay',
            ], $result);
            $this->assertSame([], $trace->unexpected);
        }

        [$sameAccountService, $sameAccountRequest, $sameAccountTrace] = $this->settlementFixture('receipt_create_same_ar_account');
        try {
            $sameAccountService->createReceiptDraft($sameAccountRequest, self::RECEIPT, self::INVOICE, 104, '2026-12-11', '250');
            $this->fail('Receipt allowed AR control account as cash/bank destination.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('not confirmed', $error->getMessage());
            $this->assertSame([], $sameAccountTrace->writes);
        }

        [$revService, $revRequest, $revTrace] = $this->settlementFixture('receipt_revise_fresh');
        $revised = $revService->reviseReceiptDraft($revRequest, self::RECEIPT, 1, 101, '2026-12-12', '300.00');
        $this->assertSame('300.00', $revised->amountBdt);
        $this->assertSame(101, $revised->cashBankAccountId);
        $this->assertCount(2, $revTrace->writes);

        foreach (['submit', 'approve', 'return'] as $action) {
            [$reviewService, $reviewRequest, $reviewTrace] = $this->settlementFixture('receipt_review_'.$action);
            $reviewed = $reviewService->reviewReceiptDraft(
                $reviewRequest,
                self::RECEIPT,
                $action === 'submit' ? 1 : 2,
                $action,
                $action === 'return' ? 'Check bank account.' : null,
            );
            $this->assertSame([], $reviewTrace->unexpected);
            $this->assertCount(2, $reviewTrace->writes);
            $this->assertSame(match ($action) {
                'submit' => OrderApprovalState::Submitted,
                'approve' => OrderApprovalState::Approved,
                'return' => OrderApprovalState::Draft,
            }, $reviewed->workflow->state);
        }

        foreach (['partial_fresh', 'partial_replay', 'partial_replay_reversed', 'over_receipt'] as $mode) {
            [$service, $request, $trace] = $this->settlementFixture('receipt_post_'.$mode);
            $result = null;
            try {
                $result = $service->postCustomerReceipt($request, self::RECEIPT, 3, self::ENTRY, '2026-12-11');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['over_receipt', 'partial_replay_reversed']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['sales.receipts.post', 'sales.receipts.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'partial_fresh') {
                $this->assertSame([
                    'receipt_key' => self::RECEIPT,
                    'invoice_key' => self::INVOICE,
                    'journal_entry_id' => '302',
                    'amount_bdt' => '250.00',
                    'invoice_outstanding_bdt' => '750.00',
                    'replayed' => false,
                ], $result);
                $this->assertCount(3, $trace->writes);
            } elseif ($mode === 'partial_replay') {
                $this->assertSame('750.00', $result['invoice_outstanding_bdt']);
                $this->assertTrue($result['replayed']);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_application_correction_restores_both_invoices_once_and_protects_dependent_transactions(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');
        foreach (['fresh', 'replay', 'conflict', 'missing_key', 'wrong_key', 'tampered', 'wrong_customer', 'unassigned', 'missing_note', 'locked', 'spent', 'paid_out', 'failure'] as $case) {
            [$service, $request, $trace] = $this->reverseFixture('refund_'.$case, true);
            $key = match ($case) {
                'missing_key' => null,
                'wrong_key' => self::ORDER,
                default => self::RECEIPT,
            };
            try {
                $result = $service->reversePostedJournalEntry($request, 302, self::ENTRY, '2026-12-12', 'Wrong invoice.', null, $key);
                $this->assertContains($case, ['fresh', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame([self::ORDER, self::INVOICE], $trace->locks);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case === 'fresh') {
                    $this->assertSame(['reversal', 302, 'Wrong invoice.', 'customer_credit_application', self::DELIVERY.':'.self::RECEIPT], $trace->header);
                    $this->assertSame([104, '250.00', 7, self::INVOICE, 'credit', 104, '250.00', 'debit'], $trace->lines);
                    $this->assertSame([7, self::ORDER], $trace->target);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'replay'], $case.' '.$error->getPrevious()?->getMessage());
                $this->assertStringContainsString('not confirmed', $error->getMessage());
                $this->assertCount($case === 'failure' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_refund_correction_is_linked_balanced_scoped_and_idempotent(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');
        foreach (['fresh', 'cash', 'replay', 'conflict', 'wrong_key', 'missing_key', 'tampered', 'wrong_customer', 'unassigned', 'missing_note', 'reversed_note', 'locked', 'early', 'future', 'failure'] as $case) {
            [$service, $request, $trace] = $this->reverseFixture('refund_'.$case);
            $key = match ($case) {
                'wrong_key' => self::ORDER,
                'missing_key' => null,
                default => self::RECEIPT,
            };
            $date = match ($case) {
                'early' => '2026-12-09',
                'future' => '2099-01-01',
                default => '2026-12-12',
            };
            try {
                $result = $service->reversePostedJournalEntry($request, 302, self::ENTRY, $date, 'Incorrect refund.', $key);
                $this->assertContains($case, ['fresh', 'cash', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame('303', $result['reversal_entry_id']);
                $this->assertSame('250.00', $result['balanced_total_bdt']);
                $this->assertCount($case === 'replay' ? 0 : 2, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame(['reversal', 302, 'Incorrect refund.', 'customer_credit_refund', self::DELIVERY.':'.self::RECEIPT], $trace->header);
                    $this->assertSame([104, '250.00', 7, self::INVOICE, 'credit', $case === 'cash' ? 101 : 102, '250.00', 'debit'], $trace->lines);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'cash', 'replay'], $case);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
                $this->assertCount($case === 'failure' ? 2 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['accounting.journals.reverse', 'accounting.journals.reverse'], $trace->abilities);
        }
    }

    public function test_linked_reversal_and_read_only_customer_reports_reconcile_posted_ar(): void
    {
        foreach (['receipt_reverse_fresh', 'receipt_reverse_replay', 'receipt_reverse_after_refund', 'invoice_reverse_blocked_by_receipt'] as $mode) {
            [$settlementService, $request, $trace] = $this->reverseFixture($mode);
            $entryId = $mode === 'invoice_reverse_blocked_by_receipt' ? 301 : 302;
            $result = null;
            try {
                $result = $settlementService->reversePostedJournalEntry($request, $entryId, self::ENTRY, '2026-12-12', 'Correct receipt posting.');
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['invoice_reverse_blocked_by_receipt', 'receipt_reverse_after_refund']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame([], $trace->unexpected);
            if ($mode === 'receipt_reverse_fresh') {
                $this->assertSame('303', $result['reversal_entry_id']);
                $this->assertFalse($result['replayed']);
                $this->assertCount(2, $trace->writes);
            } elseif ($mode === 'receipt_reverse_replay') {
                $this->assertTrue($result['replayed']);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($result);
                $this->assertSame([], $trace->writes);
            }
        }

        [$statementService, $statementRequest, $statementTrace] = $this->settlementFixture('report_customer_statement');
        $statement = $statementService->customerStatement($statementRequest, 7);
        $this->assertSame(['accounting.receivables.view', 'accounting.receivables.view'], $statementTrace->abilities);
        $this->assertSame([], $statementTrace->writes);
        $this->assertSame('1000.00', $statement['total_invoiced_bdt']);
        $this->assertSame('250.00', $statement['total_settled_bdt']);
        $this->assertSame('750.00', $statement['closing_receivable_bdt']);

        [$agingService, $agingRequest, $agingTrace] = $this->settlementFixture('report_receivable_aging');
        $aging = $agingService->receivableAgingReport($agingRequest, '2026-12-11');
        $this->assertSame(['accounting.receivables.view', 'accounting.receivables.view'], $agingTrace->abilities);
        $this->assertSame([], $agingTrace->writes);
        $this->assertSame('750.00', $aging['receivable_aging']['buckets']['0_30_bdt']);
        $this->assertSame('750.00', $aging['receivable_aging']['total_outstanding_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_customer_settlement_controller_endpoint_denies_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $resolutions = 0;
        $container->bind(CustomerSettlementService::class, static function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('Customer settlement service must not resolve when unauthorized.');
        });

        foreach ([
            ['statement', 'accounting.receivables.view', ['invalid-customer']],
            ['receivableAging', 'accounting.receivables.view', []],
            ['storeInvoiceDraft', 'sales.invoices.create', ['invalid-order', 'invalid-delivery']],
            ['updateInvoiceDraft', 'sales.invoices.edit', ['invalid-invoice']],
            ['reviewInvoiceDraft', 'sales.invoices.approve', ['invalid-invoice', 'approve']],
            ['determineReceivable', 'sales.invoices.determine_receivable', ['invalid-invoice']],
            ['postInvoice', 'sales.invoices.post', ['invalid-invoice']],
            ['storeReceiptDraft', 'sales.receipts.create', ['invalid-invoice']],
            ['updateReceiptDraft', 'sales.receipts.edit', ['invalid-receipt']],
            ['reviewReceiptDraft', 'sales.receipts.approve', ['invalid-receipt', 'approve']],
            ['applyCreditNote', 'sales.credit-notes.apply', ['invalid-invoice', 'invalid-note']],
            ['refundCreditNote', 'sales.refunds.post', ['invalid-invoice', 'invalid-note']],
            ['postReceipt', 'sales.receipts.post', ['invalid-receipt']],
        ] as [$method, $ability, $arguments]) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with($ability)
                ->willThrowException(new AuthorizationException('Synthetic AR denial.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);

            try {
                (new CustomerSettlementController)->{$method}(new Request, ...$arguments);
                $this->fail('Unauthorized endpoint '.$method.' did not throw.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Synthetic AR denial.', $exception->getMessage());
            }
        }

        $this->assertSame(0, $resolutions);
    }

    /** @return array{CustomerSettlementService, Request, \stdClass} */
    private function settlementFixture(string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => []];
        $deliveryLines = [['order_line_key' => self::LINE_1, 'product_id' => 55, 'quantity' => '4.500000']];
        $already = [self::LINE_1 => '0.000000'];

        $invoiceCreator = str_starts_with($mode, 'invoice_create_') ? 9 : 8;
        $draftInvoice = SalesInvoiceDocument::draft(
            self::INVOICE,
            self::DELIVERY,
            3,
            self::ORDER,
            7,
            2,
            '2026-12-10',
            $deliveryLines,
            $already,
            [['order_line_key' => self::LINE_1, 'quantity' => '4.000000', 'unit_price_bdt' => '250.000000']],
            $invoiceCreator,
        );
        $submittedInvoice = $draftInvoice->submit(10, 1);
        $approvedInvoice = $submittedInvoice->approve(12, 2);

        $storedInvoice = match ($mode) {
            'invoice_create_fresh', 'invoice_create_replay', 'invoice_revise_fresh', 'invoice_review_submit' => $draftInvoice,
            'invoice_review_approve', 'invoice_review_return' => $submittedInvoice,
            default => $approvedInvoice,
        };
        $invSnapshot = $storedInvoice->snapshot();

        $receiptAmount = $mode === 'receipt_post_over_receipt' ? '750.01' : '250.00';
        $receiptCreator = str_starts_with($mode, 'receipt_create_') ? 9 : 8;
        $draftReceipt = CustomerReceiptDocument::draft(self::RECEIPT, self::INVOICE, 7, 2, 102, '2026-12-11', $receiptAmount, $receiptCreator);
        $submittedReceipt = $draftReceipt->submit(10, 1);
        $approvedReceipt = $submittedReceipt->approve(12, 2);
        $storedReceipt = match ($mode) {
            'receipt_create_fresh', 'receipt_create_credit', 'receipt_create_replay', 'receipt_create_same_ar_account', 'receipt_revise_fresh', 'receipt_review_submit' => $draftReceipt,
            'receipt_review_approve', 'receipt_review_return' => $submittedReceipt,
            default => $approvedReceipt,
        };
        $recSnapshot = $storedReceipt->snapshot();

        $invoicePostingHash = hash('sha256', json_encode([
            'sales_invoice_posting', self::INVOICE, self::ENTRY, 7, 2, 104, 401, '1000.00', '2026-12-10', $approvedInvoice->workflow->approvedContentHash,
        ], JSON_THROW_ON_ERROR));
        $receiptPostingHash = hash('sha256', json_encode([
            'customer_receipt_posting', self::RECEIPT, 3, $approvedReceipt->workflow->approvedContentHash,
            self::ENTRY, self::INVOICE, 7, 2, 104, 102, $receiptAmount, '2026-12-11',
        ], JSON_THROW_ON_ERROR));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0, 1);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );

        $orderHash = hash('sha256', json_encode([TradeOrderKind::Sales->value, self::ORDER, 7, [], 2], JSON_THROW_ON_ERROR));

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (
            $mode, $trace, $orderHash, $invSnapshot, $recSnapshot, $approvedInvoice, $invoicePostingHash, $receiptPostingHash
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "journal_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                return [(object) ['id' => $mode === 'invoice_post_fresh' ? 301 : 302]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                if (in_array($mode, ['refund_locked', 'apply_locked'], true)) {
                    return [(object) ['start_date' => $bindings[0], 'end_date' => $bindings[0]]];
                }

                return $mode === 'invoice_post_locked_period'
                    ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']]
                    : [];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return $mode === 'apply_unassigned' ? [] : [(object) ['warehouse_id' => 2]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['is_active' => true]];
            }
            if (str_contains($sql, 'from "customers"')) {
                return [(object) ['id' => 7, 'code' => 'CUS-001', 'name' => 'Padma Retailers', 'is_active' => true]];
            }
            if (str_contains($sql, 'from "trade_order_documents"')) {
                return [(object) [
                    'order_key' => self::ORDER,
                    'kind' => 'sales',
                    'supplier_id' => null,
                    'customer_id' => 7,
                    'warehouse_id' => 2,
                    'state' => 'approved',
                    'content_hash' => $orderHash,
                    'approved_content_hash' => $orderHash,
                ]];
            }
            if (str_contains($sql, 'from "trade_fulfilment_drafts"')) {
                return [(object) [
                    'draft_key' => self::DELIVERY,
                    'order_key' => self::ORDER,
                    'order_kind' => 'sales',
                    'warehouse_id' => 2,
                    'state' => 'approved',
                    'version' => 3,
                ]];
            }
            if (str_contains($sql, 'from "sales_delivery_postings"')) {
                return [(object) [
                    'delivery_key' => self::DELIVERY,
                    'delivery_version' => 3,
                    'delivery_hash' => str_repeat('b', 64),
                ]];
            }
            if (str_contains($sql, 'from "trade_fulfilment_draft_lines"')) {
                return [(object) [
                    'order_line_key' => self::LINE_1,
                    'product_id' => 55,
                    'quantity' => '4.500000',
                    'position' => 1,
                ]];
            }
            if (str_contains($sql, 'from "sales_invoice_draft_lines" as "l"')) {
                return [];
            }
            if (str_contains($sql, 'from "sales_invoice_draft_lines"')) {
                $lines = [];
                foreach ($invSnapshot['lines'] as $i => $line) {
                    $lines[] = (object) [...$line, 'position' => $i + 1];
                }

                return $lines;
            }
            if (str_contains($sql, 'from "sales_invoice_drafts"')) {
                return [(object) [
                    'invoice_key' => $invSnapshot['invoice_key'],
                    'delivery_key' => $invSnapshot['delivery_key'],
                    'delivery_version' => $invSnapshot['delivery_version'],
                    'order_key' => $invSnapshot['order_key'],
                    'customer_id' => $invSnapshot['customer_id'],
                    'warehouse_id' => $invSnapshot['warehouse_id'],
                    'invoice_date' => $invSnapshot['invoice_date'],
                    'unrounded_subtotal_bdt' => $invSnapshot['unrounded_subtotal_bdt'],
                    'goods_subtotal_bdt' => $invSnapshot['goods_subtotal_bdt'],
                    'creation_hash' => $invSnapshot['creation_hash'],
                    'content_hash' => $invSnapshot['content_hash'],
                    'approved_content_hash' => $invSnapshot['approved_content_hash'],
                    'state' => $invSnapshot['state'],
                    'version' => $invSnapshot['version'],
                    'creator_id' => $invSnapshot['creator_id'],
                    'last_editor_id' => $invSnapshot['last_editor_id'],
                    'submitted_by' => $invSnapshot['submitted_by'],
                    'approved_by' => $invSnapshot['approved_by'],
                ]];
            }
            if (str_contains($sql, 'from "sales_invoice_receivables"')) {
                if (in_array($mode, ['invoice_revise_fresh', 'invoice_post_unfinalized_receivable'], true)
                    || str_starts_with($mode, 'invoice_review_')) {
                    return [];
                }

                return [(object) [
                    'goods_subtotal_bdt' => '1000.00',
                    'printed_total_bdt' => '1000.00',
                    'receivable_bdt' => '1000.00',
                    'approved_invoice_hash' => $approvedInvoice->workflow->approvedContentHash,
                    'no_discount_confirmed' => true,
                    'no_vat_tax_confirmed' => true,
                    'no_ait_confirmed' => true,
                    'no_freight_confirmed' => true,
                    'no_other_charges_confirmed' => true,
                ]];
            }
            if (str_contains($sql, 'from "sales_invoice_postings"')) {
                if (str_starts_with($mode, 'apply_')) {
                    $this->assertStringContainsString('for update', $sql);
                    $trace->locks[] = $bindings[0];
                    if ($bindings[0] === self::ORDER) {
                        return [(object) ['customer_id' => $mode === 'apply_customer' ? 8 : 7, 'warehouse_id' => 2, 'receivable_account_id' => 104,
                            'receivable_bdt' => '200.00', 'journal_entry_id' => 401]];
                    }
                }
                if ($mode === 'invoice_revise_fresh' || str_starts_with($mode, 'invoice_review_') || $mode === 'invoice_post_fresh'
                    || $mode === 'invoice_post_locked_period' || $mode === 'invoice_post_unfinalized_receivable') {
                    return [];
                }
                if (in_array($mode, ['invoice_post_replay', 'invoice_post_replay_reversed'], true)) {
                    return [(object) ['journal_entry_id' => 301, 'posting_hash' => $invoicePostingHash, 'receivable_bdt' => '1000.00']];
                }

                return [(object) [
                    'customer_id' => 7,
                    'warehouse_id' => 2,
                    'receivable_account_id' => 104,
                    'receivable_bdt' => '1000.00',
                    'journal_entry_id' => 301,
                ]];
            }
            if (str_contains($sql, 'from "customer_receipt_drafts"')) {
                return [(object) $recSnapshot];
            }
            if (str_contains($sql, 'from "customer_receipt_postings" as "r"')) {
                return in_array($mode, ['receipt_post_partial_replay', 'receipt_post_over_receipt'], true)
                    ? [(object) ['amount_bdt' => '250.00']]
                    : [];
            }
            if (str_contains($sql, 'from "customer_receipt_postings"')) {
                return in_array($mode, ['receipt_post_partial_replay', 'receipt_post_partial_replay_reversed'], true)
                    ? [(object) ['journal_entry_id' => 302, 'posting_hash' => $receiptPostingHash]]
                    : [];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                if (str_starts_with($mode, 'refund_')) {
                    return [(object) ['id' => $bindings[0] === '1110' ? 101 : 102, 'classification' => $mode === 'refund_wrong_account' ? 'income' : 'assets']];
                }
                if (str_starts_with($mode, 'report_') && count($bindings) > 1) {
                    return [
                        (object) ['id' => 102, 'code' => 'SYN-BANK', 'name' => 'Bank', 'classification' => 'assets'],
                        (object) ['id' => 104, 'code' => 'SYN-AR', 'name' => 'AR', 'classification' => 'assets'],
                        (object) ['id' => 401, 'code' => 'SYN-SALES', 'name' => 'Sales', 'classification' => 'income'],
                    ];
                }
                $id = (int) $bindings[0];

                return [(object) [
                    'id' => $id,
                    'code' => match ($id) {
                        104 => 'SYN-AR',
                        401 => 'SYN-SALES',
                        default => 'SYN-BANK',
                    },
                    'name' => match ($id) {
                        104 => 'AR',
                        401 => 'Sales',
                        default => 'Bank',
                    },
                    'classification' => $id === 401 ? 'income' : 'assets',
                ]];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if (str_contains($sql, '"entry_key" = ?') && in_array($mode, ['apply_replay', 'apply_conflict'], true)) {
                    $journal = PostedJournalEntry::posting(1, self::ENTRY, 'customer_credit_application', self::DELIVERY.':'.self::ENTRY, now('Asia/Dhaka')->format('Y-m-d'), 9, [
                        ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '60.00', 'customer_id' => 7, 'invoice_key' => self::INVOICE],
                        ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '60.00', 'customer_id' => 7, 'invoice_key' => self::ORDER],
                    ]);

                    return [(object) ['id' => 402, 'posted_by' => 9, 'request_hash' => $mode === 'apply_conflict' ? 'wrong' : $journal->fingerprint()]];
                }
                if ($mode === 'apply_reversed' && $bindings[0] === 401) {
                    return [(object) ['id' => 403]];
                }
                if (str_contains($sql, '"entry_key" = ?') && in_array($mode, ['refund_replay', 'refund_conflict'], true)) {
                    $journal = PostedJournalEntry::posting(1, self::ENTRY, 'customer_credit_refund', self::DELIVERY.':'.self::ENTRY, now('Asia/Dhaka')->format('Y-m-d'), 9, [
                        ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '100.00', 'customer_id' => 7, 'invoice_key' => self::INVOICE],
                        ['account_id' => 102, 'side' => 'credit', 'amount_bdt' => '100.00'],
                    ]);

                    return [(object) ['id' => 303, 'posted_by' => 9, 'request_hash' => $mode === 'refund_conflict' ? 'wrong' : $journal->fingerprint()]];
                }
                if (str_contains($sql, '"reverses_entry_id" = ?')) {
                    if ($mode === 'invoice_post_replay_reversed' && (int) $bindings[0] === 301) {
                        return [(object) ['id' => 305]];
                    }
                    if ($mode === 'receipt_post_partial_replay_reversed' && (int) $bindings[0] === 302) {
                        return [(object) ['id' => 306]];
                    }

                    return [];
                }
                if (str_starts_with($mode, 'report_')) {
                    if ($bindings === []) {
                        return [(object) ['id' => 301], (object) ['id' => 302]];
                    }

                    return [
                        (object) [
                            'id' => 301, 'entry_key' => '10000000-0000-4000-8000-000000000301', 'kind' => 'posting',
                            'reverses_entry_id' => null, 'reversal_reason' => null, 'source_type' => 'sales_invoice',
                            'source_id' => self::INVOICE, 'posting_date' => '2026-12-10', 'posted_by' => 9,
                        ],
                        (object) [
                            'id' => 302, 'entry_key' => '10000000-0000-4000-8000-000000000302', 'kind' => 'posting',
                            'reverses_entry_id' => null, 'reversal_reason' => null, 'source_type' => 'customer_receipt',
                            'source_id' => self::RECEIPT, 'posting_date' => '2026-12-11', 'posted_by' => 9,
                        ],
                    ];
                }

                return [];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "transfer"')) {
                return $mode === 'receipt_create_credit' ? [(object) ['invoice_key' => self::INVOICE, 'movement' => '-25.00']] : [];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "rf"')) {
                return [];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "ar"')) {
                $base = ['account_id' => 104, 'posting_date' => now('Asia/Dhaka')->format('Y-m-d')];
                if ($bindings[1] === self::ORDER) {
                    return [
                        (object) ($base + ['id' => 401, 'source_type' => 'sales_invoice', 'source_id' => self::ORDER, 'side' => 'debit', 'amount_bdt' => '200.00']),
                        (object) ($base + ['source_type' => 'customer_credit_application', 'side' => 'credit', 'amount_bdt' => $mode === 'apply_over_due' ? '140.01' : ($mode === 'apply_over_credit' ? '50.00' : '100.00')]),
                    ];
                }

                return [
                    (object) ($base + ['id' => 301, 'source_type' => 'sales_invoice', 'source_id' => self::INVOICE, 'side' => 'debit', 'amount_bdt' => '1000.00']),
                    (object) ($base + ['source_type' => 'customer_receipt', 'side' => 'credit', 'amount_bdt' => $mode === 'refund_no_payment' ? '0.00' : '750.00']),
                    (object) ($base + ['source_type' => 'customer_credit_note', 'entry_key' => in_array($mode, ['refund_wrong_note', 'apply_wrong_note'], true) ? self::ORDER : self::DELIVERY,
                        'side' => 'credit', 'amount_bdt' => $mode === 'refund_depleted' ? '50.00' : '400.00']),
                    ...($mode === 'refund_depleted' ? [(object) ($base + ['source_type' => 'customer_credit_note', 'entry_key' => self::ORDER, 'side' => 'credit', 'amount_bdt' => '350.00'])] : []),
                    ...(in_array($mode, ['apply_spent', 'refund_applied'], true) ? [(object) ($base + ['source_type' => 'customer_credit_application', 'source_id' => self::DELIVERY.':'.self::RECEIPT, 'side' => 'debit', 'amount_bdt' => '50.00'])] : []),
                    (object) ($base + ['source_type' => 'customer_credit_refund', 'source_id' => self::DELIVERY.':'.self::RECEIPT, 'side' => 'debit', 'amount_bdt' => '50.00']),
                ];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "cn"')) {
                return $mode === 'receipt_create_credit' ? [(object) ['invoice_key' => self::INVOICE, 'credited' => '125.00']] : [];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                if (str_contains($sql, 'select distinct "journal_entry_id"')) {
                    return [(object) ['journal_entry_id' => 301], (object) ['journal_entry_id' => 302]];
                }

                return [
                    (object) ['journal_entry_id' => 301, 'line_number' => 1, 'account_id' => 104, 'side' => 'debit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => 7, 'invoice_key' => self::INVOICE],
                    (object) ['journal_entry_id' => 301, 'line_number' => 2, 'account_id' => 401, 'side' => 'credit', 'amount_bdt' => '1000.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 302, 'line_number' => 1, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['journal_entry_id' => 302, 'line_number' => 2, 'account_id' => 104, 'side' => 'credit', 'amount_bdt' => '250.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => 7, 'invoice_key' => self::INVOICE],
                ];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected AR SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return in_array($mode, ['invoice_create_replay', 'receivable_replay', 'receipt_create_replay'], true) ? 0 : 1;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('delete')->willReturnCallback(static function (string $sql) use ($trace): int {
            $trace->writes[] = $sql;

            return 1;
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): bool {
            $trace->writes[] = $sql;
            if (str_starts_with($mode, 'apply_')) {
                $trace->application = [$bindings[0], $bindings[1], $bindings[3], $bindings[4], $bindings[7], $bindings[9], $bindings[10], $bindings[12], $bindings[13], $bindings[16]];

                return $mode !== 'apply_failed';
            }
            if (str_starts_with($mode, 'refund_')) {
                $trace->refund = [$bindings[0], $bindings[1], $bindings[3], $bindings[4], $bindings[7], $bindings[9], $bindings[10], $bindings[16]];

                return $mode !== 'refund_failed';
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

        $policy = $this->createMock(FinancialPostingAuthorization::class);
        $policy->method('resolveSalesInvoicePosting')->willReturn([
            'receivable_account_id' => 104,
            'credit_account_id' => 401,
        ]);

        return [new CustomerSettlementService($connection, $gate, $policy), $request, $trace];
    }

    /** @return array{SupplierSettlementService, Request, \stdClass} */
    private function reverseFixture(string $mode, bool $application = false): array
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

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($mode, $trace, $application): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "journal_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;

                $trace->header = array_slice($bindings, 1, 5);

                return [(object) ['id' => 303]];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $mode === 'refund_locked' ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']] : [];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return $mode === 'refund_unassigned' && (! $application || $bindings[1] === 3) ? [] : [(object) ['warehouse_id' => $bindings[1]]];
            }
            if (str_contains($sql, 'from "sales_invoice_postings"')) {
                $trace->locks[] = $bindings[0];
                if ($application && $bindings[0] === self::ORDER) {
                    return [(object) ['customer_id' => 7, 'warehouse_id' => 3, 'receivable_account_id' => 104, 'journal_entry_id' => 299]];
                }

                return [(object) ['customer_id' => $mode === 'refund_wrong_customer' ? 8 : 7, 'warehouse_id' => 2,
                    'receivable_account_id' => 104, 'journal_entry_id' => 301, 'receivable_bdt' => '1000.00', 'invoice_key' => self::INVOICE]];
            }
            if (str_contains($sql, 'from "customer_receipt_postings" as "r"')) {
                return $mode === 'invoice_reverse_blocked_by_receipt'
                    ? [(object) ['amount_bdt' => '250.00']]
                    : [];
            }
            if (str_contains($sql, 'from "customer_receipt_postings"')) {
                return [(object) ['invoice_key' => self::INVOICE, 'warehouse_id' => 2]];
            }
            if (str_starts_with($mode, 'refund_')) {
                if ($application && str_contains($sql, 'from "journal_entry_lines" as "transfer"')) {
                    return [(object) ['invoice_key' => self::ORDER, 'movement' => $mode === 'refund_spent' ? '-200.00' : '-250.00']];
                }
                if ($application && str_contains($sql, 'from "journal_entry_lines" as "rf"')) {
                    return $mode === 'refund_paid_out' ? [(object) ['invoice_key' => self::ORDER, 'refunded' => '10.00']] : [];
                }
                $refund = PostedJournalEntry::posting(302, self::RECEIPT, $application ? 'customer_credit_application' : 'customer_credit_refund', self::DELIVERY.':'.self::RECEIPT, '2026-12-11', 9, [
                    ['account_id' => 104, 'side' => 'debit', 'amount_bdt' => '250.00', 'customer_id' => 7, 'invoice_key' => self::INVOICE],
                    $application ? ['account_id' => 104, 'side' => 'credit', 'amount_bdt' => '250.00', 'customer_id' => 7, 'invoice_key' => self::ORDER]
                        : ['account_id' => $mode === 'refund_cash' ? 101 : 102, 'side' => 'credit', 'amount_bdt' => '250.00'],
                ]);
                if (str_contains($sql, 'from "journal_entry_lines"')) {
                    return array_map(static fn (array $line): object => (object) $line, $refund->lines);
                }
                if (str_contains($sql, 'from "journal_entries" as "note"')) {
                    return $mode === 'refund_missing_note' ? [] : [(object) ['id' => 300]];
                }
                if (str_contains($sql, '"reverses_entry_id" in')) {
                    return $mode === 'refund_reversed_note' ? [(object) ['id' => 309]] : [];
                }
                if (str_contains($sql, '"reverses_entry_id" = ?')) {
                    return in_array($mode, ['refund_replay', 'refund_conflict'], true)
                        ? [(object) ['id' => 303, 'entry_key' => self::ENTRY, 'posting_date' => '2026-12-12',
                            'reversal_reason' => $mode === 'refund_conflict' ? 'Other reason' : ($application ? 'Wrong invoice.' : 'Incorrect refund.'), 'balanced_total_bdt' => '250.00']]
                        : [];
                }
                if (str_contains($sql, 'from "journal_entries"')) {
                    return [(object) ['id' => 302, 'entry_key' => self::RECEIPT, 'kind' => 'posting', 'source_type' => $refund->sourceType,
                        'source_id' => $refund->sourceId, 'posting_date' => $refund->postingDate, 'posted_by' => 9,
                        'balanced_total_bdt' => '250.00', 'request_hash' => $mode === 'refund_tampered' ? 'invalid' : $refund->fingerprint()]];
                }
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if (str_contains($sql, '"reverses_entry_id" = ?')) {
                    return $mode === 'receipt_reverse_replay'
                        ? [(object) [
                            'id' => 303, 'entry_key' => self::ENTRY, 'posting_date' => '2026-12-12',
                            'reversal_reason' => 'Correct receipt posting.', 'balanced_total_bdt' => '250.00',
                        ]]
                        : [];
                }
                $entryId = (int) $bindings[0];

                return [(object) [
                    'id' => $entryId,
                    'entry_key' => '10000000-0000-4000-8000-000000000'.$entryId,
                    'kind' => 'posting',
                    'source_type' => $entryId === 301 ? 'sales_invoice' : 'customer_receipt',
                    'source_id' => $entryId === 301 ? self::INVOICE : self::RECEIPT,
                    'posting_date' => '2026-12-11',
                    'posted_by' => 9,
                ]];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "transfer"')) {
                return $mode === 'receipt_create_credit' ? [(object) ['invoice_key' => self::INVOICE, 'movement' => '-25.00']] : [];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "rf"')) {
                return $mode === 'receipt_reverse_after_refund' ? [(object) ['invoice_key' => self::INVOICE, 'refunded' => '50.00']] : [];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                return [
                    (object) ['line_number' => 1, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '250.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => null, 'invoice_key' => null],
                    (object) ['line_number' => 2, 'account_id' => 104, 'side' => 'credit', 'amount_bdt' => '250.00', 'supplier_id' => null, 'bill_key' => null, 'customer_id' => 7, 'invoice_key' => self::INVOICE],
                ];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected reversal SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): bool {
            $trace->writes[] = $sql;
            $trace->lines = [$bindings[0], $bindings[1], $bindings[3], $bindings[4], $bindings[7], $bindings[9], $bindings[10], $bindings[16]];

            $trace->target = [$bindings[12], $bindings[13]];

            return $mode !== 'refund_failure';
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createMock(FinancialPostingAuthorization::class);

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
