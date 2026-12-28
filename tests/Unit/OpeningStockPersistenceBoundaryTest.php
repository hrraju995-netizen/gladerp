<?php

namespace Tests\Unit;

use App\Models\User;
use App\OpeningStockDocument;
use App\OpeningStockService;
use App\VerifiedMfaSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\Processor;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

class OpeningStockPersistenceBoundaryTest extends TestCase
{
    public function test_browse_scopes_the_actual_compiled_query_and_returns_only_one_bounded_page(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('transaction');
        $account = ['id' => 9, 'account_state' => 'active', 'account_access_version' => 1, 'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-ciphertext', 'two_factor_confirmed_at' => '2026-01-01'];
        $user = new User;
        $user->setRawAttributes($account);
        $request = new Request;
        $request->setUserResolver(static fn (?string $guard = null): User => $user);
        $session = new Store('synthetic', new ArraySessionHandler(120), str_repeat('a', 40));
        $session->put(VerifiedMfaSession::KEY, ['user_id' => '9', 'session_id' => $session->getId(),
            'fingerprint' => hash('sha256', serialize(['9', 1, $account['password'], $account['two_factor_secret'], $account['two_factor_confirmed_at']]))]);
        $request->setLaravelSession($session);
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->with($user)->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('stock.openings.view');
        $accountQuery = $this->createMock(Builder::class);
        $accountQuery->method('useWritePdo')->willReturnSelf();
        $accountQuery->method('where')->willReturnSelf();
        $accountQuery->expects($this->once())->method('first')
            ->with(['id', 'account_state', 'account_access_version', 'password', 'two_factor_secret', 'two_factor_confirmed_at'])->willReturn((object) $account);
        $query = new Builder($connection, new PostgresGrammar($connection), new Processor);
        $query->from('opening_stock_documents');
        $connection->expects($this->exactly(2))->method('table')->willReturnCallback(
            static fn (string $table): Builder => match ($table) {
                'users' => $accountQuery,
                'opening_stock_documents' => $query,
            }
        );
        $rows = [];
        for ($id = 99; $id >= 74; $id--) {
            $rows[] = (object) ['id' => $id, 'warehouse_id' => 2, 'effective_date' => '2026-07-01', 'state' => 'submitted', 'version' => 2];
        }
        $connection->expects($this->once())->method('select')->willReturnCallback(function (string $sql, array $bindings, bool $readPdo) use ($rows): array {
            $this->assertFalse($readPdo);
            $this->assertSame([9, 9, 'active', 'submitted', 100, 2, '2026-07-01', '2026-07-31'], $bindings);
            $this->assertStringContainsString('"warehouse_assignments"."warehouse_id" = "opening_stock_documents"."warehouse_id"', $sql);
            $this->assertStringContainsString('"warehouse_assignments"."user_id" = ?', $sql);
            $this->assertStringContainsString('exists (select "users"."id" from "users" where "users"."id" = ? and "users"."account_state" = ?)', $sql);
            $this->assertStringContainsString('"state" = ? and "id" < ? and "warehouse_id" = ? and "effective_date" >= ? and "effective_date" <= ? order by "id" desc limit 26', $sql);
            $this->assertStringNotContainsString('evidence_reference', $sql);
            $this->assertStringNotContainsString('content_hash', $sql);

            return $rows;
        });
        $result = (new OpeningStockService($connection, $gate))->browse($request, 'submitted', 100, 2, '2026-07-01', '2026-07-31');
        $this->assertCount(25, $result['data']);
        $this->assertSame('99', $result['data'][0]['id']);
        $this->assertSame('2', $result['data'][0]['warehouse_id']);
        $this->assertSame('75', $result['next_before']);
        $this->assertSame(['id', 'warehouse_id', 'effective_date', 'state', 'version'], array_keys($result['data'][0]));
    }

