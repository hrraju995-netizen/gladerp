<?php

namespace Tests\Unit;

use App\StockQuantity;
use DomainException;
use PHPUnit\Framework\TestCase;

class StockQuantityTest extends TestCase
{
    public function test_fractional_arithmetic_is_exact_and_values_are_immutable(): void
    {
        $one = StockQuantity::from('0.1', 4);
        $two = StockQuantity::from('0.2', 4);
        $this->assertSame('0.300000', $one->plus($two)->decimal());
        $this->assertSame('0.100000', $one->decimal());
        $this->assertSame('0.000001', StockQuantity::from('1', 4)->minus(StockQuantity::from('0.999999', 4))->decimal());
        $this->assertTrue($one->minus($one)->isZero());
    }

    public function test_large_values_do_not_use_native_integer_or_float_arithmetic(): void
    {
        $value = StockQuantity::from('99999999999999999999.999998', 20);
        $this->assertSame('99999999999999999999.999999', $value->plus(StockQuantity::from('0.000001', 20))->decimal());
    }

    public function test_invalid_forms_and_excess_precision_are_rejected_without_rounding(): void
    {
        foreach ([null, 1, 1.25, true, [], '', ' 1', '1 ', '-1', '+1', '1e2', '1,000', '01', '.1', '1.', '১', '0.0000001', '1.0000000'] as $value) {
            try {
                StockQuantity::from($value, 4);
                $this->fail('Invalid quantity accepted.');
            } catch (DomainException $exception) {
                $this->assertSame('Invalid quantity or quantity precision.', $exception->getMessage());
            }
        }
    }

    public function test_negative_results_overflow_and_policy_mismatch_are_rejected(): void
    {
        foreach ([
            fn () => StockQuantity::from('0', 2)->minus(StockQuantity::from('1', 2)),
            fn () => StockQuantity::from('99.999999', 2)->plus(StockQuantity::from('0.000001', 2)),
            fn () => StockQuantity::from('1', 2)->plus(StockQuantity::from('1', 3)),
            fn () => StockQuantity::from('0', 0),
            fn () => StockQuantity::from('0', 101),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Unsafe quantity operation accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
