<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

/**
 * Exact-decimal commercial bill/invoice calculation model for Discounts, VAT/Tax,
 * signed AIT (+/-), Freight (expense/income vs supplier inventory capitalization),
 * Other Charges, Q08 header vs line rounding comparison, and balanced journal lines.
 */
final readonly class CommercialChargeBreakdown
{
    private function __construct(
        public string $documentKind,
        public string $goodsSubtotalBdt,
        public string $discountBdt,
        public string $netGoodsBdt,
        public string $vatTaxBdt,
        public string $aitSign,
        public string $aitBdt,
        public string $freightBdt,
        public string $freightTreatment,
        public string $otherChargesBdt,
        public string $grossDocumentBdt,
        public string $netSettlementBdt,
        public string $printedTotalBdt,
        public string $printedTotalBasis,
    ) {}

    /** @param array<string,string> $fields */
    public static function correctedSupplierBill(array $fields): self
    {
        return self::evaluate('supplier_bill', $fields['goods_subtotal_bdt'], $fields['discount_bdt'], $fields['vat_tax_bdt'],
            $fields['ait_sign'], $fields['ait_bdt'], $fields['freight_bdt'], $fields['other_charges_bdt'],
            $fields['printed_total_bdt'], $fields['printed_total_basis'], $fields['freight_treatment']);
    }

    /** @return array<string,string|bool> */
    public function supplierPayableFields(): array
    {
        return [
            'goods_subtotal_bdt' => $this->goodsSubtotalBdt,
            'printed_total_bdt' => $this->printedTotalBdt,
            'payable_bdt' => $this->netSettlementBdt,
            'no_discount_confirmed' => $this->discountBdt === '0.00',
            'no_vat_tax_confirmed' => $this->vatTaxBdt === '0.00',
            'no_ait_confirmed' => $this->aitSign === 'none',
            'no_freight_confirmed' => $this->freightTreatment === 'none',
            'no_other_charges_confirmed' => $this->otherChargesBdt === '0.00',
            'discount_bdt' => $this->discountBdt,
            'vat_tax_bdt' => $this->vatTaxBdt,
            'ait_sign' => $this->aitSign,
            'ait_bdt' => $this->aitBdt,
            'freight_bdt' => $this->freightBdt,
            'freight_treatment' => $this->freightTreatment,
            'other_charges_bdt' => $this->otherChargesBdt,
            'printed_total_basis' => $this->printedTotalBasis,
        ];
    }

    /** Project the settlement with the same fixed charges, without verifying a new printed invoice. */
    public function projectedSettlement(string $revisedGoodsBdt): ?string
    {
        try {
            $goods = BigDecimal::of(self::normalizeNonNegativeMoney($revisedGoodsBdt, 'goods_subtotal_bdt', true));
            if ($goods->compareTo($this->discountBdt) <= 0) {
                return null;
            }
            $change = $goods->minus($this->goodsSubtotalBdt);
            $net = BigDecimal::of($this->netSettlementBdt)->plus($change);
            if ($this->printedTotalBasis === 'gross_document') {
                self::normalizeNonNegativeMoney((string) BigDecimal::of($this->grossDocumentBdt)->plus($change), 'gross_document_bdt', true);
            }

            return self::normalizeNonNegativeMoney((string) $net, 'net_settlement_bdt', true);
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * Q08 comparison helper: evaluates header-level Half-Up subtotal rounding against
     * line-by-line Half-Up rounding without hiding rounding variance.
     *
     * @param  list<array{quantity: string, unit_price_bdt: string}>  $lines
     * @return array{
     *     unrounded_subtotal_bdt: string,
     *     header_rounded_subtotal_bdt: string,
     *     line_rounded_subtotal_bdt: string,
     *     rounding_difference_bdt: string
     * }
     */
    public static function compareSubtotalRounding(array $lines): array
    {
        if ($lines === [] || ! array_is_list($lines)) {
            throw new DomainException('Subtotal rounding comparison requires at least one bill line.');
        }

        $unroundedSum = BigDecimal::zero();
        $lineRoundedSum = BigDecimal::of('0.00');

        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['quantity'], $line['unit_price_bdt'])) {
                throw new DomainException('Each line requires quantity and unit_price_bdt.');
            }
            $qty = StockQuantity::from($line['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Comparison line quantity must be positive.');
            }
            $unitPrice = SupplierBillUnitPrice::decimal($line['unit_price_bdt']);
            $rawAmount = BigDecimal::of($qty->decimal())->multipliedBy($unitPrice);
            $unroundedSum = $unroundedSum->plus($rawAmount);
            $lineRoundedSum = $lineRoundedSum->plus($rawAmount->toScale(2, RoundingMode::HalfUp));
        }

        $headerRounded = $unroundedSum->toScale(2, RoundingMode::HalfUp);
        $lineRounded = $lineRoundedSum->toScale(2);
        $difference = $lineRounded->minus($headerRounded)->toScale(2);

        return [
            'unrounded_subtotal_bdt' => (string) $unroundedSum->strippedOfTrailingZeros(),
            'header_rounded_subtotal_bdt' => (string) $headerRounded,
            'line_rounded_subtotal_bdt' => (string) $lineRounded,
            'rounding_difference_bdt' => (string) $difference,
        ];
    }

    public static function evaluate(
        string $documentKind,
        string $goodsSubtotalBdt,
        string $discountBdt,
        string $vatTaxBdt,
        string $aitSign,
        string $aitBdt,
        string $freightBdt,
        string $otherChargesBdt,
        string $printedTotalBdt,
        string $printedTotalBasis = 'net_settlement',
        string $freightTreatment = 'none',
    ): self {
        if (! in_array($documentKind, ['supplier_bill', 'sales_invoice'], true)) {
            throw new DomainException('Commercial charges support only supplier_bill or sales_invoice.');
        }

        $goodsSubtotal = self::normalizeNonNegativeMoney($goodsSubtotalBdt, 'goods_subtotal_bdt', true);
        $discount = self::normalizeNonNegativeMoney($discountBdt, 'discount_bdt');
        $vatTax = self::normalizeNonNegativeMoney($vatTaxBdt, 'vat_tax_bdt');
        $ait = self::normalizeNonNegativeMoney($aitBdt, 'ait_bdt');
        $freight = self::normalizeNonNegativeMoney($freightBdt, 'freight_bdt');
        $otherCharges = self::normalizeNonNegativeMoney($otherChargesBdt, 'other_charges_bdt');
        $printedTotal = self::normalizeNonNegativeMoney($printedTotalBdt, 'printed_total_bdt', true);

        if (! in_array($aitSign, ['none', 'add', 'deduct'], true)) {
            throw new DomainException('AIT sign must be none, add, or deduct.');
        }
        if ($aitSign === 'none' && $ait !== '0.00') {
            throw new DomainException('AIT amount must be 0.00 when ait_sign is none.');
        }
        if ($aitSign !== 'none' && $ait === '0.00') {
            throw new DomainException('AIT amount must exceed 0.00 when ait_sign is add or deduct.');
        }

        if (! in_array($freightTreatment, ['none', 'expense_or_income', 'capitalize_inventory'], true)) {
            throw new DomainException('Invalid freight accounting treatment.');
        }
        if ($freight === '0.00' && $freightTreatment !== 'none') {
            throw new DomainException('Freight treatment must be none when freight_bdt is 0.00.');
        }
        if ($freight !== '0.00' && $freightTreatment === 'none') {
            throw new DomainException('Positive freight_bdt requires expense_or_income or capitalize_inventory treatment.');
        }
        if ($documentKind === 'sales_invoice' && $freightTreatment === 'capitalize_inventory') {
            throw new DomainException('Sales invoice freight cannot capitalize inventory.');
        }

        if (! in_array($printedTotalBasis, ['net_settlement', 'gross_document'], true)) {
            throw new DomainException('Invalid printed total verification basis.');
        }

        $netGoodsDecimal = BigDecimal::of($goodsSubtotal)->minus($discount)->toScale(2);
        if ($netGoodsDecimal->compareTo('0.00') <= 0) {
            throw new DomainException('Net goods subtotal after discount must remain positive.');
        }

        $grossDecimal = $netGoodsDecimal
            ->plus($vatTax)
            ->plus($freight)
            ->plus($otherCharges);
        if ($aitSign === 'add') {
            $grossDecimal = $grossDecimal->plus($ait);
        }
        $grossDecimal = $grossDecimal->toScale(2);

        $netSettlementDecimal = $aitSign === 'deduct'
            ? $grossDecimal->minus($ait)->toScale(2)
            : $grossDecimal;
        if ($netSettlementDecimal->compareTo('0.00') <= 0) {
            throw new DomainException('Final net settlement amount must remain positive.');
        }

        $grossStr = (string) $grossDecimal;
        $netSettlementStr = (string) $netSettlementDecimal;
        $expectedPrinted = $printedTotalBasis === 'gross_document' ? $grossStr : $netSettlementStr;
        if ($printedTotal !== $expectedPrinted) {
            throw new DomainException("Printed total ({$printedTotal}) does not match computed {$printedTotalBasis} ({$expectedPrinted}).");
        }

        return new self(
            $documentKind,
            $goodsSubtotal,
            $discount,
            (string) $netGoodsDecimal,
            $vatTax,
            $aitSign,
            $ait,
            $freight,
            $freightTreatment,
            $otherCharges,
            $grossStr,
            $netSettlementStr,
            $printedTotal,
            $printedTotalBasis,
        );
    }

    /**
     * Build balanced 2-decimal journal lines using explicit COA accounts supplied by
     * CommercialChargePostingAuthorization.
     *
     * @param  array<string, int>  $accounts
     * @return list<array{
     *     account_id: int,
     *     side: string,
     *     amount_bdt: string,
     *     supplier_id: ?int,
     *     bill_key: ?string,
     *     customer_id: ?int,
     *     invoice_key: ?string
     * }>
     */
    public function buildJournalLines(
        array $accounts,
        int $partyId,
        string $documentKey,
        bool $separateDiscountLedger = false,
    ): array {
        if ($partyId < 1 || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $documentKey) !== 1) {
            throw new DomainException('Invalid party or document identity for commercial journal.');
        }

        $lines = [];
        if ($this->documentKind === 'supplier_bill') {
            $debitAccount = $this->requireAccount($accounts, 'debit_account_id');
            $payableAccount = $this->requireAccount($accounts, 'payable_account_id', $debitAccount);

            $baseDebit = BigDecimal::of($separateDiscountLedger ? $this->goodsSubtotalBdt : $this->netGoodsBdt);
            if ($this->freightTreatment === 'capitalize_inventory') {
                $baseDebit = $baseDebit->plus($this->freightBdt);
            }
            $lines[] = $this->nonSubledgerLine($debitAccount, 'debit', (string) $baseDebit->toScale(2));

            if ($this->vatTaxBdt !== '0.00') {
                $vatAccount = $this->requireAccount($accounts, 'vat_tax_account_id', $payableAccount);
                $lines[] = $this->nonSubledgerLine($vatAccount, 'debit', $this->vatTaxBdt);
            }
            if ($this->freightTreatment === 'expense_or_income') {
                $freightAccount = $this->requireAccount($accounts, 'freight_account_id', $payableAccount);
                $lines[] = $this->nonSubledgerLine($freightAccount, 'debit', $this->freightBdt);
            }
            if ($this->otherChargesBdt !== '0.00') {
                $otherAccount = $this->requireAccount($accounts, 'other_charges_account_id', $payableAccount);
                $lines[] = $this->nonSubledgerLine($otherAccount, 'debit', $this->otherChargesBdt);
            }
            if ($this->aitSign === 'add') {
                $aitAccount = $this->requireAccount($accounts, 'ait_account_id', $payableAccount);
                $lines[] = $this->nonSubledgerLine($aitAccount, 'debit', $this->aitBdt);
            }

            if ($separateDiscountLedger && $this->discountBdt !== '0.00') {
                $discountAccount = $this->requireAccount($accounts, 'discount_account_id', $payableAccount);
                $lines[] = $this->nonSubledgerLine($discountAccount, 'credit', $this->discountBdt);
            }
            if ($this->aitSign === 'deduct') {
                $aitAccount = $this->requireAccount($accounts, 'ait_account_id', $payableAccount);
                $lines[] = $this->nonSubledgerLine($aitAccount, 'credit', $this->aitBdt);
            }

            $lines[] = [
                'account_id' => $payableAccount,
                'side' => 'credit',
                'amount_bdt' => $this->netSettlementBdt,
                'supplier_id' => $partyId,
                'bill_key' => $documentKey,
                'customer_id' => null,
                'invoice_key' => null,
            ];
        } else {
            $receivableAccount = $this->requireAccount($accounts, 'receivable_account_id');
            $creditAccount = $this->requireAccount($accounts, 'credit_account_id', $receivableAccount);

            $lines[] = [
                'account_id' => $receivableAccount,
                'side' => 'debit',
                'amount_bdt' => $this->netSettlementBdt,
                'supplier_id' => null,
                'bill_key' => null,
                'customer_id' => $partyId,
                'invoice_key' => $documentKey,
            ];

            if ($separateDiscountLedger && $this->discountBdt !== '0.00') {
                $discountAccount = $this->requireAccount($accounts, 'discount_account_id', $receivableAccount);
                $lines[] = $this->nonSubledgerLine($discountAccount, 'debit', $this->discountBdt);
            }
            if ($this->aitSign === 'deduct') {
                $aitAccount = $this->requireAccount($accounts, 'ait_account_id', $receivableAccount);
                $lines[] = $this->nonSubledgerLine($aitAccount, 'debit', $this->aitBdt);
            }

            $baseCredit = $separateDiscountLedger ? $this->goodsSubtotalBdt : $this->netGoodsBdt;
            $lines[] = $this->nonSubledgerLine($creditAccount, 'credit', $baseCredit);

            if ($this->vatTaxBdt !== '0.00') {
                $vatAccount = $this->requireAccount($accounts, 'vat_tax_account_id', $receivableAccount);
                $lines[] = $this->nonSubledgerLine($vatAccount, 'credit', $this->vatTaxBdt);
            }
            if ($this->freightTreatment === 'expense_or_income') {
                $freightAccount = $this->requireAccount($accounts, 'freight_account_id', $receivableAccount);
                $lines[] = $this->nonSubledgerLine($freightAccount, 'credit', $this->freightBdt);
            }
            if ($this->otherChargesBdt !== '0.00') {
                $otherAccount = $this->requireAccount($accounts, 'other_charges_account_id', $receivableAccount);
                $lines[] = $this->nonSubledgerLine($otherAccount, 'credit', $this->otherChargesBdt);
            }
            if ($this->aitSign === 'add') {
                $aitAccount = $this->requireAccount($accounts, 'ait_account_id', $receivableAccount);
                $lines[] = $this->nonSubledgerLine($aitAccount, 'credit', $this->aitBdt);
            }
        }

        JournalBalance::balancedTotal(array_map(
            static fn (array $line): array => [
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount' => $line['amount_bdt'],
            ],
            $lines,
        ));

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'document_kind' => $this->documentKind,
            'goods_subtotal_bdt' => $this->goodsSubtotalBdt,
            'discount_bdt' => $this->discountBdt,
            'net_goods_bdt' => $this->netGoodsBdt,
            'vat_tax_bdt' => $this->vatTaxBdt,
            'ait_sign' => $this->aitSign,
            'ait_bdt' => $this->aitBdt,
            'freight_bdt' => $this->freightBdt,
            'freight_treatment' => $this->freightTreatment,
            'other_charges_bdt' => $this->otherChargesBdt,
            'gross_document_bdt' => $this->grossDocumentBdt,
            'net_settlement_bdt' => $this->netSettlementBdt,
            'printed_total_bdt' => $this->printedTotalBdt,
            'printed_total_basis' => $this->printedTotalBasis,
        ];
    }

    /**
     * @return array{
     *     account_id: int,
     *     side: string,
     *     amount_bdt: string,
     *     supplier_id: null,
     *     bill_key: null,
     *     customer_id: null,
     *     invoice_key: null
     * }
     */
    private function nonSubledgerLine(int $accountId, string $side, string $amountBdt): array
    {
        return [
            'account_id' => $accountId,
            'side' => $side,
            'amount_bdt' => $amountBdt,
            'supplier_id' => null,
            'bill_key' => null,
            'customer_id' => null,
            'invoice_key' => null,
        ];
    }

    /**
     * @param  array<string, int>  $accounts
     */
    private function requireAccount(array $accounts, string $key, ?int $mustDifferFrom = null): int
    {
        $id = $accounts[$key] ?? null;
        if (! is_int($id) || $id < 1) {
            throw new DomainException("Missing required ledger account mapping: {$key}.");
        }
        if ($mustDifferFrom !== null && $id === $mustDifferFrom) {
            throw new DomainException("Account {$key} must be distinct from the party control account.");
        }

        return $id;
    }

    private static function normalizeNonNegativeMoney(string $raw, string $field, bool $mustBePositive = false): string
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,33})(?:\.([0-9]{1,2}))?\z/', $raw, $parts) !== 1) {
            throw new DomainException("Invalid non-negative BDT monetary value for {$field}.");
        }

        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
        if ($mustBePositive && BigDecimal::of($normalized)->compareTo('0.00') <= 0) {
            throw new DomainException("{$field} must be greater than zero BDT.");
        }

        return $normalized;
    }
}
