<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** Controlled Blade rendering and inactive-route checks only; no database or HTTP server. */
class FiscalPeriodLockPresentationTest extends TestCase
{
    public function test_fiscal_period_lock_routes_remain_inactive_and_register_renders(): void
    {
        $this->withoutVite();
        $routes = app('router')->getRoutes();
        foreach ([
            'accounting.period-locks.register',
            'accounting.period-locks.store',
            'accounting.period-locks.update',
            'accounting.period-locks.review',
            'accounting.period-locks.execute',
        ] as $routeName) {
            $this->assertNull($routes->getByName($routeName));
        }

        $html = view('preview.fiscal-period-locks', [
            'fiscal_year_code' => 'FY2026-2027',
            'active_lock_count' => 1,
            'total_executions' => 2,
            'lock_executions' => 1,
            'reopen_executions' => 1,
            'active_locks' => [[
                'id' => 71,
                'fiscal_year_code' => 'FY2026-2027',
                'start_date' => '2026-07-01',
                'end_date' => '2026-09-30',
                'reason' => 'FY2026-2027 Q1 books reconciled and closed',
                'locked_by' => 11,
                'locked_at' => '2026-10-05 10:00:00+00',
            ]],
            'history' => [
                [
                    'request_key' => '11111111-1111-4111-8111-111111111111',
                    'action' => 'lock',
                    'action_label' => 'Close / Lock Period',
                    'start_date' => '2026-07-01',
                    'end_date' => '2026-09-30',
                    'lock_id' => 71,
                    'reason' => 'FY2026-2027 Q1 books reconciled and closed',
                    'executed_by' => 12,
                    'executed_at' => '2026-10-05 10:00:00+00',
                ],
                [
                    'request_key' => '22222222-2222-4222-8222-222222222222',
                    'action' => 'reopen',
                    'action_label' => 'Reopen Locked Period',
                    'start_date' => '2026-07-01',
                    'end_date' => '2026-07-31',
                    'lock_id' => 70,
                    'reason' => 'Approved July adjustment window',
                    'executed_by' => 12,
                    'executed_at' => '2026-08-10 09:30:00+00',
                ],
            ],
        ])->render();

        $this->assertStringContainsString('Fiscal Period Locks · FY2026-2027', $html);
        $this->assertStringContainsString('01-07-2026 to 30-09-2026', $html);
        $this->assertStringContainsString('#71', $html);
        $this->assertStringContainsString('Close / Lock Period', $html);
        $this->assertStringContainsString('Reopen Locked Period', $html);
        $this->assertStringContainsString('Q11/Q29 rules', $html);
    }
}
