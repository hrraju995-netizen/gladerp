<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FiscalPeriod;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure Bangladesh July-June fiscal year and period lock boundary checks. */
class FiscalPeriodTest extends TestCase
{
    public function test_calendar_dates_map_to_july_through_june_fiscal_years(): void
    {
        $endOfYear = FiscalPeriod::forDate('2026-06-30');
        $this->assertSame('FY2025-2026', $endOfYear->fiscalYearCode);
        $this->assertSame('2025-07-01', $endOfYear->startDate);
        $this->assertSame('2026-06-30', $endOfYear->endDate);
        $this->assertSame(12, $endOfYear->fiscalMonth);

        $startOfYear = FiscalPeriod::forDate('2026-07-01');
        $this->assertSame('FY2026-2027', $startOfYear->fiscalYearCode);
        $this->assertSame('2026-07-01', $startOfYear->startDate);
        $this->assertSame('2027-06-30', $startOfYear->endDate);
        $this->assertSame(1, $startOfYear->fiscalMonth);

        $december = FiscalPeriod::forDate('2026-12-11');
        $this->assertSame('FY2026-2027', $december->fiscalYearCode);
        $this->assertSame(6, $december->fiscalMonth);

        $january = FiscalPeriod::forDate('2027-01-15');
        $this->assertSame('FY2026-2027', $january->fiscalYearCode);
        $this->assertSame(7, $january->fiscalMonth);

        $leapDay = FiscalPeriod::forDate('2028-02-29');
        $this->assertSame('FY2027-2028', $leapDay->fiscalYearCode);
        $this->assertSame(8, $leapDay->fiscalMonth);
    }

    public function test_locked_period_windows_block_inclusive_boundary_dates_and_reject_malformed_windows(): void
    {
        $locks = [
            (object) ['start_date' => '2026-07-01', 'end_date' => '2026-11-30'],
        ];

        $open = FiscalPeriod::assertOpen('2026-12-01', $locks);
        $this->assertSame('FY2026-2027', $open->fiscalYearCode);

        foreach (['2026-07-01', '2026-10-15', '2026-11-30'] as $lockedDate) {
            try {
                FiscalPeriod::assertOpen($lockedDate, $locks);
                $this->fail('Locked fiscal date '.$lockedDate.' was allowed.');
            } catch (DomainException $error) {
                $this->assertStringContainsString('locked fiscal period', $error->getMessage());
            }
        }

        foreach ([
            ['2026-02-29', []],
            ['2026-12-10', [['start_date' => '2026-12-31', 'end_date' => '2026-12-01']]],
            ['2026-12-10', [['start_date' => '2026-12-01']]],
        ] as [$date, $badLocks]) {
            try {
                FiscalPeriod::assertOpen($date, $badLocks);
                $this->fail('Invalid fiscal date or lock window accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
