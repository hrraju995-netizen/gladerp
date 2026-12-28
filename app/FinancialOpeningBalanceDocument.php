<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use InvalidArgumentException;
use JsonException;

/**
 * Immutable Financial Opening Balance (COA Cutover) document backed by the
 * independent OrderApprovalWorkflow state machine.
 */
final readonly class FinancialOpeningBalanceDocument
{
    public const int MIN_LINES = 2;

    public const int MAX_LINES = 500;

    public const int MAX_REFERENCE_LENGTH = 120;

    /**
     * @param  list<array{line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>  $lines
     */
    private function __construct(
        public string $openingKey,
        public string $effectiveDate,
        public string $fiscalYearCode,
        public ?string $reference,
        public string $cutoverNote,
        public array $lines,
        public string $balancedTotalBdt,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, side: mixed, amount_bdt: mixed, note?: mixed}>  $lines
     */
    public static function draft(
        int $creatorId,
        string $openingKey,
        string $effectiveDate,
        ?string $reference,
        string $cutoverNote,
        array $lines,
    ): self {
        $normalized = self::normalizePayload(
            openingKey: $openingKey,
            effectiveDate: $effectiveDate,
            reference: $reference,
            cutoverNote: $cutoverNote,
            lines: $lines,
        );

        $workflow = OrderApprovalWorkflow::draft(
            $creatorId,
            self::contentHash($normalized),
        );

        return new self(
            openingKey: $normalized['opening_key'],
            effectiveDate: $normalized['effective_date'],
            fiscalYearCode: $normalized['fiscal_year_code'],
            reference: $normalized['reference'],
            cutoverNote: $normalized['cutover_note'],
            lines: $normalized['lines'],
            balancedTotalBdt: $normalized['balanced_total_bdt'],
            workflow: $workflow,
        );
    }

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, side: mixed, amount_bdt: mixed, note?: mixed}>  $lines
     */
    public function revise(
        int $actorId,
        int $expectedVersion,
        string $effectiveDate,
        ?string $reference,
        string $cutoverNote,
        array $lines,
    ): self {
        $normalized = self::normalizePayload(
            openingKey: $this->openingKey,
            effectiveDate: $effectiveDate,
            reference: $reference,
            cutoverNote: $cutoverNote,
            lines: $lines,
        );

        $workflow = $this->workflow->revise(
            $actorId,
            $expectedVersion,
            self::contentHash($normalized),
        );

        return new self(
            openingKey: $normalized['opening_key'],
            effectiveDate: $normalized['effective_date'],
            fiscalYearCode: $normalized['fiscal_year_code'],
            reference: $normalized['reference'],
            cutoverNote: $normalized['cutover_note'],
            lines: $normalized['lines'],
            balancedTotalBdt: $normalized['balanced_total_bdt'],
            workflow: $workflow,
        );
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        return new self(
            openingKey: $this->openingKey,
            effectiveDate: $this->effectiveDate,
            fiscalYearCode: $this->fiscalYearCode,
            reference: $this->reference,
            cutoverNote: $this->cutoverNote,
            lines: $this->lines,
            balancedTotalBdt: $this->balancedTotalBdt,
            workflow: $this->workflow->submit($actorId, $expectedVersion),
        );
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        return new self(
            openingKey: $this->openingKey,
            effectiveDate: $this->effectiveDate,
            fiscalYearCode: $this->fiscalYearCode,
            reference: $this->reference,
            cutoverNote: $this->cutoverNote,
            lines: $this->lines,
            balancedTotalBdt: $this->balancedTotalBdt,
            workflow: $this->workflow->approve($actorId, $expectedVersion),
        );
    }

    public function returnToDraft(int $actorId, int $expectedVersion): self
    {
        return new self(
            openingKey: $this->openingKey,
            effectiveDate: $this->effectiveDate,
            fiscalYearCode: $this->fiscalYearCode,
            reference: $this->reference,
            cutoverNote: $this->cutoverNote,
            lines: $this->lines,
            balancedTotalBdt: $this->balancedTotalBdt,
            workflow: $this->workflow->returnToDraft($actorId, $expectedVersion),
        );
    }

    /**
     * @param  array{
     *     opening_key?: mixed,
     *     effective_date?: mixed,
     *     fiscal_year_code?: mixed,
     *     reference?: mixed,
     *     cutover_note?: mixed,
     *     balanced_total_bdt?: mixed,
     *     creator_id?: mixed,
     *     last_editor_id?: mixed,
     *     content_hash?: mixed,
     *     state?: mixed,
     *     version?: mixed,
     *     submitted_by?: mixed,
     *     approved_by?: mixed,
     *     approved_content_hash?: mixed,
     * }  $header
     * @param  list<array{line_key?: mixed, account_id?: mixed, side?: mixed, amount_bdt?: mixed, note?: mixed}>  $lines
     */
    public static function restore(array $header, array $lines): self
    {
        if (
            ! isset($header['opening_key'])
            || ! is_string($header['opening_key'])
            || ! isset($header['effective_date'])
            || ! is_string($header['effective_date'])
            || ! isset($header['cutover_note'])
            || ! is_string($header['cutover_note'])
        ) {
            throw new InvalidArgumentException('Opening balance header is incomplete.');
        }

        $reference = null;
        if (array_key_exists('reference', $header) && $header['reference'] !== null) {
            if (! is_string($header['reference'])) {
                throw new InvalidArgumentException('Opening balance reference must be a string or null.');
            }
            $reference = $header['reference'];
        }

        $normalized = self::normalizePayload(
            openingKey: $header['opening_key'],
            effectiveDate: $header['effective_date'],
            reference: $reference,
            cutoverNote: $header['cutover_note'],
            lines: $lines,
        );

        if (
            isset($header['fiscal_year_code'])
            && $header['fiscal_year_code'] !== $normalized['fiscal_year_code']
        ) {
            throw new InvalidArgumentException('Stored fiscal year code does not match opening effective date.');
        }

        if (
            isset($header['balanced_total_bdt'])
            && SupplierPaymentDocument::normalizeAmount($header['balanced_total_bdt']) !== $normalized['balanced_total_bdt']
        ) {
            throw new InvalidArgumentException('Stored opening balance total does not match opening lines.');
        }

        $workflow = OrderApprovalWorkflow::restoreFromDocument(
            $header,
            self::contentHash($normalized),
        );

        return new self(
            openingKey: $normalized['opening_key'],
            effectiveDate: $normalized['effective_date'],
            fiscalYearCode: $normalized['fiscal_year_code'],
            reference: $normalized['reference'],
            cutoverNote: $normalized['cutover_note'],
            lines: $normalized['lines'],
            balancedTotalBdt: $normalized['balanced_total_bdt'],
            workflow: $workflow,
        );
    }

    /**
     * @return array{
     *     opening_key: string,
     *     effective_date: string,
     *     fiscal_year_code: string,
     *     reference: ?string,
     *     cutover_note: string,
     *     balanced_total_bdt: string,
     *     lines: list<array{line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>,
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
            'opening_key' => $this->openingKey,
            'effective_date' => $this->effectiveDate,
            'fiscal_year_code' => $this->fiscalYearCode,
            'reference' => $this->reference,
            'cutover_note' => $this->cutoverNote,
            'balanced_total_bdt' => $this->balancedTotalBdt,
            'lines' => $this->lines,
            'workflow' => $this->workflow->snapshot(),
        ];
    }

    /**
     * @param  list<array{line_key?: mixed, account_id?: mixed, side?: mixed, amount_bdt?: mixed, note?: mixed}>  $lines
     * @return array{
     *     opening_key: string,
     *     effective_date: string,
     *     fiscal_year_code: string,
     *     reference: ?string,
     *     cutover_note: string,
     *     lines: list<array{line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>,
     *     balanced_total_bdt: string,
     * }
     */
    private static function normalizePayload(
        string $openingKey,
        string $effectiveDate,
        ?string $reference,
        string $cutoverNote,
        array $lines,
    ): array {
        $normalizedKey = self::assertUuidV4($openingKey, 'Opening balance key');

        try {
            $period = FiscalPeriod::forDate($effectiveDate);
        } catch (DomainException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        $normalizedReference = self::validateOptionalReference($reference);

        if (! TradeReturnDocument::validConditionNote($cutoverNote)) {
            throw new InvalidArgumentException('Opening balance cutover note must be 1 to 250 visible non-control characters.');
        }

        $lineCount = count($lines);
        if ($lineCount < self::MIN_LINES || $lineCount > self::MAX_LINES) {
            throw new InvalidArgumentException('Opening balance requires between 2 and 500 ledger lines.');
        }

        $seenKeys = [];
        $seenAccounts = [];
        $normalizedLines = [];
        $balanceInput = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException('Each opening balance line must be an array.');
            }

            $lineKey = self::assertUuidV4($line['line_key'] ?? null, 'Opening balance line key');
            if (isset($seenKeys[$lineKey])) {
                throw new InvalidArgumentException('Duplicate opening balance line_key values are not allowed.');
            }
            $seenKeys[$lineKey] = true;

            $accountId = $line['account_id'] ?? null;
            if (! is_int($accountId) || $accountId < 1) {
                throw new InvalidArgumentException('Opening balance account_id must be a positive integer.');
            }
            if (isset($seenAccounts[$accountId])) {
                throw new InvalidArgumentException('Duplicate ledger account_id values are not allowed in an opening balance.');
            }
            $seenAccounts[$accountId] = true;

            $side = $line['side'] ?? null;
            if ($side !== 'debit' && $side !== 'credit') {
                throw new InvalidArgumentException('Opening balance line side must be debit or credit.');
            }

            $amountBdt = SupplierPaymentDocument::normalizeAmount($line['amount_bdt'] ?? null);

            $note = null;
            if (array_key_exists('note', $line) && $line['note'] !== null) {
                if (! TradeReturnDocument::validConditionNote($line['note'])) {
                    throw new InvalidArgumentException('Opening balance line note must be 1 to 250 visible non-control characters.');
                }
                $note = (string) $line['note'];
            }

            $normalizedLines[] = [
                'line_key' => $lineKey,
                'account_id' => $accountId,
                'side' => $side,
                'amount_bdt' => $amountBdt,
                'note' => $note,
            ];
            $balanceInput[] = [
                'side' => $side,
                'amount' => $amountBdt,
            ];
        }

        try {
            $balancedTotal = JournalBalance::balancedTotal($balanceInput);
        } catch (DomainException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        return [
            'opening_key' => $normalizedKey,
            'effective_date' => $period->calendarDate,
            'fiscal_year_code' => $period->fiscalYearCode,
            'reference' => $normalizedReference,
            'cutover_note' => $cutoverNote,
            'lines' => $normalizedLines,
            'balanced_total_bdt' => BigDecimal::of($balancedTotal)->toScale(2, RoundingMode::Unnecessary)->__toString(),
        ];
    }

    private static function assertUuidV4(mixed $value, string $label): string
    {
        if (! is_string($value) || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException($label.' must be a lowercase canonical UUID v4.');
        }

        return $value;
    }

    private static function validateOptionalReference(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }

        if (
            $reference === ''
            || mb_strlen($reference, 'UTF-8') > self::MAX_REFERENCE_LENGTH
            || preg_match(CompanySettingsProfile::TEXT_PATTERN, $reference) !== 1
        ) {
            throw new InvalidArgumentException(
                sprintf('Opening balance reference must be 1 to %d visible non-control characters.', self::MAX_REFERENCE_LENGTH),
            );
        }

        return $reference;
    }

    /**
     * @param  array{
     *     opening_key: string,
     *     effective_date: string,
     *     fiscal_year_code: string,
     *     reference: ?string,
     *     cutover_note: string,
     *     lines: list<array{line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>,
     *     balanced_total_bdt: string,
     * }  $normalized
     */
    private static function contentHash(array $normalized): string
    {
        try {
            $encoded = json_encode([
                'opening_key' => $normalized['opening_key'],
                'effective_date' => $normalized['effective_date'],
                'fiscal_year_code' => $normalized['fiscal_year_code'],
                'reference' => $normalized['reference'],
                'cutover_note' => $normalized['cutover_note'],
                'lines' => $normalized['lines'],
                'balanced_total_bdt' => $normalized['balanced_total_bdt'],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to hash opening balance payload.', 0, $exception);
        }

        return hash('sha256', $encoded);
    }
}