    public function test_each_action_denies_before_mfa_queries_or_persistence_without_its_permission(): void
    {
        foreach (['view', 'browse', 'create', 'edit', 'submit', 'approve', 'return'] as $action) {
            $connection = $this->createMock(Connection::class);
            $connection->expects($this->never())->method('table');
            $connection->expects($this->never())->method('transaction');
            $connection->expects($this->never())->method('selectOne');
            $actor = new User;
            $actor->setRawAttributes(['id' => 9]);
            $request = new Request;
            $request->setUserResolver(static fn (?string $guard = null): User => $actor);
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('forUser')->with($actor)->willReturnSelf();
            $gate->expects($this->once())->method('authorize')->with('stock.openings.'.($action === 'browse' ? 'view' : $action))
                ->willThrowException(new AuthorizationException('Synthetic denial.'));
            $service = new OpeningStockService($connection, $gate);
            try {
                match ($action) {
                    'view' => $service->load($request, 1),
                    'browse' => $service->browse($request),
                    'create' => $service->create($request, 2, '2026-07-01', 'Synthetic', $this->lines(), 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
                    'edit' => $service->revise($request, 1, 1, 2, '2026-07-01', 'Synthetic', $this->lines()),
                    'submit' => $service->submit($request, 1, 1),
                    'approve' => $service->approve($request, 1, 2),
                    'return' => $service->returnToDraft($request, 1, 3, 'Synthetic reason'),
                };
                $this->fail('Unauthorized opening action accepted.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Synthetic denial.', $exception->getMessage());
            }
        }
    }

    public function test_a_guest_cannot_resolve_permissions_or_database_tables(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $connection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->never())->method('forUser');
        $request = new Request;
        $request->setUserResolver(static fn () => null);
        $this->expectException(DomainException::class);
        (new OpeningStockService($connection, $gate))->load($request, 1);
    }

    public function test_action_permission_without_session_mfa_cannot_reach_document_storage(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('table');
        $connection->expects($this->never())->method('transaction');
        $actor = new User;
        $actor->setRawAttributes(['id' => 9]);
        $request = new Request;
        $request->setUserResolver(static fn (?string $guard = null): User => $actor);
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('stock.openings.view');
        $this->expectExceptionMessage('Opening stock requires current MFA verification.');
        (new OpeningStockService($connection, $gate))->load($request, 1);
    }

    public function test_restored_snapshots_preserve_approval_and_new_events_do_not_replace_history(): void
    {
        $approved = $this->draft()->submit(1, 1)->approve(2, 2);
        $restored = OpeningStockDocument::restore($approved->snapshot());
        $this->assertSame($approved->snapshot(), $restored->snapshot());
        $this->assertSame([], $restored->events);
        $returned = $restored->returnToDraft(2, 3, 'Synthetic correction');
        $this->assertCount(1, $returned->events);
        $this->assertSame('returned', $returned->events[0]['action']);
        $this->assertSame(4, $returned->version);
        $this->assertNull($returned->approvedBy);
        $this->assertSame(2, $restored->approvedBy);
        $this->assertCount(3, $approved->events);
    }

    public function test_corrupted_storage_snapshots_fail_closed(): void
    {
        $snapshot = $this->draft()->submit(1, 1)->approve(2, 2)->snapshot();
        foreach ([
            ['lines' => [['product_id' => 7, 'quantity' => '99']]],
            ['content_hash' => str_repeat('0', 64)], ['approved_content_hash' => null],
            ['approved_by' => 1], ['submitted_by' => null], ['state' => 'draft'],
            ['version' => 0], ['version' => 2147483648], ['version' => '3'],
            ['unexpected' => 'synthetic'], ['creator_id' => null],
        ] as $changes) {
            try {
                OpeningStockDocument::restore(array_replace($snapshot, $changes));
                $this->fail('Invalid persisted document accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function draft(): OpeningStockDocument
    {
        return OpeningStockDocument::draft(1, 2, '2026-07-01', 'Synthetic', $this->lines());
    }

    /** @return list<array{product_id: int, quantity: string}> */
    private function lines(): array
    {
        return [['product_id' => 7, 'quantity' => '1']];
    }
}
