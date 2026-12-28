<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FoundationSmokeTest extends TestCase
{
    public function test_master_drafts_have_no_submission_or_persistence_controls(): void
    {
        $this->withoutVite();
        config(['database.default' => 'preview_database_forbidden']);

        foreach (['products', 'warehouses', 'customers', 'suppliers'] as $kind) {
            $route = app('router')->getRoutes()->getByName('preview.master.'.$kind);
            $this->assertNotNull($route);
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $response = $this->get('/preview/master-data/'.$kind)->assertOk()
                ->assertSee('Not saved')->assertSee('Save — database integration pending')
                ->assertDontSee('<form', false)->assertDontSee('wire:model', false)->assertDontSee('wire:submit', false);
            $document = new DOMDocument;
            @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
            $xpath = new DOMXPath($document);
            $expectedFields = $kind === 'products' ? 3 : 4;
            $this->assertSame($expectedFields, $xpath->query('//*[@data-draft-field and @disabled]')->length);
            $this->assertSame(0, $xpath->query('//*[@data-draft-field and @name]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-draft-status and @role="status"]')->length);
            $this->head('/preview/master-data/'.$kind)->assertOk();
        }
    }

    public function test_home_page_renders_the_application_foundation(): void
    {
        config(['database.default' => 'preview_database_forbidden']);

        $this->get('/')
            ->assertOk()
            ->assertSee('Glad ERP')
            ->assertSee('Dashboard')
            ->assertSee('UI Preview');
    }

    public function test_preview_screens_are_read_only_and_render_without_a_database(): void
    {
        config(['database.default' => 'preview_database_forbidden']);

        foreach ([
            'preview.dashboard' => ['/', 'Dashboard'],
            'preview.products' => ['/preview/products', 'Products'],
            'preview.warehouses' => ['/preview/warehouses', 'Warehouses'],
            'preview.stock-history' => ['/preview/stock-history', 'Stock History'],
        ] as $name => [$path, $title]) {
            $this->assertSame(['GET', 'HEAD'], app('router')->getRoutes()->getByName($name)->methods());

            $this->get($path)
                ->assertOk()
                ->assertSee($title)
                ->assertSee('UI Preview')
                ->assertSee('aria-current="page"', false)
                ->assertDontSee('<form', false)
                ->assertDontSee('wire:submit', false);
        }
    }

    #[DataProvider('authenticationPreviews')]
    public function test_authentication_previews_remain_disabled_demonstrations(string $scenario, int $fieldCount, string $notice): void
    {
        $this->withoutVite();
        config(['database.default' => 'preview_database_forbidden']);
        $name = 'preview.auth.'.$scenario;
        $path = '/preview/auth/'.$scenario;
        $registeredRoute = app('router')->getRoutes()->getByName($name);
        $this->assertNotNull($registeredRoute);
        $this->assertSame(['GET', 'HEAD'], $registeredRoute->methods());
        $this->assertSame(ltrim($path, '/'), $registeredRoute->uri());

        $response = $this->get($path)
            ->assertOk()
            ->assertSee('Demo only')
            ->assertSee('No sign-in, email, password change or permission check occurs here.')
            ->assertSee($notice)
            ->assertDontSee('<form', false)
            ->assertDontSee('wire:submit', false)
            ->assertDontSee('wire:model', false);

        if (str_starts_with($scenario, 'mfa-')) {
            $response->assertDontSee('otpauth://', false)
                ->assertDontSee('<svg', false)
                ->assertDontSee('<img', false);
        }

        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);
        $this->assertSame($scenario === 'login-invalid' ? 1.0 : 0.0,
            $xpath->evaluate('count(//main//input[@aria-invalid="true"])'));
        $fields = $xpath->query('//main//input');
        $this->assertNotFalse($fields);
        $this->assertCount($fieldCount, $fields);
        foreach ($fields as $field) {
            $this->assertTrue($field->hasAttribute('disabled'));
            $this->assertFalse($field->hasAttribute('name'));
            $this->assertSame('', $field->getAttribute('value'));
            if (in_array($field->getAttribute('id'), ['preview-mfa-confirm-code', 'preview-mfa-challenge-code'], true)) {
                $this->assertSame('text', $field->getAttribute('type'));
                $this->assertSame('numeric', $field->getAttribute('inputmode'));
                $this->assertSame('6', $field->getAttribute('maxlength'));
            }
            $id = $field->getAttribute('id');
            $this->assertNotSame('', $id);
            $this->assertSame(1.0, $xpath->evaluate('count(//label[@for="'.$id.'"])'));
            foreach (explode(' ', $field->getAttribute('aria-describedby')) as $descriptionId) {
                $this->assertNotSame('', $descriptionId);
                $this->assertSame(1.0, $xpath->evaluate('count(//*[@id="'.$descriptionId.'"])'));
            }
        }
        $buttons = $xpath->query('//main//button');
        $this->assertNotFalse($buttons);
        $this->assertCount($fieldCount > 0 ? 1 : 0, $buttons);
        foreach ($buttons as $button) {
            $this->assertTrue($button->hasAttribute('disabled'));
            $this->assertSame('button', $button->getAttribute('type'));
        }

        $scenarioLinks = $xpath->query('//nav[@aria-label="Authentication demonstration scenarios"]/a');
        $this->assertNotFalse($scenarioLinks);
        $this->assertCount(count(self::authenticationPreviews()), $scenarioLinks);
        $expectedLinks = [];
        foreach (self::authenticationPreviews() as [$suffix]) {
            $expectedLinks[] = route('preview.auth.'.$suffix);
        }
        $actualLinks = [];
        $currentLinks = [];
        foreach ($scenarioLinks as $link) {
            $actualLinks[] = $link->getAttribute('href');
            if ($link->hasAttribute('aria-current')) {
                $this->assertSame('page', $link->getAttribute('aria-current'));
                $currentLinks[] = $link->getAttribute('href');
            }
        }
        $this->assertSame($expectedLinks, $actualLinks);
        $this->assertSame([route($name)], $currentLinks);

        $sidebarLinks = $xpath->query('//nav[@aria-label="Screens"]/a');
        $this->assertNotFalse($sidebarLinks);
        $activeLinks = [];
        foreach ($sidebarLinks as $link) {
            if (in_array('is-active', explode(' ', $link->getAttribute('class')), true)) {
                $activeLinks[] = $link->getAttribute('href');
                $this->assertSame($scenario === 'login' ? 'page' : '', $link->getAttribute('aria-current'));
            }
        }
        $this->assertSame([route('preview.auth.login')], $activeLinks);
        $this->head($path)->assertOk()->assertContent('');
    }

    /** @return array<string, array{string, int, string}> */
    public static function authenticationPreviews(): array
    {
        return [
            'login' => ['login', 2, 'Sign in — unavailable in preview'],
            'invalid credentials' => ['login-invalid', 2, 'Synthetic message; no credentials were checked.'],
            'success' => ['login-success', 0, 'You are not signed in; no session or access grant was created'],
            'recovery' => ['forgot-password', 1, 'Request reset link — unavailable in preview'],
            'recovery requested' => ['recovery-requested', 0, 'No request was processed and no email was sent.'],
            'reset' => ['reset-password', 2, 'no reset link or token has been validated.'],
            'inactive' => ['inactive-account', 0, 'The inactive state is synthetic.'],
            'disabled' => ['disabled-account', 0, 'The disabled state is synthetic.'],
            'forbidden' => ['forbidden', 0, 'not an enforced HTTP 403 response.'],
            'module denied' => ['module-denied', 0, 'You do not have permission to access this module.'],
            'warehouse denied' => ['warehouse-denied', 0, 'You do not have permission to access this warehouse.'],
            'MFA setup' => ['mfa-setup', 1, 'Begin setup — unavailable in preview'],
            'MFA confirmation' => ['mfa-confirm', 2, 'QR code intentionally not shown'],
            'MFA challenge' => ['mfa-challenge', 1, 'not an active challenge or countdown'],
            'MFA recovery' => ['mfa-recovery', 1, 'No recovery code is accepted here.'],
            'MFA code storage' => ['mfa-codes', 0, 'No recovery codes are displayed'],
            'MFA expiry' => ['mfa-expired', 0, 'No real challenge was expired or session cleared.'],
        ];
    }

    public function test_confirmed_regional_defaults_are_available(): void
    {
        $this->assertSame('Asia/Dhaka', config('app.timezone'));
        $this->assertSame('BDT', config('business.currency'));
        $this->assertSame('d-m-Y', config('business.display_date_format'));
        $this->assertSame(7, config('business.fiscal_year_start_month'));
    }
}
