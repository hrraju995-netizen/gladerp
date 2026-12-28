<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\OrderApprovalState;
use App\StockMovementKind;
use App\TradeOrderKind;
use App\TradeReturnDocument;
use App\TradeReturnPostingPlan;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for Purchase Return and Sales Return documents and posting plans. */
class TradeReturnDocumentTest extends TestCase
{
    private const ORDER = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const FULFILMENT = '33333333-3333-4333-8333-333333333333';

    private const RETURN_1 = '44444444-4444-4444-8444-444444444444';

    private const RETURN_2 = '55555555-5555-4555-8555-555555555555';

    public function test_purchase_return_lifecycle_validation_and_posting_plan(): void
    {
        $fulfilled = [['order_line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '10.000000']];

        $draft = TradeReturnDocument::draft(
            self::RETURN_1,
            TradeOrderKind::Purchase,
            self::FULFILMENT,
            3,
            self::ORDER,
            5,
            1,
            '2026-12-11',
            'Damaged packaging received from supplier.',
            $fulfilled,
            [self::LINE_1 => '0.000000'],
            [['order_line_key' => self::LINE_1, 'quantity' => '2.5', 'condition_note' => 'Torn sacks']],
            7,
        );

        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame('2.500000', $draft->lines[0]['quantity']);
        $this->assertSame(
            [self::LINE_1 => '7.500000'],
            $draft->remainingReturnableByLine($fulfilled, [self::LINE_1 => '0.000000']),
        );

        $revised = $draft->revise(
            8,
            1,
            '2026-12-11',
            'Damaged sacks confirmed on inspection.',
            $fulfilled,
            [self::LINE_1 => '0.000000'],
            [['order_line_key' => self::LINE_1, 'quantity' => '3.000000', 'condition_note' => 'Wet bags']],
        );
        $this->assertSame(2, $revised->workflow->version);
        $this->assertSame('3.000000', $revised->lines[0]['quantity']);

        $submitted = $revised->submit(9, 2);
        foreach ([7, 8, 9] as $nonIndependentActor) {
            try {
                $submitted->approve($nonIndependentActor, 3);
                $this->fail('Trade return allowed self-approval or editor/submitter approval.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $returned = $submitted->returnToDraft(10, 3, 'Verify weight slip before approval.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);

        $approved = $returned->submit(9, 4)->approve(11, 5);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame($approved->snapshot(), TradeReturnDocument::restore($approved->snapshot())->snapshot());

        $tampered = $approved->snapshot();
        $tampered['reason'] = 'Altered reason';
        try {
            TradeReturnDocument::restore($tampered);
            $this->fail('Tampered trade return snapshot passed restore check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $plan = TradeReturnPostingPlan::prepare(
            $approved,
            6,
            11,
            $fulfilled,
            [self::LINE_1 => '0.000000'],
            [],
        );
        $this->assertFalse($plan->replayed);
        $this->assertCount(1, $plan->entries);
        $this->assertSame(StockMovementKind::Issue, $plan->entries[0]->kind);
        $this->assertSame('purchase_return', $plan->entries[0]->sourceType);
        $this->assertSame('3.000000', $plan->entries[0]->quantity->decimal());
        $this->assertSame([self::LINE_1 => '7.000000'], $plan->remainingReturnableByLine);

        $hash = $plan->entries[0]->fingerprint();
        $replay = TradeReturnPostingPlan::prepare(
            $approved,
            6,
            11,
            $fulfilled,
            [self::LINE_1 => '3.000000'],
            [self::LINE_1 => $hash],
        );
        $this->assertTrue($replay->replayed);
        $this->assertSame([], $replay->entries);
        $this->assertSame([self::LINE_1 => '7.000000'], $replay->remainingReturnableByLine);

        try {
            TradeReturnPostingPlan::prepare(
                $approved,
                6,
                11,
                $fulfilled,
                [self::LINE_1 => '3.000000'],
                [self::LINE_1 => str_repeat('b', 64)],
            );
            $this->fail('Conflicting return hash passed replay check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_sales_return_over_return_and_blank_validation_rejections(): void
    {
        $fulfilled = [['order_line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '6.000000']];

        $approved = TradeReturnDocument::draft(
            self::RETURN_1,
            TradeOrderKind::Sales,
            self::FULFILMENT,
            3,
            self::ORDER,
            15,
            1,
            '2026-12-12',
            'Customer returned excess unopened cartons.',
            $fulfilled,
            [self::LINE_1 => '2.000000'],
            [['order_line_key' => self::LINE_1, 'quantity' => '4.000000', 'condition_note' => 'Sealed intact']],
            7,
        )->submit(8, 1)->approve(9, 2);

        $plan = TradeReturnPostingPlan::prepare(
            $approved,
            3,
            9,
            $fulfilled,
            [self::LINE_1 => '2.000000'],
            [],
        );
        $this->assertSame(StockMovementKind::Receipt, $plan->entries[0]->kind);
        $this->assertSame('sales_return', $plan->entries[0]->sourceType);
        $this->assertSame([self::LINE_1 => '0.000000'], $plan->remainingReturnableByLine);

        try {
            TradeReturnDocument::draft(
                self::RETURN_2,
                TradeOrderKind::Sales,
                self::FULFILMENT,
                3,
                self::ORDER,
                15,
                1,
                '2026-12-12',
                'Customer return attempt',
                $fulfilled,
                [self::LINE_1 => '2.000000'],
                [['order_line_key' => self::LINE_1, 'quantity' => '4.000001', 'condition_note' => 'Sealed']],
                7,
            );
            $this->fail('Over-return exceeding fulfilled quantity was allowed.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        try {
            TradeReturnDocument::draft(
                self::RETURN_2,
                TradeOrderKind::Sales,
                self::FULFILMENT,
                3,
                self::ORDER,
                15,
                1,
                '2026-12-12',
                'Customer return attempt',
                $fulfilled,
                [self::LINE_1 => '0'],
                [['order_line_key' => self::LINE_1, 'quantity' => '1.000000', 'condition_note' => '   ']],
                7,
            );
            $this->fail('Blank condition note was accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
