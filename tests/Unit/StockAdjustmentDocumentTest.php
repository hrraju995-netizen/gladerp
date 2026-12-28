<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\OrderApprovalState;
use App\StockAdjustmentDocument;
use App\StockAdjustmentKind;
use App\StockAdjustmentPostingPlan;
use App\StockMovementKind;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for Stock Adjustment & Damage documents and posting plans. */
class StockAdjustmentDocumentTest extends TestCase
{
    private const ADJUSTMENT = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222222';

    private const LINE_2 = '33333333-3333-4333-8333-333333333333';

    public function test_damage_adjustment_lifecycle_validation_and_posting_plan(): void
    {
        $draft = StockAdjustmentDocument::draft(
            self::ADJUSTMENT,
            StockAdjustmentKind::Damage,
            1,
            '2026-12-11',
            'Rainwater leakage damaged bags in rack B.',
            'DMG-RPT-2026-01',
            [
                ['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1.25', 'note' => 'Wet bottom layer'],
            ],
            5,
        );

        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame('1.250000', $draft->lines[0]['quantity']);

        $revised = $draft->revise(
            6,
            1,
            '2026-12-11',
            'Rainwater leakage verified by storekeeper.',
            'DMG-RPT-2026-01A',
            [
                ['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1.500000', 'note' => 'Verified damaged'],
            ],
        );
        $this->assertSame(2, $revised->workflow->version);
        $this->assertSame('1.500000', $revised->lines[0]['quantity']);

        $submitted = $revised->submit(7, 2);
        foreach ([5, 6, 7] as $nonIndependentActor) {
            try {
                $submitted->approve($nonIndependentActor, 3);
                $this->fail('Stock adjustment allowed self-approval or editor/submitter approval.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $returned = $submitted->returnToDraft(8, 3, 'Attach supervisor inspection number.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);

        $approved = $returned->submit(7, 4)->approve(9, 5);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(
            $approved->snapshot(),
            StockAdjustmentDocument::restore($approved->snapshot())->snapshot(),
        );

        $tampered = $approved->snapshot();
        $tampered['evidence_reference'] = 'FORGED-REF';
        try {
            StockAdjustmentDocument::restore($tampered);
            $this->fail('Tampered stock adjustment snapshot passed restore check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $plan = StockAdjustmentPostingPlan::prepare($approved, 6, 9, []);
        $this->assertFalse($plan->replayed);
        $this->assertCount(1, $plan->entries);
        $this->assertSame(StockMovementKind::Issue, $plan->entries[0]->kind);
        $this->assertSame('stock_damage', $plan->entries[0]->sourceType);
        $this->assertSame('1.500000', $plan->entries[0]->quantity->decimal());

        $hash = $plan->entries[0]->fingerprint();
        $replay = StockAdjustmentPostingPlan::prepare($approved, 6, 9, [self::LINE_1 => $hash]);
        $this->assertTrue($replay->replayed);
        $this->assertSame([], $replay->entries);

        try {
            StockAdjustmentPostingPlan::prepare($approved, 6, 9, [self::LINE_1 => str_repeat('c', 64)]);
            $this->fail('Conflicting adjustment hash passed replay check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_surplus_shortage_kinds_and_validation_rejections(): void
    {
        $surplus = StockAdjustmentDocument::draft(
            self::ADJUSTMENT,
            StockAdjustmentKind::Surplus,
            2,
            '2026-12-11',
            'Physical cycle count surplus confirmed.',
            'CNT-2026-12',
            [['line_key' => self::LINE_1, 'product_id' => 11, 'quantity' => '0.500000', 'note' => 'Extra sealed pack']],
            5,
        )->submit(6, 1)->approve(7, 2);

        $surplusPlan = StockAdjustmentPostingPlan::prepare($surplus, 3, 7, []);
        $this->assertSame(StockMovementKind::Receipt, $surplusPlan->entries[0]->kind);
        $this->assertSame('stock_adjustment_in', $surplusPlan->entries[0]->sourceType);

        $shortage = StockAdjustmentDocument::draft(
            self::ADJUSTMENT,
            StockAdjustmentKind::Shortage,
            2,
            '2026-12-11',
            'Physical count shortage.',
            'CNT-2026-13',
            [['line_key' => self::LINE_1, 'product_id' => 11, 'quantity' => '0.250000', 'note' => 'Missing unit']],
            5,
        )->submit(6, 1)->approve(7, 2);

        $shortagePlan = StockAdjustmentPostingPlan::prepare($shortage, 3, 7, []);
        $this->assertSame(StockMovementKind::Issue, $shortagePlan->entries[0]->kind);
        $this->assertSame('stock_adjustment_out', $shortagePlan->entries[0]->sourceType);

        try {
            StockAdjustmentDocument::draft(
                self::ADJUSTMENT,
                StockAdjustmentKind::Damage,
                1,
                '2026-12-11',
                '   ',
                'DMG-01',
                [['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1', 'note' => 'Damaged']],
                5,
            );
            $this->fail('Blank reason was accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        try {
            StockAdjustmentDocument::draft(
                self::ADJUSTMENT,
                StockAdjustmentKind::Damage,
                1,
                '2026-12-11',
                'Damaged stock',
                'DMG-01',
                [
                    ['line_key' => self::LINE_1, 'product_id' => 10, 'quantity' => '1', 'note' => 'A'],
                    ['line_key' => self::LINE_2, 'product_id' => 10, 'quantity' => '2', 'note' => 'B'],
                ],
                5,
            );
            $this->fail('Duplicate product in stock adjustment was allowed.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
