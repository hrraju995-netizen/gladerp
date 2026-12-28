<?php

namespace Tests\Unit;

use App\OrderApprovalState;
use App\SalesDeliveryBalance;
use App\StockMovementKind;
use App\StockPostingRequest;
use App\StockQuantity;
use App\TradeFulfilmentDraft;
use App\TradeOrderDocument;
use App\TradeOrderKind;
use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure synthetic order quantities; no database, application boot or issued documents. */
class TradeOrderDocumentTest extends TestCase
{
    private const ORDER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const LINE = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const OTHER_LINE = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    public function test_purchase_and_sales_bind_approval_to_identity_party_and_exact_lines(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $draft = $this->draft($kind);
            $same = $draft->revise(2, 1, 5, $this->lines('3.000000'), 9);
            $this->assertSame($draft, $same);
            $moved = $draft->revise(2, 1, 5, $this->lines(), 10);
            $this->assertSame(10, $moved->warehouseId);
            $this->assertSame(2, $moved->workflow->version);
            $this->assertNotSame($draft->workflow->contentHash, $moved->workflow->contentHash);
            $this->assertSame(9, $draft->warehouseId);
            $this->rejects(fn () => $draft->revise(2, 1, 5, $this->lines(), 0));
            $edited = $draft->revise(2, 1, 6, $this->lines('4'), 9);
            $this->assertNotSame($draft->workflow->contentHash, $edited->workflow->contentHash);
            $submitted = $edited->submit(3, 2);
            foreach ([1, 2, 3] as $actor) {
                $this->rejects(fn () => $submitted->approve($actor, 3));
            }
            $approved = $submitted->approve(4, 3);
            $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
            $this->assertSame($edited->workflow->contentHash, $approved->workflow->approvedContentHash);
            $this->assertSame('4.000000', $approved->lines[0]['quantity']);
            $this->assertSame(9, $approved->warehouseId);
            $this->rejects(fn () => $approved->revise(5, 4, 6, $this->lines('4'), 10));
            $this->rejects(fn () => $approved->revise(5, 4, 6, $this->lines('5'), 9));
            $returned = $approved->returnToDraft(5, 4);
            $this->assertNull($returned->workflow->approvedContentHash);
            $this->rejects(fn () => $returned->remaining(self::LINE, StockQuantity::from('0', 18)));
        }
        $this->assertNotSame($this->draft(TradeOrderKind::Purchase)->workflow->contentHash, $this->draft(TradeOrderKind::Sales)->workflow->contentHash);
        $other = TradeOrderDocument::draft(TradeOrderKind::Purchase, self::OTHER_LINE, 1, 5, $this->lines(), 9);
        $this->assertNotSame($this->draft(TradeOrderKind::Purchase)->workflow->contentHash, $other->workflow->contentHash);
    }

    public function test_partial_and_final_fulfilment_cannot_exceed_ordered_quantity(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $draft = $this->draft($kind);
            $this->rejects(fn () => $draft->remaining(self::LINE, StockQuantity::from('0', 18)));
            $approved = $draft->submit(2, 1)->approve(3, 2);
            $fulfilled = StockQuantity::from('1.25', 18);
            $this->assertSame('1.750000', $approved->remaining(self::LINE, $fulfilled)->decimal());
            $this->assertSame('1.000000', $approved->remainingAfter(self::LINE, $fulfilled, StockQuantity::from('0.75', 18))->decimal());
            $this->assertSame('0.000000', $approved->remainingAfter(self::LINE, $fulfilled, StockQuantity::from('1.75', 18))->decimal());
            $this->rejects(fn () => $approved->remainingAfter(self::LINE, $fulfilled, StockQuantity::from('1.750001', 18)));
            $this->rejects(fn () => $approved->remainingAfter(self::LINE, $fulfilled, StockQuantity::from('0', 18)));
            $this->rejects(fn () => $approved->remaining(self::LINE, StockQuantity::from('3.000001', 18)));
            $this->rejects(fn () => $approved->remaining(self::OTHER_LINE, $fulfilled));
            $this->rejects(fn () => $approved->remaining(self::LINE, StockQuantity::from('1', 12)));
            $this->assertSame('3.000000', $approved->lines[0]['quantity']);
            $this->assertSame(3, $approved->workflow->version);
        }
    }

    public function test_repeated_product_lines_keep_separate_fulfilment_limits(): void
    {
        $lines = [...$this->lines('2'), ['line_key' => self::OTHER_LINE, 'product_id' => 7, 'quantity' => '5']];
        $approved = TradeOrderDocument::draft(TradeOrderKind::Purchase, self::ORDER, 1, 5, $lines, 9)->submit(2, 1)->approve(3, 2);
        $this->assertSame('1.000000', $approved->remaining(self::LINE, StockQuantity::from('1', 18))->decimal());
        $this->assertSame('4.000000', $approved->remaining(self::OTHER_LINE, StockQuantity::from('1', 18))->decimal());
        $this->rejects(fn () => $approved->remainingAfter(self::LINE, StockQuantity::from('1', 18), StockQuantity::from('2', 18)));
    }

    public function test_sales_delivery_balance_counts_only_complete_matching_final_issues_once(): void
    {
        $order = TradeOrderDocument::draft(TradeOrderKind::Sales, self::ORDER, 1, 5,
            [...$this->lines('3'), ['line_key' => self::OTHER_LINE, 'product_id' => 7, 'quantity' => '5']], 9)
            ->submit(2, 1)->approve(3, 2);
        $first = $this->deliveryPosting($order, 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', '1.25');
        $second = $this->deliveryPosting($order, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', '0.000001');
        $balances = SalesDeliveryBalance::fromFinalPostings($order, [$first, $second, $first]);
        $this->assertSame(['ordered' => '3.000000', 'delivered' => '1.250001', 'remaining' => '1.749999'], $balances[self::LINE]);
        $this->assertSame(['ordered' => '5.000000', 'delivered' => '0.000000', 'remaining' => '5.000000'], $balances[self::OTHER_LINE]);
        foreach ([['issue_hashes' => []], ['issue_hashes' => [self::LINE => str_repeat('0', 64)]],
            ['posted_version' => 1], ['posted_request_hash' => ''], ['actor_id' => 8]] as $change) {
            $this->rejects(fn () => SalesDeliveryBalance::fromFinalPostings($order, [$first, [...$first, ...$change]]));
        }
        $excess = $this->deliveryPosting($order, 'ffffffff-ffff-4fff-8fff-ffffffffffff', '1.75');
        $this->rejects(fn () => SalesDeliveryBalance::fromFinalPostings($order, [$first, $second, $excess]));
        $otherWarehouse = TradeOrderDocument::draft(TradeOrderKind::Sales, self::ORDER, 1, 5, $order->lines, 10)
            ->submit(2, 1)->approve(3, 2);
        $this->rejects(fn () => SalesDeliveryBalance::fromFinalPostings($otherWarehouse, [$first]));
    }

    public function test_draft_comparison_uses_final_delivery_balances_without_reserving_quantities(): void
    {
        $order = $this->draft(TradeOrderKind::Sales)->submit(2, 1)->approve(3, 2);
        $prior = $this->deliveryPosting($order, self::OTHER_LINE, '1.25');
        $balances = SalesDeliveryBalance::fromFinalPostings($order, [$prior]);

        foreach ([['1', false, '0.750000'], ['1.75', false, '0.000000'], ['1.750001', true, '0.000001']] as [$quantity, $exceeds, $difference]) {
            $draft = TradeFulfilmentDraft::create('dddddddd-dddd-4ddd-8ddd-dddddddddddd', $order, 1,
                [['order_line_key' => self::LINE, 'quantity' => $quantity]]);
            $result = SalesDeliveryBalance::compareDraft($draft, $balances);
            $this->assertSame($draft->request->requestKey, $result['key']);
            $this->assertSame($draft->version, $result['version']);
            $this->assertSame(['requested' => $draft->request->lines[0]['quantity'], 'exceeds' => $exceeds,
                'difference' => $difference], $result['lines'][self::LINE]);
            $this->rejects(fn () => SalesDeliveryBalance::compareDraft($draft, []));
        }
        $this->rejects(fn () => SalesDeliveryBalance::compareDraft($prior['delivery'], $balances));
    }

    private function deliveryPosting(TradeOrderDocument $order, string $deliveryKey, string $quantity): array
    {
        $delivery = TradeFulfilmentDraft::create($deliveryKey, $order, 1, [['order_line_key' => self::LINE, 'quantity' => $quantity]])
            ->review('submit', 2, 1)->review('approve', 3, 2);
        $issue = new StockPostingRequest(StockMovementKind::Issue, 4, 7, 9, 'delivery', $deliveryKey, self::LINE, $quantity);

        return ['delivery' => $delivery, 'posted_version' => $delivery->version, 'posted_request_hash' => $delivery->request->fingerprint(),
            'actor_id' => 4, 'issue_hashes' => [self::LINE => $issue->fingerprint()]];
    }

    public function test_malformed_lines_duplicate_keys_and_unapproved_amount_fields_are_rejected(): void
    {
        foreach ([[], [...$this->lines(), ...$this->lines()], $this->lines('0'), $this->lines('1.0000001'),
            [['line_key' => self::LINE, 'product_id' => '7', 'quantity' => '1']],
            [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => 1.0]],
            [['line_key' => '1', 'product_id' => 7, 'quantity' => '1']],
            [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => '1', 'price' => '5']]] as $lines) {
            $this->rejects(fn () => TradeOrderDocument::draft(TradeOrderKind::Purchase, self::ORDER, 1, 5, $lines, 9));
        }
        $this->rejects(fn () => TradeOrderDocument::draft(TradeOrderKind::Purchase, 'not-a-numbering-policy', 1, 5, $this->lines(), 9));
        $this->rejects(fn () => TradeOrderDocument::draft(TradeOrderKind::Purchase, self::ORDER, 1, 0, $this->lines(), 9));
        $this->rejects(fn () => TradeOrderDocument::draft(TradeOrderKind::Purchase, self::ORDER, 1, 5, $this->lines(), 0));
        $this->rejects(fn () => $this->draft(TradeOrderKind::Purchase)->revise(2, 2, 5, $this->lines(), 9));
    }

    private function draft(TradeOrderKind $kind): TradeOrderDocument
    {
        return TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $this->lines(), 9);
    }

    /** @return list<array{line_key: string, product_id: int, quantity: string}> */
    private function lines(string $quantity = '3'): array
    {
        return [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => $quantity]];
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid trade order accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
