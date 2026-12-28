<?php

declare(strict_types=1);

namespace App;

/**
 * Supported Fiscal Period governance actions against `fiscal_period_locks`.
 */
enum FiscalPeriodLockAction: string
{
    case Lock = 'lock';
    case Reopen = 'reopen';

    public function label(): string
    {
        return match ($this) {
            self::Lock => 'Close / Lock Period',
            self::Reopen => 'Reopen Locked Period',
        };
    }
}
