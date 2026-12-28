<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FiscalPeriodLockAction;
use App\FiscalPeriodLockRequestDocument;
use App\OrderApprovalState;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FiscalPeriodLockRequestDocumentTest extends TestCase
{
    private const LOCK_REQUEST = '11111111-1111-4111-8111-111111111111';

    private const REOPEN_REQUEST = '22222222-2222-4222-8222-222222222222';

    public function test_q1_lock_and_reopen_requests_derive_fiscal_year_and_complete_approval(): void
    {
        $lockDraft = FiscalPeriodLockRequestDocument::draft(
            creatorId: 9,
            requestKey: self::LOCK_REQUEST,
            action: FiscalPeriodLockAction::Lock,
            startDate: '2026-07-01',
            endDate: '2026-09-30',
            targetLockId: null,
            reason: 'FY2026-2027 Q1 books reconciled and closed',
        );

        $this->assertSame(FiscalPeriodLockAction::Lock, $lockDraft->action);
        $this->assertSame('FY2026-2027', $lockDraft->fiscalYearCode);
        $this->assertNull($lockDraft->targetLockId);
        $this->assertSame(OrderApprovalState::Draft, $lockDraft->workflow->state);
        $this->assertSame(1, $lockDraft->workflow->version);

        $revised = $lockDraft->revise(
            actorId: 10,
            expectedVersion: 1,
            action: 'lock',
            startDate: '2026-07-01',
            endDate: '2026-09-30',
            targetLockId: null,
            reason: 'FY2026-2027 Q1 books reconciled and verified',
        );
        $submitted = $revised->submit(8, 2);
        $this->assertSame(OrderApprovalState::Submitted, $submitted->workflow->state);

        try {
            $submitted->approve(9, 3);
            $this->fail('Creator was allowed to self-approve period lock request.');
        } catch (DomainException|InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $approved = $submitted->approve(11, 3);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(4, $approved->workflow->version);
        $this->assertSame($approved->workflow->contentHash, $approved->workflow->approvedContentHash);

        $snapshot = $approved->snapshot();
        $header = [
            'request_key' => $snapshot['request_key'],
            'action' => $snapshot['action'],
            'fiscal_year_code' => $snapshot['fiscal_year_code'],
            'start_date' => $snapshot['start_date'],
            'end_date' => $snapshot['end_date'],
            'target_lock_id' => $snapshot['target_lock_id'],
            'reason' => $snapshot['reason'],
            ...$snapshot['workflow'],
        ];
        $restored = FiscalPeriodLockRequestDocument::restore($header);
        $this->assertSame($snapshot, $restored->snapshot());

        $reopenDraft = FiscalPeriodLockRequestDocument::draft(
            creatorId: 9,
            requestKey: self::REOPEN_REQUEST,
            action: FiscalPeriodLockAction::Reopen,
            startDate: '2026-07-01',
            endDate: '2026-09-30',
            targetLockId: 71,
            reason: 'Approved adjusting audit entry for Q1',
        );

        $this->assertSame(FiscalPeriodLockAction::Reopen, $reopenDraft->action);
        $this->assertSame(71, $reopenDraft->targetLockId);
        $this->assertSame('FY2026-2027', $reopenDraft->fiscalYearCode);
    }

    public function test_rejects_cross_fiscal_year_inverted_dates_target_mismatch_blank_reason_and_tampered_restore(): void
    {
        try {
            FiscalPeriodLockRequestDocument::draft(
                9,
                self::LOCK_REQUEST,
                FiscalPeriodLockAction::Lock,
                '2026-06-25',
                '2026-07-05',
                null,
                'Cross fiscal year span',
            );
            $this->fail('Accepted lock window spanning multiple July-June fiscal years.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FiscalPeriodLockRequestDocument::draft(
                9,
                self::LOCK_REQUEST,
                FiscalPeriodLockAction::Lock,
                '2026-09-30',
                '2026-07-01',
                null,
                'Inverted window',
            );
            $this->fail('Accepted inverted period lock dates.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FiscalPeriodLockRequestDocument::draft(
                9,
                self::LOCK_REQUEST,
                FiscalPeriodLockAction::Lock,
                '2026-07-01',
                '2026-09-30',
                71,
                'Lock with target_lock_id',
            );
            $this->fail('Accepted target_lock_id on lock request.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FiscalPeriodLockRequestDocument::draft(
                9,
                self::REOPEN_REQUEST,
                FiscalPeriodLockAction::Reopen,
                '2026-07-01',
                '2026-09-30',
                null,
                'Reopen without target_lock_id',
            );
            $this->fail('Accepted reopen request without target_lock_id.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FiscalPeriodLockRequestDocument::draft(
                9,
                self::LOCK_REQUEST,
                FiscalPeriodLockAction::Lock,
                '2026-07-01',
                '2026-09-30',
                null,
                '   ',
            );
            $this->fail('Accepted blank governance reason.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $valid = FiscalPeriodLockRequestDocument::draft(
            9,
            self::LOCK_REQUEST,
            FiscalPeriodLockAction::Lock,
            '2026-07-01',
            '2026-09-30',
            null,
            'Valid lock request',
        );
        $snapshot = $valid->snapshot();
        $header = [
            'request_key' => $snapshot['request_key'],
            'action' => $snapshot['action'],
            'fiscal_year_code' => 'FY2025-2026',
            'start_date' => $snapshot['start_date'],
            'end_date' => $snapshot['end_date'],
            'target_lock_id' => $snapshot['target_lock_id'],
            'reason' => $snapshot['reason'],
            ...$snapshot['workflow'],
        ];

        $this->expectException(InvalidArgumentException::class);
        FiscalPeriodLockRequestDocument::restore($header);
    }
}
