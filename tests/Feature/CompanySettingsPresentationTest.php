<?php

namespace Tests\Feature;

use App\CompanySettingsProfile;
use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class CompanySettingsPresentationTest extends TestCase
{
    public function test_company_settings_routes_remain_inactive_and_views_render(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'settings.company.show',
            'settings.company.initialize',
            'settings.company.update',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $uninitializedHtml = view('preview.company-settings', [
            'profile' => null,
            'events' => [],
        ])->render();
        $this->assertStringContainsString('No company profile has been initialized yet', $uninitializedHtml);
        $this->assertStringContainsString('Asia/Dhaka', $uninitializedHtml);
        $this->assertStringContainsString('BDT', $uninitializedHtml);

        $profile = CompanySettingsProfile::initialize(
            'Shade Trading Ltd',
            'Shade Trading PLC',
            '+880 1700-000000',
            'accounts@shade-synthetic.example',
            'Motijheel, Dhaka',
            'BIN-000000000',
            9,
        );
        $readyHtml = view('preview.company-settings', [
            'profile' => $profile,
            'events' => [[
                'action' => 'initialized',
                'actor_id' => 9,
                'after_version' => 1,
                'recorded_at' => '2026-12-11T05:00:00Z',
            ]],
        ])->render();

        $this->assertStringContainsString('Shade Trading Ltd', $readyHtml);
        $this->assertStringContainsString('Shade Trading PLC', $readyHtml);
        $this->assertStringContainsString('BIN-000000000', $readyHtml);
        $this->assertStringContainsString('11-12-2026 11:00', $readyHtml);
    }
}
