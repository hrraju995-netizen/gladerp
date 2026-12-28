<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CustomerReceiptDocument;
use App\OrderApprovalState;
use App\SalesInvoiceDocument;
use App\SupplierBillPayableStatus;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure domain tests for SalesInvoiceDocument and CustomerReceiptDocument (no DB). */
class SalesInvoiceAndReceiptDocumentTest extends TestCase
{
    private const INVOICE = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const DELIVERY = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const ORDER = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const LINE_1 = '11111111-1111-4111-8111-111111111111';

    private const LINE_2 = '22222222-2222-4222-8222-222222222222';

    private const RECEIPT = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    public function test_sales_invoice_calculates_exact_unrounded_lines_rounds_subtotal_once_enforces_no_self_approval_and_evaluates_receivable(): void
    {
        $deliveryLines = [
            ['order_line_key' => self::LINE_1, 'product_id' => 11, 'quantity' => '4.000000'],
            ['order_line_key' => self::LINE_2, 'product_id' => 12, 'quantity' => '3.000000'],
        ];
        $alreadyInvoiced = [
            self::LINE_1 => '0.000000',
            self::LINE_2 => '0.000000',
        ];

        $draft = SalesInvoiceDocument::draft(
            self::INVOICE,
            self::DELIVERY,
            3,
            self::ORDER,
            7,
            2,
            '2026-12-10',
            $deliveryLines,
            $alreadyInvoiced,
            [
                ['order_line_key' => self::LINE_1, 'quantity' => '1.500000', 'unit_price_bdt' => '101.250000'],
                ['order_line_key' => self::LINE_2, 'quantity' => '2.500000', 'unit_price_bdt' => '339.250000'],
            ],
            8,
        );

        $this->assertSame('1000', $draft->unroundedSubtotalBdt);
        $this->assertSame('1000.00', $draft->goodsSubtotalBdt);
        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame([
            self::LINE_1 => '2.500000',
            self::LINE_2 => '0.500000',
        ], $draft->remainingDeliveryQuantities($deliveryLines, $alreadyInvoiced));

        $revised = $draft->revise(
            8,
            1,
            '2026-12-10',
            $deliveryLines,
            $alreadyInvoiced,
            [
                ['order_line_key' => self::LINE_1, 'quantity' => '2.000000', 'unit_price_bdt' => '250.002000'],
                ['order_line_key' => self::LINE_2, 'quantity' => '1.000000', 'unit_price_bdt' => '500.001000'],
            ],
        );
        $this->assertSame('1000.005', $revised->unroundedSubtotalBdt);
        $this->assertSame('1000.01', $revised->goodsSubtotalBdt);
        $this->assertSame(2, $revised->workflow->version);

        $submitted = $revised->submit(9, 2);
        try {
            $submitted->approve(8, 3);
            $this->fail('Invoice creator/editor approved own invoice.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
        try {
            $submitted->approve(9, 3);
            $this->fail('Invoice submitter approved own submission.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $returned = $submitted->returnToDraft(10, 3, 'Recheck invoice quantity before approval.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);
        $this->assertSame(4, $returned->workflow->version);

        $resubmitted = $returned->submit(9, 4);
        $approved = $resubmitted->approve(10, 5);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);

        $restored = SalesInvoiceDocument::restore($approved->snapshot());
        $this->assertSame($approved->workflow->approvedContentHash, $restored->workflow->approvedContentHash);

        $deferred = $approved->evaluateReceivable('1000.01', [
            'discount' => 'present',
            'vat_tax' => 'none',
            'ait' => 'none',
            'freight' => 'none',
            'other_charges' => 'none',
        ]);
        $this->assertSame(SupplierBillPayableStatus::ChargesDeferred, $deferred->status);
        $this->assertFalse($deferred->isFinalized());

        $determined = $approved->evaluateReceivable('1000.01', [
            'discount' => 'none',
            'vat_tax' => 'none',
            'ait' => 'none',
            'freight' => 'none',
            'other_charges' => 'none',
        ]);
        $this->assertSame(SupplierBillPayableStatus::Determined, $determined->status);
        $this->assertTrue($determined->isFinalized());
        $this->assertSame('1000.01', $determined->payableBdt);

        try {
            SalesInvoiceDocument::draft(
                self::INVOICE,
                self::DELIVERY,
                3,
                self::ORDER,
                7,
                2,
                '2026-12-10',
                $deliveryLines,
                [self::LINE_1 => '3.500000', self::LINE_2 => '0.000000'],
                [['order_line_key' => self::LINE_1, 'quantity' => '1.000000', 'unit_price_bdt' => '100']],
                8,
            );
            $this->fail('Invoice quantity exceeded remaining delivered balance.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_customer_receipt_lifecycle_enforces_independent_approval_and_invoice_due_bounds(): void
    {
        $draft = CustomerReceiptDocument::draft(self::RECEIPT, self::INVOICE, 7, 2, 102, '2026-12-11', '200', 8);
        $this->assertSame('200.00', $draft->amountBdt);
        $this->assertSame('800.00', $draft->remainingInvoiceOutstandingAfterReceipt('1000.00'));

        $revised = $draft->revise(8, 1, 101, '2026-12-11', '250.00');
        $this->assertSame('750.00', $revised->remainingInvoiceOutstandingAfterReceipt('1000.00'));
        $this->assertSame(2, $revised->workflow->version);

        $submitted = $revised->submit(9, 2);
        try {
            $submitted->approve(9, 3);
            $this->fail('Submitter approved own Customer Receipt.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $returned = $submitted->returnToDraft(10, 3, 'Verify cash register before approving.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);
        try {
            $returned->returnToDraft(10, 4, 'Cannot return a draft again.');
            $this->fail('Returned an unsubmitted receipt draft.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $approved = $returned->submit(9, 4)->approve(10, 5);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        try {
            $approved->returnToDraft(10, 6, 'Cannot return an approved receipt.');
            $this->fail('Returned an approved Customer Receipt.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $restored = CustomerReceiptDocument::restore($approved->snapshot());
        $this->assertSame('250.00', $restored->amountBdt);
        $this->assertSame('0.00', $restored->remainingInvoiceOutstandingAfterReceipt('250.00'));

        try {
            $restored->remainingInvoiceOutstandingAfterReceipt('249.99');
            $this->fail('Receipt exceeded invoice due balance.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
