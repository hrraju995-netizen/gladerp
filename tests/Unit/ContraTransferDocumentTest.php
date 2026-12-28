<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\ContraTransferDocument;
use App\OrderApprovalState;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for ContraTransferDocument lifecycle, validation, and snapshot integrity. */
class ContraTransferDocumentTest extends TestCase
{
    private const TRANSFER = '11111111-1111-4111-8111-111111111111';

    public function test_contra_transfer_lifecycle_validation_and_snapshot_integrity(): void
    {
        $draft = ContraTransferDocument::draft(
            self::TRANSFER,
            101,
            102,
            '2026-12-11',
            '300.5',
            'Cash deposit into bank account',
            5,
        );

        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame(1, $draft->workflow->version);
        $this->assertSame('300.50', $draft->amountBdt);

        $revised = $draft->revise(
            6,
            1,
            101,
            102,
            '2026-12-11',
            '300.50',
            'Cash deposit slip #CD-2026-01',
        );
        $this->assertSame(2, $revised->workflow->version);

        $submitted = $revised->submit(7, 2);
        foreach ([5, 6, 7] as $nonIndependentActor) {
            try {
                $submitted->approve($nonIndependentActor, 3);
                $this->fail('Contra transfer allowed self-approval or editor/submitter approval.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $returned = $submitted->returnToDraft(8, 3, 'Confirm bank deposit slip number.');
        $this->assertSame(OrderApprovalState::Draft, $returned->workflow->state);

        $approved = $returned->submit(7, 4)->approve(9, 5);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(
            $approved->snapshot(),
            ContraTransferDocument::restore($approved->snapshot())->snapshot(),
        );

        $tampered = $approved->snapshot();
        $tampered['amount_bdt'] = '999.00';
        try {
            ContraTransferDocument::restore($tampered);
            $this->fail('Tampered contra transfer snapshot passed restore check.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        foreach ([
            ['src' => 101, 'dst' => 101, 'amt' => '100.00', 'note' => 'Same account'],
            ['src' => 101, 'dst' => 102, 'amt' => '0.00', 'note' => 'Zero amount'],
            ['src' => 101, 'dst' => 102, 'amt' => '10.005', 'note' => 'Excess decimals'],
            ['src' => 101, 'dst' => 102, 'amt' => '10.00', 'note' => '   '],
        ] as $invalid) {
            try {
                ContraTransferDocument::draft(
                    self::TRANSFER,
                    $invalid['src'],
                    $invalid['dst'],
                    '2026-12-11',
                    $invalid['amt'],
                    $invalid['note'],
                    5,
                );
                $this->fail('Invalid contra transfer input was accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
