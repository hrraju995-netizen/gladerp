<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

final class JournalBalance
{
    /** @param list<array{side: 'debit'|'credit', amount: string}> $lines BDT journal amounts before persistence. */
    public static function balancedTotal(array $lines): string
    {
        $debits = BigDecimal::zero();
        $credits = BigDecimal::zero();

        foreach ($lines as $line) {
            $amount = $line['amount'] ?? null;
            if (! is_string($amount) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $amount) !== 1) {
                throw new DomainException('Journal amounts must be decimal strings.');
            }

            $value = BigDecimal::of($amount);
            if ($value->isZero()) {
                throw new DomainException('Journal amounts must be positive.');
            }

            match ($line['side'] ?? null) {
                'debit' => $debits = $debits->plus($value),
                'credit' => $credits = $credits->plus($value),
                default => throw new DomainException('Invalid journal side.'),
            };
        }

        if ($debits->isZero() || $debits->compareTo($credits) !== 0) {
            throw new DomainException('Journal debit and credit totals must be equal and positive.');
        }

        return (string) $debits;
    }
}
