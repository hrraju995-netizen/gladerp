<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

/** Exact non-negative quantities. Storage maximum must be supplied by an approved schema. */
final readonly class StockQuantity
{
    private function __construct(private BigDecimal $amount, public int $integerDigits) {}

    public static function from(mixed $value, int $integerDigits): self
    {
        if ($integerDigits < 1 || $integerDigits > 100 || ! is_string($value)
            || strlen($value) > $integerDigits + 7
            || preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,6}))?\z/', $value, $matches) !== 1
            || strlen($matches[1]) > $integerDigits) {
            throw new DomainException('Invalid quantity or quantity precision.');
        }

        return new self(BigDecimal::of($value)->toScale(6), $integerDigits);
    }

    public function plus(self $other): self
    {
        $this->compatible($other);

        return self::from((string) $this->amount->plus($other->amount), $this->integerDigits);
    }

    public function minus(self $other): self
    {
        $this->compatible($other);
        if ($this->amount->compareTo($other->amount) < 0) {
            throw new DomainException('Insufficient quantity.');
        }

        return self::from((string) $this->amount->minus($other->amount), $this->integerDigits);
    }

    public function isZero(): bool
    {
        return $this->amount->isZero();
    }

    public function decimal(): string
    {
        return (string) $this->amount;
    }

    private function compatible(self $other): void
    {
        if ($this->integerDigits !== $other->integerDigits) {
            throw new DomainException('Quantity policies differ.');
        }
    }
}
