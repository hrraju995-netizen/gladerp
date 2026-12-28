<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\OrderApprovalState;
use App\SupplierPaymentDocument;
use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure single-bill Supplier Payment lifecycle, return-reason and outstanding boundary checks. */
class SupplierPaymentDocumentTest extends TestCase
{
    private const PAYMENT = '11111111-1111-4111-8111-111111111111';

    private const BILL = '22222222-2222-4222-8222-222222222222';

    public function test_single_bill_payment_draft_requires_independent_approval_and_supports_return_only_from_submitted(): void
    {
        $draft = SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, '2026-12-10', '250', 9);
        $this->assertSame('250.00', $draft->amountBdt);
        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame(1, $draft->workflow->version);

        $unchanged = $draft->revise(10, 1, 11, '2026-12-10', '250.00');
        $this->assertSame($draft, $unchanged);

        $revised = $draft->revise(10, 1, 12, '2026-12-11', '250.00');
        $this->assertSame(2, $revised->workflow->version);
        $this->assertSame(12, $revised->cashBankAccountId);

        $this->rejects(fn () => $revised->returnToDraft(11, 2, 'Cannot return an unsubmitted draft.'));

        $submitted = $revised->submit(11, 2);
        $this->assertSame(OrderApprovalState::Submitted, $submitted->workflow->state);
        $this->assertSame(3, $submitted->workflow->version);

        foreach ([9, 10, 11] as $involvedActor) {
            $this->rejects(fn () => $submitted->approve($involvedActor, 3));
        }

        $approved = $submitted->approve(12, 3);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(4, $approved->workflow->version);
        $this->assertSame(12, $approved->workflow->approvedBy);

        $this->rejects(fn () => $approved->returnToDraft(13, 4, 'Approved payments require reversal if posted, not return.'));

        foreach (['', '   ', "Bad\nreason", "Bad\treason", "\u{200B}", str_repeat('x', 1001)] as $invalidReason) {
            $this->rejects(fn () => $submitted->returnToDraft(12, 3, $invalidReason));
        }

        $returned = $submitted->returnToDraft(12, 3, 'Verify bank voucher date before approval.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);
        $this->assertSame(4, $returned->workflow->version);
        $this->assertNull($returned->workflow->approvedBy);
    }

    public function test_partial_and_full_settlements_compute_exact_remaining_outstanding_and_reject_overpayment(): void
    {
        $partial = SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, '2026-12-10', '250.00', 9);
        $this->assertSame('750.00', $partial->remainingBillOutstandingAfterPayment('1000.00'));

        $final = SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, '2026-12-12', '750.00', 9);
        $this->assertSame('0.00', $final->remainingBillOutstandingAfterPayment('750.00'));

        $overpayment = SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, '2026-12-12', '750.01', 9);
        $this->rejects(fn () => $overpayment->remainingBillOutstandingAfterPayment('750.00'));
        $this->rejects(fn () => $partial->remainingBillOutstandingAfterPayment('0.00'));
    }

    public function test_invalid_amounts_dates_uuids_and_tampered_snapshots_are_rejected(): void
    {
        foreach (['0', '0.00', '-250.00', '250.005', '0250.00', ' 250.00 '] as $invalidAmount) {
            $this->rejects(fn () => SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, '2026-12-10', $invalidAmount, 9));
        }

        foreach (['2026-02-29', '10-12-2026', '2026-13-01', ''] as $invalidDate) {
            $this->rejects(fn () => SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, $invalidDate, '250.00', 9));
        }

        $this->rejects(fn () => SupplierPaymentDocument::draft('not-a-uuid', self::BILL, 5, 2, 11, '2026-12-10', '250.00', 9));

        $approved = SupplierPaymentDocument::draft(self::PAYMENT, self::BILL, 5, 2, 11, '2026-12-10', '250.00', 9)
            ->submit(10, 1)
            ->approve(11, 2);
        $snapshot = $approved->snapshot();
        $workflowKeys = ['creator_id', 'last_editor_id', 'content_hash', 'state', 'version', 'submitted_by', 'approved_by', 'approved_content_hash'];
        $workflow = array_intersect_key($snapshot, array_flip($workflowKeys));
        $restored = SupplierPaymentDocument::restore([
            ...array_diff_key($snapshot, array_flip($workflowKeys)),
            'workflow' => $workflow,
        ]);
        $this->assertSame('250.00', $restored->amountBdt);

        $this->rejects(fn () => SupplierPaymentDocument::restore([
            ...array_diff_key($snapshot, array_flip($workflowKeys)),
            'amount_bdt' => '250.01',
            'workflow' => $workflow,
        ]));
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid supplier payment accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
