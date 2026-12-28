<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

/**
 * First-stage Supplier Bill payable determination without ledger account mapping or GL posting.
 */
final readonly class SupplierBillPayable
{
    public const PRINTED_TOTAL_PATTERN = '/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,33})(?:\.([0-9]{1,2}))?\z/';

    public const ZERO_PRICE_PATTERN = '/\A0(?:\.0{1,6})?\z/';

    /** @var list<string> */
    public const CHARGE_KINDS = [
        'discount',
        'vat_tax',
        'ait',
        'freight',
        'other_charges',
    ];

    /**
     * @param  ?list<string>  $lineAmountsBdt
     * @param  list<string>  $unknownCharges
     * @param  list<string>  $presentCharges
     */
    private function __construct(
        public SupplierBillPayableStatus $status,
        public ?array $lineAmountsBdt,
        public ?string $unroundedSubtotalBdt,
        public ?string $goodsSubtotalBdt,
        public ?string $printedTotalBdt,
        public ?string $differenceBdt,
        public ?string $signedDifferenceBdt,
        public ?string $payableBdt,
        public array $unknownCharges,
        public array $presentCharges,
    ) {}

    public function isFinalized(): bool
    {
        return $this->status === SupplierBillPayableStatus::Determined && $this->payableBdt !== null;
    }

    public static function normalizePrintedTotal(?string $printedTotalBdt): ?string
    {
        if ($printedTotalBdt === null || $printedTotalBdt === '') {
            return null;
        }
        if (preg_match(self::PRINTED_TOTAL_PATTERN, $printedTotalBdt, $parts) !== 1) {
            throw new DomainException('Enter a positive printed supplier bill total in BDT with up to two decimal places.');
        }

        return $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    /**
     * @param  array<array-key, mixed>  $chargeConfirmations
     * @return array{unknown: list<string>, present: list<string>}
     */
    public static function classifyCharges(array $chargeConfirmations): array
    {
        foreach ($chargeConfirmations as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::CHARGE_KINDS, true)) {
                throw new DomainException('Unknown supplier bill charge category.');
            }
            if ($value !== null && (! is_string($value) || ! in_array($value, ['', 'none', 'present', 'unknown'], true))) {
                throw new DomainException('Supplier bill charge status must be none, present or unknown.');
            }
        }

        $unknown = [];
        $present = [];
        foreach (self::CHARGE_KINDS as $kind) {
            $value = $chargeConfirmations[$kind] ?? null;
            if ($value === null || $value === '' || $value === 'unknown') {
                $unknown[] = $kind;
            } elseif ($value === 'present') {
                $present[] = $kind;
            }
        }

        return ['unknown' => $unknown, 'present' => $present];
    }

    /**
     * @param  array<array-key, mixed>  $chargeConfirmations
     * @return array{printed_total_bdt: ?string, unknown: list<string>, present: list<string>}
     */
    public static function validateInputs(?string $printedTotalBdt, array $chargeConfirmations): array
    {
        $printed = self::normalizePrintedTotal($printedTotalBdt);
        $charges = self::classifyCharges($chargeConfirmations);

        return ['printed_total_bdt' => $printed, ...$charges];
    }

    /**
     * Sum full-precision allocation/line amounts and round once Half-Up to two decimals.
     *
     * @param  iterable<mixed>  $unroundedAmounts
     * @return array{normalized_amounts_bdt: list<?string>, unrounded_subtotal_bdt: ?string, goods_subtotal_bdt: ?string}
     */
    public static function subtotalFromUnroundedAmounts(iterable $unroundedAmounts): array
    {
        $normalized = [];
        $subtotal = BigDecimal::zero();
        $complete = true;
        $count = 0;

        foreach ($unroundedAmounts as $raw) {
            $count++;
            if ($raw === null) {
                $normalized[] = null;
                $complete = false;

                continue;
            }
            if (! is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/', $raw) !== 1) {
                throw new DomainException('Bill unrounded amounts must be decimal strings.');
            }
            $amount = BigDecimal::of($raw)->strippedOfTrailingZeros();
            if ($amount->compareTo(BigDecimal::zero()) <= 0) {
                throw new DomainException('Bill unrounded amounts must be positive.');
            }
            $normalized[] = (string) $amount;
            if ($complete) {
                $subtotal = $subtotal->plus($amount);
            }
        }

        if ($count === 0 || ! $complete) {
            return [
                'normalized_amounts_bdt' => $normalized,
                'unrounded_subtotal_bdt' => null,
                'goods_subtotal_bdt' => null,
            ];
        }

        return [
            'normalized_amounts_bdt' => $normalized,
            'unrounded_subtotal_bdt' => (string) $subtotal->strippedOfTrailingZeros(),
            'goods_subtotal_bdt' => (string) $subtotal->toScale(2, RoundingMode::HalfUp),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @param  array<array-key, mixed>  $chargeConfirmations
     */
    public static function evaluate(array $lines, ?string $printedTotalBdt = null, array $chargeConfirmations = []): self
    {
        $validated = self::validateInputs($printedTotalBdt, $chargeConfirmations);
        if ($lines === [] || ! array_is_list($lines)) {
            throw new DomainException('A supplier bill requires at least one billed line.');
        }

        $allowedLineKeys = ['quantity', 'unit_price_bdt', 'order_line_key', 'product_id', 'allocation_key', 'receipt_key'];
        $rawLineAmounts = [];
        $deferredLinePricing = false;

        foreach ($lines as $line) {
            if (is_object($line)) {
                $line = get_object_vars($line);
            }
            if (! is_array($line) || ! array_key_exists('quantity', $line)) {
                throw new DomainException('Invalid supplier bill line.');
            }
            foreach (array_keys($line) as $key) {
                if (! is_string($key) || ! in_array($key, $allowedLineKeys, true)) {
                    throw new DomainException('Unexpected supplier bill line attribute.');
                }
            }

            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Supplier bill line quantity must be positive.');
            }

            $rawPrice = $line['unit_price_bdt'] ?? null;
            if ($rawPrice === null || (is_string($rawPrice) && preg_match(self::ZERO_PRICE_PATTERN, $rawPrice) === 1)) {
                $deferredLinePricing = true;
                $rawLineAmounts[] = null;

                continue;
            }

            $price = SupplierBillUnitPrice::decimal($rawPrice);
            $lineAmount = BigDecimal::of($quantity->decimal())->multipliedBy($price)->strippedOfTrailingZeros();
            $rawLineAmounts[] = (string) $lineAmount;
        }

        $printed = $validated['printed_total_bdt'];
        $unknown = $validated['unknown'];
        $present = $validated['present'];

        if ($deferredLinePricing) {
            return new self(
                SupplierBillPayableStatus::LinePricingDeferred,
                null,
                null,
                null,
                $printed,
                null,
                null,
                null,
                $unknown,
                $present,
            );
        }

        $totals = self::subtotalFromUnroundedAmounts($rawLineAmounts);
        /** @var list<string> $lineAmounts */
        $lineAmounts = $totals['normalized_amounts_bdt'];
        $unroundedSubtotal = $totals['unrounded_subtotal_bdt'];
        $goodsSubtotal = $totals['goods_subtotal_bdt'];
        if ($unroundedSubtotal === null || $goodsSubtotal === null) {
            throw new DomainException('Incomplete supplier bill subtotal.');
        }

        $difference = null;
        $signedDifference = null;
        if ($printed !== null) {
            $signed = BigDecimal::of($printed)->toScale(2)->minus(BigDecimal::of($goodsSubtotal)->toScale(2))->toScale(2);
            $signedDifference = (string) $signed;
            $difference = (string) $signed->abs()->toScale(2);
        }

        if ($printed === null) {
            $status = SupplierBillPayableStatus::PrintedTotalUnknown;
        } elseif ($present !== []) {
            $status = SupplierBillPayableStatus::ChargesDeferred;
        } elseif ($unknown !== []) {
            $status = SupplierBillPayableStatus::ChargesUnknown;
        } elseif ($difference !== '0.00') {
            $status = SupplierBillPayableStatus::TotalMismatch;
        } else {
            $status = SupplierBillPayableStatus::Determined;
        }

        return new self(
            $status,
            $lineAmounts,
            $unroundedSubtotal,
            $goodsSubtotal,
            $printed,
            $difference,
            $signedDifference,
            $status === SupplierBillPayableStatus::Determined ? $goodsSubtotal : null,
            $unknown,
            $present,
        );
    }
}
