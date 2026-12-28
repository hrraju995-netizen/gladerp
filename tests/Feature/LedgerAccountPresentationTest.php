<?php

namespace Tests\Feature;

use App\LedgerAccountClass;
use App\Models\User;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class LedgerAccountPresentationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        $this->assertNull($routes->getByName('accounting.accounts.workspace'));
        require base_path('routes/ledger-accounts.php');
        $routes->refreshNameLookups();
    }

    public function test_root_offers_each_classification_without_a_creation_target(): void
    {
        Gate::define('accounting.accounts.create', static fn (?User $user): bool => true);
        $html = view('preview.ledger-accounts', [
            'classes' => LedgerAccountClass::cases(), 'classification' => null, 'parent' => null,
            'parentId' => null, 'rows' => null, 'errors' => new ViewErrorBag,
        ])->render();

        foreach (['assets', 'liabilities', 'equity', 'income', 'expenses'] as $classification) {
            $url = route('accounting.accounts.workspace', ['classification' => $classification]);
            $this->assertStringContainsString('href="'.e($url).'"', $html);
        }
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_reader_can_follow_groups_and_branch_pages_without_creation_controls(): void
    {
        $html = $this->renderBranch(false);
        $scope = ['classification' => 'assets'];
        foreach ([
            [...$scope, 'parent_id' => 3],
            [...$scope, 'parent_id' => 11],
            [...$scope, 'parent_id' => 7, 'page' => 1],
            [...$scope, 'parent_id' => 7, 'page' => 3],
        ] as $destination) {
            $url = route('accounting.accounts.workspace', $destination);
            $this->assertStringContainsString('href="'.e($url).'"', $html);
        }
        $this->assertStringContainsString('Cash &amp; bank', $html);
        $this->assertStringContainsString('Petty cash', $html);
        $leafUrl = route('accounting.accounts.workspace', [...$scope, 'parent_id' => 12]);
        $this->assertStringNotContainsString('href="'.e($leafUrl).'"', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_creator_form_posts_to_the_protected_endpoint_with_csrf_and_current_parent(): void
    {
        session()->put('_token', 'synthetic-account-form-token');
        $html = $this->renderBranch(true);
        $this->assertStringContainsString('<form method="post" action="'.e(route('accounting.accounts.workspace.create')).'"', $html);
        $this->assertStringContainsString('name="_token" value="synthetic-account-form-token"', $html);
        $this->assertStringContainsString('name="classification" value="assets"', $html);
        $this->assertStringContainsString('name="parent_id" value="7"', $html);
        foreach (['code', 'name', 'kind'] as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $html);
        }
    }

    private function renderBranch(bool $canCreate): string
    {
        Gate::define('accounting.accounts.create', static fn (?User $user): bool => $canCreate);
        $rows = new Paginator([
            (object) ['id' => 11, 'code' => '1100', 'name' => 'Cash & bank', 'kind' => 'group'],
            (object) ['id' => 12, 'code' => '1200', 'name' => 'Petty cash', 'kind' => 'ledger'],
            (object) ['id' => 13, 'code' => '1300', 'name' => 'Next page', 'kind' => 'ledger'],
        ], 2, 2, ['path' => route('accounting.accounts.workspace')]);
        $rows->appends(['classification' => 'assets', 'parent_id' => 7]);

        return view('preview.ledger-accounts', [
            'classes' => LedgerAccountClass::cases(), 'classification' => 'assets', 'parentId' => 7,
            'parent' => (object) ['code' => '1000', 'name' => 'Current assets', 'parent_id' => 3],
            'rows' => $rows, 'errors' => new ViewErrorBag,
        ])->render();
    }
}
