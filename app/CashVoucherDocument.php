<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use JsonException;

/**
 * Immutable Cash/Bank Debit & Credit voucher document backed by the
 * independent OrderApprovalWorkflow state machine.
 */
final readonly class CashVoucherDocument
{
    public const int MAX_LINES = 50;

    public const int MAX_PARTY_LENGTH = 160;

    public const int MAX_REFERENCE_LENGTH = 120;

    /**
     * @param  list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>  $lines
     */
    private function __construct(
        public string $voucherKey,
        public CashVoucherKind $kind,
        public string $voucherDate,
        public int $cashBankAccountId,
        public string $payeeOrPayer,
        public ?string $reference,
        public string $narration,
        public array $lines,
        public string $totalAmountBdt,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, amount_bdt: mixed, memo?: mixed}>  $lines
     */
    public static function draft(
        int $creatorId,
        string $voucherKey,
        CashVoucherKind|string $kind,
        string $voucherDate,
        int $cashBankAccountId,
        string $payeeOrPayer,
        ?string $reference,
        string $narration,
        array $lines,
    ): self {
        $normalized = self::normalizePayload(
            voucherKey: $voucherKey,
            kind: $kind,
            voucherDate: $voucherDate,
            cashBankAccountId: $cashBankAccountId,
            payeeOrPayer: $payeeOrPayer,
            reference: $reference,
            narration: $narration,
            lines: $lines,
        );

        $workflow = OrderApprovalWorkflow::draft(
            $creatorId,
            self::contentHash($normalized),
        );

        return new self(
            voucherKey: $normalized['voucher_key'],
            kind: $normalized['kind'],
            voucherDate: $normalized['voucher_date'],
            cashBankAccountId: $normalized['cash_bank_account_id'],
            payeeOrPayer: $normalized['payee_or_payer'],
            reference: $normalized['reference'],
            narration: $normalized['narration'],
            lines: $normalized['lines'],
            totalAmountBdt: $normalized['total_amount_bdt'],
            workflow: $workflow,
        );
    }

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, amount_bdt: mixed, memo?: mixed}>  $lines
     */
    public function revise(
        int $actorId,
        int $expectedVersion,
        CashVoucherKind|string $kind,
        string $voucherDate,
        int $cashBankAccountId,
        string $payeeOrPayer,
        ?string $reference,
        string $narration,
        array $lines,
    ): self {
        $normalized = self::normalizePayload(
            voucherKey: $this->voucherKey,
            kind: $kind,
            voucherDate: $voucherDate,
            cashBankAccountId: $cashBankAccountId,
            payeeOrPayer: $payeeOrPayer,
            reference: $reference,
            narration: $narration,
            lines: $lines,
        );

        $workflow = $this->workflow->revise(
            $actorId,
            $expectedVersion,
            self::contentHash($normalized),
        );

        return new self(
            voucherKey: $normalized['voucher_key'],
            kind: $normalized['kind'],
            voucherDate: $normalized['voucher_date'],
            cashBankAccountId: $normalized['cash_bank_account_id'],
            payeeOrPayer: $normalized['payee_or_payer'],
            reference: $normalized['reference'],
            narration: $normalized['narration'],
            lines: $normalized['lines'],
            totalAmountBdt: $normalized['total_amount_bdt'],
            workflow: $workflow,
        );
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        return new self(
            voucherKey: $this->voucherKey,
            kind: $this->kind,
            voucherDate: $this->voucherDate,
            cashBankAccountId: $this->cashBankAccountId,
            payeeOrPayer: $this->payeeOrPayer,
            reference: $this->reference,
            narration: $this->narration,
            lines: $this->lines,
            totalAmountBdt: $this->totalAmountBdt,
            workflow: $this->workflow->submit($actorId, $expectedVersion),
        );
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        return new self(
            voucherKey: $this->voucherKey,
            kind: $this->kind,
            voucherDate: $this->voucherDate,
            cashBankAccountId: $this->cashBankAccountId,
            payeeOrPayer: $this->payeeOrPayer,
            reference: $this->reference,
            narration: $this->narration,
            lines: $this->lines,
            totalAmountBdt: $this->totalAmountBdt,
            workflow: $this->workflow->approve($actorId, $expectedVersion),
        );
    }

    public function returnToDraft(int $actorId, int $expectedVersion): self
    {
        return new self(
            voucherKey: $this->voucherKey,
            kind: $this->kind,
            voucherDate: $this->voucherDate,
            cashBankAccountId: $this->cashBankAccountId,
            payeeOrPayer: $this->payeeOrPayer,
            reference: $this->reference,
            narration: $this->narration,
            lines: $this->lines,
            totalAmountBdt: $this->totalAmountBdt,
            workflow: $this->workflow->returnToDraft($actorId, $expectedVersion),
        );
    }

    /**
     * @param  array{
     *     voucher_key?: mixed,
     *     kind?: mixed,
     *     voucher_date?: mixed,
     *     cash_bank_account_id?: mixed,
     *     payee_or_payer?: mixed,
     *     reference?: mixed,
     *     narration?: mixed,
     *     total_amount_bdt?: mixed,
     *     creator_id?: mixed,
     *     last_editor_id?: mixed,
     *     content_hash?: mixed,
     *     state?: mixed,
     *     version?: mixed,
     *     submitted_by?: mixed,
     *     approved_by?: mixed,
     *     approved_content_hash?: mixed,
     * }  $header
     * @param  list<array{line_key?: mixed, account_id?: mixed, amount_bdt?: mixed, memo?: mixed}>  $lines
     */
    public static function restore(array $header, array $lines): self
    {
        if (
            ! isset($header['voucher_key'])
            || ! is_string($header['voucher_key'])
            || ! isset($header['kind'])
            || ! is_string($header['kind'])
            || ! isset($header['voucher_date'])
            || ! is_string($header['voucher_date'])
            || ! isset($header['cash_bank_account_id'])
            || ! is_int($header['cash_bank_account_id'])
            || ! isset($header['payee_or_payer'])
            || ! is_string($header['payee_or_payer'])
            || ! isset($header['narration'])
            || ! is_string($header['narration'])
        ) {
            throw new InvalidArgumentException('Cash voucher header is incomplete.');
        }

        $reference = null;
        if (array_key_exists('reference', $header) && $header['reference'] !== null) {
            if (! is_string($header['reference'])) {
                throw new InvalidArgumentException('Cash voucher reference must be a string or null.');
            }
            $reference = $header['reference'];
        }

        $normalized = self::normalizePayload(
            voucherKey: $header['voucher_key'],
            kind: $header['kind'],
            voucherDate: $header['voucher_date'],
            cashBankAccountId: $header['cash_bank_account_id'],
            payeeOrPayer: $header['payee_or_payer'],
            reference: $reference,
            narration: $header['narration'],
            lines: $lines,
        );

        if (
            isset($header['total_amount_bdt'])
            && SupplierPaymentDocument::normalizeAmount($header['total_amount_bdt']) !== $normalized['total_amount_bdt']
        ) {
            throw new InvalidArgumentException('Stored cash voucher total does not match voucher lines.');
        }

        $workflow = OrderApprovalWorkflow::restoreFromDocument(
            $header,
            self::contentHash($normalized),
        );

        return new self(
            voucherKey: $normalized['voucher_key'],
            kind: $normalized['kind'],
            voucherDate: $normalized['voucher_date'],
            cashBankAccountId: $normalized['cash_bank_account_id'],
            payeeOrPayer: $normalized['payee_or_payer'],
            reference: $normalized['reference'],
            narration: $normalized['narration'],
            lines: $normalized['lines'],
            totalAmountBdt: $normalized['total_amount_bdt'],
            workflow: $workflow,
        );
    }

    /**
     * @return array{
     *     voucher_key: string,
     *     kind: string,
     *     voucher_date: string,
     *     cash_bank_account_id: int,
     *     payee_or_payer: string,
     *     reference: ?string,
     *     narration: string,
     *     total_amount_bdt: string,
     *     lines: list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>,
     *     workflow: array{
     *         creator_id: int,
     *         last_editor_id: int,
     *         content_hash: string,
     *         state: string,
     *         version: int,
     *         submitted_by: ?int,
     *         approved_by: ?int,
     *         approved_content_hash: ?string,
     *     },
     * }
     */
    public function snapshot(): array
    {
        return [
            'voucher_key' => $this->voucherKey,
            'kind' => $this->kind->value,
            'voucher_date' => $this->voucherDate,
            'cash_bank_account_id' => $this->cashBankAccountId,
            'payee_or_payer' => $this->payeeOrPayer,
            'reference' => $this->reference,
            'narration' => $this->narration,
            'total_amount_bdt' => $this->totalAmountBdt,
            'lines' => $this->lines,
            'workflow' => $this->workflow->snapshot(),
        ];
    }

    /**
     * @param  list<array{line_key?: mixed, account_id?: mixed, amount_bdt?: mixed, memo?: mixed}>  $lines
     * @return array{
     *     voucher_key: string,
     *     kind: CashVoucherKind,
     *     voucher_date: string,
     *     cash_bank_account_id: int,
     *     payee_or_payer: string,
     *     reference: ?string,
     *     narration: string,
     *     lines: list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>,
     *     total_amount_bdt: string,
     * }
     */
    private static function normalizePayload(
        string $voucherKey,
        CashVoucherKind|string $kind,
        string $voucherDate,
        int $cashBankAccountId,
        string $payeeOrPayer,
        ?string $reference,
        string $narration,
        array $lines,
    ): array {
        $normalizedKey = self::assertUuidV4($voucherKey, 'Cash voucher key');
        $resolvedKind = self::resolveKind($kind);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($voucherDate);

        if ($cashBankAccountId < 1) {
            throw new InvalidArgumentException('Cash or bank account ID must be positive.');
        }

        $normalizedParty = self::validateText(
            $payeeOrPayer,
            self::MAX_PARTY_LENGTH,
            'Payee or payer',
        );
        $normalizedReference = self::validateOptionalReference($reference);

        if (! TradeReturnDocument::validConditionNote($narration)) {
            throw new InvalidArgumentException('Cash voucher narration must be 1 to 250 visible non-control characters.');
        }

        $lineCount = count($lines);
        if ($lineCount < 1 || $lineCount > self::MAX_LINES) {
            throw new InvalidArgumentException('Cash voucher must contain between 1 and 50 counter lines.');
        }

        $seenKeys = [];
        $normalizedLines = [];
        $total = BigDecimal::zero();

        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException('Each cash voucher line must be an array.');
            }

            $lineKey = self::assertUuidV4($line['line_key'] ?? null, 'Cash voucher line key');
            if (isset($seenKeys[$lineKey])) {
                throw new InvalidArgumentException('Duplicate cash voucher line_key values are not allowed.');
            }
            $seenKeys[$lineKey] = true;

            $accountId = $line['account_id'] ?? null;
            if (! is_int($accountId) || $accountId < 1) {
                throw new InvalidArgumentException('Counter ledger account_id must be a positive integer.');
            }
            if ($accountId === $cashBankAccountId) {
                throw new InvalidArgumentException('Counter ledger account cannot be the same as the cash or bank account.');
            }

            $amountBdt = SupplierPaymentDocument::normalizeAmount($line['amount_bdt'] ?? null);

            $memo = null;
            if (array_key_exists('memo', $line) && $line['memo'] !== null) {
                if (! TradeReturnDocument::validConditionNote($line['memo'])) {
                    throw new InvalidArgumentException('Cash voucher line memo must be 1 to 250 visible non-control characters.');
                }
                $memo = (string) $line['memo'];
            }

            $normalizedLines[] = [
                'line_key' => $lineKey,
                'account_id' => $accountId,
                'amount_bdt' => $amountBdt,
                'memo' => $memo,
            ];
            $total = $total->plus($amountBdt);
        }

        return [
            'voucher_key' => $normalizedKey,
            'kind' => $resolvedKind,
            'voucher_date' => $normalizedDate,
            'cash_bank_account_id' => $cashBankAccountId,
            'payee_or_payer' => $normalizedParty,
            'reference' => $normalizedReference,
            'narration' => $narration,
            'lines' => $normalizedLines,
            'total_amount_bdt' => $total->toScale(2, RoundingMode::Unnecessary)->__toString(),
        ];
    }

    private static function resolveKind(CashVoucherKind|string $kind): CashVoucherKind
    {
        if ($kind instanceof CashVoucherKind) {
            return $kind;
        }

        $resolved = CashVoucherKind::tryFrom($kind);
        if ($resolved === null) {
            throw new InvalidArgumentException('Unsupported cash voucher kind.');
        }

        return $resolved;
    }

    private static function assertUuidV4(mixed $value, string $label): string
    {
        if (! is_string($value) || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException($label.' must be a lowercase canonical UUID v4.');
        }

        return $value;
    }

    private static function validateText(string $value, int $maxLength, string $label): string
    {
        if (
            $value === ''
            || mb_strlen($value, 'UTF-8') > $maxLength
            || preg_match(CompanySettingsProfile::TEXT_PATTERN, $value) !== 1
        ) {
            throw new InvalidArgumentException(
                sprintf('%s must be 1 to %d visible non-control characters.', $label, $maxLength),
            );
        }

        return $value;
    }

    private static function validateOptionalReference(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }

        return self::validateText(
            $reference,
            self::MAX_REFERENCE_LENGTH,
            'Cash voucher reference',
        );
    }

    /**
     * @param  array{
     *     voucher_key: string,
     *     kind: CashVoucherKind,
     *     voucher_date: string,
     *     cash_bank_account_id: int,
     *     payee_or_payer: string,
     *     reference: ?string,
     *     narration: string,
     *     lines: list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>,
     *     total_amount_bdt: string,
     * }  $normalized
     */
    private static function contentHash(array $normalized): string
    {
        try {
            $encoded = json_encode([
                'voucher_key' => $normalized['voucher_key'],
                'kind' => $normalized['kind']->value,
                'voucher_date' => $normalized['voucher_date'],
                'cash_bank_account_id' => $normalized['cash_bank_account_id'],
                'payee_or_payer' => $normalized['payee_or_payer'],
                'reference' => $normalized['reference'],
                'narration' => $normalized['narration'],
                'lines' => $normalized['lines'],
                'total_amount_bdt' => $normalized['total_amount_bdt'],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to hash cash voucher payload.', 0, $exception);
        }

        return hash('sha256', $encoded);
    }
}
