<?php

namespace Tests\Unit;

use App\StockQuantity;
use App\StockTransferBalance;
use DomainException;
use PHPUnit\Framework\TestCase;

class StockTransferBalanceTest extends TestCase
{
    public function test_partial_receipts_conserve_stock_and_do_not_write_off_remainder(): void
    {
        $transfer = StockTransferBalance::dispatch(7, 1, 2, $this->quantity('10'), $this->quantity('4.5'));
        $this->assertSame('5.500000', $transfer->sourceAfterDispatch->decimal());
        $this->assertSame('4.500000', $transfer->inTransit()->decimal());
        $first = $transfer->receive(7, 2, $this->quantity('1.25'), $this->quantity('3'));
        $this->assertSame('4.250000', $first['destination_on_hand']->decimal());
        $this->assertSame('3.250000', $first['transfer']->inTransit()->decimal());
        $this->assertSame('0.000000', $transfer->received->decimal());
        $total = $first['transfer']->sourceAfterDispatch->plus($first['transfer']->inTransit())->plus($first['destination_on_hand']);
        $this->assertSame('13.000000', $total->decimal());
        $final = $first['transfer']->receive(7, 2, $this->quantity('3.25'), $first['destination_on_hand']);
        $this->assertTrue($final['transfer']->inTransit()->isZero());
        $this->assertSame('7.500000', $final['destination_on_hand']->decimal());
    }

    public function test_invalid_dispatches_and_receipts_cannot_mutate_an_existing_snapshot(): void
    {
        $transfer = StockTransferBalance::dispatch(7, 1, 2, $this->quantity('10'), $this->quantity('4'));
        foreach ([
            fn () => StockTransferBalance::dispatch(7, 1, 1, $this->quantity('10'), $this->quantity('1')),
            fn () => StockTransferBalance::dispatch(0, 1, 2, $this->quantity('10'), $this->quantity('1')),
            fn () => StockTransferBalance::dispatch(7, 1, 2, $this->quantity('10'), $this->quantity('11')),
            fn () => StockTransferBalance::dispatch(7, 1, 2, $this->quantity('10'), $this->quantity('0')),
            fn () => $transfer->receive(8, 2, $this->quantity('1'), $this->quantity('0')),
            fn () => $transfer->receive(7, 3, $this->quantity('1'), $this->quantity('0')),
            fn () => $transfer->receive(7, 2, $this->quantity('5'), $this->quantity('0')),
            fn () => $transfer->receive(7, 2, $this->quantity('0'), $this->quantity('0')),
            fn () => $transfer->receive(7, 2, $this->quantity('1'), $this->quantity('9999.999999')),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Invalid transfer accepted.');
            } catch (DomainException) {
                $this->assertSame('4.000000', $transfer->inTransit()->decimal());
                $this->assertSame('6.000000', $transfer->sourceAfterDispatch->decimal());
            }
        }
    }

    public function test_completed_transfer_rejects_further_receipt(): void
    {
        $transfer = StockTransferBalance::dispatch(7, 1, 2, $this->quantity('1'), $this->quantity('1'));
        $result = $transfer->receive(7, 2, $this->quantity('1'), $this->quantity('0'));
        $this->expectException(DomainException::class);
        $result['transfer']->receive(7, 2, $this->quantity('0.000001'), $result['destination_on_hand']);
    }

    private function quantity(string $value): StockQuantity
    {
        return StockQuantity::from($value, 4);
    }
}
