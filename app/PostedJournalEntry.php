<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Immutable balanced General Ledger entry with source-document and linked-reversal provenance.
 */
final readonly class PostedJournalEntry
{
    public const SOURCE_REFERENCE_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}\z/';

    /**
     * @param  list<array{
     *     line_number: int,
     *     account_id: int,
     *     side: 'debit'|'credit',
     *     amount_bdt: string,
     *     supplier_id: ?int,
     *     bill_key: ?string,
     *     customer_id: ?int,
     *     invoice_key: ?string
     * }>  $lines
     */
    private function __construct(
        public int $entryId,
        public string $entryKey,
        public string $kind,
        public ?int $reversesEntryId,
        public ?string $reversalReason,
        public string $sourceType,
        public string $sourceId,
        public string $postingDate,
        public string $balancedTotalBdt,
        public int $postedBy,
        public array $lines,
    ) {}

    /**
     * @param  list<array{
     *     account_id: int,
     *     side: 'debit'|'credit',
     *     amount_bdt: string,
     *     supplier_id?: ?int,
     *     bill_key?: ?string,
     *     customer_id?: ?int,
     *     invoice_key?: ?string
     * }>  $rawLines
     */
    public static function posting(
        int $entryId,
        string $entryKey,
        string $sourceType,
        string $sourceId,
        string $postingDate,
        int $postedBy,
        array $rawLines,
    ): self {
        return self::build($entryId, $entryKey, 'posting', null, null, $sourceType, $sourceId, $postingDate, $postedBy, $rawLines);
    }

    public function reverse(
        int $reversalEntryId,
        string $reversalEntryKey,
        string $reversalDate,
        int $postedBy,
        string $reason,
    ): self {
        if ($this->kind !== 'posting') {
            throw new DomainException('Only an original posting entry may be reversed.');
        }
        if ($reversalEntryId <= $this->entryId) {
            throw new DomainException('Reversal journal entry ID must follow the original entry.');
        }
        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > 1000 || preg_match('/[[:cntrl:]]/u', $trimmedReason) !== 0) {
            throw new DomainException('A non-empty reversal reason without control characters is required.');
        }

        $flippedLines = [];
        foreach ($this->lines as $line) {
            $flippedLines[] = [
                'account_id' => $line['account_id'],
                'side' => $line['side'] === 'debit' ? 'credit' : 'debit',
                'amount_bdt' => $line['amount_bdt'],
                'supplier_id' => $line['supplier_id'],
                'bill_key' => $line['bill_key'],
                'customer_id' => $line['customer_id'],
                'invoice_key' => $line['invoice_key'],
            ];
        }

        return self::build(
            $reversalEntryId,
            $reversalEntryKey,
            'reversal',
            $this->entryId,
            $trimmedReason,
            $this->sourceType,
            $this->sourceId,
            $reversalDate,
            $postedBy,
            $flippedLines,
        );
    }

    /**
     * @param  list<array{
     *     account_id: int,
     *     side: 'debit'|'credit',
     *     amount_bdt: string,
     *     supplier_id?: ?int,
     *     bill_key?: ?string,
     *     customer_id?: ?int,
     *     invoice_key?: ?string
     * }>  $rawLines
     */
    public static function restore(
        int $entryId,
        string $entryKey,
        string $kind,
        ?int $reversesEntryId,
        ?string $reversalReason,
        string $sourceType,
        string $sourceId,
        string $postingDate,
        int $postedBy,
        array $rawLines,
    ): self {
        return self::build(
            $entryId,
            $entryKey,
            $kind,
            $reversesEntryId,
            $reversalReason,
            $sourceType,
            $sourceId,
            $postingDate,
            $postedBy,
            $rawLines,
        );
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'entry_key' => $this->entryKey,
            'kind' => $this->kind,
            'reverses_entry_id' => $this->reversesEntryId,
            'reversal_reason' => $this->reversalReason,
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'posting_date' => $this->postingDate,
            'balanced_total_bdt' => $this->balancedTotalBdt,
            'lines' => $this->lines,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<array{
     *     account_id: int,
     *     side: 'debit'|'credit',
     *     amount_bdt: string,
     *     supplier_id?: ?int,
     *     bill_key?: ?string,
     *     customer_id?: ?int,
     *     invoice_key?: ?string
     * }>  $rawLines
     */
    private static function build(
        int $entryId,
        string $entryKey,
        string $kind,
        ?int $reversesEntryId,
        ?string $reversalReason,
        string $sourceType,
        string $sourceId,
        string $postingDate,
        int $postedBy,
        array $rawLines,
    ): self {
        if ($entryId < 1 || $postedBy < 1) {
            throw new DomainException('Invalid journal entry or actor identity.');
        }
        if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $entryKey) !== 1) {
            throw new DomainException('Invalid journal entry UUID.');
        }
        if (! in_array($kind, ['posting', 'reversal'], true)) {
            throw new DomainException('Invalid journal entry kind.');
        }
        if ($kind === 'posting' && ($reversesEntryId !== null || $reversalReason !== null)) {
            throw new DomainException('Original posting entries cannot carry reversal links.');
        }
        if ($kind === 'reversal') {
            if ($reversesEntryId === null || $reversesEntryId < 1 || $reversesEntryId >= $entryId
                || $reversalReason === null || trim($reversalReason) === '') {
                throw new DomainException('Reversal entries require an earlier original entry and reason.');
            }
        }
        foreach ([$sourceType, $sourceId] as $ref) {
            if (preg_match(self::SOURCE_REFERENCE_PATTERN, $ref) !== 1) {
                throw new DomainException('Invalid journal source reference.');
            }
        }
        $date = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if (! array_is_list($rawLines) || count($rawLines) < 2 || count($rawLines) > 500) {
            throw new DomainException('A posted journal entry requires between 2 and 500 lines.');
        }

        $balanceInput = [];
        $normalizedLines = [];
        foreach ($rawLines as $index => $line) {
            if (! is_array($line) || ! is_int($line['account_id'] ?? null) || $line['account_id'] < 1
                || ! is_string($line['side'] ?? null) || ! in_array($line['side'], ['debit', 'credit'], true)) {
                throw new DomainException('Invalid posted journal line.');
            }
            $amount = SupplierPaymentDocument::normalizeAmount($line['amount_bdt'] ?? null);
            $supplierId = $line['supplier_id'] ?? null;
            if ($supplierId !== null && (! is_int($supplierId) || $supplierId < 1)) {
                throw new DomainException('Invalid journal line supplier reference.');
            }
            $billKey = $line['bill_key'] ?? null;
            if ($billKey !== null && (! is_string($billKey) || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $billKey) !== 1)) {
                throw new DomainException('Invalid journal line bill reference.');
            }
            if ($billKey !== null && $supplierId === null) {
                throw new DomainException('Journal line bill reference requires a supplier.');
            }
            $customerId = $line['customer_id'] ?? null;
            if ($customerId !== null && (! is_int($customerId) || $customerId < 1)) {
                throw new DomainException('Invalid journal line customer reference.');
            }
            $invoiceKey = $line['invoice_key'] ?? null;
            if ($invoiceKey !== null && (! is_string($invoiceKey) || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $invoiceKey) !== 1)) {
                throw new DomainException('Invalid journal line invoice reference.');
            }
            if ($invoiceKey !== null && $customerId === null) {
                throw new DomainException('Journal line invoice reference requires a customer.');
            }
            if ($supplierId !== null && $customerId !== null) {
                throw new DomainException('A journal line cannot reference both a supplier and a customer.');
            }

            $balanceInput[] = ['side' => $line['side'], 'amount' => $amount];
            $normalizedLines[] = [
                'line_number' => $index + 1,
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount_bdt' => $amount,
                'supplier_id' => $supplierId,
                'bill_key' => $billKey,
                'customer_id' => $customerId,
                'invoice_key' => $invoiceKey,
            ];
        }

        $balancedTotal = SupplierPaymentDocument::normalizeAmount(JournalBalance::balancedTotal($balanceInput));

        return new self(
            $entryId,
            $entryKey,
            $kind,
            $reversesEntryId,
            $reversalReason,
            $sourceType,
            $sourceId,
            $date,
            $balancedTotal,
            $postedBy,
            $normalizedLines,
        );
    }
}
