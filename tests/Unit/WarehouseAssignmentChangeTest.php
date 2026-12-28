<?php

namespace Tests\Unit;

use App\WarehouseAssignmentChange;
use DomainException;
use PHPUnit\Framework\TestCase;

class WarehouseAssignmentChangeTest extends TestCase
{
    public function test_exact_additions_removals_and_retained_assignments(): void
    {
        $change = WarehouseAssignmentChange::between([3, 1], ['4', '3']);
        $this->assertSame([1, 3], $change->before);
        $this->assertSame([3, 4], $change->after);
        $this->assertSame([4], $change->added);
        $this->assertSame([1], $change->removed);
        $this->assertTrue($change->changed());
    }

    public function test_reordering_is_no_change_and_empty_selection_removes_every_assignment(): void
    {
        $same = WarehouseAssignmentChange::between([1, 2], ['2', '1']);
        $this->assertFalse($same->changed());
        $this->assertSame([], $same->added);
        $this->assertSame([], $same->removed);
        $empty = WarehouseAssignmentChange::between([1, 2], []);
        $this->assertSame([1, 2], $empty->removed);
        $this->assertSame([], $empty->after);
        $this->assertSame([], $empty->added);
        $this->assertFalse(WarehouseAssignmentChange::between([], [])->changed());
    }

    public function test_forged_ambiguous_duplicate_and_oversized_selections_are_rejected(): void
    {
        foreach ([null, '1', [0], [-1], [true], [1.0], ['01'], ['1e2'], [' 1'], ['1.0'],
            [1, '1'], ['999999999999999999999999'], ['id' => 1], range(1, 1001)] as $input) {
            try {
                WarehouseAssignmentChange::between([], $input);
                $this->fail('Invalid warehouse selection accepted.');
            } catch (DomainException $exception) {
                $this->assertSame('Invalid warehouse selection.', $exception->getMessage());
            }
        }
    }
}
