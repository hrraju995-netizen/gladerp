<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\StockTransferController;
use App\Models\User;
use App\OrderApprovalState;
use App\StockMovementKind;
use App\StockPostingAuthorization;
use App\StockPostingRequest;
use App\StockTransferDocument;
use App\StockTransferReceiptDocument;
use App\StockTransferService;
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
class StockTransferPersistenceBoundaryTest extends TestCase
{
    private const TRANSFER = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const RECEIPT = '33333333-3333-4333-8333-333333333333';

    public function test_dispatch_and_receipt_posting_remain_disabled_without_policy(): void
    {
        $unwiredConnection = $this->createMock(Connection::class);
        $unwiredConnection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $request = $this->request();
        $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly(2))->method('authorize')->willReturn(Response::allow());
        $service = new StockTransferService($unwiredConnection, $gate);

        try {
            $service->postTransferDispatch($request, self::TRANSFER, 3);
            $this->fail('Dispatch posted without StockPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }

        try {
            $service->postTransferReceipt($request, self::RECEIPT, 3);
            $this->fail('Receipt posted without StockPostingAuthorization.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('unavailable', $error->getMessage());
        }
    }

    public function test_dispatch_posting_replays_and_enforces_negative_stock(): void
    {
        $transfer = $this->approvedTransfer();

        foreach (['dispatch_fresh', 'dispatch_replay', 'dispatch_negative_stock'] as $mode) {
            [$service, $request, $trace] = $this->transferFixture($transfer, null, $mode);
            $plan = null;
            try {
                $plan = $service->postTransferDispatch($request, self::TRANSFER, 3);
            } catch (RuntimeException $error) {
                $this->assertSame('dispatch_negative_stock', $mode);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['inventory.transfers.dispatch_post', 'inventory.transfers.dispatch_post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'dispatch_fresh') {
                $this->assertNotNull($plan);
                $this->assertFalse($plan->replayed);
                $this->assertCount(1, $plan->entries);
                $this->assertSame(['30.000000', '20.000000'], $trace->beforeAfter);
                $this->assertCount(3, $trace->writes);
                $this->assertStringContainsString('insert into "stock_ledger_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "stock_transfer_dispatch_postings"', $trace->writes[1]);
                $this->assertStringContainsString('insert into "stock_transfer_dispatch_posting_lines"', $trace->writes[2]);
            } elseif ($mode === 'dispatch_replay') {
                $this->assertNotNull($plan);
                $this->assertTrue($plan->replayed);
                $this->assertSame([], $plan->entries);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_receipt_posting_supports_partial_receipt_replay_and_blocks_over_receipt(): void
    {
        $transfer = $this->approvedTransfer();
        $receipt = $this->approvedReceipt('6.250000');

        foreach (['receipt_fresh', 'receipt_replay', 'receipt_over_receipt'] as $mode) {
            [$service, $request, $trace] = $this->transferFixture($transfer, $receipt, $mode);
            $plan = null;
            try {
                $plan = $service->postTransferReceipt($request, self::RECEIPT, 3);
            } catch (RuntimeException $error) {
                $this->assertSame('receipt_over_receipt', $mode);
                $this->assertStringContainsString('not confirmed', $error->getMessage());
            }

            $this->assertSame(['inventory.transfers.receipts.post', 'inventory.transfers.receipts.post'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($mode === 'receipt_fresh') {
                $this->assertNotNull($plan);
                $this->assertFalse($plan->replayed);
                $this->assertSame([self::LINE_1 => '3.750000'], $plan->remainingInTransitByLine);
                $this->assertSame(['0.000000', '6.250000'], $trace->beforeAfter);
                $this->assertCount(2, $trace->writes);
                $this->assertStringContainsString('insert into "stock_ledger_entries"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "stock_transfer_receipt_postings"', $trace->writes[1]);
            } elseif ($mode === 'receipt_replay') {
                $this->assertNotNull($plan);
                $this->assertTrue($plan->replayed);
                $this->assertSame([], $plan->entries);
                $this->assertSame([self::LINE_1 => '3.750000'], $plan->remainingInTransitByLine);
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_draft_creation_revision_and_blocked_return_after_dispatch(): void
    {
        $transfer = $this->approvedTransfer();

        foreach (['transfer_create_fresh', 'transfer_create_replay'] as $mode) {
            [$service, $request, $trace] = $this->transferFixture($transfer, null, $mode);
            $result = $service->createTransferDraft(
                $request,
                self::TRANSFER,
                1,
                2,
                '2026-12-11',
                [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']],
            );
            $this->assertSame(['inventory.transfers.create', 'inventory.transfers.create'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame($mode === 'transfer_create_replay', $result['replayed']);
        }

        [$reviseService, $reviseRequest, $reviseTrace] = $this->transferFixture($transfer, null, 'transfer_revise');
        $revised = $reviseService->reviseTransferDraft(
            $reviseRequest,
            self::TRANSFER,
            1,
            '2026-12-11',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '8.000000']],
        );
        $this->assertSame(['inventory.transfers.edit', 'inventory.transfers.edit'], $reviseTrace->abilities);
        $this->assertSame(OrderApprovalState::Draft, $revised->workflow->state);
        $this->assertSame('8.000000', $revised->lines[0]['quantity']);

        [$blockedService, $blockedRequest, $blockedTrace] = $this->transferFixture($transfer, null, 'transfer_return_blocked');
        try {
            $blockedService->reviewTransferDraft($blockedRequest, self::TRANSFER, 3, 'return', 'Reopen transfer.');
            $this->fail('Dispatched transfer was allowed to return to draft.');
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
        $gate->expects($this->once())->method('authorize')->with('inventory.transfers.create')
            ->willThrowException(new AuthorizationException('Forbidden'));
        $container->instance(Gate::class, $gate);
        $container->bind(StockTransferService::class, static function (): never {
            throw new RuntimeException('Service resolved before authorization.');
        });
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $this->expectException(AuthorizationException::class);
        (new StockTransferController)->storeTransferDraft(new Request([], ['transfer_key' => 'invalid']));
    }

    private function approvedTransfer(): StockTransferDocument
    {
        return StockTransferDocument::draft(
            self::TRANSFER,
            1,
            2,
            '2026-12-11',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']],
            5,
        )->submit(8, 1)->approve(9, 2);
    }

    private function approvedReceipt(string $quantity): StockTransferReceiptDocument
    {
        return StockTransferReceiptDocument::draft(
            self::RECEIPT,
            self::TRANSFER,
            3,
            1,
            2,
            '2026-12-11',
            [[
                'line_key' => self::LINE_1,
                'product_id' => 10,
                'dispatch_ledger_entry_id' => 501,
                'dispatched_quantity' => '10.000000',
            ]],
            [self::LINE_1 => '0.000000'],
            [['transfer_line_key' => self::LINE_1, 'quantity' => $quantity]],
            5,
        )->submit(8, 1)->approve(9, 2);
    }

    /**
     * @return array{StockTransferService, Request, \stdClass}
     */
    private function transferFixture(
        StockTransferDocument $transfer,
        ?StockTransferReceiptDocument $receipt,
        string $mode,
    ): array {
        $trace = (object) ['writes' => [], 'abilities' => [], 'unexpected' => [], 'beforeAfter' => []];

        $dispatchRequest = new StockPostingRequest(
            StockMovementKind::TransferDispatch,
            9,
            10,
            1,
            'stock_transfer_dispatch',
            self::TRANSFER,
            self::LINE_1,
            '10.000000',
            2,
            null,
        );
        $dispatchFingerprint = $dispatchRequest->fingerprint();

        $receiptRequest = new StockPostingRequest(
            StockMovementKind::TransferReceipt,
            9,
            10,
            2,
            'stock_transfer_receipt',
            self::RECEIPT,
            self::LINE_1,
            '6.250000',
            null,
            501,
        );
        $receiptFingerprint = $receiptRequest->fingerprint();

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

        $draftTransfer = StockTransferDocument::draft(
            self::TRANSFER,
            1,
            2,
            '2026-12-11',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']],
            9,
        );
        $activeTransfer = in_array($mode, ['transfer_create_fresh', 'transfer_create_replay', 'transfer_revise'], true)
            ? $draftTransfer
            : $transfer;
        $transferSnapshot = $activeTransfer->snapshot();
        $receiptSnapshot = $receipt?->snapshot() ?? [];

        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use (
            $mode, $trace, $activeTransfer, $transferSnapshot, $receipt, $receiptSnapshot, $dispatchFingerprint, $receiptFingerprint
        ): array {
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'insert into "stock_ledger_entries"') && str_contains($sql, 'returning "id"')) {
                $trace->writes[] = $sql;
                $trace->beforeAfter = [$bindings[11], $bindings[12]];

                return [(object) ['id' => str_starts_with($mode, 'receipt_') ? 601 : 501]];
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                return [(object) ['warehouse_id' => str_starts_with($mode, 'receipt_') ? 2 : 1]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['id' => 1, 'is_active' => true], (object) ['id' => 2, 'is_active' => true]];
            }
            if (str_contains($sql, 'from "products"')) {
                return [(object) ['id' => 10, 'is_active' => true]];
            }
            if (str_contains($sql, 'from "stock_transfer_drafts"')) {
                return [(object) [
                    'transfer_key' => $activeTransfer->transferKey,
                    'source_warehouse_id' => $activeTransfer->sourceWarehouseId,
                    'destination_warehouse_id' => $activeTransfer->destinationWarehouseId,
                    'transfer_date' => $activeTransfer->transferDate,
                    'creation_hash' => $transferSnapshot['creation_hash'],
                    'content_hash' => $transferSnapshot['content_hash'],
                    'approved_content_hash' => $transferSnapshot['approved_content_hash'],
                    'state' => $transferSnapshot['state'],
                    'version' => $transferSnapshot['version'],
                    'creator_id' => $transferSnapshot['creator_id'],
                    'last_editor_id' => $transferSnapshot['last_editor_id'],
                    'submitted_by' => $transferSnapshot['submitted_by'],
                    'approved_by' => $transferSnapshot['approved_by'],
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_draft_lines"')) {
                return [(object) [
                    'line_key' => self::LINE_1,
                    'product_id' => 10,
                    'quantity' => '10.000000',
                    'position' => 1,
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_dispatch_postings"')) {
                if (in_array($mode, ['dispatch_fresh', 'dispatch_negative_stock', 'transfer_revise'], true)) {
                    return [];
                }

                return [(object) [
                    'transfer_key' => self::TRANSFER,
                    'source_warehouse_id' => 1,
                    'destination_warehouse_id' => 2,
                    'transfer_version' => 3,
                    'transfer_hash' => $activeTransfer->workflow->contentHash,
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_dispatch_posting_lines"')) {
                return [(object) [
                    'line_key' => self::LINE_1,
                    'product_id' => 10,
                    'dispatch_ledger_entry_id' => 501,
                    'dispatched_quantity' => '10.000000',
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_receipt_drafts"')) {
                return [(object) [
                    'receipt_key' => $receipt->receiptKey,
                    'transfer_key' => $receipt->transferKey,
                    'transfer_version' => $receipt->transferVersion,
                    'source_warehouse_id' => $receipt->sourceWarehouseId,
                    'destination_warehouse_id' => $receipt->destinationWarehouseId,
                    'receipt_date' => $receipt->receiptDate,
                    'creation_hash' => $receiptSnapshot['creation_hash'],
                    'content_hash' => $receiptSnapshot['content_hash'],
                    'approved_content_hash' => $receiptSnapshot['approved_content_hash'],
                    'state' => $receiptSnapshot['state'],
                    'version' => $receiptSnapshot['version'],
                    'creator_id' => $receiptSnapshot['creator_id'],
                    'last_editor_id' => $receiptSnapshot['last_editor_id'],
                    'submitted_by' => $receiptSnapshot['submitted_by'],
                    'approved_by' => $receiptSnapshot['approved_by'],
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_receipt_draft_lines"')) {
                return [(object) [
                    'transfer_line_key' => self::LINE_1,
                    'product_id' => 10,
                    'dispatch_ledger_entry_id' => 501,
                    'quantity' => $receipt->lines[0]['quantity'],
                    'position' => 1,
                ]];
            }
            if (str_contains($sql, 'from "stock_transfer_receipt_postings"')) {
                return $mode === 'receipt_replay'
                    ? [(object) ['receipt_version' => 3, 'receipt_hash' => $receipt->workflow->contentHash]]
                    : [];
            }
            if (str_contains($sql, 'from "stock_ledger_entries"')) {
                if (str_contains($sql, 'where "id" in')) {
                    return [(object) [
                        'id' => 501,
                        'product_id' => 10,
                        'warehouse_id' => 1,
                        'destination_warehouse_id' => 2,
                        'quantity' => '10.000000',
                    ]];
                }
                if (str_contains($sql, 'group by "dispatch_id"')) {
                    if ($mode === 'receipt_replay') {
                        return [(object) ['dispatch_id' => 501, 'received_quantity' => '6.250000']];
                    }
                    if ($mode === 'receipt_over_receipt') {
                        return [(object) ['dispatch_id' => 501, 'received_quantity' => '5.000000']];
                    }

                    return [];
                }
                if (str_contains($sql, 'group by "product_id"')) {
                    if (str_starts_with($mode, 'receipt_')) {
                        return [(object) ['product_id' => 10, 'balance' => '0.000000']];
                    }

                    return [(object) [
                        'product_id' => 10,
                        'balance' => $mode === 'dispatch_negative_stock' ? '4.000000' : '30.000000',
                    ]];
                }
                if ($mode === 'dispatch_replay') {
                    return [(object) ['id' => 501, 'source_line' => self::LINE_1, 'request_hash' => $dispatchFingerprint]];
                }
                if ($mode === 'receipt_replay') {
                    return [(object) ['id' => 601, 'source_line' => self::LINE_1, 'request_hash' => $receiptFingerprint]];
                }

                return [];
            }

            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected transfer SQL: '.$sql);
        };

        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback(
            static fn (string $sql, array $bindings = []): array => $selectCallback($sql, $bindings, false),
        );
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            return $mode === 'transfer_create_replay' ? 0 : 1;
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
        $expectedGateCalls = $mode === 'transfer_return_blocked' ? 2 : 2;
        $gate->expects($this->exactly($expectedGateCalls))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly($expectedGateCalls))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace): Response {
            $trace->abilities[] = $ability;

            return Response::allow();
        });

        $policy = $this->createMock(StockPostingAuthorization::class);

        return [new StockTransferService($connection, $gate, $policy), $request, $trace];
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
