<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CommercialChargeBreakdown;
use App\CommercialChargePostingAuthorization;
use App\CommercialSettlementService;
use App\FinancialPostingAuthorization;
use App\GeneralLedgerReport;
use App\Http\CommercialSettlementController;
use App\Models\User;
use App\PostedJournalEntry;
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
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Mocked PostgreSQL boundary tests for itemized charges & Q35 delivery eligibility. */
class CommercialSettlementBoundaryTest extends TestCase
{
    private const BILL_KEY = '11111111-1111-4111-8111-111111111111';

    private const ENTRY_KEY = '22222222-2222-4222-8222-222222222222';

    private const ORDER_KEY = '33333333-3333-4333-8333-333333333333';

    private const DELIVERY_KEY = '44444444-4444-4444-8444-444444444444';

    public function test_corrected_supplier_bill_posts_reapproved_charges_and_only_one_supplier_credit(): void
    {
        $scenario = (object) [];
        foreach (['review', 'stale', 'self', 'draft', 'closed', 'tampered', 'cancelled', 'fail', 'post', 'retry', 'conflict', 'reversed'] as $mode) {
            $scenario->mode = $mode;
            $writes = $lines = [];
            $connection = $this->billPostingConnection($writes, $lines, $scenario);
            $gate = $this->createMock(Gate::class);
            $gate->method('forUser')->willReturnSelf();
            $gate->expects($this->exactly(2))->method('authorize')->with('purchase.bills.post_itemized')->willReturn(Response::allow());
            $policy = $this->createMock(CommercialChargePostingAuthorization::class);
            $policy->method('resolveItemizedSupplierBillAccounts')->willReturn(['debit_account_id' => 1210, 'payable_account_id' => 2100,
                'discount_account_id' => 4210, 'vat_tax_account_id' => 1410, 'freight_account_id' => 5205,
                'other_charges_account_id' => 5210, 'ait_account_id' => 2210]);
            $service = new CommercialSettlementService($connection, $gate, $policy);
            if ($mode === 'review') {
                $review = $service->reviewCorrectedBill($this->request(), self::BILL_KEY);
                $this->assertSame('1170.00', $review['bill']['correction']->netSettlementBdt);
                $this->assertSame([], $writes);

                continue;
            }
            try {
                $posted = $service->postItemizedSupplierBill($this->request(), self::BILL_KEY, self::ENTRY_KEY,
                    '2026-12-15', $mode !== 'conflict', $mode === 'stale' ? str_repeat('f', 64) : $scenario->hash);
                $this->assertContains($mode, ['post', 'retry']);
                $this->assertSame('1170.00', $posted['payable_bdt']);
                $this->assertSame($mode === 'retry', $posted['replayed']);
                if ($mode === 'retry') {
                    $this->assertSame([], $writes);

                    continue;
                }
                $rows = array_chunk($lines, 9);
                $this->assertSame([1210, 1410, 5205, 5210, 4210, 2210, 2100], array_column($rows, 0));
                $this->assertSame(['1000.00', '150.00', '100.00', '20.00', '50.00', '50.00', '1170.00'], array_column($rows, 1));
                $this->assertSame(['debit', 'debit', 'debit', 'debit', 'credit', 'credit', 'credit'], array_column($rows, 7));
                $this->assertSame([self::BILL_KEY], array_values(array_filter(array_column($rows, 2))));
                $this->assertSame([44], array_values(array_filter(array_column($rows, 8))));
                $this->assertSame('1170.00', $scenario->existing->payable_bdt);
                $accounts = [];
                foreach ([1210 => 'assets', 1410 => 'assets', 5205 => 'expenses', 5210 => 'expenses',
                    4210 => 'income', 2210 => 'liabilities', 2100 => 'liabilities'] as $code => $class) {
                    $accounts[$code] = ['code' => (string) $code, 'name' => 'Account '.$code, 'classification' => $class];
                }
                $journal = PostedJournalEntry::posting(701, self::ENTRY_KEY, 'supplier_bill', self::BILL_KEY,
                    '2026-12-15', 9, array_map(static fn (array $values): array => array_combine([
                        'account_id', 'amount_bdt', 'bill_key', 'customer_id', 'invoice_key', 'journal_entry_id', 'line_number', 'side', 'supplier_id',
                    ], $values), $rows));
                $this->assertSame('1170.00', GeneralLedgerReport::supplierStatement(44, $accounts, [$journal])['closing_payable_bdt']);
                $this->assertSame('1170.00', GeneralLedgerReport::supplierPayableAging('2026-12-15', $accounts, [$journal])['total_outstanding_bdt']);
                $trial = GeneralLedgerReport::trialBalance($accounts, [$journal]);
                $this->assertSame('1270.00', $trial['movement_debit_bdt']);
                $this->assertSame('1270.00', $trial['movement_credit_bdt']);
                $this->assertCorrectedBillReversal(clone $scenario, $journal, $accounts);
            } catch (DomainException|RuntimeException $error) {
                $this->assertNotContains($mode, ['post', 'retry'], $error->getMessage());
                $this->assertCount($mode === 'fail' ? 2 : 0, $writes, $mode);
                if ($mode === 'fail') {
                    unset($scenario->existing);
                }
            }
        }
    }

