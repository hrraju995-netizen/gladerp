<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CustomerCreditNote;
use App\FinancialPostingAuthorization;
use App\Http\TradeReturnController;
use App\Models\User;
use App\OrderApprovalState;
use App\PostedJournalEntry;
use App\StockMovementKind;
use App\StockPostingAuthorization;
use App\StockPostingRequest;
use App\SupplierDebitNote;
use App\TradeOrderKind;
use App\TradeReturnDocument;
use App\TradeReturnService;
use App\VerifiedMfaSession;
use Brick\Math\BigDecimal;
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
class TradeReturnPersistenceBoundaryTest extends TestCase
{
    private const ORDER = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const FULFILMENT = '33333333-3333-4333-8333-333333333333';

    private const SECOND_INVOICE = '77777777-7777-4777-8777-777777777777';

    private const INVOICE = '66666666-6666-4666-8666-666666666666';

    private const PRIOR_RETURN = '55555555-5555-4555-8555-555555555555';

    private const RETURN_KEY = '44444444-4444-4444-8444-444444444444';

    public function test_itemized_credit_reverses_vat_and_discount_and_clears_rounding_on_final_return(): void
    {
        $invoice = (object) ['invoice_key' => self::INVOICE, 'customer_id' => 5, 'receivable_account_id' => 113,
            'credit_account_id' => 410, 'receivable_bdt' => '105.00'];
        $lines = [
            (object) ['account_id' => 113, 'side' => 'debit', 'amount_bdt' => '105.00', 'customer_id' => 5, 'invoice_key' => self::INVOICE],
            (object) ['account_id' => 515, 'side' => 'debit', 'amount_bdt' => '5.00'],
            (object) ['account_id' => 410, 'side' => 'credit', 'amount_bdt' => '100.00'],
            (object) ['account_id' => 231, 'side' => 'credit', 'amount_bdt' => '10.00'],
        ];
        $totals = [];
        foreach ([0, 1, 2] as $step) {
            $part = CustomerCreditNote::allocate($invoice, $lines, BigDecimal::of($step), BigDecimal::of($step + 1), BigDecimal::of(3));
            $this->assertSame(['credit', 'credit', 'debit', 'debit'], array_column($part, 'side'));
            foreach ($part as $line) {
                $id = $line['account_id'];
                $totals[$id] = ($totals[$id] ?? BigDecimal::zero())->plus($line['amount_bdt']);
            }
        }
        $this->assertSame([113 => '105.00', 515 => '5.00', 231 => '10.00', 410 => '100.00'], array_map('strval', $totals));
    }

    public function test_purchase_and_sales_return_posting_remain_disabled_without_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturn(Response::allow());
        $service = new TradeReturnService($unwiredConnection, $gate);

