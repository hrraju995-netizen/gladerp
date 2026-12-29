<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\TradeRegisterReport;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for warehouse-scoped Purchase/Sales Register and formula-safe CSV export. */
class TradeRegisterReportTest extends TestCase
{
    private const BILL_1 = '11111111-1111-4111-8111-111111111111';

    private const BILL_2 = '22222222-2222-4222-8222-222222222222';

    private const PAY_1 = '33333333-3333-4333-8333-333333333333';

    private const INV_1 = '44444444-4444-4444-8444-444444444444';

    private const INV_2 = '55555555-5555-4555-8555-555555555555';

    private const RCP_1 = '66666666-6666-4666-8666-666666666666';

    public function test_purchase_register_tracks_partial_payment_and_reversed_bills(): void
    {
        $suppliers = [
            5 => ['code' => 'SUP-001', 'name' => 'Shapla Traders'],
            6 => ['code' => 'SUP-002', 'name' => 'Meghna Imports'],
        ];
        $bills = [
            (object) [
                'bill_key' => self::BILL_1,
                'supplier_id' => 5,
                'warehouse_id' => 1,
                'journal_entry_id' => 101,
                'payable_bdt' => '1000.00',
                'posting_date' => '2026-12-10',
            ],
            (object) [
                'bill_key' => self::BILL_2,
                'supplier_id' => 6,
                'warehouse_id' => 1,
                'journal_entry_id' => 102,
                'payable_bdt' => '500.00',
                'posting_date' => '2026-12-11',
            ],
        ];
        $payments = [
            (object) [
                'payment_key' => self::PAY_1,
                'bill_key' => self::BILL_1,
                'supplier_id' => 5,
                'warehouse_id' => 1,
                'journal_entry_id' => 103,
                'amount_bdt' => '250.00',
                'posting_date' => '2026-12-11',
            ],
        ];

        $register = TradeRegisterReport::purchaseRegister(
            1,
            '2026-12-01',
            '2026-12-31',
            $suppliers,
            $bills,
            $payments,
            [102],
        );

        $this->assertSame('purchase', $register['register_kind']);
        $this->assertSame(2, $register['total_documents']);
        $this->assertSame(1, $register['active_documents']);
        $this->assertSame(1, $register['reversed_documents']);
        $this->assertSame('1000.00', $register['total_amount_bdt']);
        $this->assertSame('250.00', $register['total_settled_bdt']);
        $this->assertSame('750.00', $register['total_outstanding_bdt']);
        $this->assertSame('partially_paid', $register['documents'][0]['status']);
        $this->assertSame('reversed', $register['documents'][1]['status']);
        $this->assertSame('0.00', $register['documents'][1]['effective_amount_bdt']);
        $this->assertCount(2, $register['by_party']);

        $filtered = TradeRegisterReport::purchaseRegister(
            1,
            '2026-12-01',
            '2026-12-31',
            $suppliers,
            $bills,
            $payments,
            [102],
            5,
        );
        $this->assertSame(1, $filtered['total_documents']);

        try {
            TradeRegisterReport::purchaseRegister(
                1,
                '2026-12-01',
                '2026-12-31',
                $suppliers,
                $bills,
                $payments,
                [101],
            );
            $this->fail('Reversed bill with active non-reversed payment was accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_sales_register_and_formula_safe_csv_serialization(): void
    {
        $customers = [
            7 => ['code' => 'CUS-001', 'name' => '=SUM(A1) Store'],
        ];
        $invoices = [
            (object) [
                'invoice_key' => self::INV_1,
                'customer_id' => 7,
                'warehouse_id' => 1,
                'journal_entry_id' => 201,
                'receivable_bdt' => '1000.00',
                'posting_date' => '2026-12-10',
            ],
            (object) [
                'invoice_key' => self::INV_2,
                'customer_id' => 7,
                'warehouse_id' => 1,
                'journal_entry_id' => 202,
                'receivable_bdt' => '300.00',
                'posting_date' => '2026-12-11',
            ],
        ];
        $receipts = [
            (object) [
                'receipt_key' => self::RCP_1,
                'invoice_key' => self::INV_1,
                'customer_id' => 7,
                'warehouse_id' => 1,
                'journal_entry_id' => 203,
                'amount_bdt' => '1000.00',
                'posting_date' => '2026-12-11',
            ],
        ];

        $register = TradeRegisterReport::salesRegister(
            1,
            '2026-12-01',
            '2026-12-31',
            $customers,
            $invoices,
            $receipts,
        );

        $this->assertSame('sales', $register['register_kind']);
        $this->assertSame('1300.00', $register['total_amount_bdt']);
        $this->assertSame('1000.00', $register['total_settled_bdt']);
        $this->assertSame('300.00', $register['total_outstanding_bdt']);
        $this->assertSame('collected', $register['documents'][0]['status']);
        $this->assertSame('unpaid', $register['documents'][1]['status']);

        $invoices[0]->credited_bdt = '300.00';
        $invoices[0]->credit_movement_bdt = '300.00';
        $invoices[1]->credit_movement_bdt = '-300.00';
        $applied = TradeRegisterReport::salesRegister(1, '2026-12-01', '2026-12-31', $customers, $invoices, $receipts);
        $this->assertSame('0.00', $applied['total_outstanding_bdt']);
        $this->assertSame('1000.00', $applied['total_settled_bdt']);
        $this->assertSame('settled_with_credit', $applied['documents'][1]['status']);
        $this->assertSame(['0.00', '0.00'], array_column($applied['documents'], 'outstanding_bdt'));

        $invoices[1]->credited_bdt = '80.00';
        $invoices[1]->refunded_bdt = '50.00';
        $afterReturn = TradeRegisterReport::salesRegister(1, '2026-12-01', '2026-12-31', $customers, $invoices, $receipts);
        $this->assertSame('-30.00', $afterReturn['total_outstanding_bdt']);
        $this->assertSame('950.00', $afterReturn['total_settled_bdt']);

        $csv = TradeRegisterReport::toSafeCsv(
            ['Party', 'Formula', 'Plus', 'Minus', 'At', 'Amount'],
            [['=SUM(A1) Store', '+cmd', '-1+1', '@evil', "\tTab", '1000.00']],
        );

        $this->assertStringContainsString('"\'=SUM(A1) Store"', $csv);
        $this->assertStringContainsString('"\'+cmd"', $csv);
        $this->assertStringContainsString('"\'-1+1"', $csv);
        $this->assertStringContainsString('"\'@evil"', $csv);
        $this->assertStringContainsString('"\''."\t".'Tab"', $csv);
        $this->assertStringContainsString('"1000.00"', $csv);
    }
}
