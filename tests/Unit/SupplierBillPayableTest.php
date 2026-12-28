<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\SupplierBillPayable;
use App\SupplierBillPayableStatus;
use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure decimal and first-stage charge gate checks; no Laravel boot or database connection. */
class SupplierBillPayableTest extends TestCase
{
    /** @return array<string, string> */
    private function confirmedNoCharges(): array
    {
        return [
            'discount' => 'none',
            'vat_tax' => 'none',
            'ait' => 'none',
            'freight' => 'none',
            'other_charges' => 'none',
        ];
    }

    /** @return list<array{quantity: string, unit_price_bdt: ?string}> */
    private function sampleThreeLineBill(): array
    {
        return [
            ['quantity' => '1.500000', 'unit_price_bdt' => '101.250000'],
            ['quantity' => '2.500000', 'unit_price_bdt' => '199.250000'],
            ['quantity' => '1.200000', 'unit_price_bdt' => '291.670000'],
        ];
    }

    public function test_exact_match_rounds_once_after_summing_full_precision_line_amounts(): void
    {
        foreach (['1000.00', '1000.0', '1000'] as $printedInput) {
            $result = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), $printedInput, $this->confirmedNoCharges());

            $this->assertSame(SupplierBillPayableStatus::Determined, $result->status);
            $this->assertTrue($result->isFinalized());
            $this->assertSame(['151.875', '498.125', '350.004'], $result->lineAmountsBdt);
            $this->assertSame('1000.004', $result->unroundedSubtotalBdt);
            $this->assertSame('1000.00', $result->goodsSubtotalBdt);
            $this->assertSame('1000.00', $result->printedTotalBdt);
            $this->assertSame('0.00', $result->differenceBdt);
            $this->assertSame('0.00', $result->signedDifferenceBdt);
            $this->assertSame('1000.00', $result->payableBdt);
            $this->assertSame([], $result->unknownCharges);
            $this->assertSame([], $result->presentCharges);
        }

        $highPrecision = SupplierBillPayable::evaluate([
            ['quantity' => '9007199254740993.005000', 'unit_price_bdt' => '1.000000'],
            ['quantity' => '5000.000001', 'unit_price_bdt' => '0.000001'],
        ], '9007199254740993.01', $this->confirmedNoCharges());

        $this->assertTrue($highPrecision->isFinalized());
        $this->assertSame('9007199254740993.010000000001', $highPrecision->unroundedSubtotalBdt);
        $this->assertSame('9007199254740993.01', $highPrecision->goodsSubtotalBdt);
        $this->assertSame('9007199254740993.01', $highPrecision->payableBdt);
    }

    public function test_one_paisa_printed_total_mismatch_reports_difference_and_blocks_payable_without_adjustment(): void
    {
        $higherPrinted = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), '1000.01', $this->confirmedNoCharges());
        $this->assertSame(SupplierBillPayableStatus::TotalMismatch, $higherPrinted->status);
        $this->assertFalse($higherPrinted->isFinalized());
        $this->assertSame('1000.004', $higherPrinted->unroundedSubtotalBdt);
        $this->assertSame('1000.00', $higherPrinted->goodsSubtotalBdt);
        $this->assertSame('1000.01', $higherPrinted->printedTotalBdt);
        $this->assertSame('0.01', $higherPrinted->differenceBdt);
        $this->assertSame('0.01', $higherPrinted->signedDifferenceBdt);
        $this->assertNull($higherPrinted->payableBdt);

        $lowerPrinted = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), '999.99', $this->confirmedNoCharges());
        $this->assertSame(SupplierBillPayableStatus::TotalMismatch, $lowerPrinted->status);
        $this->assertFalse($lowerPrinted->isFinalized());
        $this->assertSame('0.01', $lowerPrinted->differenceBdt);
        $this->assertSame('-0.01', $lowerPrinted->signedDifferenceBdt);
        $this->assertNull($lowerPrinted->payableBdt);
    }

    public function test_unknown_or_omitted_charges_are_never_assumed_zero_and_block_payable(): void
    {
        $allUnknown = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), '1000.00', []);
        $this->assertSame(SupplierBillPayableStatus::ChargesUnknown, $allUnknown->status);
        $this->assertFalse($allUnknown->isFinalized());
        $this->assertSame(SupplierBillPayable::CHARGE_KINDS, $allUnknown->unknownCharges);
        $this->assertSame('0.00', $allUnknown->differenceBdt);
        $this->assertNull($allUnknown->payableBdt);

        foreach (SupplierBillPayable::CHARGE_KINDS as $chargeKind) {
            $omitted = $this->confirmedNoCharges();
            unset($omitted[$chargeKind]);
            foreach ([
                $omitted,
                [...$this->confirmedNoCharges(), $chargeKind => null],
                [...$this->confirmedNoCharges(), $chargeKind => ''],
                [...$this->confirmedNoCharges(), $chargeKind => 'unknown'],
            ] as $declarations) {
                $evaluation = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), '1000.00', $declarations);
                $this->assertSame(SupplierBillPayableStatus::ChargesUnknown, $evaluation->status);
                $this->assertFalse($evaluation->isFinalized());
                $this->assertSame([$chargeKind], $evaluation->unknownCharges);
                $this->assertSame([], $evaluation->presentCharges);
                $this->assertNull($evaluation->payableBdt);
            }
        }
    }

    public function test_present_charges_unknown_printed_total_and_zero_or_missing_line_prices_remain_deferred(): void
    {
        foreach (SupplierBillPayable::CHARGE_KINDS as $chargeKind) {
            $withCharge = [...$this->confirmedNoCharges(), $chargeKind => 'present'];
            $evaluation = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), '1000.00', $withCharge);
            $this->assertSame(SupplierBillPayableStatus::ChargesDeferred, $evaluation->status);
            $this->assertFalse($evaluation->isFinalized());
            $this->assertSame([$chargeKind], $evaluation->presentCharges);
            $this->assertNull($evaluation->payableBdt);
        }

        foreach ([null, ''] as $missingPrintedTotal) {
            $evaluation = SupplierBillPayable::evaluate($this->sampleThreeLineBill(), $missingPrintedTotal, $this->confirmedNoCharges());
            $this->assertSame(SupplierBillPayableStatus::PrintedTotalUnknown, $evaluation->status);
            $this->assertFalse($evaluation->isFinalized());
            $this->assertSame('1000.00', $evaluation->goodsSubtotalBdt);
            $this->assertNull($evaluation->printedTotalBdt);
            $this->assertNull($evaluation->differenceBdt);
            $this->assertNull($evaluation->payableBdt);
        }

        foreach ([null, '0', '0.00', '0.000000'] as $deferredPrice) {
            $lines = $this->sampleThreeLineBill();
            $lines[2]['unit_price_bdt'] = $deferredPrice;
            $evaluation = SupplierBillPayable::evaluate($lines, '650.00', $this->confirmedNoCharges());
            $this->assertSame(SupplierBillPayableStatus::LinePricingDeferred, $evaluation->status);
            $this->assertFalse($evaluation->isFinalized());
            $this->assertNull($evaluation->lineAmountsBdt);
            $this->assertNull($evaluation->unroundedSubtotalBdt);
            $this->assertNull($evaluation->goodsSubtotalBdt);
            $this->assertNull($evaluation->payableBdt);
        }
    }

    public function test_coerced_zero_flags_excess_decimals_and_malformed_inputs_are_rejected(): void
    {
        $lines = $this->sampleThreeLineBill();
        $confirmed = $this->confirmedNoCharges();

        foreach (['0', '0.00', '-1000.00', '1000.004', '01000.00', ' 1000.00 ', '1e3'] as $invalidPrinted) {
            $this->rejects(fn () => SupplierBillPayable::evaluate($lines, $invalidPrinted, $confirmed));
        }

        foreach ([
            ['none', 'none', 'none', 'none', 'none'],
            [...$confirmed, 'discount' => 0],
            [...$confirmed, 'discount' => '0'],
            [...$confirmed, 'vat_tax' => false],
            [...$confirmed, 'ait' => true],
            [...$confirmed, 'freight' => 'no'],
            [...$confirmed, 'unexpected_charge' => 'none'],
        ] as $invalidCharges) {
            $this->rejects(fn () => SupplierBillPayable::evaluate($lines, '1000.00', $invalidCharges));
        }

        foreach ([
            [],
            ['first' => $lines[0]],
            [['quantity' => '0', 'unit_price_bdt' => '10.00']],
            [['quantity' => '-1', 'unit_price_bdt' => '10.00']],
            [['quantity' => '1.0000001', 'unit_price_bdt' => '10.00']],
            [['quantity' => '1', 'unit_price_bdt' => '-10.00']],
            [['quantity' => '1', 'unit_price_bdt' => '10.1234567']],
            [['quantity' => '1', 'unit_price_bdt' => '10.00', 'ledger_code' => '5000']],
        ] as $invalidLines) {
            $this->rejects(fn () => SupplierBillPayable::evaluate($invalidLines, '10.00', $confirmed));
        }
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid supplier bill payable input accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
