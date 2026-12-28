<?php

namespace Tests\Unit;

use App\JournalBalance;
use DomainException;
use PHPUnit\Framework\TestCase;

class JournalBalanceTest extends TestCase
{
    public function test_split_debits_balance_exactly_against_one_credit(): void
    {
        $this->assertSame('100000000000000000000.005', JournalBalance::balancedTotal([
            ['side' => 'debit', 'amount' => '99999999999999999999.995'],
            ['side' => 'credit', 'amount' => '100000000000000000000.0050'],
            ['side' => 'debit', 'amount' => '0.010'],
        ]));
    }

    public function test_a_difference_smaller_than_one_paisa_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        JournalBalance::balancedTotal([
            ['side' => 'debit', 'amount' => '12.001'],
            ['side' => 'credit', 'amount' => '12.002'],
        ]);
    }

    public function test_empty_one_sided_and_invalid_lines_are_rejected(): void
    {
        $debit = ['side' => 'debit', 'amount' => '1'];
        $credit = ['side' => 'credit', 'amount' => '1'];
        foreach ([[], [$debit], [$credit], [$debit, $credit, ['side' => 'credit', 'amount' => '0']],
            [$debit, $credit, ['side' => 'other', 'amount' => '1']],
            [$debit, ['side' => 'credit', 'amount' => 1.0]],
            [$debit, ['side' => 'credit', 'amount' => '1e0']],
            [$debit, ['side' => 'credit', 'amount' => '-1']]] as $lines) {
            try {
                JournalBalance::balancedTotal($lines);
                $this->fail('Invalid journal accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
