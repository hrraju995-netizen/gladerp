<?php

namespace Tests\Feature;

use App\MasterDataKind;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** Rendering only: no authenticated request, database or mutation is exercised. */
class MasterCatalogPresentationTest extends TestCase
{
    public function test_view_only_catalogs_do_not_render_mutation_controls(): void
    {
        $this->registerCatalogRoutesForRendering();
        foreach (MasterDataKind::cases() as $kind) {
            Gate::define($kind->permission('view'), static fn (?User $user): bool => true);
            foreach (['create', 'edit', 'deactivate'] as $action) {
                Gate::define($kind->permission($action), static fn (?User $user): bool => false);
            }
            $html = view('preview.master-catalog', ['kind' => $kind])->render();
            $this->assertStringContainsString('data-master-catalog', $html);
            $this->assertStringContainsString('data-controls disabled', $html);
            $this->assertStringNotContainsString('data-create-code', $html);
            $this->assertStringNotContainsString('data-save', $html);
            $this->assertStringNotContainsString('data-deactivate', $html);
            $this->assertStringNotContainsString('<form', $html);
        }
    }

    public function test_explicit_permissions_render_only_supported_mutations_with_confirmation(): void
    {
        $this->registerCatalogRoutesForRendering();
        foreach (MasterDataKind::cases() as $kind) {
            foreach (['view', 'create', 'edit', 'deactivate'] as $action) {
                Gate::define($kind->permission($action), static fn (?User $user): bool => true);
            }
            $html = view('preview.master-catalog', ['kind' => $kind])->render();
            $this->assertStringContainsString('data-endpoint="/catalog/'.$kind->value.'"', $html);
            $this->assertStringContainsString('data-create-code', $html);
            $this->assertStringContainsString('data-edit-name', $html);
            $this->assertStringContainsString('data-contacts="'.($kind->hasContacts() ? 'true' : 'false').'"', $html);
            foreach (['data-create-phone', 'data-create-address', 'data-edit-phone', 'data-edit-address'] as $control) {
                if ($kind->hasContacts()) {
                    $this->assertStringContainsString($control, $html);
                } else {
                    $this->assertStringNotContainsString($control, $html);
                }
            }
            $this->assertStringContainsString('data-confirm type="checkbox"', $html);
            $this->assertStringContainsString('data-deactivate disabled', $html);
            $this->assertStringNotContainsString('data-edit-code', $html);
            $this->assertStringNotContainsString('data-delete', $html);
            $this->assertStringNotContainsString('data-reactivate', $html);
        }
    }

    private function registerCatalogRoutesForRendering(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('catalog.warehouses.workspace'));
        require base_path('routes/catalog.php');
        app('router')->getRoutes()->refreshNameLookups();
    }
}