        try {
            $service->postTradeReturn($request, TradeOrderKind::Purchase, self::RETURN_KEY, 3);
            $this->fail('Purchase Return posted without StockPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }

        try {
            $service->postTradeReturn($request, TradeOrderKind::Sales, self::RETURN_KEY, 3);
            $this->fail('Sales Return posted without StockPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_supplier_debit_note_clears_tax_discount_and_ap_to_the_last_paisa(): void
    {
        $bill = (object) ['bill_key' => self::INVOICE, 'supplier_id' => 5, 'debit_account_id' => 12, 'payable_account_id' => 210, 'payable_bdt' => '100.01'];
        $lines = [
            (object) ['account_id' => 12, 'side' => 'debit', 'amount_bdt' => '100.00'],
            (object) ['account_id' => 13, 'side' => 'debit', 'amount_bdt' => '5.01'],
            (object) ['account_id' => 14, 'side' => 'credit', 'amount_bdt' => '5.00'],
            (object) ['account_id' => 210, 'side' => 'credit', 'amount_bdt' => '100.01', 'supplier_id' => 5, 'bill_key' => self::INVOICE],
        ];
        $totals = [];
        foreach ([0, 1, 2] as $step) {
            $part = SupplierDebitNote::allocate($bill, $lines, BigDecimal::of($step), BigDecimal::of($step + 1), BigDecimal::of(3));
            $this->assertSame(['debit', 'credit', 'debit', 'credit'], array_column($part, 'side'));
            foreach ($part as $line) {
                $id = $line['account_id'];
                $totals[$id] = ($totals[$id] ?? BigDecimal::zero())->plus($line['amount_bdt']);
            }
        }
        $this->assertSame([210 => '100.01', 13 => '5.01', 14 => '5.00', 12 => '100.00'], array_map(strval(...), $totals));
    }

    public function test_purchase_return_posting_replays_and_enforces_no_negative_stock(): void
    {
        $doc = $this->approvedReturn(TradeOrderKind::Purchase);

        foreach (['purchase_fresh', 'purchase_after_adjustment', 'purchase_replay', 'purchase_unbilled', 'purchase_short', 'purchase_failure', 'purchase_negative_stock'] as $mode) {
            [$service, $request, $trace] = $this->returnFixture($doc, $mode);
            $plan = null;
            try {
                $plan = $service->postTradeReturn($request, TradeOrderKind::Purchase, self::RETURN_KEY, 3);
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['purchase_short', 'purchase_failure', 'purchase_negative_stock']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['purchase.returns.post', 'purchase.returns.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if (in_array($mode, ['purchase_fresh', 'purchase_after_adjustment'], true)) {
                $this->assertNotNull($plan);
                $this->assertFalse($plan->replayed);
                $this->assertSame([self::LINE_1 => '7.500000'], $plan->remainingReturnableByLine);
                $this->assertSame(['10.000000', '7.500000'], $trace->beforeAfter);
                $this->assertCount(4, $trace->writes);
                $this->assertSame('375.00', $plan->debitNote['amount_bdt']);
                $this->assertSame([210, '375.00', 5, self::INVOICE, 'debit', 12, '375.00', 'credit'], $trace->credit);
                $this->assertStringContainsString('insert into "stock_ledger_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "trade_return_postings"', $trace->writes[1]);
            } elseif ($mode === 'purchase_unbilled') {
                $this->assertCount(2, $trace->writes);
                $this->assertNull($plan->debitNote);
            } elseif ($mode === 'purchase_replay') {
                $this->assertSame([self::INVOICE => '375.00'], $plan->debitNote['bills']);
                $this->assertNotNull($plan);
                $this->assertTrue($plan->replayed);
                $this->assertSame([], $plan->entries);
                $this->assertSame([self::LINE_1 => '7.500000'], $plan->remainingReturnableByLine);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($plan);
                $this->assertCount(match ($mode) {
                    'purchase_failure' => 4, 'purchase_short' => 2, default => 0
                }, $trace->writes);
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_reversed_purchase_return_stays_in_history_and_releases_quantities(): void
    {
        [$service, $request, $trace] = $this->returnFixture($this->approvedReturn(TradeOrderKind::Purchase), 'corrected_report');
        $report = $service->fulfilmentReturnReport($request, TradeOrderKind::Purchase, self::ORDER, self::FULFILMENT);
        $this->assertSame(0, $report['total_return_entries']);
        $this->assertSame('10.000000', $report['lines'][0]['net_quantity']);
        $this->assertSame([], $report['debit_notes']);
        $this->assertSame(121, $report['reversals'][0]->id);
        $this->assertSame([], $trace->writes);
        $this->assertSame([], $trace->unexpected);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_purchase_return_reversal_restores_stock_and_ap_once(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $doc = $this->approvedReturn(TradeOrderKind::Purchase);
        foreach (['fresh', 'replay', 'conflict', 'unbilled', 'missing', 'spent', 'later', 'consumed', 'short', 'tampered', 'partial', 'closed', 'failure', 'wrong_bill', 'audit_failure', 'dependent'] as $case) {
            [$service, $request, $trace] = $this->returnFixture($doc, 'undo_purchase_'.$case);
            try {
                $result = $service->reversePurchaseReturn($request, self::RETURN_KEY, self::ORDER, 'Wrong return.');
                $this->assertContains($case, ['fresh', 'unbilled', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame($case === 'unbilled' ? null : 121, $result['debit_note_reversal_id']);
                $this->assertCount(match ($case) {
                    'replay' => 0,'unbilled' => 2,default => 4
                }, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame(['4.000000', '6.500000'], $trace->beforeAfter);
                    $this->assertStringContainsString('purchase_return_reversals', end($trace->writes));
                }
                if ($case === 'fresh') {
                    $this->assertSame([210, '375.00', 5, self::INVOICE, 'credit', 12, '375.00', 'debit'], $trace->credit);
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'unbilled', 'replay'], $case);
                $this->assertCount(match ($case) {
                    'failure' => 3,'audit_failure' => 4,default => 0
                }, $trace->writes, $case);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['accounting.journals.reverse', 'purchase.returns.post', 'purchase.returns.post', 'accounting.journals.reverse'], $trace->abilities);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_sales_return_reversal_is_atomic_scoped_and_replay_safe(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $doc = $this->approvedReturn(TradeOrderKind::Sales);
        foreach (['fresh', 'unbilled', 'replay', 'conflict', 'spent', 'later', 'consumed', 'short', 'tampered', 'partial', 'closed', 'failure'] as $case) {
            [$service, $request, $trace] = $this->returnFixture($doc, 'undo_'.$case);
            try {
                $result = $service->reverseSalesReturn($request, self::RETURN_KEY, self::ORDER, 'Wrong return.');
                $this->assertContains($case, ['fresh', 'unbilled', 'replay']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame(120, $result['cogs_reversal_id']);
                $this->assertSame($case === 'unbilled' ? null : 121, $result['credit_note_reversal_id']);
                $this->assertCount(match ($case) {
                    'replay' => 0, 'unbilled' => 3, default => 5
                }, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame(['4.000000', '1.500000'], $trace->beforeAfter);
                    $this->assertSame([102, '250.00', 'credit', 510, '250.00', 'debit'], $trace->journal);
                    if ($case === 'fresh') {
                        $this->assertSame([113, '375.00', 5, self::INVOICE, 'debit', 410, '375.00', 'credit'], $trace->credit);
                    }
                }
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['fresh', 'unbilled', 'replay'], $case);
                $this->assertCount($case === 'failure' ? 5 : 0, $trace->writes, $case);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['accounting.journals.reverse', 'sales.returns.post', 'sales.returns.post', 'accounting.journals.reverse'], $trace->abilities);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_sales_return_posting_replays_and_blocks_over_return(): void
    {
        $doc = $this->approvedReturn(TradeOrderKind::Sales);

        $container = new Container;
        $container->instance('config', new Repository(['business' => require dirname(__DIR__, 2).'/config/business.php']));
        Container::setInstance($container);
        foreach (['sales_fresh', 'replacement', 'sales_final', 'split', 'unbilled', 'sales_replay', 'sales_over_return', 'missing', 'reversed', 'locked', 'backdated', 'prior_mismatch', 'changed_cost', 'write_failure', 'credit_failure', 'short_invoice'] as $mode) {
            [$service, $request, $trace] = $this->returnFixture($doc, $mode);
            $plan = null;
            try {
                $plan = $service->postTradeReturn($request, TradeOrderKind::Sales, self::RETURN_KEY, 3);
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['sales_over_return', 'missing', 'reversed', 'locked', 'backdated', 'prior_mismatch', 'changed_cost', 'write_failure', 'credit_failure', 'short_invoice']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['sales.returns.post', 'sales.returns.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if (in_array($mode, ['sales_fresh', 'replacement', 'sales_final'], true)) {
                $this->assertNotNull($plan);
                $this->assertFalse($plan->replayed);
                $this->assertSame([self::LINE_1 => $mode === 'sales_final' ? '0.000000' : '7.500000'], $plan->remainingReturnableByLine);
                $this->assertSame($mode === 'sales_final' ? ['12.500000', '15.000000'] : ['5.000000', '7.500000'], $trace->beforeAfter);
                $this->assertCount(6, $trace->writes);
                $this->assertSame('375.00', $plan->creditNote['amount_bdt']);
                $this->assertSame([self::INVOICE => '375.00'], $plan->creditNote['invoices']);
                $this->assertSame([113, '375.00', 5, self::INVOICE, 'credit', 410, '375.00', 'debit'], $trace->credit);
                $this->assertSame(81, $plan->journalEntryId);
                $this->assertSame('250.00', $plan->cogsReversedBdt);
                $this->assertSame([12, '250.00', 'debit', 51, '250.00', 'credit'], $trace->journal);
            } elseif ($mode === 'split') {
                $this->assertSame('375.00', $plan->creditNote['amount_bdt']);
                $this->assertSame([self::INVOICE => '150.00', self::SECOND_INVOICE => '225.00'], $plan->creditNote['invoices']);
                $this->assertSame([self::INVOICE, '150.00', self::SECOND_INVOICE, '225.00'], $trace->allocations);
            } elseif ($mode === 'unbilled') {
                $this->assertNull($plan->creditNote);
                $this->assertCount(4, $trace->writes);
            } elseif ($mode === 'sales_replay') {
                $this->assertSame('375.00', $plan->creditNote['amount_bdt']);
                $this->assertSame('91', $plan->creditNote['journal_entry_id']);
                $this->assertSame(81, $plan->journalEntryId);
                $this->assertSame('250.00', $plan->cogsReversedBdt);
                $this->assertNotNull($plan);
                $this->assertTrue($plan->replayed);
                $this->assertSame([], $plan->entries);
                $this->assertSame([self::LINE_1 => '7.500000'], $plan->remainingReturnableByLine);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($plan);
                $this->assertCount(match ($mode) {
                    'sales_over_return' => 0,
                    'credit_failure' => 6,
                    'write_failure', 'short_invoice' => 4,
                    default => 2,
                }, $trace->writes);
            }
        }
    }

    public function test_draft_create_revise_and_blocked_return_after_posting(): void
    {
        $doc = $this->approvedReturn(TradeOrderKind::Purchase);

        foreach (['create_fresh', 'create_replay'] as $mode) {
            [$service, $request, $trace] = $this->returnFixture($doc, $mode);
            $result = $service->createReturnDraft(
                $request,
                TradeOrderKind::Purchase,
                self::RETURN_KEY,
                self::ORDER,
                self::FULFILMENT,
                3,
                '2026-12-11',
                'Damaged cartons received.',
                [['order_line_key' => self::LINE_1, 'quantity' => '2.500000', 'condition_note' => 'Torn box']],
            );
            $this->assertSame(['purchase.returns.create', 'purchase.returns.create'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame($mode === 'create_replay', $result['replayed']);
            $this->assertSame([self::LINE_1 => '7.500000'], $result['remaining_returnable_by_line']);
        }

        [$sales, $salesRequest] = $this->returnFixture($this->approvedReturn(TradeOrderKind::Sales), 'create_fresh');
        $replacement = $sales->createReturnDraft($salesRequest, TradeOrderKind::Sales, self::RETURN_KEY, self::ORDER,
            self::FULFILMENT, 3, '2026-12-11', 'Damaged cartons received.',
            [['order_line_key' => self::LINE_1, 'quantity' => '2.500000', 'condition_note' => 'Torn box']]);
        $this->assertSame([self::LINE_1 => '7.500000'], $replacement['remaining_returnable_by_line']);

        [$reviseService, $reviseRequest, $reviseTrace] = $this->returnFixture($doc, 'revise');
        $revised = $reviseService->reviseReturnDraft(
            $reviseRequest,
            TradeOrderKind::Purchase,
            self::RETURN_KEY,
            1,
            '2026-12-11',
            'Updated return quantity.',
            [['order_line_key' => self::LINE_1, 'quantity' => '4.000000', 'condition_note' => 'Wet bags']],
        );
        $this->assertSame(['purchase.returns.edit', 'purchase.returns.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame('4.000000', $revised->lines[0]['quantity']);

        [$blockedService, $blockedRequest, $blockedTrace] = $this->returnFixture($doc, 'return_blocked');
        try {
            $blockedService->reviewReturnDraft(
                $blockedRequest,
                TradeOrderKind::Purchase,
                self::RETURN_KEY,
                3,
                'return',
                'Attempt reopen after posting.',
            );
            $this->fail('Posted trade return was allowed to return to draft.');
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
        $gate->expects($this->once())->method('authorize')->with('sales.returns.create')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(TradeReturnService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new TradeReturnController)->storeSalesReturnDraft(
            new Request([], ['return_key' => 'invalid']),
            'bad-order',
            'bad-delivery',
        );
    }

    private function approvedReturn(TradeOrderKind $kind): TradeReturnDocument
    {
        return TradeReturnDocument::draft(
            self::RETURN_KEY,
            $kind,
            self::FULFILMENT,
            3,
            self::ORDER,
            5,
            1,
            '2026-12-11',
            'Damaged cartons received.',
            [['order_line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']],
            [self::LINE_1 => '0.000000'],
            [['order_line_key' => self::LINE_1, 'quantity' => '2.500000', 'condition_note' => 'Torn box']],
            9,
        )->submit(8, 1)->approve(11, 2);
    }

    /**
     * @return array{TradeReturnService, Request, \stdClass}
     */
    private function returnFixture(TradeReturnDocument $approvedDoc, string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => [], 'beforeAfter' => []];
        $kind = $approvedDoc->orderKind;

        $draftDoc = TradeReturnDocument::draft(
            self::RETURN_KEY,
            $kind,
            self::FULFILMENT,
            3,
            self::ORDER,
            5,
            1,
            '2026-12-11',
            'Damaged cartons received.',
            [['order_line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']],
            [self::LINE_1 => '0.000000'],
            [['order_line_key' => self::LINE_1, 'quantity' => '2.500000', 'condition_note' => 'Torn box']],
            9,
        );
        $activeDoc = in_array($mode, ['create_fresh', 'create_replay', 'revise'], true)
            ? $draftDoc
            : $approvedDoc;
        $snapshot = $activeDoc->snapshot();

        $postingRequest = new StockPostingRequest(
            $kind === TradeOrderKind::Purchase ? StockMovementKind::Issue : StockMovementKind::Receipt,
            9,
            10,
            1,
            $kind === TradeOrderKind::Purchase ? 'purchase_return' : 'sales_return',
            self::RETURN_KEY,
            self::LINE_1,
            '2.500000',
            null,
            null,
        );
        $postingFingerprint = $postingRequest->fingerprint();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0, 1, 1, 1, 1);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
            ->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (
            $mode, $trace, $kind, $activeDoc, $snapshot, $postingFingerprint
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if ($mode === 'corrected_report') {
                if (str_contains($sql, 'from "stock_ledger_entries" as "sle"')) {
                    $this->assertContains('purchase_return_reversal', $bindings);
                    $this->assertStringContainsString('"sle"."source_id" not in', $sql);

                    return [];
                }
                if (str_contains($sql, 'from "trade_return_postings" as "t"')) {
                    $this->assertContains(self::FULFILMENT, $bindings);
                    $this->assertContains(self::ORDER, $bindings);
                    $this->assertContains('purchase', $bindings);
                    if (str_contains($sql, 'join "purchase_return_reversals"')) {
                        return [(object) ['return_key' => self::RETURN_KEY, 'id' => 121, 'posting_date' => '2026-12-18', 'reversal_reason' => 'Wrong return.']];
                    }
                    $this->assertStringContainsString('not exists', $sql);

                    return [];
                }
            }
            $purchaseUndo = str_starts_with($mode, 'undo_purchase_');
            if ($purchaseUndo) {
                $mode = str_replace('undo_purchase_', 'undo_', $mode);
            }
            if (str_starts_with($sql, 'select') && str_contains($sql, 'from "purchase_return_reversals"') && ! str_contains($sql, 'stock_ledger_entries')) {
                return in_array($mode, ['undo_replay', 'undo_conflict'], true) ? [(object) ['actor_id' => 9, 'reversal_key' => self::ORDER, 'posting_date' => '2026-12-18', 'journal_entry_id' => 121, 'reversal_reason' => $mode === 'undo_conflict' ? 'Other' : 'Wrong return.']] : [];
            }
            if (str_starts_with($mode, 'purchase_')) {
                $debit = PostedJournalEntry::posting(92, self::PRIOR_RETURN, 'supplier_debit_note', self::RETURN_KEY, '2026-12-11', 9, [
                    ['account_id' => 210, 'side' => 'debit', 'amount_bdt' => '375.00', 'supplier_id' => 5, 'bill_key' => self::INVOICE],
                    ['account_id' => 12, 'side' => 'credit', 'amount_bdt' => '375.00'],
                ]);
                if (str_contains($sql, 'from "journal_entries" as "debit"')) {
                    return [(object) ['id' => 92, 'entry_key' => self::PRIOR_RETURN, 'source_type' => $debit->sourceType, 'source_id' => self::RETURN_KEY,
                        'posted_by' => 9, 'posting_date' => $debit->postingDate, 'balanced_total_bdt' => '375.00', 'request_hash' => $debit->fingerprint()]];
                }
                if (str_contains($sql, 'from "supplier_bill_postings" as "bill"')) {
                    return $mode === 'purchase_unbilled' ? [] : [(object) ['bill_key' => self::INVOICE, 'supplier_id' => 5, 'warehouse_id' => 1,
                        'debit_account_id' => 12, 'payable_account_id' => 210, 'payable_bdt' => '1500.00', 'journal_entry_id' => 90, 'posting_date' => '2026-12-10']];
                }
                if (str_contains($sql, 'from "supplier_bill_allocation_lines" as "item"')) {
                    if ($mode === 'purchase_after_adjustment') {
                        $this->assertStringContainsString('goods_receipt_reversals', $sql);
                        $line = ['order_line_key' => self::LINE_1, 'product_id' => 10, 'bill_key' => self::INVOICE, 'unit_price_bdt' => '150.00'];

                        return [(object) ($line + ['receipt_key' => self::PRIOR_RETURN, 'cancelled_receipt' => self::PRIOR_RETURN, 'quantity' => '4']),
                            (object) ($line + ['receipt_key' => self::FULFILMENT, 'quantity' => '6'])];
                    }

                    return [(object) ['receipt_key' => self::FULFILMENT, 'order_line_key' => self::LINE_1, 'product_id' => 10, 'bill_key' => self::INVOICE,
                        'quantity' => $mode === 'purchase_short' ? '1' : '10', 'unit_price_bdt' => '150.00']];
                }
                if ($mode === 'purchase_after_adjustment' && str_contains($sql, 'from "journal_entry_lines" as "dn"')) {
                    return [(object) ['bill_key' => self::INVOICE, 'debited' => '600.00']];
                }
                if (str_contains($sql, 'from "journal_entry_lines" as "dn"') || str_contains($sql, 'from "stock_ledger_entries" as "returned"')) {
                    return [];
                }
                if (str_contains($sql, 'from "journal_entry_lines"')) {
                    return $bindings[0] === 92 ? array_map(static fn (array $line): object => (object) $line, $debit->lines) : [
                        (object) ['account_id' => 12, 'side' => 'debit', 'amount_bdt' => '1500.00'],
                        (object) ['account_id' => 210, 'side' => 'credit', 'amount_bdt' => '1500.00', 'supplier_id' => 5, 'bill_key' => self::INVOICE],
                    ];
                }
                if (str_contains($sql, 'insert into "journal_entries"')) {
                    $trace->writes[] = $sql;
                    $this->assertSame(['posting', 'supplier_debit_note', self::RETURN_KEY, '2026-12-11', '375.00'], array_slice($bindings, 1, 5));

                    return [(object) ['id' => 92]];
                }
            }
            if (str_contains($sql, 'from "sales_delivery_postings"')) {
                $this->assertContains('delivery_reversal', $bindings);

                return [(object) ['delivery_version' => 3]];
            }
            if (str_starts_with($mode, 'undo_')) {
                $cost = PostedJournalEntry::posting(110, self::LINE_1, 'sales_return_cogs', self::RETURN_KEY, '2026-12-11', 9, [
                    ['account_id' => 102, 'amount_bdt' => '250.00', 'side' => 'debit'],
                    ['account_id' => 510, 'amount_bdt' => '250.00', 'side' => 'credit'],
                ]);
                $note = PostedJournalEntry::posting(111, self::PRIOR_RETURN, 'customer_credit_note', self::RETURN_KEY, '2026-12-11', 9, [
                    ['account_id' => 113, 'amount_bdt' => '375.00', 'side' => 'credit', 'customer_id' => 5, 'invoice_key' => self::INVOICE],
                    ['account_id' => 410, 'amount_bdt' => '375.00', 'side' => 'debit'],
                ]);
                if ($purchaseUndo) {
                    $note = PostedJournalEntry::posting(111, self::PRIOR_RETURN, 'supplier_debit_note', self::RETURN_KEY, '2026-12-11', 9, [
                        ['account_id' => 210, 'side' => 'debit', 'amount_bdt' => '375.00', 'supplier_id' => 5, 'bill_key' => self::INVOICE],
                        ['account_id' => 12, 'side' => 'credit', 'amount_bdt' => '375.00'],
                    ]);
                    if (str_contains($sql, 'from "supplier_bill_postings" as "bill"')) {
                        return $mode === 'undo_missing' ? [(object) ['bill_key' => self::INVOICE]] : [];
                    }
                    if (str_contains($sql, 'from "supplier_bill_postings" as "p"')) {
                        return $mode === 'undo_wrong_bill' ? [] : [(object) ['bill_key' => self::INVOICE]];
                    }
                    if (str_contains($sql, 'from "journal_entry_lines" as "balance"')) {
                        return $mode === 'undo_dependent' ? [(object) ['bill_key' => self::INVOICE]] : [];
                    }
                    if (str_contains($sql, 'from "journal_entries" as "later"')) {
                        return $mode === 'undo_later' ? [(object) ['id' => 114]] : [];
                    }
                    if (str_contains($sql, 'from "journal_entries" as "used"')) {
                        $this->assertContains('supplier_credit_refund', $bindings);
                        $this->assertContains('supplier_credit_application', $bindings);
                    }
                }
                if (str_contains($sql, 'from "trade_return_postings" as "later"')) {
                    return $mode === 'undo_later' ? [(object) ['id' => 114]] : [];
                }
                if (str_contains($sql, 'from "trade_return_postings"')) {
                    return [(object) ['actor_id' => 9, 'recorded_at' => '2026-12-11 10:00:00', 'return_hash' => $activeDoc->workflow->contentHash, 'return_version' => 3]];
                }
                if (str_contains($sql, 'from "journal_entries" as "used"')) {
                    $this->assertContains(self::PRIOR_RETURN.':%', $bindings);

                    return $mode === 'undo_spent' ? [(object) ['id' => 115]] : [];
                }
                if (str_contains($sql, 'from "journal_entries"')) {
                    if (str_contains($sql, '"reverses_entry_id" =')) {
                        if (! in_array($mode, ['undo_replay', 'undo_conflict', 'undo_partial'], true) || ($mode === 'undo_partial' && $bindings[0] === 111)) {
                            return [];
                        }
                        $undo = $bindings[0] === 110 ? $cost->reverse(120, self::ORDER, '2026-12-18', 9, 'Wrong return.')
                            : $note->reverse(121, $purchaseUndo ? self::ORDER : self::FULFILMENT, '2026-12-18', 9, 'Wrong return.');

                        return [(object) ['id' => $undo->entryId, 'entry_key' => $undo->entryKey, 'posting_date' => $undo->postingDate,
                            'posted_by' => 9, 'reversal_reason' => $mode === 'undo_conflict' ? 'Other' : 'Wrong return.', 'request_hash' => $undo->fingerprint()]];
                    }

                    return array_map(static fn ($j) => (object) ['id' => $j->entryId, 'source_type' => $j->sourceType, 'source_id' => self::RETURN_KEY,
                        'entry_key' => $j->entryKey, 'posted_by' => 9, 'posting_date' => $j->postingDate, 'balanced_total_bdt' => $j->balancedTotalBdt,
                        'request_hash' => $mode === 'undo_tampered' ? 'bad' : $j->fingerprint()], $purchaseUndo ? (in_array($mode, ['undo_unbilled', 'undo_missing'], true) ? [] : [$note]) : ($mode === 'undo_unbilled' ? [$cost] : [$cost, $note]));
                }
                if (str_contains($sql, 'from "journal_entry_lines"')) {
                    return array_map(static fn (array $line): object => (object) $line, ($bindings[0] === 110 ? $cost : $note)->lines);
                }
                if (str_contains($sql, 'from "stock_ledger_entries"')) {
                    if (str_contains($sql, '"on_hand_after"')) {
                        return [(object) ['on_hand_after' => $mode === 'undo_short' ? '1.000000' : '4.000000']];
                    }
                    if (str_contains($sql, '"id" >')) {
                        return $mode === 'undo_consumed' ? [(object) ['id' => 710]] : [];
                    }
                    $common = ['source_line' => self::LINE_1, 'quantity' => '2.500000', 'actor_id' => 9, 'warehouse_id' => 1, 'product_id' => 10];
                    if ($purchaseUndo) {
                        $rows = [(object) ($common + ['id' => 701, 'source_type' => 'purchase_return', 'kind' => 'issue', 'on_hand_before' => '6.500000', 'on_hand_after' => '4.000000', 'request_hash' => $postingFingerprint])];
                        if (in_array($mode, ['undo_replay', 'undo_conflict', 'undo_partial'], true)) {
                            $receipt = new StockPostingRequest(StockMovementKind::Receipt, 9, 10, 1, 'purchase_return_reversal', self::RETURN_KEY, self::LINE_1, '2.500000');
                            $rows[] = (object) ($common + ['id' => 702, 'source_type' => $receipt->sourceType, 'kind' => 'receipt', 'request_hash' => $receipt->fingerprint()]);
                        }

                        return $rows;
                    }
                    $rows = [(object) ($common + ['id' => 701, 'source_type' => 'sales_return', 'kind' => 'receipt', 'request_hash' => $postingFingerprint])];
                    if ($mode === 'undo_replay') {
                        $issue = new StockPostingRequest(StockMovementKind::Issue, 9, 10, 1, 'sales_return_reversal', self::RETURN_KEY, self::LINE_1, '2.500000');
                        $rows[] = (object) ($common + ['id' => 702, 'source_type' => $issue->sourceType, 'kind' => 'issue', 'request_hash' => $issue->fingerprint()]);
                    }

                    return $rows;
                }
                if (str_contains($sql, 'insert into "journal_entries"')) {
                    $trace->writes[] = $sql;
                    $this->assertSame(['reversal', $bindings[4] === 'sales_return_cogs' ? 110 : 111, 'Wrong return.'], array_slice($bindings, 1, 3));

                    return [(object) ['id' => $bindings[2] + 10]];
                }
            }
            if (str_contains($sql, 'insert into "stock_ledger_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;
                $trace->beforeAfter = [$bindings[11], $bindings[12]];

                return [(object) ['id' => 701]];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"')) {
                return $mode === 'locked' ? [(object) ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']] : [];
            }
            if (str_contains($sql, 'from "sales_invoice_postings" as "p"')) {
                if ($mode === 'split') {
                    $scope = ['warehouse_id' => 1, 'customer_id' => 5, 'receivable_account_id' => 113, 'credit_account_id' => 410,
                        'posting_date' => '2026-12-10', 'delivery_version' => 3];

                    return [(object) ($scope + ['invoice_key' => self::INVOICE, 'journal_entry_id' => 90, 'receivable_bdt' => '150.00', 'unrounded_subtotal_bdt' => '150']),
                        (object) ($scope + ['invoice_key' => self::SECOND_INVOICE, 'journal_entry_id' => 92, 'receivable_bdt' => '1350.00', 'unrounded_subtotal_bdt' => '1350'])];
                }

                return $mode === 'unbilled' ? [] : [(object) ['invoice_key' => self::INVOICE, 'warehouse_id' => 1, 'customer_id' => 5,
                    'journal_entry_id' => 90, 'receivable_account_id' => 113, 'credit_account_id' => 410,
                    'receivable_bdt' => '1500.00', 'posting_date' => '2026-12-10', 'delivery_version' => 3, 'unrounded_subtotal_bdt' => '1500']];
            }
            if (str_contains($sql, 'from "sales_invoice_draft_lines"')) {
                return [(object) ['order_line_key' => self::LINE_1, 'quantity' => $mode === 'split' ? ($bindings[0] === self::INVOICE ? '1' : '9') : ($mode === 'short_invoice' ? '1' : '10'), 'product_id' => 10, 'unit_price_bdt' => '150.00']];
            }
            if (str_contains($sql, 'from "trade_return_postings" as "t"')) {
                $this->assertStringContainsString('"undo"."id" is null', $sql);

                return $mode === 'sales_final' ? [(object) ['source_line' => self::LINE_1, 'quantity' => '7.500000']] : [];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                if ($bindings[0] === 'customer_credit_note') {
                    return [(object) ['id' => 91, 'entry_key' => self::RETURN_KEY, 'posted_by' => 9]];
                }
                if (str_contains($sql, 'reverses_entry_id')) {
                    return $mode === 'reversed' ? [(object) ['id' => 99]] : [];
                }
                if ($mode === 'sales_replay') {
                    $this->assertSame(['sales_return_cogs', self::RETURN_KEY, 'posting'], $bindings);

                    return [(object) ['id' => 81, 'posted_by' => 9, 'balanced_total_bdt' => '250.00']];
                }
                if ($bindings[0] === 'sales_return_cogs') {
                    $this->assertSame(self::PRIOR_RETURN, $bindings[1]);

                    return [(object) ['id' => 80, 'posted_by' => 8, 'balanced_total_bdt' => $mode === 'prior_mismatch' ? '751.00' : '750.00']];
                }
                $this->assertSame(['sales_delivery_cogs', self::FULFILMENT, 'posting'], $bindings);

                return $mode === 'missing' ? [] : [(object) ['id' => 71, 'posted_by' => 8, 'posting_date' => $mode === 'backdated' ? '2026-12-12' : '2026-12-10', 'balanced_total_bdt' => '1000.00']];
            }
            if (str_contains($sql, 'from "ledger_accounts"')) {
                return [(object) ['id' => 51, 'code' => '5100', 'classification' => 'expenses'],
                    (object) ['id' => 12, 'code' => '1210', 'classification' => 'assets']];
            }
            if (str_contains($sql, 'from "journal_entry_lines" as "cn"')) {
                return $mode === 'sales_final' ? [(object) ['invoice_key' => self::INVOICE, 'credited' => '1125.00']] : [];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                if ($mode === 'split' && in_array($bindings[0], [90, 92], true)) {
                    $amount = $bindings[0] === 90 ? '150.00' : '1350.00';

                    return [(object) ['account_id' => 113, 'side' => 'debit', 'amount_bdt' => $amount, 'customer_id' => 5, 'invoice_key' => $bindings[0] === 90 ? self::INVOICE : self::SECOND_INVOICE],
                        (object) ['account_id' => 410, 'side' => 'credit', 'amount_bdt' => $amount]];
                }
                if ($bindings[0] === 90) {
                    return [(object) ['account_id' => 113, 'side' => 'debit', 'amount_bdt' => '1500.00', 'customer_id' => 5, 'invoice_key' => self::INVOICE],
                        (object) ['account_id' => 410, 'side' => 'credit', 'amount_bdt' => '1500.00']];
                }
                if ($bindings[0] === 91) {
                    return [(object) ['invoice_key' => self::INVOICE, 'amount_bdt' => '375.00']];
                }

                return [(object) ['account_id' => 51, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                    (object) ['account_id' => 12, 'side' => 'credit', 'amount_bdt' => '1000.00']];
            }
            if (str_contains($sql, 'insert into "journal_entries"')) {
                $trace->writes[] = $sql;
                if ($bindings[2] === 'customer_credit_note') {
                    $this->assertSame(['posting', 'customer_credit_note', self::RETURN_KEY, '2026-12-11', '375.00'], array_slice($bindings, 1, 5));

                    return [(object) ['id' => 91]];
                }
                $this->assertSame(['posting', 'sales_return_cogs', self::RETURN_KEY, '2026-12-11', '250.00'], array_slice($bindings, 1, 5));

                return [(object) ['id' => 81]];
            }
            if (str_contains($sql, 'from "opening_stock_unit_costs"')) {
                return [(object) ['stock_ledger_entry_id' => 1, 'unit_cost_bdt' => $mode === 'changed_cost' ? '110.00' : '100.00']];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "trade_order_documents"')) {
                return [(object) [
                    'order_key' => self::ORDER,
                    'kind' => $kind->value,
                    'supplier_id' => $kind === TradeOrderKind::Purchase ? 5 : null,
                    'customer_id' => $kind === TradeOrderKind::Sales ? 5 : null,
                    'warehouse_id' => 1,
                    'state' => 'approved',
                ]];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return [(object) ['warehouse_id' => 1]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['id' => 1, 'is_active' => true]];
            }
            if (str_contains($sql, 'from "suppliers"') || str_contains($sql, 'from "customers"')) {
                return [(object) ['id' => 5, 'is_active' => true]];
            }
            if (str_contains($sql, 'from "trade_fulfilment_drafts"')) {
                return [(object) [
                    'draft_key' => self::FULFILMENT,
                    'order_key' => self::ORDER,
                    'order_kind' => $kind->value,
                    'warehouse_id' => 1,
                    'state' => 'approved',
                ]];
            }
            if (str_contains($sql, 'from "goods_receipt_postings"')) {
                return [(object) ['receipt_version' => 3]];
            }
            if (str_contains($sql, 'from "trade_fulfilment_draft_lines"')) {
                return [(object) ['order_line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']];
            }
            if (str_contains($sql, 'from "products"')) {
                return [(object) ['id' => 10, 'is_active' => true, 'code' => 'A', 'name' => 'A', 'unit' => 'kg']];
            }
            if (str_contains($sql, 'from "trade_return_drafts"')) {
                return [(object) [
                    'return_key' => $activeDoc->returnKey,
                    'order_kind' => $activeDoc->orderKind->value,
                    'fulfilment_key' => $activeDoc->fulfilmentKey,
                    'fulfilment_version' => $activeDoc->fulfilmentVersion,
                    'order_key' => $activeDoc->orderKey,
                    'supplier_id' => $kind === TradeOrderKind::Purchase ? $activeDoc->partyId : null,
                    'customer_id' => $kind === TradeOrderKind::Sales ? $activeDoc->partyId : null,
                    'warehouse_id' => $activeDoc->warehouseId,
                    'return_date' => $activeDoc->returnDate,
                    'reason' => $activeDoc->reason,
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
            if (str_contains($sql, 'from "trade_return_draft_lines"')) {
                if (str_contains($sql, 'group by "item"."order_line_key"')) {
                    $this->assertContains($kind === TradeOrderKind::Sales ? 'sales_return_reversal' : 'purchase_return_reversal', $bindings);
                    $this->assertStringContainsString('not exists', $sql);

                    return [];
                }

                return [(object) [
                    'order_line_key' => self::LINE_1,
                    'product_id' => 10,
                    'quantity' => '2.500000',
                    'condition_note' => 'Torn box',
                    'position' => 1,
                ]];
            }
            if (str_contains($sql, 'from "stock_ledger_entries"')) {
                if (str_contains($sql, 'order by "id"')) {
                    $base = ['product_id' => 10, 'warehouse_id' => 1, 'source_line' => self::LINE_1, 'recorded_at' => '2026-12-10'];

                    return [
                        (object) ($base + ['id' => 1, 'kind' => 'opening', 'source_type' => 'opening_stock', 'source_id' => '1', 'quantity' => '15.000000']),
                        (object) ($base + ['id' => 2, 'kind' => 'issue', 'source_type' => 'delivery', 'source_id' => self::FULFILMENT, 'quantity' => '10.000000']),
                        ...(in_array($mode, ['sales_final', 'prior_mismatch'], true) ? [
                            (object) ($base + ['id' => 700, 'kind' => 'receipt', 'source_type' => 'sales_return', 'source_id' => self::PRIOR_RETURN, 'quantity' => '7.500000']),
                        ] : []),
                        ...($mode === 'replacement' ? [
                            (object) ($base + ['id' => 698, 'kind' => 'receipt', 'source_type' => 'sales_return', 'source_id' => self::PRIOR_RETURN, 'quantity' => '10.000000']),
                            (object) ($base + ['id' => 699, 'kind' => 'issue', 'source_type' => 'sales_return_reversal', 'source_id' => self::PRIOR_RETURN, 'quantity' => '10.000000']),
                        ] : []),
                        (object) ($base + ['id' => 701, 'kind' => 'receipt', 'source_type' => 'sales_return', 'source_id' => self::RETURN_KEY, 'quantity' => '2.500000']),
                    ];
                }
                if (str_contains($sql, 'group by "sle"."source_line"')) {
                    if ($mode === 'replacement') {
                        $this->assertContains('sales_return_reversal', $bindings);
                        $this->assertStringContainsString('"sle"."source_id" not in', $sql);
                    }
                    if (in_array($mode, ['sales_final', 'prior_mismatch'], true)) {
                        return [(object) ['source_line' => self::LINE_1, 'returned_quantity' => '7.500000']];
                    }
                    if ($mode === 'sales_over_return') {
                        return [(object) ['source_line' => self::LINE_1, 'returned_quantity' => '8.000000']];
                    }
                    if (in_array($mode, ['purchase_replay', 'sales_replay'], true)) {
                        return [(object) ['source_line' => self::LINE_1, 'returned_quantity' => '2.500000']];
                    }

                    return [];
                }
                if (str_contains($sql, 'group by "product_id"')) {
                    $balance = match ($mode) {
                        'purchase_negative_stock' => '1.000000',
                        'sales_fresh', 'replacement' => '5.000000',
                        'sales_final', 'prior_mismatch' => '12.500000',
                        default => '10.000000',
                    };

                    return [(object) ['product_id' => 10, 'balance' => $balance]];
                }
                if (in_array($mode, ['purchase_replay', 'sales_replay'], true)) {
                    return [(object) ['id' => 701, 'source_line' => self::LINE_1, 'request_hash' => $postingFingerprint]];
                }

                return [];
            }
            if (str_contains($sql, 'from "trade_return_postings"')) {
                if (str_contains($sql, 'select "return_key"') && str_contains($sql, '"fulfilment_key"')) {
                    $rows = [(object) ['return_key' => self::RETURN_KEY, 'fulfilment_key' => self::FULFILMENT]];
                    if (in_array($mode, ['sales_final', 'prior_mismatch', 'replacement'], true)) {
                        $rows[] = (object) ['return_key' => self::PRIOR_RETURN, 'fulfilment_key' => self::FULFILMENT];
                    }

                    return $rows;
                }
                if (in_array($mode, ['purchase_replay', 'sales_replay', 'return_blocked'], true)) {
                    return [(object) [
                        'return_key' => self::RETURN_KEY,
                        'return_version' => 3,
                        'return_hash' => $activeDoc->workflow->contentHash,
                    ]];
                }

                return [];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected return SQL: '.$sql);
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
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): bool {
            $trace->writes[] = $sql;
            if (str_contains($sql, 'insert into "purchase_return_reversals"')) {
                return $mode !== 'undo_purchase_audit_failure';
            }
            if (str_contains($sql, 'insert into "journal_entry_lines"')) {
                if (in_array($bindings[0], [113, 210], true)) {
                    if ($mode === 'split') {
                        $trace->allocations = [$bindings[4], $bindings[1], $bindings[22], $bindings[19]];
                    }
                    $trace->credit = [$bindings[0], $bindings[1], $bindings[0] === 210 ? $bindings[8] : $bindings[3],
                        $bindings[0] === 210 ? $bindings[2] : $bindings[4], $bindings[7], $bindings[9], $bindings[10], $bindings[16]];

                    return ! in_array($mode, ['credit_failure', 'undo_failure', 'purchase_failure', 'undo_purchase_failure'], true);
                }
                $trace->journal = [$bindings[0], $bindings[1], $bindings[7], $bindings[9], $bindings[10], $bindings[16]];

                return $mode !== 'write_failure';
            }

            return true;
        });

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(str_starts_with($mode, 'undo_') ? 4 : 2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(str_starts_with($mode, 'undo_') ? 4 : 2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createMock(StockPostingAuthorization::class);

        $finance = $this->createMock(FinancialPostingAuthorization::class);
        if (in_array($mode, ['undo_closed', 'undo_purchase_closed'], true)) {
            $finance->expects($this->once())->method('authorizeJournalReversal')->willThrowException(new DomainException('Closed period'));
        }

        return [new TradeReturnService($connection, $gate, $policy, $finance), $request, $trace];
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