    private function assertCorrectedBillReversal(object $scenario, PostedJournalEntry $journal, array $accounts): void
    {
        $scenario->original = $journal;
        $key = '55555555-5555-4555-8555-555555555555';
        foreach (['closed', 'stale', 'early', 'tampered', 'invalid_lines', 'dependent', 'write_failure', 'undo', 'replay', 'conflict'] as $mode) {
            $scenario->mode = $mode;
            $writes = $lines = [];
            $connection = $this->billPostingConnection($writes, $lines, $scenario);
            $gate = $this->createMock(Gate::class);
            $gate->method('forUser')->willReturnSelf();
            $abilities = [];
            $gate->method('authorize')->willReturnCallback(static function (string $ability) use (&$abilities): Response {
                $abilities[] = $ability;

                return Response::allow();
            });
            $finance = $this->createMock(FinancialPostingAuthorization::class);
            $service = new CommercialSettlementService($connection, $gate, null, $finance);
            try {
                $result = $service->reverseCorrectedBill($this->request(), self::BILL_KEY, 701,
                    $mode === 'stale' ? str_repeat('0', 64) : $scenario->hash, $key,
                    $mode === 'early' ? '2026-12-14' : '2026-12-16', $mode === 'conflict' ? 'Different reason' : 'Incorrect posting');
                $this->assertContains($mode, ['undo', 'replay']);
                $this->assertSame(['reversal_id' => 702, 'replayed' => $mode === 'replay'], $result);
                if ($mode === 'replay') {
                    $this->assertSame([], $writes);

                    continue;
                }
                $this->assertSame(['accounting.journals.reverse', 'accounting.journals.reverse', 'purchase.bills.post_itemized'], $abilities);
                $this->assertCount(1, $writes);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $writes[0]);
                $rows = array_chunk($lines, 9);
                $this->assertSame(['credit', 'credit', 'credit', 'credit', 'debit', 'debit', 'debit'], array_column($rows, 7));
                $this->assertSame(array_column($journal->lines, 'amount_bdt'), array_column($rows, 1));
                $this->assertSame(array_column($journal->lines, 'account_id'), array_column($rows, 0));
                $undo = PostedJournalEntry::restore(702, $key, 'reversal', 701, 'Incorrect posting', 'supplier_bill', self::BILL_KEY,
                    '2026-12-16', 9, array_map(static fn (array $values): array => array_combine([
                        'account_id', 'amount_bdt', 'bill_key', 'customer_id', 'invoice_key', 'journal_entry_id', 'line_number', 'side', 'supplier_id',
                    ], $values), $rows));
                $this->assertSame($undo->fingerprint(), $scenario->undo->request_hash);
                $entries = [$journal, $undo];
                $this->assertSame('0.00', GeneralLedgerReport::supplierStatement(44, $accounts, $entries)['closing_payable_bdt']);
                $this->assertSame('1170.00', GeneralLedgerReport::supplierPayableAging('2026-12-15', $accounts, $entries)['total_outstanding_bdt']);
                $this->assertSame('0.00', GeneralLedgerReport::supplierPayableAging('2026-12-16', $accounts, $entries)['total_outstanding_bdt']);
                $trial = GeneralLedgerReport::trialBalance($accounts, $entries);
                $this->assertSame('0.00', $trial['closing_debit_bdt']);
                $this->assertSame('0.00', $trial['closing_credit_bdt']);
            } catch (DomainException|RuntimeException $error) {
                $this->assertNotContains($mode, ['undo', 'replay'], $error->getMessage());
                $this->assertCount($mode === 'write_failure' ? 1 : 0, $writes, $mode);
                if ($mode === 'write_failure') {
                    unset($scenario->undo);
                }
            }
        }
    }

    public function test_post_itemized_bill_requires_policy_and_posts_balanced_itemized_journal(): void
    {
        $unwiredConn = $this->createMock(Connection::class);
        $unwiredConn->expects($this->never())->method('transaction');
        $unwiredGate = $this->createMock(Gate::class);
        $request = $this->request();
        $unwiredGate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $unwiredGate->expects($this->once())->method('authorize')->with('purchase.bills.post_itemized')->willReturn(Response::allow());

        try {
            (new CommercialSettlementService($unwiredConn, $unwiredGate))->postItemizedSupplierBill(
                $request,
                self::BILL_KEY,
                self::ENTRY_KEY,
                '2026-12-15',
            );
            $this->fail('Posted itemized bill without CommercialChargePostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }

        $writes = [];
        $lineBindings = [];
        $connection = $this->billPostingConnection($writes, $lineBindings);
        $gate = $this->createMock(Gate::class);
        $abilities = [];
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(static function (string $ability) use (&$abilities): Response {
            $abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createMock(CommercialChargePostingAuthorization::class);
        $policy->expects($this->once())->method('resolveItemizedSupplierBillAccounts')
            ->with($connection, self::BILL_KEY, $this->isInstanceOf(CommercialChargeBreakdown::class), 9, '2026-12-15')
            ->willReturn([
                'debit_account_id' => 1210,
                'payable_account_id' => 2100,
                'vat_tax_account_id' => 1410,
                'freight_account_id' => 5205,
                'ait_account_id' => 2210,
            ]);

        $service = new CommercialSettlementService($connection, $gate, $policy);
        $posted = $service->postItemizedSupplierBill($request, self::BILL_KEY, self::ENTRY_KEY, '2026-12-15');

        $this->assertSame(['purchase.bills.post_itemized', 'purchase.bills.post_itemized'], $abilities);
        $this->assertFalse($posted['replayed']);
        $this->assertSame('1150.00', $posted['payable_bdt']);
        $this->assertCount(5 * 9, $lineBindings);
        $this->assertStringContainsString('insert into "supplier_bill_postings"', $writes[1]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_posted_credit_voucher_counts_once_and_reversal_removes_eligibility(): void
    {
        $container = new Container;
        $container->instance('config', new Repository(['business' => require dirname(__DIR__, 2).'/config/business.php']));
        Container::setInstance($container);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->method('transaction')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $connection->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );
        $saved = [];
        $reversed = false;
        $select = function (string $sql, array $bindings) use (&$saved, &$reversed): array {
            if (str_contains($sql, 'from "cash_voucher_postings"')) {
                $this->assertContains('SO-ADV:'.self::ORDER_KEY, $bindings);
                $this->assertContains('credit_voucher', $bindings);
                $this->assertContains('approved', $bindings);
                $this->assertStringContainsString('for update', $sql);

                return [(object) ['journal_entry_id' => 101, 'total_amount_bdt' => '2000.00', 'posting_date' => '2026-12-01']];
            }
            if (str_contains($sql, 'from "journal_entry_lines"')) {
                $this->assertContains('2200', $bindings);

                return [(object) ['aggregate' => '2000.00']];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                return str_contains($sql, 'select exists') ? [(object) ['exists' => $reversed]]
                    : ($reversed ? [(object) ['reverses_entry_id' => 101]] : []);
            }

            return match (true) {
                str_contains($sql, 'from "users"') => [(object) $this->account()],
                str_contains($sql, 'from "trade_order_documents"') => [(object) ['warehouse_id' => 1, 'customer_id' => 44]],
                str_contains($sql, 'from "warehouse_assignments"'), str_contains($sql, 'from "warehouses"'),
                str_contains($sql, 'from "customers"') => [(object) ['exists' => true]],
                str_contains($sql, 'from "sales_order_advance_collections"') => $saved,
                str_contains($sql, 'from "customer_receipt_postings"'), str_contains($sql, 'from "sales_delivery_eligibility_overrides"') => [],
                str_contains($sql, 'from "trade_fulfilment_drafts"') => [(object) ['warehouse_id' => 1, 'version' => 3, 'state' => 'approved']],
                str_contains($sql, 'from "sales_order_delivery_payment_rules"') => [(object) [
                    'order_commercial_value_bdt' => '2000.00', 'minimum_collection_percent' => '100.00',
                    'denominator_basis' => 'full_order_value', 'approved_credit_limit_bdt' => '0.00',
                ]],
                default => throw new RuntimeException('Unexpected query: '.$sql),
            };
        };
        $connection->method('select')->willReturnCallback($select);
        $connection->method('selectFromWriteConnection')->willReturnCallback($select);
        $connection->expects($this->once())->method('insert')->willReturnCallback(function (string $sql, array $values) use (&$saved): bool {
            $this->assertStringContainsString('insert into "sales_order_advance_collections"', $sql);
            $this->assertSame([self::ENTRY_KEY, self::ORDER_KEY, 44, 101, '2000.00', '2026-12-01', 9], array_slice($values, 0, 7));
            $saved[] = (object) ['collection_key' => self::ENTRY_KEY, 'order_key' => self::ORDER_KEY, 'customer_id' => 44,
                'journal_entry_id' => 101, 'amount_bdt' => '2000.00', 'collection_date' => '2026-12-01'];

            return true;
        });
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->method('authorize')->willReturn(Response::allow());
        $service = new CommercialSettlementService($connection, $gate);
        $request = $this->request();
        $evaluate = static fn (): array => $service->evaluateSalesDeliveryEligibility($request, self::ORDER_KEY, self::DELIVERY_KEY, '2000.00');
        $this->assertFalse($evaluate()['eligible']);
        $this->assertFalse($service->recordSalesOrderAdvance($request, self::ORDER_KEY, self::ENTRY_KEY)['replayed']);
        $this->assertTrue($service->recordSalesOrderAdvance($request, self::ORDER_KEY, self::ENTRY_KEY)['replayed']);
        $this->assertTrue($evaluate()['eligible']);
        $reversed = true;
        $this->assertFalse($evaluate()['eligible']);
        $this->expectException(DomainException::class);
        $service->recordSalesOrderAdvance($request, self::ORDER_KEY, self::ENTRY_KEY);
    }

    public function test_evaluate_delivery_eligibility_excludes_reversed_customer_receipt_postings(): void
    {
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

        $selectCallback = function (string $sql): array {
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "trade_fulfilment_drafts"')) {
                return [(object) ['warehouse_id' => 1, 'version' => 3, 'state' => 'approved']];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return [(object) ['exists' => true]];
            }
            if (str_contains($sql, 'from "sales_order_delivery_payment_rules"')) {
                return [(object) [
                    'order_commercial_value_bdt' => '10000.00',
                    'minimum_collection_percent' => '50.00',
                    'denominator_basis' => 'cumulative_delivery_value',
                    'approved_credit_limit_bdt' => '5000.00',
                ]];
            }
            if (str_contains($sql, 'from "sales_order_advance_collections"')) {
                return [(object) ['journal_entry_id' => 101, 'amount_bdt' => '2000.00']];
            }
            if (str_contains($sql, 'from "customer_receipt_postings"')) {
                return [(object) ['journal_entry_id' => 102, 'amount_bdt' => '1000.00']];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                return [(object) ['reverses_entry_id' => 102]];
            }
            if (str_contains($sql, 'from "sales_delivery_eligibility_overrides"')) {
                return [];
            }

            throw new RuntimeException('Unexpected eligibility SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql),
        );

        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->with('sales.deliveries.eligibility.view')->willReturn(Response::allow());

        $service = new CommercialSettlementService($connection, $gate);
        $evaluation = $service->evaluateSalesDeliveryEligibility($request, self::ORDER_KEY, self::DELIVERY_KEY, '4000.00', '0.00');

        $this->assertTrue($evaluation['eligible']);
        $this->assertSame('2000.00', $evaluation['verified_collection_bdt']);
        $this->assertSame('1000.00', $evaluation['reversed_collection_excluded_bdt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_controller_checks_commercial_gate_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('purchase.bills.determine_charges')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(CommercialSettlementService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new CommercialSettlementController)->determineSupplierBillCharges(new Request([], ['ait_sign' => 'bad']), 'bad-uuid');
    }

    /**
     * @param  list<string>  $writes
     * @param  list<mixed>  $lineBindings
     */
    private function billPostingConnection(array &$writes, array &$lineBindings, ?object $scenario = null): Connection
    {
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

        $billHash = str_repeat('a', 64);
        if ($scenario) {
            $charges = CommercialChargeBreakdown::evaluate('supplier_bill', '1000', '50', '150', 'deduct', '50',
                '100', '20', '1220', 'gross_document', 'expense_or_income');
            $invoice = (object) ['invoice_number' => 'INV-1', 'invoice_date' => '2026-12-01'];
            $row = (object) ['allocation_key' => self::ENTRY_KEY, 'receipt_key' => self::DELIVERY_KEY, 'order_key' => self::ORDER_KEY, 'unrounded_amount_bdt' => '1000'];
            $item = (object) ['allocation_key' => self::ENTRY_KEY, 'receipt_key' => self::DELIVERY_KEY, 'order_line_key' => self::ORDER_KEY,
                'product_id' => 7, 'quantity' => '2', 'unit_price_bdt' => '500.00'];
            $billHash = hash('sha256', json_encode([self::BILL_KEY, 1, 44, $invoice, [$row], [$item], '1000.00', $charges->snapshot()], JSON_THROW_ON_ERROR));
            $scenario->hash = $billHash;
            $scenario->bill = compact('charges', 'invoice', 'row', 'item');
        }
        $selectCallback = function (string $sql, array $bindings = []) use ($billHash, $scenario): array {
            if (isset($scenario->original)) {
                $original = $scenario->original;
                if (str_contains($sql, 'from "journal_entries"')) {
                    if (str_contains($sql, '"reverses_entry_id"')) {
                        return isset($scenario->undo) ? [$scenario->undo] : [];
                    }

                    return [(object) ['id' => 701, 'entry_key' => self::ENTRY_KEY, 'source_type' => 'supplier_bill', 'source_id' => self::BILL_KEY,
                        'posting_date' => '2026-12-15', 'posted_by' => 9, 'balanced_total_bdt' => $original->balancedTotalBdt, 'request_hash' => $original->fingerprint()]];
                }
                if (str_contains($sql, 'from "journal_entry_lines" as "ap"')) {
                    $this->assertStringContainsString('"undo"."posting_date" >', $sql);

                    return $scenario->mode === 'dependent' ? [(object) ['id' => 123]] : [];
                }
                if (str_contains($sql, 'from "journal_entry_lines"')) {
                    $lines = $original->lines;
                    if ($scenario->mode === 'invalid_lines') {
                        $lines[0]['account_id'] = 9999;
                    }

                    return array_map(static fn (array $line): object => (object) $line, $lines);
                }
                if (str_contains($sql, 'insert into "journal_entries"')) {
                    $this->assertSame(['reversal', 701, 'Incorrect posting', 'supplier_bill', self::BILL_KEY], array_slice($bindings, 1, 5));
                    $scenario->undo = (object) ['id' => 702, 'posted_by' => 9, 'request_hash' => $bindings[8]];

                    return [(object) ['id' => 702]];
                }
            }
            if ($scenario) {
                $charges = $scenario->bill['charges'];
                if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                    return [(object) ['supplier_id' => 44, 'warehouse_id' => 1, 'actor_id' => 5, 'submitted_by' => 5,
                        'approved_by' => $scenario->mode === 'self' ? 5 : 6, 'state' => $scenario->mode === 'draft' ? 'draft' : 'approved',
                        'submitted_hash' => $billHash, 'correction_charges' => json_encode($charges->snapshot())]];
                }
                if (str_contains($sql, 'from "supplier_bill_payables"')) {
                    return [(object) [...$charges->supplierPayableFields(), 'approved_bill_hash' => $billHash, 'determined_by' => 6,
                        'vat_tax_bdt' => $scenario->mode === 'tampered' ? '149.00' : '150.00']];
                }
                if (str_contains($sql, 'from "supplier_bill_allocations" as "a"')) {
                    return [(object) [...(array) $scenario->bill['row'], 'reversed_on' => $scenario->mode === 'cancelled' ? '2026-12-02' : null]];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts"')) {
                    return [(object) ['aggregate' => 1]];
                }
                if (str_contains($sql, 'from "supplier_bill_allocation_lines"')) {
                    return [$scenario->bill['item']];
                }
                if (str_contains($sql, 'from "supplier_invoice_references"')) {
                    return [$scenario->bill['invoice']];
                }
                if (str_contains($sql, 'from "fiscal_period_locks"')) {
                    $this->assertStringNotContainsString('"status"', $sql);

                    return [(object) ['exists' => $scenario->mode === 'closed']];
                }
                if (str_contains($sql, 'from "supplier_bill_postings"') && isset($scenario->existing)) {
                    return [$scenario->existing];
                }
                if (str_contains($sql, 'from "journal_entries"')) {
                    return [(object) ['exists' => $scenario->mode === 'reversed']];
                }
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "fiscal_period_locks"') || str_contains($sql, 'from "supplier_bill_postings"')) {
                return [];
            }
            if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                return [(object) [
                    'supplier_id' => 44,
                    'warehouse_id' => 1,
                    'state' => 'approved',
                    'submitted_hash' => $billHash,
                ]];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')
                || str_contains($sql, 'from "warehouses"')
                || str_contains($sql, 'from "suppliers"')) {
                return [(object) ['exists' => true]];
            }
            if (str_contains($sql, 'from "supplier_bill_payables"')) {
                return [(object) [
                    'approved_bill_hash' => $billHash,
                    'goods_subtotal_bdt' => '1000.00',
                    'discount_bdt' => '50.00',
                    'vat_tax_bdt' => '150.00',
                    'ait_sign' => 'deduct',
                    'ait_bdt' => '50.00',
                    'freight_bdt' => '100.00',
                    'freight_treatment' => 'expense_or_income',
                    'other_charges_bdt' => '0.00',
                    'printed_total_bdt' => '1150.00',
                    'printed_total_basis' => 'net_settlement',
                    'payable_bdt' => '1150.00',
                ]];
            }
            if (str_contains($sql, 'insert into "journal_entries"')) {
                return [(object) ['id' => 701]];
            }

            throw new RuntimeException('Unexpected bill posting SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings),
        );
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings = []) use (&$writes, &$lineBindings, $scenario): bool {
            $writes[] = $sql;
            if ($scenario && str_contains($sql, 'insert into "supplier_bill_postings"')) {
                $scenario->existing = (object) ['supplier_id' => $bindings[1], 'warehouse_id' => $bindings[2], 'journal_entry_id' => $bindings[3],
                    'debit_account_id' => $bindings[4], 'payable_account_id' => $bindings[5], 'payable_bdt' => $bindings[6],
                    'posting_date' => $bindings[7], 'posting_hash' => $bindings[8], 'posted_by' => $bindings[9]];

                return $scenario->mode !== 'fail';
            }
            if (str_contains($sql, 'insert into "journal_entry_lines"')) {
                $lineBindings = $bindings;

                return ($scenario->mode ?? null) !== 'write_failure';
            }

            return true;
        });

        return $connection;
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
