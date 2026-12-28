<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** Rendering/route declarations only; no actual authorization or persistence is proven. */
class OpeningStockPresentationTest extends TestCase
{
    public function test_missing_catalog_routes_do_not_break_opening_rendering_when_view_permissions_are_allowed(): void
    {
        $this->routes();
        foreach (['warehouses', 'products'] as $module) {
            Gate::define('catalog.'.$module.'.view', static fn (?User $user): bool => true);
            $this->assertNull(app('router')->getRoutes()->getByName('catalog.'.$module.'.index'));
        }

        $html = view('preview.opening-stock')->render();

        $this->assertStringContainsString('data-opening-stock', $html);
        $this->assertStringContainsString('data-details disabled', $html);
        $this->assertStringContainsString('This protected workflow is not active.', $html);
        $this->assertStringNotContainsString('data-opening-directory', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_opening_screen_can_reference_the_separate_built_preview_assets(): void
    {
        $this->routes();
        $hotFile = storage_path('framework/testing-opening-preview.hot');
        $this->assertFileDoesNotExist($hotFile);
        $manifestPath = public_path('preview-build/manifest.json');
        if (! is_file($manifestPath)) {
            $this->markTestSkipped('Preview assets have not been built; asset rendering is not verified.');
        }
        $manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        app()->instance(Vite::class, (new Vite)->useBuildDirectory('preview-build')->useHotFile($hotFile));

        $html = view('preview.opening-stock')->render();

        foreach (['resources/css/app.css', 'resources/js/app.js'] as $entry) {
            $file = $manifest[$entry]['file'];
            $this->assertMatchesRegularExpression('/\Aassets\/app-[A-Za-z0-9_-]+\.(?:css|js)\z/', $file);
            $this->assertFileExists(public_path('preview-build/'.$file));
            $this->assertStringContainsString('/preview-build/'.$file, $html);
        }
        $this->assertStringNotContainsString('/@vite/client', $html);
        $this->assertStringNotContainsString('/build/assets/', $html);
        $this->assertStringContainsString('data-controls disabled', $html);
        $this->assertStringContainsString('This protected workflow is not active.', $html);
    }

    public function test_catalog_lookup_controls_require_each_separate_catalog_view_permission(): void
    {
        $this->routes();
        require base_path('routes/catalog.php');
        app('router')->getRoutes()->refreshNameLookups();
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$warehouses, $products]) {
            Gate::define('catalog.warehouses.view', static fn (?User $user): bool => $warehouses);
            Gate::define('catalog.products.view', static fn (?User $user): bool => $products);
            $html = view('preview.opening-stock')->render();
            foreach (['warehouses' => $warehouses, 'products' => $products] as $kind => $allowed) {
                if ($allowed) {
                    $this->assertStringContainsString('data-opening-directory="'.$kind.'"', $html);
                    $this->assertStringContainsString('data-endpoint="/catalog/'.$kind.'"', $html);
                } else {
                    $this->assertStringNotContainsString('data-opening-directory="'.$kind.'"', $html);
                }
            }
            $this->assertStringContainsString('data-details disabled', $html);
            $this->assertStringContainsString('data-controls disabled', $html);
        }
    }

    public function test_view_only_screen_does_not_render_mutation_actions(): void
    {
        $this->routes();
        foreach (['create', 'edit', 'submit', 'approve', 'return'] as $action) {
            Gate::define('stock.openings.'.$action, static fn (?User $user): bool => false);
        }
        $html = view('preview.opening-stock')->render();
        $this->assertStringContainsString('data-controls disabled', $html);
        $this->assertStringContainsString('data-load', $html);
        $this->assertStringContainsString('data-document-search', $html);
        foreach (['data-document-warehouse', 'data-document-from', 'data-document-to', 'data-document-state'] as $filter) {
            $this->assertStringContainsString($filter, $html);
        }
        $this->assertStringContainsString('data-document-older disabled', $html);
        foreach (['data-create ', 'data-save ', 'data-submit ', 'data-approve ', 'data-return ', 'data-new>'] as $control) {
            $this->assertStringNotContainsString($control, $html);
        }
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_explicit_actions_render_confirmation_and_retry_boundaries_without_posting(): void
    {
        $this->routes();
        foreach (['create', 'edit', 'submit', 'approve', 'return'] as $action) {
            Gate::define('stock.openings.'.$action, static fn (?User $user): bool => true);
        }
        $html = view('preview.opening-stock')->render();
        foreach (['data-create disabled', 'data-save disabled', 'data-submit disabled', 'data-approve disabled', 'data-return disabled', 'data-retry hidden', 'data-confirm disabled'] as $control) {
            $this->assertStringContainsString($control, $html);
        }
        $routes = app('router')->getRoutes();
        $this->assertNull($routes->getByName('stock.openings.post'));
        foreach (['store', 'submit', 'approve', 'return'] as $name) {
            $this->assertSame(['POST'], $routes->getByName('stock.openings.'.$name)->methods());
        }
        $this->assertSame(['PATCH'], $routes->getByName('stock.openings.update')->methods());
        $this->assertSame(['GET', 'HEAD'], $routes->getByName('stock.openings.show')->methods());
        $this->assertSame(['GET', 'HEAD'], $routes->getByName('stock.openings.index')->methods());
        foreach (['workspace', 'index', 'store', 'show', 'update', 'submit', 'approve', 'return'] as $name) {
            $middleware = $routes->getByName('stock.openings.'.$name)->gatherMiddleware();
            foreach (['web', 'auth:web', 'account.active', 'auth.mfa'] as $guard) {
                $this->assertContains($guard, $middleware);
            }
        }
    }

    private function routes(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('stock.openings.workspace'));
        require base_path('routes/opening-stock.php');
        app('router')->getRoutes()->refreshNameLookups();
    }
}
