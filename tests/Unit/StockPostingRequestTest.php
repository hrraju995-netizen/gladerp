<?php

namespace Tests\Unit;

use App\StockMovementKind;
use App\StockPostingRequest;
use DomainException;
use PHPUnit\Framework\TestCase;

class StockPostingRequestTest extends TestCase
{
    public function test_canonical_quantity_and_fixed_source_identity_define_replay_fingerprint(): void
    {
        $first = $this->request('1');
        $this->assertSame('1.000000', $first->quantity->decimal());
        $this->assertSame($first->fingerprint(), $this->request('1.000000')->fingerprint());
        $this->assertNotSame($first->fingerprint(), $this->request('2')->fingerprint());
        $this->assertSame(['source_type' => 'synthetic_receipt', 'source_id' => 'DOC-1', 'source_line' => 'LINE-1', 'kind' => 'receipt'], $first->identity());
        $other = new StockPostingRequest(StockMovementKind::Receipt, 9, 8, 2, 'synthetic_receipt', 'DOC-1', 'LINE-1', '1');
        $this->assertSame($first->identity(), $other->identity());
        $this->assertNotSame($first->fingerprint(), $other->fingerprint());
    }

    public function test_approved_storage_precision_rejects_zero_excess_decimals_and_overflow(): void
    {
        $this->assertSame('999999999999999999.999999', $this->request('999999999999999999.999999')->quantity->decimal());
        foreach (['0', '0.000000', '0.0000001', '1000000000000000000', '-1', '1e3'] as $value) {
            try {
                $this->request($value);
                $this->fail('Invalid stock quantity accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_transfer_references_match_only_the_intended_stage(): void
    {
        $dispatch = new StockPostingRequest(StockMovementKind::TransferDispatch, 9, 7, 1, 'synthetic_transfer', 'T-1', '1', '2', 2);
        $receipt = new StockPostingRequest(StockMovementKind::TransferReceipt, 9, 7, 2, 'synthetic_transfer_receipt', 'R-1', '1', '1', dispatchId: 4);
        $this->assertFalse($dispatch->kind->increasesOnHand());
        $this->assertTrue($receipt->kind->increasesOnHand());
        foreach ([
            [StockMovementKind::TransferDispatch, null, null],
            [StockMovementKind::TransferDispatch, 1, null],
            [StockMovementKind::TransferDispatch, 2, 4],
            [StockMovementKind::TransferReceipt, null, null],
            [StockMovementKind::TransferReceipt, 2, 4],
            [StockMovementKind::Issue, 2, null],
            [StockMovementKind::Opening, null, 4],
        ] as [$kind, $destination, $dispatchId]) {
            try {
                new StockPostingRequest($kind, 9, 7, 1, 'synthetic', 'D-1', '1', '1', $destination, $dispatchId);
                $this->fail('Invalid transfer shape accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function request(string $quantity): StockPostingRequest
    {
        return new StockPostingRequest(StockMovementKind::Receipt, 9, 7, 2, 'synthetic_receipt', 'DOC-1', 'LINE-1', $quantity);
    }
}
