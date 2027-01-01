<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CommercialChargeBreakdown;
use App\JournalBalance;
use App\SalesDeliveryEligibilityEvaluator;
use DomainException;
use PHPUnit\Framework\TestCase;

class CommercialChargeAndDeliveryEligibilityTest extends TestCase
{
    private const DOC_KEY = '11111111-1111-4111-8111-111111111111';

    private const DEL_KEY = '22222222-2222-4222-8222-222222222222';

    public function test_projected_settlement_preserves_fixed_charges_and_rejects_invalid_revised_bills(): void
    {
        $bill = CommercialChargeBreakdown::evaluate('supplier_bill', '100.00', '10.00', '5.00',
            'deduct', '12.00', '2.00', '1.00', '98.00', 'gross_document', 'capitalize_inventory');
        $this->assertSame('86.00', $bill->netSettlementBdt);
        $this->assertSame('66.50', $bill->projectedSettlement('80.50'));
        $this->assertNull($bill->projectedSettlement('10.00'));
        $this->assertNull($bill->projectedSettlement('14.00'));
        $this->assertSame('0.01', $bill->projectedSettlement('14.01'));
        $this->assertNull($bill->projectedSettlement('14.001'));
        $zero = CommercialChargeBreakdown::evaluate('supplier_bill', '25', '0', '0', 'none', '0', '0', '0', '25');
        $this->assertSame('9007199254740993.01', $zero->projectedSettlement('9007199254740993.01'));
    }

    public function test_subtotal_rounding_comparison_exposes_header_vs_line_variance(): void
    {
        $comparison = CommercialChargeBreakdown::compareSubtotalRounding([
            ['quantity' => '1.000000', 'unit_price_bdt' => '10.005000'],
            ['quantity' => '1.000000', 'unit_price_bdt' => '10.005000'],
        ]);

        $this->assertSame('20.01', $comparison['unrounded_subtotal_bdt']);
        $this->assertSame('20.01', $comparison['header_rounded_subtotal_bdt']);
        $this->assertSame('20.02', $comparison['line_rounded_subtotal_bdt']);
        $this->assertSame('0.01', $comparison['rounding_difference_bdt']);
    }

    public function test_supplier_bill_and_sales_invoice_itemized_breakdowns_produce_exact_balanced_journals(): void
    {
        // Supplier bill: goods 1000.00 - discount 50.00 = 950.00 + VAT 142.50 + cap freight 30.00 + other 20.00 - AIT deduct 47.50 = 1095.00
        $bill = CommercialChargeBreakdown::evaluate(
            documentKind: 'supplier_bill',
            goodsSubtotalBdt: '1000.00',
            discountBdt: '50.00',
            vatTaxBdt: '142.50',
            aitSign: 'deduct',
            aitBdt: '47.50',
            freightBdt: '30.00',
            otherChargesBdt: '20.00',
            printedTotalBdt: '1095.00',
            printedTotalBasis: 'net_settlement',
            freightTreatment: 'capitalize_inventory',
        );

        $this->assertSame('950.00', $bill->netGoodsBdt);
        $this->assertSame('1142.50', $bill->grossDocumentBdt);
        $this->assertSame('1095.00', $bill->netSettlementBdt);

        $billLines = $bill->buildJournalLines([
            'debit_account_id' => 1210,
            'payable_account_id' => 2100,
            'vat_tax_account_id' => 1410,
            'other_charges_account_id' => 5210,
            'ait_account_id' => 2210,
            'discount_account_id' => 4210,
        ], 44, self::DOC_KEY, true);

        $total = JournalBalance::balancedTotal(array_map(
            static fn (array $line): array => [
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount' => $line['amount_bdt'],
            ],
            $billLines,
        ));
        // Debits: (1000 + 30) + 142.50 + 20 = 1192.50; Credits: 50 + 47.50 + 1095.00 = 1192.50
        $this->assertSame('1192.50', $total);

        // Sales invoice: goods 2000.00 - discount 100.00 = 1900.00 + VAT 285.00 + freight 75.00 + AIT add 40.00 = 2300.00
        $invoice = CommercialChargeBreakdown::evaluate(
            documentKind: 'sales_invoice',
            goodsSubtotalBdt: '2000.00',
            discountBdt: '100.00',
            vatTaxBdt: '285.00',
            aitSign: 'add',
            aitBdt: '40.00',
            freightBdt: '75.00',
            otherChargesBdt: '0.00',
            printedTotalBdt: '2300.00',
            printedTotalBasis: 'net_settlement',
            freightTreatment: 'expense_or_income',
        );

        $invoiceLines = $invoice->buildJournalLines([
            'receivable_account_id' => 1130,
            'credit_account_id' => 4100,
            'vat_tax_account_id' => 2310,
            'freight_account_id' => 4150,
            'ait_account_id' => 2320,
        ], 55, self::DOC_KEY, false);

        $invTotal = JournalBalance::balancedTotal(array_map(
            static fn (array $line): array => [
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount' => $line['amount_bdt'],
            ],
            $invoiceLines,
        ));
        $this->assertSame('2300.00', $invTotal);

        $this->expectException(DomainException::class);
        CommercialChargeBreakdown::evaluate(
            'sales_invoice',
            '1000.00',
            '0.00',
            '0.00',
            'none',
            '0.00',
            '50.00',
            '0.00',
            '1050.00',
            'net_settlement',
            'capitalize_inventory',
        );
    }

