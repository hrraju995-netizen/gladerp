<?php

declare(strict_types=1);

namespace App;

/**
 * Supported exact-decimal inventory costing methods for valuation and COGS calculation.
 */
enum InventoryCostingMethod: string
{
    case WeightedAverage = 'weighted_average';
    case Fifo = 'fifo';

    public function label(): string
    {
        return match ($this) {
            self::WeightedAverage => 'Weighted Average Cost (WAC)',
            self::Fifo => 'First-In, First-Out (FIFO)',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $method): string => $method->value, self::cases());
    }
}
