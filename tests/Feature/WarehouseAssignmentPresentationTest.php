<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** Synthetic Blade rendering only; does not execute the protected HTTP workflow. */
class WarehouseAssignmentPresentationTest extends TestCase
{
    public function test_management_controls_require_permission_and_start_disabled(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('catalog.warehouse-assignments.workspace'));
        require base_path('routes/catalog.php');
        app('router')->getRoutes()->refreshNameLookups();
        foreach ([false, true] as $manage) {
            Gate::define('security.warehouse-assignments.manage', static fn (?User $user): bool => $manage);
            $html = view('preview.warehouse-assignments')->render();
            $this->assertStringContainsString('data-controls disabled', $html);
            $this->assertStringContainsString('data-user-id', $html);
            $this->assertStringContainsString('data-directory="users"', $html);
            $this->assertStringContainsString('data-current hidden', $html);
            $this->assertStringContainsString('/catalog/warehouse-assignments/users/__USER__', $html);
            $this->assertStringNotContainsString('<form', $html);
            if ($manage) {
                $this->assertStringContainsString('data-directory="warehouses"', $html);
                $this->assertStringContainsString('data-warehouse-ids', $html);
                $this->assertStringContainsString('data-review-panel hidden', $html);
                $this->assertStringContainsString('type="checkbox" data-confirm', $html);
                $this->assertStringContainsString('data-save disabled', $html);
                $this->assertStringContainsString('All warehouse assignments will be removed.', $html);
            } else {
                $this->assertStringNotContainsString('data-directory="warehouses"', $html);
                $this->assertStringNotContainsString('data-warehouse-ids', $html);
                $this->assertStringNotContainsString('data-save', $html);
                $this->assertStringNotContainsString('data-confirm', $html);
            }
        }
    }
}
