<?php

namespace Tests\Feature;

use App\Http\JournalDraftReviewController;
use App\Http\LedgerAccountController;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class LedgerAccountBoundaryTest extends TestCase
{
    private ?DatabaseManager $originalManager = null;

    protected function tearDown(): void
    {
        try {
            if ($this->originalManager !== null) {
                DB::swap($this->originalManager);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_root_lists_only_the_five_account_classes(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        $response = (new LedgerAccountController)->index(Request::create('/synthetic-accounts'));

        $this->assertSame(['classifications' => ['assets', 'liabilities', 'equity', 'income', 'expenses']], $response->getData(true));
    }

    public function test_journal_review_matches_each_line_to_a_ledger_or_rejects_the_missing_line(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        Gate::define('accounting.journals.review', static fn (?User $user): bool => true);
        $this->originalManager = DB::getFacadeRoot();
        DB::swap(Mockery::mock(DatabaseManager::class));
        $lookup = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->twice()->with('ledger_accounts')->andReturn($lookup);
        $lookup->shouldReceive('useWritePdo')->twice()->andReturnSelf();
        $lookup->shouldReceive('where')->twice()->with('kind', 'ledger')->andReturnSelf();
        $lookup->shouldReceive('whereIn')->twice()->with('id', [7, 9])->andReturnSelf();
        $bank = (object) ['id' => 7, 'code' => 'BANK', 'name' => 'Bank', 'classification' => 'assets'];
        $payable = (object) ['id' => 9, 'code' => 'AP', 'name' => 'Payable', 'classification' => 'liabilities'];
        $lookup->shouldReceive('get')->twice()->with(['id', 'code', 'name', 'classification'])
            ->andReturn(collect([$payable, $bank]), collect([$bank]));
        $request = Request::create('/synthetic-journal', 'POST', ['lines' => [
            ['account_id' => 7, 'side' => 'credit', 'amount' => '0.10'],
            ['account_id' => 7, 'side' => 'credit', 'amount' => '0.20'],
            ['account_id' => 9, 'side' => 'debit', 'amount' => '0.30'],
        ]]);
        $controller = new JournalDraftReviewController;
        $review = $controller($request)->getData(true);
        $this->assertSame('BDT', $review['currency']);
        $this->assertSame('0.30', $review['balanced_total']);
        $this->assertSame(['BANK', 'BANK', 'AP'], array_column($review['lines'], 'code'));
        $this->assertSame(['0.10', '0.20', '0.30'], array_column($review['lines'], 'amount'));
        try {
            $controller($request);
            $this->fail('Missing ledger account accepted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('lines.2.account_id', $error->errors());
        }
    }

    public function test_viewing_the_chart_does_not_grant_journal_review(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        Gate::define('accounting.journals.review', static fn (?User $user): bool => false);
        $this->expectException(AuthorizationException::class);
        (new JournalDraftReviewController)(Request::create('/synthetic-journal', 'POST'));
    }

    public function test_saved_journal_renders_the_owners_snapshot_and_hides_it_from_another_actor(): void
    {
        $this->withoutVite();
        require base_path('routes/ledger-accounts.php');
        app('router')->getRoutes()->refreshNameLookups();
        foreach (['accounting.accounts.view', 'accounting.journals.review', 'accounting.journals.create_draft'] as $ability) {
            Gate::define($ability, static fn (?User $user): bool => true);
        }
        $this->originalManager = DB::getFacadeRoot();
        DB::swap(Mockery::mock(DatabaseManager::class));
        $key = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $snapshot = ['currency' => 'BDT', 'balanced_total' => '4000.00', 'lines' => [
            ['side' => 'debit', 'amount' => '4000.00', 'code' => 'AP', 'name' => 'Original & saved'],
            ['side' => 'credit', 'amount' => '4000.00', 'code' => 'BANK', 'name' => 'Cash'],
        ]];
        foreach ([14, 15] as $actorId) {
            $actor = new User;
            $actor->setAttribute('id', $actorId);
            $request = Request::create('/synthetic-saved', 'GET', ['draft_key' => strtoupper($key)]);
            $request->setUserResolver(static fn () => $actor);
            $query = Mockery::mock(Builder::class);
            DB::shouldReceive('table')->once()->with('journal_drafts')->andReturn($query);
            $query->shouldReceive('useWritePdo')->once()->andReturnSelf();
            $query->shouldReceive('where')->once()->with('created_by', $actorId)->andReturnSelf();
            $query->shouldReceive('where')->once()->with('draft_key', $key)->andReturnSelf();
            $query->shouldReceive('first')->once()->with(['draft_key', 'created_at', 'review_snapshot'])
                ->andReturn($actorId === 14 ? (object) ['draft_key' => $key, 'created_at' => '2026-12-09 12:00:00+06',
                    'review_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)] : null);
            if ($actorId === 15) {
                try {
                    (new JournalDraftReviewController)->savedDraft($request);
                    $this->fail('Another actor could open the draft.');
                } catch (HttpExceptionInterface $error) {
                    $this->assertSame(404, $error->getStatusCode());
                }
            } else {
                $response = (new JournalDraftReviewController)->savedDraft($request);
                $this->assertSame(200, $response->getStatusCode());
                $this->assertStringContainsString('Original &amp; saved', $response->getContent());
                $this->assertStringContainsString('4000.00', $response->getContent());
                $this->assertStringContainsString($key, $response->getContent());
            }
        }
    }

    public function test_saved_draft_list_uses_the_authenticated_owner_and_renders_the_stored_total(): void
    {
        $this->withoutVite();
        require base_path('routes/ledger-accounts.php');
        app('router')->getRoutes()->refreshNameLookups();
        foreach (['accounting.accounts.view', 'accounting.journals.review', 'accounting.journals.create_draft'] as $ability) {
            Gate::define($ability, static fn (?User $user): bool => true);
        }
        $actor = new User;
        $actor->setAttribute('id', 14);
        $request = Request::create('/synthetic-list', 'GET', ['created_by' => 15, 'page' => 2]);
        $request->setUserResolver(static fn () => $actor);
        $this->originalManager = DB::getFacadeRoot();
        DB::swap(Mockery::mock(DatabaseManager::class));
        $lookup = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->once()->with('journal_drafts')->andReturn($lookup);
        $lookup->shouldReceive('useWritePdo')->once()->andReturnSelf();
        $lookup->shouldReceive('where')->once()->with('created_by', 14)->andReturnSelf();
        $lookup->shouldReceive('orderByDesc')->once()->with('created_at')->ordered()->andReturnSelf();
        $lookup->shouldReceive('orderByDesc')->once()->with('id')->ordered()->andReturnSelf();
        $key = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $listUrl = route('accounting.journals.drafts.index');
        $lookup->shouldReceive('simplePaginate')->once()->with(25, [
            'draft_key', 'created_at', 'review_snapshot->balanced_total as balanced_total',
        ], 'page', 2)->andReturn(new Paginator([(object) [
            'draft_key' => $key, 'created_at' => '2026-12-09 20:30:00+00', 'balanced_total' => '4000.005',
        ]], 25, 2, ['path' => $listUrl]));

        $response = (new JournalDraftReviewController)->savedDrafts($request);
        $html = $response->getContent();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('href="'.e(route('accounting.journals.drafts.saved', ['draft_key' => $key])).'"', $html);
        $this->assertStringContainsString('10-12-2026 02:30', $html);
        $this->assertStringContainsString('4000.005', $html);
        $this->assertStringContainsString('href="'.e($listUrl.'?page=1').'"', $html);
        $this->assertStringNotContainsString('?page=3', $html);
    }

    public function test_journal_draft_retries_preserve_the_original_reviewed_snapshot(): void
    {
        foreach (['accounting.accounts.view', 'accounting.journals.review', 'accounting.journals.create_draft'] as $ability) {
            Gate::define($ability, static fn (?User $user): bool => true);
        }
        $this->originalManager = DB::getFacadeRoot();
        DB::swap(Mockery::mock(DatabaseManager::class));
        $accounts = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->with('ledger_accounts')->andReturn($accounts);
        $accounts->shouldReceive('useWritePdo')->andReturnSelf();
        $accounts->shouldReceive('where')->with('kind', 'ledger')->andReturnSelf();
        $accounts->shouldReceive('whereIn')->with('id', [7, 9])->andReturnSelf();
        $accounts->shouldReceive('get')->with(['id', 'code', 'name', 'classification'])->andReturn(collect([
            (object) ['id' => 7, 'code' => 'BANK', 'name' => 'Bank', 'classification' => 'assets'],
            (object) ['id' => 9, 'code' => 'AP', 'name' => 'Payable', 'classification' => 'liabilities'],
        ]));

        $key = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $actor = new User;
        $actor->setAttribute('id', 14);
        $drafts = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->with('journal_drafts')->andReturn($drafts);
        $stored = null;
        $attempts = 0;
        $drafts->shouldReceive('insertOrIgnore')->times(3)->andReturnUsing(
            static function (array $row) use (&$stored, &$attempts): int {
                $attempts++;
                if ($stored !== null) {
                    return 0;
                }
                $stored = $row;

                return 1;
            }
        );
        $drafts->shouldReceive('useWritePdo')->times(3)->andReturnSelf();
        $drafts->shouldReceive('where')->times(3)->with(['created_by' => 14, 'draft_key' => $key])->andReturnSelf();
        $drafts->shouldReceive('first')->times(3)->with(['review_hash'])->andReturnUsing(
            static function () use (&$stored): object {
                return (object) ['review_hash' => $stored['review_hash']];
            }
        );

        $lines = [
            ['account_id' => 7, 'side' => 'credit', 'amount' => '4000.00'],
            ['account_id' => 9, 'side' => 'debit', 'amount' => '4000.00'],
        ];
        $controller = new JournalDraftReviewController;
        $request = Request::create('/synthetic-journal', 'POST', ['lines' => $lines]);
        $request->setUserResolver(static fn () => $actor);
        $snapshot = $controller($request)->getData(true);
        $hash = $snapshot['review_hash'];
        unset($snapshot['review_hash']);
        $request->merge(['draft_key' => strtoupper($key), 'review_hash' => $hash]);
        $created = $controller->store($request);
        $receipt = ['draft_key' => $key, 'review_hash' => $hash, 'state' => 'draft'];
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame($receipt, $created->getData(true));
        $this->assertSame($snapshot, json_decode($stored['review_snapshot'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(14, $stored['created_by']);
        $this->assertSame($key, $stored['draft_key']);
        $this->assertNotNull($stored['created_at']);

        $retry = $controller->store($request);
        $this->assertSame(200, $retry->getStatusCode());
        $this->assertSame($receipt, $retry->getData(true));

        $lines[0]['amount'] = $lines[1]['amount'] = '3500.00';
        $request->merge(['lines' => $lines]);
        try {
            $controller->store($request);
            $this->fail('Changed lines accepted with stale review hash.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(409, $error->getStatusCode());
            $this->assertSame(2, $attempts);
        }
        $request->merge(['review_hash' => $controller($request)->getData(true)['review_hash']]);
        try {
            $controller->store($request);
            $this->fail('Existing draft key accepted for a different reviewed journal.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(409, $error->getStatusCode());
            $this->assertSame(3, $attempts);
            $this->assertSame($hash, $stored['review_hash']);
        }
    }

    public function test_read_permission_does_not_allow_account_creation(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        Gate::define('accounting.accounts.create', static fn (?User $user): bool => false);
        $this->expectException(AuthorizationException::class);

        (new LedgerAccountController)->store(Request::create('/synthetic-accounts', 'POST'));
    }

    public function test_parent_lookup_requires_a_classification(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        $this->expectException(ValidationException::class);

        (new LedgerAccountController)->index(Request::create('/synthetic-accounts', 'GET', ['parent_id' => 1]));
    }

    public function test_workspace_rejects_an_unauthorized_branch_before_querying_it(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => false);
        $this->expectException(AuthorizationException::class);

        (new LedgerAccountController)->workspace(Request::create('/synthetic-workspace', 'GET', ['classification' => 'assets', 'parent_id' => 7]));
    }

    public function test_workspace_read_permission_alone_cannot_submit_the_form(): void
    {
        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        Gate::define('accounting.accounts.create', static fn (?User $user): bool => false);
        $this->expectException(AuthorizationException::class);

        (new LedgerAccountController)->createFromWorkspace($this->createRequest('BANK', 7));
    }

    public function test_created_account_is_returned_in_its_parent_branch(): void
    {
        $controller = new LedgerAccountController;
        $connection = $this->syntheticTransaction();
        $this->expectParentLookup($connection, 7, (object) ['id' => 7]);
        $write = Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->once()->with('ledger_accounts')->andReturn($write);
        $stored = [];
        $write->shouldReceive('insertGetId')->once()->andReturnUsing(function (array $values) use (&$stored): int {
            $stored = $values;

            return 42;
        });

        $created = $controller->store($this->createRequest('BANK', 7));
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('42', $created->getData(true)['data']['id']);
        $this->assertSame('BANK', $stored['code']);
        $this->assertSame('Bank account', $stored['name']);
        $this->assertSame('ledger', $stored['kind']);
        $this->assertSame(7, $stored['parent_id']);
        $this->assertSame('assets', $stored['classification']);
        $this->assertSame(9, $stored['created_by']);
        $this->assertNotNull($stored['created_at']);

        Gate::define('accounting.accounts.view', static fn (?User $user): bool => true);
        $read = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->once()->with('ledger_accounts')->andReturn($read);
        $read->shouldReceive('useWritePdo')->once()->andReturnSelf();
        $read->shouldReceive('where')->once()->with('classification', 'assets')->andReturnSelf();
        $read->shouldReceive('where')->once()->with('parent_id', 7)->andReturnSelf();
        foreach (['code', 'id'] as $column) {
            $read->shouldReceive('orderBy')->once()->with($column)->andReturnSelf();
        }
        $columns = ['id', 'parent_id', 'classification', 'code', 'name', 'kind'];
        $row = array_intersect_key(['id' => 42, ...$stored], array_flip($columns));
        $read->shouldReceive('simplePaginate')->once()->with(50, $columns)->andReturn(new Paginator([(object) $row], 50, 1));
        $branch = $controller->index(Request::create('/synthetic-accounts', 'GET', ['classification' => 'assets', 'parent_id' => 7]));
        $this->assertSame(200, $branch->getStatusCode());
        $this->assertSame([$row], $branch->getData(true)['data']);
    }

    public function test_duplicate_code_conflict_is_reported_without_retrying_the_insert(): void
    {
        $connection = $this->syntheticTransaction();
        $write = Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->once()->with('ledger_accounts')->andReturn($write);
        $conflict = new UniqueConstraintViolationException('synthetic', 'insert', [], new \RuntimeException('Duplicate code'));
        $write->shouldReceive('insertGetId')->once()->andThrow($conflict);

        $response = (new LedgerAccountController)->store($this->createRequest('bank', null));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Account code is already reserved.', $response->getData(true)['message']);
    }

    public function test_rejected_parent_lookup_performs_no_insert(): void
    {
        $connection = $this->syntheticTransaction();
        $this->expectParentLookup($connection, 8, null);

        $response = (new LedgerAccountController)->store($this->createRequest('BANK', 8));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Choose a parent group in the same classification.', $response->getData(true)['message']);
    }

    private function syntheticTransaction(): Connection
    {
        Gate::define('accounting.accounts.create', static fn (?User $user): bool => true);
        $this->originalManager = DB::getFacadeRoot();
        DB::swap(Mockery::mock(DatabaseManager::class));
        $connection = Mockery::mock(Connection::class);
        DB::shouldReceive('connection')->once()->withNoArgs()->andReturn($connection);
        $connection->shouldReceive('transaction')->once()->andReturnUsing(static fn (\Closure $operation): ?array => $operation());

        return $connection;
    }

    private function expectParentLookup(Connection $connection, int $parentId, ?object $result): void
    {
        $lookup = Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->once()->with('ledger_accounts')->andReturn($lookup);
        $lookup->shouldReceive('where')->once()->with('id', $parentId)->andReturnSelf();
        $lookup->shouldReceive('where')->once()->with('classification', 'assets')->andReturnSelf();
        $lookup->shouldReceive('where')->once()->with('kind', 'group')->andReturnSelf();
        $lookup->shouldReceive('sharedLock')->once()->andReturnSelf();
        $lookup->shouldReceive('first')->once()->with(['id'])->andReturn($result);
        $lookup->shouldNotReceive('insertGetId');
    }

    private function createRequest(string $code, ?int $parentId): Request
    {
        $user = new User;
        $user->setAttribute('id', 9);
        $request = Request::create('/synthetic-accounts', 'POST', [
            'code' => $code, 'parent_id' => $parentId, 'classification' => 'assets', 'kind' => 'ledger',
            'name' => 'Bank account', 'created_by' => 999,
        ]);
        $request->setUserResolver(static fn () => $user);

        return $request;
    }
}
