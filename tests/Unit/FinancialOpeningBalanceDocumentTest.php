<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\FinancialOpeningBalanceDocument;
use App\OrderApprovalState;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FinancialOpeningBalanceDocumentTest extends TestCase
{
    private const OPENING = '11111111-1111-4111-8111-111111111111';

    private const LINE_1 = '22222222-2222-4222-8222-222222222221';

    private const LINE_2 = '22222222-2222-4222-8222-222222222222';

    private const LINE_3 = '22222222-2222-4222-8222-222222222223';

    private const LINE_4 = '22222222-2222-4222-8222-222222222224';

    public function test_balanced_cutover_derives_fiscal_year_and_completes_approval_lifecycle(): void
    {
        $draft = FinancialOpeningBalanceDocument::draft(
            creatorId: 9,
            openingKey: self::OPENING,
            effectiveDate: '2026-07-01',
            reference: 'CUTOVER-FY26-27',
            cutoverNote: 'Initial COA cutover trial balance',
            lines: [
                ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '15000.00', 'note' => 'Cash in hand'],
                ['line_key' => self::LINE_2, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '10000.00', 'note' => 'Opening stock GL control'],
                ['line_key' => self::LINE_3, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '5000.00', 'note' => 'Trade payables control'],
                ['line_key' => self::LINE_4, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '20000.00', 'note' => 'Owner equity'],
            ],
        );

        $this->assertSame('FY2026-2027', $draft->fiscalYearCode);
        $this->assertSame('25000.00', $draft->balancedTotalBdt);
        $this->assertSame(OrderApprovalState::Draft, $draft->workflow->state);
        $this->assertSame(1, $draft->workflow->version);

        $revised = $draft->revise(
            actorId: 10,
            expectedVersion: 1,
            effectiveDate: '2026-07-01',
            reference: 'CUTOVER-FY26-27-REV',
            cutoverNote: 'Verified cutover balances',
            lines: [
                ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '15000.00', 'note' => 'Cash in hand'],
                ['line_key' => self::LINE_2, 'account_id' => 102, 'side' => 'debit', 'amount_bdt' => '10000.00', 'note' => 'Opening stock GL control'],
                ['line_key' => self::LINE_3, 'account_id' => 201, 'side' => 'credit', 'amount_bdt' => '5000.00', 'note' => 'Trade payables control'],
                ['line_key' => self::LINE_4, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '20000.00', 'note' => 'Owner equity'],
            ],
        );

        $submitted = $revised->submit(8, 2);
        $this->assertSame(OrderApprovalState::Submitted, $submitted->workflow->state);

        try {
            $submitted->approve(9, 3);
            $this->fail('Creator was allowed to self-approve opening balance.');
        } catch (DomainException|InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $approved = $submitted->approve(11, 3);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(4, $approved->workflow->version);
        $this->assertSame($approved->workflow->contentHash, $approved->workflow->approvedContentHash);

        $snapshot = $approved->snapshot();
        $header = [
            'opening_key' => $snapshot['opening_key'],
            'effective_date' => $snapshot['effective_date'],
            'fiscal_year_code' => $snapshot['fiscal_year_code'],
            'reference' => $snapshot['reference'],
            'cutover_note' => $snapshot['cutover_note'],
            'balanced_total_bdt' => $snapshot['balanced_total_bdt'],
            ...$snapshot['workflow'],
        ];
        $restored = FinancialOpeningBalanceDocument::restore($header, $snapshot['lines']);
        $this->assertSame($snapshot, $restored->snapshot());
    }

    public function test_rejects_unbalanced_duplicate_account_or_line_key_too_few_lines_invalid_date_and_tampered_restore(): void
    {
        try {
            FinancialOpeningBalanceDocument::draft(
                9,
                self::OPENING,
                '2026-07-01',
                null,
                'Unbalanced cutover',
                [
                    ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '15000.00'],
                    ['line_key' => self::LINE_2, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '14999.99'],
                ],
            );
            $this->fail('Accepted unbalanced opening balance without explicit equality.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FinancialOpeningBalanceDocument::draft(
                9,
                self::OPENING,
                '2026-07-01',
                null,
                'Duplicate account in opening lines',
                [
                    ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                    ['line_key' => self::LINE_2, 'account_id' => 101, 'side' => 'credit', 'amount_bdt' => '1000.00'],
                ],
            );
            $this->fail('Accepted duplicate ledger account in opening balance.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FinancialOpeningBalanceDocument::draft(
                9,
                self::OPENING,
                '2026-07-01',
                null,
                'Duplicate line key',
                [
                    ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                    ['line_key' => self::LINE_1, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '1000.00'],
                ],
            );
            $this->fail('Accepted duplicate line_key.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FinancialOpeningBalanceDocument::draft(
                9,
                self::OPENING,
                '2026-07-01',
                null,
                'Single line cutover',
                [
                    ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                ],
            );
            $this->fail('Accepted opening balance with fewer than 2 lines.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            FinancialOpeningBalanceDocument::draft(
                9,
                self::OPENING,
                '2026-02-30',
                null,
                'Invalid calendar date',
                [
                    ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                    ['line_key' => self::LINE_2, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '1000.00'],
                ],
            );
            $this->fail('Accepted invalid calendar date.');
        } catch (DomainException|InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $valid = FinancialOpeningBalanceDocument::draft(
            9,
            self::OPENING,
            '2026-07-01',
            null,
            'Tamper test',
            [
                ['line_key' => self::LINE_1, 'account_id' => 101, 'side' => 'debit', 'amount_bdt' => '1000.00'],
                ['line_key' => self::LINE_2, 'account_id' => 301, 'side' => 'credit', 'amount_bdt' => '1000.00'],
            ],
        );
        $snapshot = $valid->snapshot();
        $header = [
            'opening_key' => $snapshot['opening_key'],
            'effective_date' => $snapshot['effective_date'],
            'fiscal_year_code' => $snapshot['fiscal_year_code'],
            'reference' => $snapshot['reference'],
            'cutover_note' => $snapshot['cutover_note'],
            'balanced_total_bdt' => '999.00',
            ...$snapshot['workflow'],
        ];

        $this->expectException(InvalidArgumentException::class);
        FinancialOpeningBalanceDocument::restore($header, $snapshot['lines']);
    }
}
