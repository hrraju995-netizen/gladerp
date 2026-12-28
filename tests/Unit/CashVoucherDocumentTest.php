<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CashVoucherDocument;
use App\CashVoucherKind;
use App\OrderApprovalState;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CashVoucherDocumentTest extends TestCase
{
    private const VOUCHER_CREDIT = '11111111-1111-4111-8111-111111111111';

    private const VOUCHER_DEBIT = '22222222-2222-4222-8222-222222222222';

    private const LINE_1 = '33333333-3333-4333-8333-333333333331';

    private const LINE_2 = '33333333-3333-4333-8333-333333333332';

    public function test_credit_and_debit_vouchers_enforce_totals_and_workflow_lifecycle(): void
    {
        $creditDraft = CashVoucherDocument::draft(
            creatorId: 9,
            voucherKey: self::VOUCHER_CREDIT,
            kind: CashVoucherKind::CreditVoucher,
            voucherDate: '2026-12-11',
            cashBankAccountId: 101,
            payeeOrPayer: 'Synthetic Sundry Payer',
            reference: 'CRV-2026-001',
            narration: 'Cash receipt against miscellaneous income',
            lines: [
                [
                    'line_key' => self::LINE_1,
                    'account_id' => 401,
                    'amount_bdt' => '600.00',
                    'memo' => 'Service fee portion',
                ],
                [
                    'line_key' => self::LINE_2,
                    'account_id' => 402,
                    'amount_bdt' => '400.00',
                    'memo' => null,
                ],
            ],
        );

        $this->assertSame(CashVoucherKind::CreditVoucher, $creditDraft->kind);
        $this->assertSame('debit', $creditDraft->kind->cashSide());
        $this->assertSame('credit', $creditDraft->kind->counterSide());
        $this->assertSame('1000.00', $creditDraft->totalAmountBdt);
        $this->assertSame(OrderApprovalState::Draft, $creditDraft->workflow->state);
        $this->assertSame(1, $creditDraft->workflow->version);

        $revised = $creditDraft->revise(
            actorId: 10,
            expectedVersion: 1,
            kind: 'credit_voucher',
            voucherDate: '2026-12-11',
            cashBankAccountId: 101,
            payeeOrPayer: 'Synthetic Sundry Payer',
            reference: 'CRV-2026-001',
            narration: 'Cash receipt against miscellaneous income (verified)',
            lines: [
                [
                    'line_key' => self::LINE_1,
                    'account_id' => 401,
                    'amount_bdt' => '1000.00',
                    'memo' => 'Combined miscellaneous receipt',
                ],
            ],
        );

        $submitted = $revised->submit(8, 2);
        $this->assertSame(OrderApprovalState::Submitted, $submitted->workflow->state);

        try {
            $submitted->approve(9, 3);
            $this->fail('Creator was allowed to self-approve cash voucher.');
        } catch (DomainException|InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $approved = $submitted->approve(11, 3);
        $this->assertSame(OrderApprovalState::Approved, $approved->workflow->state);
        $this->assertSame(4, $approved->workflow->version);
        $this->assertSame($approved->workflow->contentHash, $approved->workflow->approvedContentHash);

        $snapshot = $approved->snapshot();
        $header = [
            'voucher_key' => $snapshot['voucher_key'],
            'kind' => $snapshot['kind'],
            'voucher_date' => $snapshot['voucher_date'],
            'cash_bank_account_id' => $snapshot['cash_bank_account_id'],
            'payee_or_payer' => $snapshot['payee_or_payer'],
            'reference' => $snapshot['reference'],
            'narration' => $snapshot['narration'],
            'total_amount_bdt' => $snapshot['total_amount_bdt'],
            ...$snapshot['workflow'],
        ];
        $restored = CashVoucherDocument::restore($header, $snapshot['lines']);
        $this->assertSame($approved->snapshot(), $restored->snapshot());

        $debitDraft = CashVoucherDocument::draft(
            creatorId: 9,
            voucherKey: self::VOUCHER_DEBIT,
            kind: CashVoucherKind::DebitVoucher,
            voucherDate: '2026-12-11',
            cashBankAccountId: 101,
            payeeOrPayer: 'Synthetic Utility Desk',
            reference: null,
            narration: 'Petty cash office expense payment',
            lines: [
                [
                    'line_key' => self::LINE_1,
                    'account_id' => 501,
                    'amount_bdt' => '200.00',
                    'memo' => 'Courier dispatch',
                ],
                [
                    'line_key' => self::LINE_2,
                    'account_id' => 502,
                    'amount_bdt' => '50.50',
                    'memo' => 'Stationery',
                ],
            ],
        );

        $this->assertSame('credit', $debitDraft->kind->cashSide());
        $this->assertSame('debit', $debitDraft->kind->counterSide());
        $this->assertSame('250.50', $debitDraft->totalAmountBdt);
    }

    public function test_rejects_invalid_lines_same_account_duplicate_line_keys_and_tampered_restore(): void
    {
        try {
            CashVoucherDocument::draft(
                9,
                self::VOUCHER_DEBIT,
                CashVoucherKind::DebitVoucher,
                '2026-12-11',
                101,
                'Party',
                null,
                'Empty lines',
                [],
            );
            $this->fail('Accepted voucher with zero lines.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            CashVoucherDocument::draft(
                9,
                self::VOUCHER_DEBIT,
                CashVoucherKind::DebitVoucher,
                '2026-12-11',
                101,
                'Party',
                null,
                'Same account on counter line',
                [['line_key' => self::LINE_1, 'account_id' => 101, 'amount_bdt' => '100.00']],
            );
            $this->fail('Accepted counter line matching cash/bank account.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            CashVoucherDocument::draft(
                9,
                self::VOUCHER_DEBIT,
                CashVoucherKind::DebitVoucher,
                '2026-12-11',
                101,
                'Party',
                null,
                'Duplicate line keys',
                [
                    ['line_key' => self::LINE_1, 'account_id' => 501, 'amount_bdt' => '50.00'],
                    ['line_key' => self::LINE_1, 'account_id' => 502, 'amount_bdt' => '50.00'],
                ],
            );
            $this->fail('Accepted duplicate line keys.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            CashVoucherDocument::draft(
                9,
                self::VOUCHER_DEBIT,
                CashVoucherKind::DebitVoucher,
                '2026-02-30',
                101,
                'Party',
                null,
                'Invalid calendar date',
                [['line_key' => self::LINE_1, 'account_id' => 501, 'amount_bdt' => '100.00']],
            );
            $this->fail('Accepted impossible calendar date.');
        } catch (DomainException|InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $tooManyLines = [];
        for ($i = 1; $i <= CashVoucherDocument::MAX_LINES + 1; $i++) {
            $tooManyLines[] = [
                'line_key' => sprintf('33333333-3333-4333-8333-%012d', $i),
                'account_id' => 500 + $i,
                'amount_bdt' => '10.00',
            ];
        }
        try {
            CashVoucherDocument::draft(
                9,
                self::VOUCHER_DEBIT,
                CashVoucherKind::DebitVoucher,
                '2026-12-11',
                101,
                'Party',
                null,
                'Too many lines',
                $tooManyLines,
            );
            $this->fail('Accepted more than 50 lines.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $doc = CashVoucherDocument::draft(
            9,
            self::VOUCHER_CREDIT,
            CashVoucherKind::CreditVoucher,
            '2026-12-11',
            101,
            'Party',
            null,
            'Tamper detection',
            [['line_key' => self::LINE_1, 'account_id' => 401, 'amount_bdt' => '1000.00']],
        );
        $snapshot = $doc->snapshot();
        $header = [
            'voucher_key' => $snapshot['voucher_key'],
            'kind' => $snapshot['kind'],
            'voucher_date' => $snapshot['voucher_date'],
            'cash_bank_account_id' => $snapshot['cash_bank_account_id'],
            'payee_or_payer' => $snapshot['payee_or_payer'],
            'reference' => $snapshot['reference'],
            'narration' => $snapshot['narration'],
            'total_amount_bdt' => '999.00',
            ...$snapshot['workflow'],
        ];

        $this->expectException(InvalidArgumentException::class);
        CashVoucherDocument::restore($header, $snapshot['lines']);
    }
}
