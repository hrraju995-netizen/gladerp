<?php

namespace Tests\Unit;

use App\TradeFulfilmentRequest;
use App\TradeOrderDocument;
use App\TradeOrderKind;
use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Synthetic storage projections, without database access or application boot. */
class TradeOrderRestorationTest extends TestCase
{
    private const ORDER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const LINE = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const OTHER = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    public function test_all_lifecycle_states_round_trip_without_replaying_events(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $draft = $this->draft($kind);
            $submitted = $draft->submit(2, 1);
            $approved = $submitted->approve(3, 2);
            foreach ([$draft, $submitted, $approved, $approved->returnToDraft(4, 3)] as $document) {
                $restored = TradeOrderDocument::restore($document->snapshot());
                $this->assertSame($document->snapshot(), $restored->snapshot());
                $this->assertSame([], $restored->workflow->events);
            }
            $restored = TradeOrderDocument::restore($approved->snapshot());
            $request = TradeFulfilmentRequest::forOrder(self::OTHER, $restored, [
                ['order_line_key' => self::LINE, 'quantity' => '1'],
            ]);
            $this->assertSame([self::LINE => '0.000000'], $request->remainingAfter($restored, [self::LINE => '2']));
            $returned = $restored->returnToDraft(4, 3);
            $this->assertCount(1, $returned->workflow->events);
            $this->assertSame('returned', $returned->workflow->events[0]['action']);
            $this->rejects(fn () => $request->remainingAfter($returned, [self::LINE => '2']));
        }
    }

    public function test_content_changes_cannot_reuse_old_approval_metadata(): void
    {
        $snapshot = $this->draft()->submit(2, 1)->approve(3, 2)->snapshot();
        foreach (['kind' => 'sales', 'order_key' => self::OTHER, 'party_id' => 6, 'warehouse_id' => 10] as $key => $value) {
            $altered = $snapshot;
            $altered[$key] = $value;
            $this->rejects(fn () => TradeOrderDocument::restore($altered));
        }
        foreach (['line_key' => self::OTHER, 'product_id' => 8, 'quantity' => '4'] as $key => $value) {
            $altered = $snapshot;
            $altered['lines'][0][$key] = $value;
            $this->rejects(fn () => TradeOrderDocument::restore($altered));
        }
        $normalized = $snapshot;
        $normalized['lines'][0]['quantity'] = '3';
        $this->assertSame($snapshot, TradeOrderDocument::restore($normalized)->snapshot());
        foreach (['content_hash' => str_repeat('0', 64), 'approved_content_hash' => str_repeat('0', 64),
            'approved_by' => 1, 'state' => 'draft', 'version' => 1] as $key => $value) {
            $altered = $snapshot;
            $altered['workflow'][$key] = $value;
            $this->rejects(fn () => TradeOrderDocument::restore($altered));
        }
    }

    public function test_malformed_missing_extra_and_coercible_storage_fields_are_rejected(): void
    {
        $snapshot = $this->draft()->snapshot();
        foreach (array_keys($snapshot) as $key) {
            $missing = $snapshot;
            unset($missing[$key]);
            $this->rejects(fn () => TradeOrderDocument::restore($missing));
        }
        $this->rejects(fn () => TradeOrderDocument::restore([...$snapshot, 'events' => []]));
        foreach (['kind' => 'unknown', 'order_key' => 'invalid', 'party_id' => '5', 'warehouse_id' => '9', 'lines' => null, 'workflow' => null] as $key => $value) {
            $altered = $snapshot;
            $altered[$key] = $value;
            $this->rejects(fn () => TradeOrderDocument::restore($altered));
        }
        foreach ([[], [...$snapshot['lines'], ...$snapshot['lines']],
            [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => 3.0]],
            [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => '3', 'price' => '10']]] as $lines) {
            $altered = $snapshot;
            $altered['lines'] = $lines;
            $this->rejects(fn () => TradeOrderDocument::restore($altered));
        }
        $snapshot['workflow']['events'] = [];
        $this->rejects(fn () => TradeOrderDocument::restore($snapshot));
    }

    private function draft(TradeOrderKind $kind = TradeOrderKind::Purchase): TradeOrderDocument
    {
        return TradeOrderDocument::draft($kind, self::ORDER, 1, 5, [
            ['line_key' => self::LINE, 'product_id' => 7, 'quantity' => '3'],
        ], 9);
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Inconsistent order snapshot accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
