<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FinancialPostingAuthorization;
use App\Models\User;
use App\PostedJournalEntry;
use App\SalesDeliveryBalance;
use App\SalesDeliveryPostingPlan;
use App\StockMovementKind;
use App\StockPostingAuthorization;
use App\StockPostingRequest;
use App\TradeFulfilmentDraft;
use App\TradeFulfilmentDraftService;
use App\TradeOrderDocument;
use App\TradeOrderKind;
use App\VerifiedMfaSession;
use DomainException;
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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Pure unit and mocked PostgreSQL boundary tests for Sales Delivery stock-issue posting. */
class SalesDeliveryPostingTest extends TestCase
{
    private const ORDER = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const DELIVERY = '33333333-3333-4333-8333-333333333333';

    public function test_plan_prepares_issue_entries_replays_without_double_deduction_and_rejects_invalid_state(): void
    {
        $order = $this->approvedSalesOrder();
        $delivery = $this->approvedDelivery($order, '4.500000');

        $fresh = SalesDeliveryPostingPlan::prepare($order, $delivery, 3, 9, [self::LINE_1 => '2.000000'], []);
        $this->assertFalse($fresh->replayed);
        $this->assertCount(1, $fresh->entries);
        $this->assertSame(StockMovementKind::Issue, $fresh->entries[0]->kind);
        $this->assertSame('delivery', $fresh->entries[0]->sourceType);
        $this->assertSame(self::DELIVERY, $fresh->entries[0]->sourceId);
        $this->assertSame('4.500000', $fresh->entries[0]->quantity->decimal());
        $this->assertSame([self::LINE_1 => '3.500000'], $fresh->remainingByOrderLine);

        $hash = $fresh->entries[0]->fingerprint();
        $replay = SalesDeliveryPostingPlan::prepare($order, $delivery, 3, 9, [self::LINE_1 => '6.500000'], [self::LINE_1 => $hash]);
        $this->assertTrue($replay->replayed);
        $this->assertSame([], $replay->entries);
        $this->assertSame([self::LINE_1 => '3.500000'], $replay->remainingByOrderLine);

        $draftOnly = TradeFulfilmentDraft::create(self::DELIVERY, $order, 8, [
            ['order_line_key' => self::LINE_1, 'quantity' => '4.500000'],
        ]);
        try {
            SalesDeliveryPostingPlan::prepare($order, $draftOnly, 1, 9, [self::LINE_1 => '0'], []);
            $this->fail('Unapproved Sales Delivery prepared a posting plan.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        try {
            SalesDeliveryPostingPlan::prepare($order, $delivery, 3, 9, [self::LINE_1 => '6.500000'], [self::LINE_1 => str_repeat('f', 64)]);
            $this->fail('Conflicting delivery hash passed replay check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_post_sales_delivery_is_disabled_without_policy_enforces_no_negative_stock_and_replays_cleanly(): void
    {
        $container = new Container;
        $container->instance('config', new Repository(['business' => require dirname(__DIR__, 2).'/config/business.php']));
        Container::setInstance($container);
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $unwiredGate = $this->createMock(Gate::class);
        $request = $this->request();
        $unwiredGate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
        $unwiredGate->expects($this->once())->method('authorize')->with('sales.fulfilments.post')->willReturn(Response::allow());
        $unwiredService = new TradeFulfilmentDraftService($unwiredConnection, $unwiredGate);

        try {
            $unwiredService->postSalesDelivery($request, self::ORDER, self::DELIVERY, 3);
            $this->fail('Sales Delivery posted without StockPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }

        $order = $this->approvedSalesOrder();
        $delivery = $this->approvedDelivery($order, '4.500000');

        foreach (['fresh', 'replay', 'negative_stock', 'missing_cost', 'locked', 'journal_failure'] as $mode) {
            [$service, $authRequest, $trace] = $this->postingFixture($order, $delivery, $mode);
            $plan = null;
            try {
                $plan = $service->postSalesDelivery($authRequest, self::ORDER, self::DELIVERY, 3);
            } catch (RuntimeException $error) {
                $this->assertContains($mode, ['negative_stock', 'missing_cost', 'locked', 'journal_failure']);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['sales.fulfilments.post', 'sales.fulfilments.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'fresh') {
                $this->assertNotNull($plan);
                $this->assertFalse($plan->replayed);
                $this->assertSame([self::LINE_1 => '5.500000'], $plan->remainingByOrderLine);
                $this->assertCount(4, $trace->writes);
                $this->assertSame('450.00', $plan->cogsBdt);
                $this->assertSame(71, $plan->journalEntryId);
                $this->assertStringContainsString('insert into "journal_entries"', $trace->writes[2]);
                $this->assertStringContainsString('insert into "journal_entry_lines"', $trace->writes[3]);
                $this->assertSame([51, '450.00', 'debit', 12, '450.00', 'credit'], $trace->journal);
                $this->assertStringContainsString('insert into "stock_ledger_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "sales_delivery_postings"', $trace->writes[1]);
                $this->assertSame(['10.000000', '5.500000'], $trace->beforeAfter);

                $balances = SalesDeliveryBalance::fromFinalPostings($order, [[
                    'delivery' => $delivery,
                    'posted_version' => 3,
                    'posted_request_hash' => $delivery->request->fingerprint(),
                    'actor_id' => 9,
                    'issue_hashes' => [self::LINE_1 => $plan->entries[0]->fingerprint()],
                ]]);
                $this->assertSame('4.500000', $balances[self::LINE_1]['delivered']);
                $this->assertSame('5.500000', $balances[self::LINE_1]['remaining']);
            } elseif ($mode === 'replay') {
                $this->assertNotNull($plan);
                $this->assertTrue($plan->replayed);
                $this->assertSame(71, $plan->journalEntryId);
                $this->assertSame([], $plan->entries);
                $this->assertSame([self::LINE_1 => '5.500000'], $plan->remainingByOrderLine);
                $this->assertSame([], $trace->writes);
            } else {
                $this->assertNull($plan);
                $this->assertCount(match ($mode) {
                    'negative_stock' => 0,
                    'journal_failure' => 4,
                    default => 2,
                }, $trace->writes);
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_delivery_correction_restores_stock_and_cost_once_and_rejects_dependencies(): void
    {
        Carbon::setTestNow('2026-12-19 10:00:00');
        $order = $this->approvedSalesOrder();
        $draft = $this->approvedDelivery($order, '4.500000');
        foreach (['fresh', 'replay', 'invoice', 'return', 'later', 'conflict', 'failed', 'tampered'] as $case) {
            [$service, $request, $trace] = $this->postingFixture($order, $draft, 'undo_'.$case);
            try {
                $result = $service->reverseSalesDelivery($request, self::ORDER, self::DELIVERY, self::LINE_1, 'Wrong shipment');
                $this->assertContains($case, ['fresh', 'replay']);
                $this->assertSame(['journal_entry_id' => 72, 'replayed' => $case === 'replay'], $result);
                $this->assertCount($case === 'fresh' ? 3 : 0, $trace->writes);
                if ($case === 'fresh') {
                    $this->assertSame(['5.500000', '10.000000'], $trace->beforeAfter);
                    $this->assertSame([51, '450.00', 'credit', 12, '450.00', 'debit'], $trace->journal);
                }
            } catch (RuntimeException) {
                $this->assertNotContains($case, ['fresh', 'replay'], $case);
                $this->assertCount($case === 'failed' ? 3 : 0, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
        }
    }

    private function approvedSalesOrder(): TradeOrderDocument
    {
        return TradeOrderDocument::draft(
            TradeOrderKind::Sales,
            self::ORDER,
            7,
            15,
            [['line_key' => self::LINE_1, 'product_id' => 55, 'quantity' => '10.000000']],
            2,
        )->submit(8, 1)->approve(9, 2);
    }

    private function approvedDelivery(TradeOrderDocument $order, string $quantity): TradeFulfilmentDraft
    {
        return TradeFulfilmentDraft::create(self::DELIVERY, $order, 8, [
            ['order_line_key' => self::LINE_1, 'quantity' => $quantity],
        ])->review('submit', 10, 1)->review('approve', 11, 2);
    }

    /** @return array{TradeFulfilmentDraftService, Request, \stdClass} */
    private function postingFixture(TradeOrderDocument $order, TradeFulfilmentDraft $delivery, string $mode): array
    {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => [], 'beforeAfter' => []];
        $issueRequest = new StockPostingRequest(
            StockMovementKind::Issue,
            9,
            55,
            2,
            'delivery',
            self::DELIVERY,
            self::LINE_1,
            '4.500000',
        );
        $issueFingerprint = $issueRequest->fingerprint();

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

        $orderSnapshot = $order->snapshot();
        $deliverySnapshot = $delivery->snapshot();

        $connection->method('select')->willReturnCallback(
            function (string $sql, array $bindings, bool $readPdo = false) use (
                $mode, $trace, $order, $delivery, $orderSnapshot, $deliverySnapshot, $issueFingerprint
            ): array {
                if ($readPdo) {
                    $trace->unexpected[] = 'read replica';
                }
                if (str_starts_with($mode, 'undo_')) {
                    $cost = PostedJournalEntry::posting(71, self::ORDER, 'sales_delivery_cogs', self::DELIVERY, '2026-12-10', 9, [
                        ['account_id' => 51, 'side' => 'debit', 'amount_bdt' => '450.00'],
                        ['account_id' => 12, 'side' => 'credit', 'amount_bdt' => '450.00'],
                    ]);
                    if (str_contains($sql, 'from "sales_invoice_drafts"')) {
                        return $mode === 'undo_invoice' ? [(object) ['invoice_key' => self::LINE_1]] : [];
                    }
                    if (str_contains($sql, 'from "trade_return_drafts"')) {
                        return $mode === 'undo_return' ? [(object) ['return_key' => self::LINE_1]] : [];
                    }
                    if (str_contains($sql, 'from "journal_entry_lines"')) {
                        return array_map(static fn (array $line): object => (object) $line, $cost->lines);
                    }
                    if (str_contains($sql, 'from "journal_entries"')) {
                        if (str_contains($sql, 'reverses_entry_id')) {
                            return in_array($mode, ['undo_replay', 'undo_conflict'], true) ? [(object) [
                                'id' => 72, 'posted_by' => 9, 'posting_date' => '2026-12-19',
                                'request_hash' => $mode === 'undo_conflict' ? 'bad' : $cost->reverse(72, self::LINE_1, '2026-12-19', 9, 'Wrong shipment')->fingerprint(),
                            ]] : [];
                        }

                        return [(object) ['id' => 71, 'entry_key' => self::ORDER, 'source_type' => $cost->sourceType, 'source_id' => self::DELIVERY,
                            'posting_date' => $cost->postingDate, 'posted_by' => 9, 'request_hash' => $cost->fingerprint(), 'balanced_total_bdt' => '450.00']];
                    }
                    if (str_contains($sql, 'from "stock_ledger_entries"')) {
                        if (str_contains($sql, '"id" >')) {
                            return $mode === 'undo_later' ? [(object) ['id' => 55]] : [];
                        }
                        $common = ['source_line' => self::LINE_1, 'actor_id' => 9, 'warehouse_id' => 2, 'product_id' => 55, 'quantity' => '4.500000'];
                        $rows = [(object) ($common + ['id' => 31, 'kind' => 'issue', 'source_type' => 'delivery', 'on_hand_before' => '10.000000',
                            'on_hand_after' => '5.500000', 'request_hash' => $mode === 'undo_tampered' ? 'bad' : $issueFingerprint])];
                        if ($mode === 'undo_replay') {
                            $receipt = new StockPostingRequest(StockMovementKind::Receipt, 9, 55, 2, 'delivery_reversal', self::DELIVERY, self::LINE_1, '4.500000');
                            $rows[] = (object) ($common + ['id' => 32, 'kind' => 'receipt', 'source_type' => 'delivery_reversal', 'request_hash' => $receipt->fingerprint()]);
                        }

                        return $rows;
                    }
                }
                if (str_contains($sql, 'from "users"')) {
                    return [(object) $this->account()];
                }
                if (str_contains($sql, 'from "trade_order_documents"')) {
                    return [(object) [
                        'order_key' => $order->orderKey,
                        'kind' => 'sales',
                        'supplier_id' => null,
                        'customer_id' => $order->partyId,
                        'warehouse_id' => $order->warehouseId,
                        'creator_id' => $orderSnapshot['workflow']['creator_id'],
                        'last_editor_id' => $orderSnapshot['workflow']['last_editor_id'],
                        'version' => $orderSnapshot['workflow']['version'],
                        'submitted_by' => $orderSnapshot['workflow']['submitted_by'],
                        'approved_by' => $orderSnapshot['workflow']['approved_by'],
                        'state' => $orderSnapshot['workflow']['state'],
                        'content_hash' => $orderSnapshot['workflow']['content_hash'],
                        'approved_content_hash' => $orderSnapshot['workflow']['approved_content_hash'],
                    ]];
                }
                if (str_contains($sql, 'from "trade_order_lines"')) {
                    return [(object) [
                        'line_key' => self::LINE_1,
                        'product_id' => 55,
                        'quantity' => '10.000000',
                        'position' => 1,
                    ]];
                }
                if (str_contains($sql, 'from "warehouse_assignments"')) {
                    return [(object) ['warehouse_id' => 2]];
                }
                if (str_contains($sql, 'from "trade_fulfilment_drafts"') && ! str_contains($sql, 'from "stock_ledger_entries"')) {
                    return [(object) [
                        'draft_key' => $delivery->request->requestKey,
                        'order_kind' => 'sales',
                        'order_key' => $order->orderKey,
                        'warehouse_id' => $order->warehouseId,
                        'order_version' => $order->workflow->version,
                        'order_content_hash' => $order->workflow->contentHash,
                        'creation_hash' => $deliverySnapshot['creation_hash'],
                        'creator_id' => $deliverySnapshot['creator_id'],
                        'last_editor_id' => $deliverySnapshot['last_editor_id'],
                        'version' => $deliverySnapshot['version'],
                        'state' => $deliverySnapshot['state'],
                        'submitted_by' => $deliverySnapshot['submitted_by'],
                        'approved_by' => $deliverySnapshot['approved_by'],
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
                if (str_contains($sql, 'from "products"')) {
                    return [(object) ['id' => 55, 'code' => 'P55', 'name' => 'Test product', 'unit' => 'kg']];
                }
                if (str_contains($sql, 'from "fiscal_period_locks"')) {
                    return $mode === 'locked' ? [(object) ['start_date' => $bindings[0], 'end_date' => $bindings[0]]] : [];
                }
                if (str_contains($sql, 'from "opening_stock_unit_costs"')) {
                    return $mode === 'missing_cost' ? [] : [(object) ['stock_ledger_entry_id' => 1, 'unit_cost_bdt' => '100.000000']];
                }
                if (str_contains($sql, 'from "ledger_accounts"')) {
                    return [(object) ['id' => 51, 'code' => '5100', 'classification' => 'expenses'],
                        (object) ['id' => 12, 'code' => '1210', 'classification' => 'assets']];
                }
                if (str_contains($sql, 'from "journal_entries"')) {
                    return str_contains($sql, 'reverses_entry_id') ? [] : [(object) ['id' => 71, 'posted_by' => 9, 'balanced_total_bdt' => '450.00']];
                }
                if (str_contains($sql, 'from "warehouses"')) {
                    return [(object) ['id' => 2]];
                }
                if (str_contains($sql, 'from "stock_ledger_entries"')) {
                    if (str_contains($sql, 'order by "id"')) {
                        return [
                            (object) ['id' => 1, 'kind' => 'opening', 'source_type' => 'opening_stock', 'source_id' => '1',
                                'source_line' => '1', 'warehouse_id' => 2, 'product_id' => 55, 'quantity' => '10.000000', 'recorded_at' => '2026-12-01'],
                            (object) ['id' => 2, 'kind' => 'issue', 'source_type' => 'delivery', 'source_id' => self::DELIVERY,
                                'source_line' => self::LINE_1, 'warehouse_id' => 2, 'product_id' => 55, 'quantity' => '4.500000', 'recorded_at' => '2026-12-02'],
                        ];
                    }
                    if (str_contains($sql, 'group by "source_line"')) {
                        return $mode === 'replay'
                            ? [(object) ['source_line' => self::LINE_1, 'total' => '4.500000']]
                            : [];
                    }
                    if (str_contains($sql, 'group by "product_id"')) {
                        $balance = $mode === 'negative_stock' ? '2.000000' : '10.000000';

                        return [(object) ['product_id' => 55, 'balance' => $balance]];
                    }

                    return $mode === 'replay' ? [(object) [
                        'source_line' => self::LINE_1,
                        'kind' => 'issue',
                        'actor_id' => 9,
                        'product_id' => 55,
                        'warehouse_id' => 2,
                        'quantity' => '4.500000',
                        'destination_warehouse_id' => null,
                        'dispatch_id' => null,
                        'request_hash' => $issueFingerprint,
                    ]] : [];
                }
                if (str_contains($sql, 'from "sales_delivery_postings"')) {
                    return ($mode === 'replay' || str_starts_with($mode, 'undo_')) ? [(object) [
                        'delivery_key' => self::DELIVERY,
                        'order_key' => self::ORDER,
                        'actor_id' => 9,
                        'delivery_version' => 3,
                        'delivery_hash' => $delivery->request->fingerprint(),
                    ]] : [];
                }

                $trace->unexpected[] = $sql;
                throw new RuntimeException('Unexpected delivery SQL: '.$sql);
            },
        );
        $connection->method('selectFromWriteConnection')->willReturnCallback(function (string $sql, array $bindings) use ($trace): array {
            $trace->writes[] = $sql;
            if ($bindings[1] === 'reversal') {
                $this->assertSame([71, 'Wrong shipment', 'sales_delivery_cogs', self::DELIVERY], array_slice($bindings, 2, 4));

                return [(object) ['id' => 72]];
            }
            $this->assertSame(['posting', 'sales_delivery_cogs', self::DELIVERY], array_slice($bindings, 1, 3));

            return [(object) ['id' => 71]];
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): bool {
            $trace->writes[] = $sql;
            if (str_contains($sql, 'insert into "journal_entry_lines"')) {
                $trace->journal = [$bindings[0], $bindings[1], $bindings[7], $bindings[9], $bindings[10], $bindings[16]];

                return ! in_array($mode, ['journal_failure', 'undo_failed'], true);
            }
            if (str_contains($sql, 'insert into "stock_ledger_entries"')) {
                $trace->beforeAfter = [$bindings[9], $bindings[10]];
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

        return [new TradeFulfilmentDraftService($connection, $gate, $policy, $this->createMock(FinancialPostingAuthorization::class)), $request, $trace];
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
