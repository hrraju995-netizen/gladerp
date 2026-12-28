<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\OrderApprovalState;
use App\StockMovementKind;
use App\StockTransferDispatchPostingPlan;
use App\StockTransferDocument;
use App\StockTransferReceiptDocument;
use App\StockTransferReceiptPostingPlan;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for two-stage Warehouse Stock Transfer documents and posting plans. */
class StockTransferDocumentTest extends TestCase
{
    private const TRANSFER = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const LINE_2 = '33333333-3333-4333-8333-333333333333';

    private const RECEIPT_1 = '44444444-4444-4444-8444-444444444444';

    private const RECEIPT_2 = '55555555-5555-4555-8555-555555555555';

    public function test_transfer_lifecycle_validation_and_snapshot_integrity(): void
    {
        $draft = StockTransferDocument::draft(
            self::TRANSFER,
            1,
            2,
            '2026-12-11',
            [
                ['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000'],
                ['line_key' => self::LINE_2, 'product_id' => 11, 'quantity' => '4.5'],
            ],
            5,
        );

        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame(1, $draft->workflow->version);
        $this->assertSame('4.500000', $draft->lines[1]['quantity']);

        $revised = $draft->revise(
            6,
            1,
            '2026-12-11',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10']],
        );
        $this->assertSame(2, $revised->workflow->version);
        $this->assertCount(1, $revised->lines);

        $submitted = $revised->submit(7, 2);
        $this->assertSame(OrderApprovalState::Submitted, $submitted->workflow->state);
        $this->assertSame(3, $submitted->workflow->version);

        foreach ([5, 6, 7] as $nonIndependentActor) {
            try {
                $submitted->approve($nonIndependentActor, 3);
                $this->fail('Transfer allowed self-approval or editor/submitter approval.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $submitted->returnToDraft(8, 3, '   ');
            $this->fail('Blank return reason was accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $returned = $submitted->returnToDraft(8, 3, 'Adjust quantity before dispatch.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);
        $this->assertSame(4, $returned->workflow->version);

        $approved = $returned->submit(7, 4)->approve(9, 5);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(6, $approved->workflow->version);

        $restored = StockTransferDocument::restore($approved->snapshot());
        $this->assertSame($approved->snapshot(), $restored->snapshot());

        $tampered = $approved->snapshot();
        $tampered['lines'][0]['quantity'] = '9.000000';
        try {
            StockTransferDocument::restore($tampered);
            $this->fail('Tampered transfer snapshot passed restore check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        try {
            StockTransferDocument::draft(
                self::TRANSFER,
                2,
                2,
                '2026-12-11',
                [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1']],
                5,
            );
            $this->fail('Same source and destination warehouse was allowed.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        try {
            StockTransferDocument::draft(
                self::TRANSFER,
                1,
                2,
                '2026-12-11',
                [
                    ['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1'],
                    ['line_key' => self::LINE_2, 'product_id' => 10, 'quantity' => '2'],
                ],
                5,
            );
            $this->fail('Duplicate product in transfer draft was allowed.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_dispatch_posting_plan_prepares_replays_and_rejects_conflicts(): void
    {
        $draft = StockTransferDocument::draft(
            self::TRANSFER,
            1,
            2,
            '2026-12-11',
            [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']],
            5,
        );

        try {
            StockTransferDispatchPostingPlan::prepare($draft, 1, 9, []);
            $this->fail('Unapproved transfer prepared dispatch posting plan.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $approved = $draft->submit(7, 1)->approve(9, 2);
        $fresh = StockTransferDispatchPostingPlan::prepare($approved, 3, 9, []);
        $this->assertFalse($fresh->replayed);
        $this->assertCount(1, $fresh->entries);
        $this->assertSame(StockMovementKind::TransferDispatch, $fresh->entries[0]->kind);
        $this->assertSame(1, $fresh->entries[0]->warehouseId);
        $this->assertSame(2, $fresh->entries[0]->destinationWarehouseId);
        $this->assertSame('stock_transfer_dispatch', $fresh->entries[0]->sourceType);
        $this->assertSame('10.000000', $fresh->entries[0]->quantity->decimal());

        $hash = $fresh->entries[0]->fingerprint();
        $replay = StockTransferDispatchPostingPlan::prepare($approved, 3, 9, [self::LINE_1 => $hash]);
        $this->assertTrue($replay->replayed);
        $this->assertSame([], $replay->entries);

        try {
            StockTransferDispatchPostingPlan::prepare($approved, 3, 9, [self::LINE_1 => str_repeat('a', 64)]);
            $this->fail('Conflicting dispatch hash passed replay check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_partial_and_full_transfer_receipts_and_over_receipt_rejection(): void
    {
        $dispatchedLines = [[
            'line_key' => self::LINE_1,
            'product_id' => 10,
            'dispatch_ledger_entry_id' => 501,
            'dispatched_quantity' => '10.000000',
        ]];

        $receiptOne = StockTransferReceiptDocument::draft(
            self::RECEIPT_1,
            self::TRANSFER,
            3,
            1,
            2,
            '2026-12-11',
            $dispatchedLines,
            [self::LINE_1 => '0.000000'],
            [['transfer_line_key' => self::LINE_1, 'quantity' => '6.25']],
            21,
        )->submit(22, 1)->approve(23, 2);

        $this->assertSame('6.250000', $receiptOne->lines[0]['quantity']);
        $this->assertSame(
            [self::LINE_1 => '3.750000'],
            $receiptOne->remainingInTransitByLine($dispatchedLines, [self::LINE_1 => '0.000000']),
        );

        $planOne = StockTransferReceiptPostingPlan::prepare(
            $receiptOne,
            3,
            23,
            $dispatchedLines,
            [self::LINE_1 => '0.000000'],
            [],
        );
        $this->assertFalse($planOne->replayed);
        $this->assertCount(1, $planOne->entries);
        $this->assertSame(StockMovementKind::TransferReceipt, $planOne->entries[0]->kind);
        $this->assertSame(2, $planOne->entries[0]->warehouseId);
        $this->assertSame(501, $planOne->entries[0]->dispatchId);
        $this->assertSame([self::LINE_1 => '3.750000'], $planOne->remainingInTransitByLine);

        $hashOne = $planOne->entries[0]->fingerprint();
        $replayOne = StockTransferReceiptPostingPlan::prepare(
            $receiptOne,
            3,
            23,
            $dispatchedLines,
            [self::LINE_1 => '6.250000'],
            [self::LINE_1 => $hashOne],
        );
        $this->assertTrue($replayOne->replayed);
        $this->assertSame([], $replayOne->entries);
        $this->assertSame([self::LINE_1 => '3.750000'], $replayOne->remainingInTransitByLine);

        try {
            StockTransferReceiptDocument::draft(
                self::RECEIPT_2,
                self::TRANSFER,
                3,
                1,
                2,
                '2026-12-12',
                $dispatchedLines,
                [self::LINE_1 => '6.250000'],
                [['transfer_line_key' => self::LINE_1, 'quantity' => '3.750001']],
                21,
            );
            $this->fail('Over-receipt exceeding in-transit balance was permitted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $receiptTwo = StockTransferReceiptDocument::draft(
            self::RECEIPT_2,
            self::TRANSFER,
            3,
            1,
            2,
            '2026-12-12',
            $dispatchedLines,
            [self::LINE_1 => '6.250000'],
            [['transfer_line_key' => self::LINE_1, 'quantity' => '3.75']],
            21,
        )->submit(22, 1)->approve(23, 2);

        $planTwo = StockTransferReceiptPostingPlan::prepare(
            $receiptTwo,
            3,
            23,
            $dispatchedLines,
            [self::LINE_1 => '6.250000'],
            [],
        );
        $this->assertSame([self::LINE_1 => '0.000000'], $planTwo->remainingInTransitByLine);
        $this->assertSame($receiptTwo->snapshot(), StockTransferReceiptDocument::restore($receiptTwo->snapshot())->snapshot());
    }
}