    public function test_q35_delivery_eligibility_excludes_reversed_receipts_checks_credit_and_handles_overrides(): void
    {
        $rule = [
            'order_commercial_value_bdt' => '10000.00',
            'minimum_collection_percent' => '60.00',
            'denominator_basis' => 'cumulative_delivery_value',
            'approved_credit_limit_bdt' => '2500.00',
        ];

        $collections = [
            ['amount_bdt' => '3000.00', 'is_reversed' => false],
            ['amount_bdt' => '1500.00', 'is_reversed' => true],
        ];

        // Cumulative delivery = 2000 + 3000 = 5000.00 -> required 60% = 3000.00 -> verified 3000.00 (1500 reversed excluded)
        // Uncollected exposure = 5000 - 3000 = 2000.00 <= credit limit 2500.00 -> Eligible by policy
        $eligible = SalesDeliveryEligibilityEvaluator::evaluate($rule, '2000.00', '3000.00', $collections, self::DEL_KEY, 3);
        $this->assertTrue($eligible['eligible']);
        $this->assertSame('eligible_by_policy', $eligible['status']);
        $this->assertSame('1500.00', $eligible['reversed_collection_excluded_bdt']);
        $this->assertSame('0.00', $eligible['effective_shortfall_bdt']);

        // Candidate increases cumulative to 7000.00 -> 60% required = 4200 (shortfall 1200) AND exposure = 4000 > credit 2500 (excess 1500)
        $denied = SalesDeliveryEligibilityEvaluator::evaluate($rule, '2000.00', '5000.00', $collections, self::DEL_KEY, 3);
        $this->assertFalse($denied['eligible']);
        $this->assertSame('denied_insufficient_collection_or_credit', $denied['status']);
        $this->assertSame('1200.00', $denied['collection_shortfall_bdt']);
        $this->assertSame('1500.00', $denied['credit_excess_bdt']);
        $this->assertSame('1500.00', $denied['effective_shortfall_bdt']);

        // Distinct supervisor override covering >= 1500.00 permits release
        $overridden = SalesDeliveryEligibilityEvaluator::evaluate(
            $rule,
            '2000.00',
            '5000.00',
            $collections,
            self::DEL_KEY,
            3,
            [
                'delivery_key' => self::DEL_KEY,
                'delivery_version' => 3,
                'max_shortfall_bdt' => '1500.00',
                'requested_by' => 7,
                'approved_by' => 11,
                'reason' => 'Confirmed bank cheque clearing tomorrow morning',
            ],
        );
        $this->assertTrue($overridden['eligible']);
        $this->assertTrue($overridden['used_override']);
        $this->assertSame('eligible_by_override', $overridden['status']);
    }
}
