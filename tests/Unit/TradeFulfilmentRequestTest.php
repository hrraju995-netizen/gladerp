<?php

namespace Tests\Unit;

use App\GoodsReceiptPostingPlan;
use App\SupplierBillReceiptReference;
use App\TradeFulfilmentDraft;
use App\TradeFulfilmentRequest;
use App\TradeOrderDocument;
use App\TradeOrderKind;
use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure synthetic quantity intents; no application, database or stock posting. */
class TradeFulfilmentRequestTest extends TestCase
{
    private const ORDER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const FIRST = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const SECOND = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const REQUEST = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    public function test_partial_and_final_quantities_preserve_independent_lines_for_both_flows(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $order = $this->order($kind);
            $request = TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $this->lines());
            $this->assertSame($kind, $request->orderKind);
            $this->assertSame(9, $request->warehouseId);
            $this->assertSame([7, 7], array_column($request->lines, 'product_id'));
            $this->assertSame(['1.000000', '2.000000'], array_column($request->lines, 'quantity'));
            $this->assertSame([self::FIRST => '1.000000', self::SECOND => '0.000000'], $request->remainingAfter($order, [self::SECOND => '3', self::FIRST => '1']));
            $this->assertSame([self::FIRST => '0.000000', self::SECOND => '0.000000'], $request->remainingAfter($order, [self::FIRST => '2', self::SECOND => '3']));
            $this->rejects(fn () => $request->remainingAfter($order, [self::FIRST => '2.000001', self::SECOND => '3']));
            $this->rejects(fn () => $request->remainingAfter($order, [self::FIRST => '0', self::SECOND => '3.000001']));
            $this->assertSame(3, $order->workflow->version);
            $this->assertSame('3.000000', $order->lines[0]['quantity']);
        }
    }

    public function test_totals_must_be_complete_exact_and_valid_without_zero_fallback(): void
    {
        $order = $this->order();
        $request = TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $this->lines());
        foreach ([[], [self::FIRST => '0'], [self::FIRST => '0', self::REQUEST => '0'],
            [self::FIRST => '0', self::SECOND => '0', self::REQUEST => '0'],
            [self::FIRST => null, self::SECOND => '0'], [self::FIRST => 0.0, self::SECOND => '0'],
            [self::FIRST => '-1', self::SECOND => '0'], [self::FIRST => '0.0000001', self::SECOND => '0']] as $totals) {
            $this->rejects(fn () => $request->remainingAfter($order, $totals));
        }
    }

    public function test_draft_returned_changed_or_different_orders_cannot_validate_an_old_request(): void
    {
        $order = $this->order();
        $request = TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $this->lines());
        $returned = $order->returnToDraft(4, 3);
        $this->rejects(fn () => TradeFulfilmentRequest::forOrder(self::REQUEST, $returned, $this->lines()));
        foreach ([$returned, $returned->submit(2, 4)->approve(3, 5), $this->order(TradeOrderKind::Sales),
            $this->order(TradeOrderKind::Purchase, self::REQUEST), $this->order(TradeOrderKind::Purchase, self::ORDER, '4'),
            $this->order(TradeOrderKind::Purchase, self::ORDER, '3', 10)] as $other) {
            $this->rejects(fn () => $request->remainingAfter($other, [self::FIRST => '0', self::SECOND => '0']));
        }
    }

    public function test_invalid_duplicate_and_injected_line_fields_are_rejected(): void
    {
        $order = $this->order();
        $first = $this->lines()[0];
        foreach ([[], [$first, $first], [['order_line_key' => self::REQUEST, 'quantity' => '1']],
            [['order_line_key' => self::FIRST, 'quantity' => '0']],
            [['order_line_key' => self::FIRST, 'quantity' => '3.000001']],
            [['order_line_key' => self::FIRST, 'quantity' => 1.0]],
            [['order_line_key' => self::FIRST, 'quantity' => '0.0000001']],
            [['order_line_key' => self::FIRST, 'quantity' => '1', 'product_id' => 9]],
            ['unexpected' => $first], array_fill(0, 1001, $first)] as $lines) {
            $this->rejects(fn () => TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $lines));
        }
        $this->rejects(fn () => TradeFulfilmentRequest::forOrder('invalid', $order, $this->lines()));
    }

    public function test_fingerprint_binds_identity_revision_kind_and_normalized_quantities(): void
    {
        $order = $this->order();
        $request = TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $this->lines());
        $normalized = $this->lines();
        $normalized[0]['quantity'] = '1.000000';
        $this->assertSame($request->fingerprint(), TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $normalized)->fingerprint());
        $normalized[0]['quantity'] = '2';
        $this->assertNotSame($request->fingerprint(), TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $normalized)->fingerprint());
        $this->assertNotSame($request->fingerprint(), TradeFulfilmentRequest::forOrder(self::FIRST, $order, $this->lines())->fingerprint());
        $this->assertNotSame($request->fingerprint(), TradeFulfilmentRequest::forOrder(self::REQUEST, $this->order(TradeOrderKind::Sales), $this->lines())->fingerprint());
        $this->assertNotSame($request->fingerprint(), TradeFulfilmentRequest::forOrder(self::REQUEST, $this->order(TradeOrderKind::Purchase, self::ORDER, '3', 10), $this->lines())->fingerprint());
        $reapproved = $order->returnToDraft(4, 3)->submit(2, 4)->approve(3, 5);
        $this->assertNotSame($request->fingerprint(), TradeFulfilmentRequest::forOrder(self::REQUEST, $reapproved, $this->lines())->fingerprint());
    }

    public function test_effective_quantities_accumulate_by_order_line_without_rounding(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $order = $this->order($kind);
            $request = TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $this->lines());
            $this->assertSame([self::FIRST => '1.499999', self::SECOND => '2.000000'],
                $request->remainingAfterEffectiveQuantities($order, [
                    self::SECOND => ['1'], self::FIRST => ['0.5', '0.000001'],
                ]));
            $this->assertSame([self::FIRST => '2.000000', self::SECOND => '3.000000'],
                $request->remainingAfterEffectiveQuantities($order, [self::FIRST => [], self::SECOND => []]));
            $this->rejects(fn () => $request->remainingAfterEffectiveQuantities($order, [
                self::FIRST => ['1', '1.000001'], self::SECOND => [],
            ]));
            $this->rejects(fn () => $request->remainingAfterEffectiveQuantities($order->returnToDraft(4, 3), [
                self::FIRST => [], self::SECOND => [],
            ]));
        }
    }

    public function test_effective_quantities_require_complete_valid_lists_for_each_requested_line(): void
    {
        $order = $this->order();
        $request = TradeFulfilmentRequest::forOrder(self::REQUEST, $order, $this->lines());
        foreach ([[], [self::FIRST => []], [self::FIRST => [], self::REQUEST => []],
            [self::FIRST => [], self::SECOND => [], self::REQUEST => []],
            [self::FIRST => null, self::SECOND => []], [self::FIRST => ['x' => '1'], self::SECOND => []],
            [self::FIRST => ['0'], self::SECOND => []], [self::FIRST => [1.0], self::SECOND => []],
            [self::FIRST => ['-1'], self::SECOND => []], [self::FIRST => ['0.0000001'], self::SECOND => []],
            [self::FIRST => ['999999999999999999', '1'], self::SECOND => []]] as $records) {
            $this->rejects(fn () => $request->remainingAfterEffectiveQuantities($order, $records));
        }
    }

    public function test_separate_partial_drafts_bind_order_warehouse_and_revision_without_posting(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $order = $this->order($kind);
            $first = TradeFulfilmentDraft::create(self::REQUEST, $order, 1, [$this->lines()[0]]);
            $second = TradeFulfilmentDraft::create(self::FIRST, $order, 2, [$this->lines()[1]]);
            $this->assertNotSame($first->request->requestKey, $second->request->requestKey);
            $this->assertSame($kind, $first->request->orderKind);
            $this->assertSame(self::ORDER, $first->request->orderKey);
            $this->assertSame(9, $first->request->warehouseId);
            $this->assertSame(3, $first->request->orderVersion);
            $this->assertSame(1, $first->creatorId);
            $this->assertSame(1, $first->version);
            $this->assertSame($first->creationFingerprint,
                TradeFulfilmentDraft::create(self::REQUEST, $order, 1, [['order_line_key' => self::FIRST, 'quantity' => '1.000000']])->creationFingerprint);
            $this->assertNotSame($first->creationFingerprint,
                TradeFulfilmentDraft::create(self::REQUEST, $order, 2, [$this->lines()[0]])->creationFingerprint);
            $this->assertNotSame($first->creationFingerprint,
                TradeFulfilmentDraft::create(self::REQUEST, $order, 1, [['order_line_key' => self::FIRST, 'quantity' => '2']])->creationFingerprint);
            $this->assertNotSame($first->creationFingerprint, $second->creationFingerprint);
            $this->assertSame('1.000000', $first->snapshot()['lines'][0]['quantity']);
            $this->assertSame('approved', $order->workflow->state->value);
            $this->assertSame('3.000000', $order->lines[0]['quantity']);
            $this->assertArrayNotHasKey('posted', $first->snapshot());
            $rows = $first->creationRows();
            $this->assertSame($first->creationFingerprint, $rows['header']['creation_hash']);
            $this->assertArrayNotHasKey('lines', $rows['header']);
            $this->assertSame([['draft_key' => self::REQUEST, 'order_key' => self::ORDER,
                'order_line_key' => self::FIRST, 'product_id' => 7, 'quantity' => '1.000000', 'position' => 1]], $rows['lines']);
            $this->assertSame(['draft_key' => self::REQUEST, 'actor_id' => 1, 'action' => 'created',
                'after_version' => 1, 'before_values' => null,
                'after_values' => json_encode($first->snapshot(), JSON_THROW_ON_ERROR)], $rows['event']);
        }
    }

    public function test_draft_revision_requires_current_version_and_original_approved_order(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $order = $this->order($kind);
            $draft = TradeFulfilmentDraft::create(self::REQUEST, $order, 1, [$this->lines()[0]]);
            $this->assertSame($draft, $draft->revise($order, 2, 1, [['order_line_key' => self::FIRST, 'quantity' => '1.000000']]));
            $revised = $draft->revise($order, 2, 1, [['order_line_key' => self::FIRST, 'quantity' => '2']]);
            $this->assertSame(2, $revised->version);
            $this->assertSame(1, $revised->creatorId);
            $this->assertSame(2, $revised->lastEditorId);
            $this->assertSame($draft->creationFingerprint, $revised->creationFingerprint);
            $this->rejects(fn () => $revised->creationRows());
            $this->assertSame(self::REQUEST, $revised->request->requestKey);
            $this->assertSame('1.000000', $draft->request->lines[0]['quantity']);
            $this->assertSame('2.000000', $revised->request->lines[0]['quantity']);
            $this->rejects(fn () => $revised->revise($order, 2, 1, $this->lines()));
            $this->rejects(fn () => $draft->revise($order, 0, 1, $this->lines()));
            $this->rejects(fn () => $draft->revise($order->returnToDraft(4, 3), 2, 1, $this->lines()));
            $this->rejects(fn () => $draft->revise($this->order($kind, self::ORDER, '3', 10), 2, 1, $this->lines()));
            $this->rejects(fn () => $draft->revise($this->order($kind, self::ORDER, '4'), 2, 1, $this->lines()));
            $this->rejects(fn () => TradeFulfilmentDraft::create(self::REQUEST, $order, 0, $this->lines()));
        }
    }

    public function test_draft_snapshot_restores_only_the_matching_approved_order_and_valid_metadata(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $order = $this->order($kind);
            $draft = TradeFulfilmentDraft::create(self::REQUEST, $order, 1, $this->lines());
            $revised = $draft->revise($order, 2, 1, [['order_line_key' => self::FIRST, 'quantity' => '2']]);
            foreach ([$draft, $revised] as $original) {
                $restored = TradeFulfilmentDraft::restore($original->snapshot(), $order);
                $this->assertSame($original->snapshot(), $restored->snapshot());
                $this->assertSame($original->request->fingerprint(), $restored->request->fingerprint());
            }
            $snapshot = $draft->snapshot();
            $reorderedKeys = $snapshot;
            $reorderedKeys['lines'][0] = [
                'quantity' => $snapshot['lines'][0]['quantity'], 'product_id' => $snapshot['lines'][0]['product_id'],
                'order_line_key' => $snapshot['lines'][0]['order_line_key'],
            ];
            $this->assertSame($snapshot, TradeFulfilmentDraft::restore($reorderedKeys, $order)->snapshot());
            foreach ([
                ['draft_key' => 'invalid'], ['order_kind' => 'other'], ['order_key' => self::FIRST],
                ['warehouse_id' => 10], ['order_version' => 4], ['order_content_hash' => str_repeat('0', 64)],
                ['creator_id' => 0], ['creator_id' => '1'], ['last_editor_id' => 2],
                ['version' => 0], ['version' => 2147483648], ['creation_hash' => str_repeat('0', 64)],
                ['creation_hash' => str_repeat('A', 64)], ['lines' => []], ['unknown' => true],
                ['lines' => [['order_line_key' => self::FIRST, 'product_id' => 8, 'quantity' => '1.000000']]],
                ['lines' => [['order_line_key' => self::FIRST, 'product_id' => 7, 'quantity' => '1']]],
                ['lines' => [$snapshot['lines'][0], $snapshot['lines'][0]]],
            ] as $change) {
                $this->rejects(fn () => TradeFulfilmentDraft::restore([...$snapshot, ...$change], $order));
            }
            $missing = $snapshot;
            unset($missing['draft_key']);
            $this->rejects(fn () => TradeFulfilmentDraft::restore($missing, $order));
            $this->rejects(fn () => TradeFulfilmentDraft::restore($snapshot, $order->returnToDraft(4, 3)));
            $this->rejects(fn () => TradeFulfilmentDraft::restore($snapshot, $this->order($kind, self::ORDER, '3', 10)));
        }
    }

    public function test_review_requires_independence_and_resubmission_after_a_reasoned_return(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $order = $this->order($kind);
            $draft = TradeFulfilmentDraft::create(self::REQUEST, $order, 10, $this->lines());
            $edited = $draft->revise($order, 11, 1, [['order_line_key' => self::FIRST, 'quantity' => '2']]);
            $submitted = $edited->review('submit', 12, 2);
            foreach ([10, 11, 12] as $actor) {
                $this->rejects(fn () => $submitted->review('approve', $actor, 3));
            }
            $this->rejects(fn () => $submitted->revise($order, 11, 3, $this->lines()));
            $this->rejects(fn () => $submitted->review('return', 13, 3, '   '));
            $returned = $submitted->review('return', 13, 3, 'Correct the quantities');
            $this->assertNull($returned->submittedBy);
            $this->rejects(fn () => $returned->review('approve', 13, 4));
            $again = $returned->review('submit', 14, 4);
            $this->rejects(fn () => $again->review('approve', 13, 3));
            $approved = $again->review('approve', 13, 5);
            $this->assertSame('approved', $approved->state->value);
            $this->assertSame(14, $approved->submittedBy);
            $this->assertSame(13, $approved->approvedBy);
            $this->assertSame($edited->request->lines, $approved->request->lines);
            $this->assertSame($approved->snapshot(), TradeFulfilmentDraft::restore($approved->snapshot(), $order)->snapshot());
            $this->rejects(fn () => $approved->review('return', 13, 6, 'Reopen'));
            $this->rejects(fn () => $approved->revise($order, 11, 6, $this->lines()));
        }
    }

    public function test_goods_receipt_caps_cumulative_quantity_and_reconciles_every_line_on_retry(): void
    {
        $order = $this->order(quantity: '100');
        $draft = TradeFulfilmentDraft::create(self::REQUEST, $order, 1, [
            ['order_line_key' => self::FIRST, 'quantity' => '60'],
            ['order_line_key' => self::SECOND, 'quantity' => '2'],
        ]);
        $approved = $draft->review('submit', 2, 1)->review('approve', 3, 2);
        $totals = [self::FIRST => '40', self::SECOND => '0'];
        $plan = GoodsReceiptPostingPlan::prepare($order, $approved, 3, 4, $totals, []);
        $this->assertFalse($plan->replayed);
        $this->assertCount(2, $plan->entries);
        $this->assertSame([self::FIRST => '0.000000', self::SECOND => '3.000000'], $plan->remainingByOrderLine);
        $hashes = [];
        foreach ($plan->entries as $entry) {
            $this->assertSame('goods_receipt', $entry->sourceType);
            $this->assertSame(self::REQUEST, $entry->sourceId);
            $hashes[$entry->sourceLine] = $entry->fingerprint();
        }
        $posted = [self::FIRST => '100', self::SECOND => '2'];
        $retry = GoodsReceiptPostingPlan::prepare($order, $approved, 3, 4, $posted, $hashes);
        $this->assertTrue($retry->replayed);
        $this->assertSame([], $retry->entries);
        $this->assertSame($plan->remainingByOrderLine, $retry->remainingByOrderLine);
        $this->rejects(fn () => GoodsReceiptPostingPlan::prepare($order, $approved, 3, 4, [self::FIRST => '41', self::SECOND => '0'], []));
        $this->rejects(fn () => GoodsReceiptPostingPlan::prepare($order, $approved, 3, 4, $posted, [self::FIRST => $hashes[self::FIRST]]));
        $this->rejects(fn () => GoodsReceiptPostingPlan::prepare($order, $approved, 3, 4, $posted, [...$hashes, self::SECOND => str_repeat('0', 64)]));
        $this->rejects(fn () => GoodsReceiptPostingPlan::prepare($order, $draft, 1, 4, $totals, []));
        $this->rejects(fn () => GoodsReceiptPostingPlan::prepare($order, $approved, 2, 4, $totals, []));
    }

    public function test_supplier_bill_reference_preserves_partial_receipt_lines_and_requires_matching_posting(): void
    {
        $order = $this->order();
        $draft = TradeFulfilmentDraft::create(self::REQUEST, $order, 10, $this->lines());
        $receipt = $draft->review('submit', 11, 1)->review('approve', 12, 2);
        $hash = $receipt->request->fingerprint();
        $reference = SupplierBillReceiptReference::fromPosting($order, $receipt, self::REQUEST, self::ORDER, 3, $hash);
        $this->assertSame(5, $reference->supplierId);
        $this->assertSame(9, $reference->warehouseId);
        $this->assertSame([self::FIRST, self::SECOND], array_column($reference->lines, 'order_line_key'));
        $this->assertSame(['1.000000', '2.000000'], array_column($reference->lines, 'quantity'));
        foreach ([
            [$order, $draft, self::REQUEST, self::ORDER, 1, $hash],
            [$order, $receipt, self::FIRST, self::ORDER, 3, $hash],
            [$order, $receipt, self::REQUEST, self::SECOND, 3, $hash],
            [$order, $receipt, self::REQUEST, self::ORDER, 2, $hash],
            [$order, $receipt, self::REQUEST, self::ORDER, 3, str_repeat('0', 64)],
            [$this->order(TradeOrderKind::Sales), $receipt, self::REQUEST, self::ORDER, 3, $hash],
        ] as $arguments) {
            $this->rejects(fn () => SupplierBillReceiptReference::fromPosting(...$arguments));
        }
    }

    public function test_partial_supplier_bills_cannot_exceed_each_received_line(): void
    {
        $order = $this->order(quantity: '150');
        $line = static fn (string $key, string $quantity): array => ['order_line_key' => $key, 'quantity' => $quantity];
        $receipt = TradeFulfilmentDraft::create(self::REQUEST, $order, 10, [$line(self::FIRST, '100'), $line(self::SECOND, '2')])
            ->review('submit', 11, 1)->review('approve', 12, 2);
        $reference = SupplierBillReceiptReference::fromPosting($order, $receipt, self::REQUEST, self::ORDER, 3, $receipt->request->fingerprint());
        $zero = [self::FIRST => '0', self::SECOND => '0'];
        $previous = [self::FIRST => '40', self::SECOND => '0'];
        $this->assertSame([self::FIRST => '60.000000', self::SECOND => '2.000000'],
            $reference->remainingAfterBill($zero, [$line(self::FIRST, '40')]));
        $this->assertSame([self::FIRST => '0.000000', self::SECOND => '1.999999'],
            $reference->remainingAfterBill($previous, [$line(self::FIRST, '60'), $line(self::SECOND, '0.000001')]));
        foreach ([
            [$previous, [$line(self::FIRST, '60.000001')]],
            [$zero, [$line(self::SECOND, '3')]],
            [$zero, [$line(self::FIRST, '1'), $line(self::FIRST, '1')]],
            [$zero, [$line(self::REQUEST, '1')]],
            [$zero, [$line(self::FIRST, '0')]],
            [$zero, [$line(self::FIRST, '0.0000001')]],
            [[self::FIRST => '40'], [$line(self::FIRST, '1')]],
            [[self::FIRST => '101', self::SECOND => '0'], [$line(self::SECOND, '1')]],
        ] as [$billed, $requested]) {
            $this->rejects(fn () => $reference->remainingAfterBill($billed, $requested));
        }
    }

    public function test_supplier_bill_keeps_each_receipts_balance_even_for_the_same_purchase_order_line(): void
    {
        $makeAllocation = function (string $key, string $quantity, int $supplier = 5, int $warehouse = 9): array {
            $order = $this->order(warehouseId: $warehouse, supplierId: $supplier);
            $receipt = TradeFulfilmentDraft::create($key, $order, 10, $this->lines())
                ->review('submit', 11, 1)->review('approve', 12, 2);

            return ['receipt' => SupplierBillReceiptReference::fromPosting($order, $receipt, $key, self::ORDER, 3, $receipt->request->fingerprint()),
                'billed' => [self::FIRST => '0', self::SECOND => '0'],
                'lines' => [['order_line_key' => self::FIRST, 'quantity' => $quantity]]];
        };
        $first = $makeAllocation(self::REQUEST, '1');
        $otherKey = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        $second = $makeAllocation($otherKey, '0.25');
        $remaining = SupplierBillReceiptReference::remainingByReceipt(5, 9, [$first, $second]);
        $this->assertSame('0.000000', $remaining[self::REQUEST][self::FIRST]);
        $this->assertSame('0.750000', $remaining[$otherKey][self::FIRST]);
        foreach ([[], [$first, $first], [$first, $makeAllocation($otherKey, '1', supplier: 6)],
            [$first, $makeAllocation($otherKey, '1', warehouse: 8)], [$second, $makeAllocation(self::REQUEST, '1.000001')]] as $invalid) {
            $this->rejects(fn () => SupplierBillReceiptReference::remainingByReceipt(5, 9, $invalid));
        }
    }

    private function order(TradeOrderKind $kind = TradeOrderKind::Purchase, string $key = self::ORDER, string $quantity = '3', int $warehouseId = 9, int $supplierId = 5): TradeOrderDocument
    {
        return TradeOrderDocument::draft($kind, $key, 1, $supplierId, [
            ['line_key' => self::FIRST, 'product_id' => 7, 'quantity' => $quantity],
            ['line_key' => self::SECOND, 'product_id' => 7, 'quantity' => '5'],
        ], $warehouseId)->submit(2, 1)->approve(3, 2);
    }

    /** @return list<array{order_line_key: string, quantity: string}> */
    private function lines(): array
    {
        return [['order_line_key' => self::FIRST, 'quantity' => '1'], ['order_line_key' => self::SECOND, 'quantity' => '2']];
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid fulfilment accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
