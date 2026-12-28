<?php

declare(strict_types=1);

namespace App;

use DomainException;

final class SupplierBillUnitPrice
{
    public const PATTERN = '/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,6}))?\z/';

    public static function decimal(mixed $value): string
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value, $parts) !== 1) {
            throw new DomainException('Enter a positive BDT unit price with up to twelve integer digits and six decimal places.');
        }

        return $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0');
    }
}
