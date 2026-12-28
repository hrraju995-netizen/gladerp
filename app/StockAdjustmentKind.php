<?php

declare(strict_types=1);

namespace App;

enum StockAdjustmentKind: string
{
    case Damage = 'damage';
    case Shortage = 'shortage';
    case Surplus = 'surplus';
    case CountCorrectionOut = 'count_correction_out';
    case CountCorrectionIn = 'count_correction_in';

    public function movementKind(): StockMovementKind
    {
        return match ($this) {
            self::Surplus, self::CountCorrectionIn => StockMovementKind::Receipt,
            self::Damage, self::Shortage, self::CountCorrectionOut => StockMovementKind::Issue,
        };
    }

    public function sourceType(): string
    {
        return match ($this) {
            self::Damage => 'stock_damage',
            self::Shortage, self::CountCorrectionOut => 'stock_adjustment_out',
            self::Surplus, self::CountCorrectionIn => 'stock_adjustment_in',
        };
    }

    public function increasesOnHand(): bool
    {
        return $this->movementKind()->increasesOnHand();
    }
}
