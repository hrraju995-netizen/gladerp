<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class AuditHistoryPresentationTest extends TestCase
{
    public function test_audit_history_route_remains_inactive_and_view_renders(): void
    {
        $this->withoutVite();
        $this->assertNull(app('router')->getRoutes()->getByName('audit.history.stream'));

        $transferKey = '11111111-1111-4111-8111-111111111111';
        $html = view('preview.audit-history', [
            'stream' => 'stock_transfer',
            'stream_label' => 'Stock Transfers (Dispatch)',
            'page' => 1,
            'has_more' => false,
            'filters' => [
                'entity_key' => $transferKey,
                'actor_id' => 9,
                'from_date' => '2026-12-01',
                'to_date' => '2026-12-11',
            ],
            'events' => [[
                'event_id' => 42,
                'stream' => 'stock_transfer',
                'entity_key' => $transferKey,
                'action' => 'return',
                'after_version' => 3,
                'actor_id' => 9,
                'actor_name' => 'Amina Akter',
                'reason' => 'Adjust line quantity.',
                'changed_fields' => ['state', 'version'],
                'recorded_at' => '2026-12-11T05:00:00Z',
            ]],
        ])->render();

        $this->assertStringContainsString('Audit History · Stock Transfers (Dispatch)', $html);
        $this->assertStringContainsString('Amina Akter (#9)', $html);
        $this->assertStringContainsString('11-12-2026 11:00', $html);
        $this->assertStringContainsString('Adjust line quantity.', $html);
        $this->assertStringContainsString('state', $html);
        $this->assertStringContainsString('automatically redacted (Q30)', $html);
    }
}
