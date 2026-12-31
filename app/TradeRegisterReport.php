<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;
use stdClass;

/**
 * Warehouse-scoped Purchase Register & Sales Register derived from posted bill/invoice
 * and payment/receipt postings, with reversal-aware settlement totals and formula-safe CSV export.
 */
final class TradeRegisterReport
{
    /**
     * @param  array<int, array{code: string, name: string}>  $suppliersById
     * @param  iterable<array<string, mixed>|stdClass>  $postedBills
     * @param  iterable<array<string, mixed>|stdClass>  $postedPayments
     * @param  list<int>  $reversedJournalEntryIds
     * @return array<string, mixed>
     */
    public static function purchaseRegister(
        int $warehouseId,
        string $fromDate,
        string $toDate,
        array $suppliersById,
        iterable $postedBills,
        iterable $postedPayments,
        array $reversedJournalEntryIds = [],
        ?int $filterSupplierId = null,
    ): array {
        return self::buildRegister(
            'purchase',
            $warehouseId,
            $fromDate,
            $toDate,
            $suppliersById,
            $postedBills,
            $postedPayments,
            $reversedJournalEntryIds,
            $filterSupplierId,
            'bill_key',
            'supplier_id',
            'payable_bdt',
            'payment_key',
            'paid',
            'partially_paid',
        );
    }

    /**
     * @param  array<int, array{code: string, name: string}>  $customersById
     * @param  iterable<array<string, mixed>|stdClass>  $postedInvoices
     * @param  iterable<array<string, mixed>|stdClass>  $postedReceipts
     * @param  list<int>  $reversedJournalEntryIds
     * @return array<string, mixed>
     */
    public static function salesRegister(
        int $warehouseId,
        string $fromDate,
        string $toDate,
        array $customersById,
        iterable $postedInvoices,
        iterable $postedReceipts,
        array $reversedJournalEntryIds = [],
        ?int $filterCustomerId = null,
    ): array {
        return self::buildRegister(
            'sales',
            $warehouseId,
            $fromDate,
            $toDate,
            $customersById,
            $postedInvoices,
            $postedReceipts,
            $reversedJournalEntryIds,
            $filterCustomerId,
            'invoice_key',
            'customer_id',
            'receivable_bdt',
            'receipt_key',
            'collected',
            'partially_collected',
        );
    }

    /**
     * Serialize table rows into RFC 4180 CSV while neutralizing formula-injection prefixes.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function toSafeCsv(array $headers, array $rows): string
    {
        $lines = [self::formatCsvRow($headers)];
        foreach ($rows as $row) {
            $lines[] = self::formatCsvRow($row);
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * @param  array<int, array{code: string, name: string}>  $partiesById
     * @param  iterable<array<string, mixed>|stdClass>  $postedDocs
     * @param  iterable<array<string, mixed>|stdClass>  $postedSettlements
     * @param  list<int>  $reversedJournalEntryIds
     * @return array{
     *     register_kind: string,
     *     warehouse_id: int,
     *     from_date: string,
     *     to_date: string,
     *     filter_party_id: ?int,
     *     total_documents: int,
     *     active_documents: int,
     *     reversed_documents: int,
     *     total_amount_bdt: string,
     *     total_settled_bdt: string,
     *     total_outstanding_bdt: string,
     *     by_party: list<array{
     *         party_id: int,
     *         party_code: string,
     *         party_name: string,
     *         document_count: int,
     *         reversed_count: int,
     *         total_amount_bdt: string,
     *         total_settled_bdt: string,
     *         total_outstanding_bdt: string
     *     }>,
     *     documents: list<array{
     *         document_key: string,
     *         party_id: int,
     *         party_code: string,
     *         party_name: string,
     *         journal_entry_id: int,
     *         posting_date: string,
     *         posted_amount_bdt: string,
     *         effective_amount_bdt: string,
     *         settled_bdt: string,
     *         outstanding_bdt: string,
     *         is_reversed: bool,
     *         status: string
     *     }>
     * }
     */
    private static function buildRegister(
        string $registerKind,
        int $warehouseId,
        string $fromDate,
        string $toDate,
        array $partiesById,
        iterable $postedDocs,
        iterable $postedSettlements,
        array $reversedJournalEntryIds,
        ?int $filterPartyId,
        string $docKeyField,
        string $partyField,
        string $amountField,
        string $settlementKeyField,
        string $fullySettledStatus,
        string $partiallySettledStatus,
    ): array {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for trade register.');
        }
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Register start date cannot follow end date.');
        }
        if ($filterPartyId !== null && $filterPartyId < 1) {
            throw new DomainException('Invalid party filter for trade register.');
        }

        $reversedSet = [];
        foreach ($reversedJournalEntryIds as $entryId) {
            $reversedSet[self::positiveInt($entryId, 'Invalid reversed journal entry identity.')] = true;
        }

        /** @var array<string, array{document_key: string, party_id: int, party_code: string, party_name: string, journal_entry_id: int, posting_date: string, posted_amount: BigDecimal}> $docsByKey */
        $docsByKey = [];

        foreach ($postedDocs as $rawDoc) {
            $row = is_array($rawDoc) ? $rawDoc : get_object_vars($rawDoc);
            $docWarehouseId = self::positiveInt($row['warehouse_id'] ?? null, 'Invalid document warehouse.');
            if ($docWarehouseId !== $warehouseId) {
                throw new DomainException('Trade document belongs to another warehouse.');
            }
            $docKey = self::requireUuid($row[$docKeyField] ?? null, 'Invalid trade document UUID.');
            if (isset($docsByKey[$docKey])) {
                throw new DomainException('Duplicate trade document in register.');
            }
            $postingDate = SupplierPaymentDocument::validateCalendarDate($row['posting_date'] ?? null);
            $partyId = self::positiveInt($row[$partyField] ?? null, 'Invalid trade document party identity.');
            $journalEntryId = self::positiveInt($row['journal_entry_id'] ?? null, 'Invalid journal entry identity.');
            $amount = BigDecimal::of(SupplierPaymentDocument::normalizeAmount($row[$amountField] ?? null))->toScale(2);

            if ($postingDate < $from || $postingDate > $to) {
                continue;
            }
            if ($filterPartyId !== null && $partyId !== $filterPartyId) {
                continue;
            }

            $party = self::requireParty($partiesById, $partyId);
            $docsByKey[$docKey] = [
                'document_key' => $docKey,
                'party_id' => $partyId,
                'party_code' => $party['code'],
                'party_name' => $party['name'],
                'journal_entry_id' => $journalEntryId,
                'posting_date' => $postingDate,
                'posted_amount' => $amount,
                'transfer' => BigDecimal::of($row['credit_movement_bdt'] ?? '0.00')->toScale(2),
                'refunded' => BigDecimal::of($row['refunded_bdt'] ?? '0.00')->toScale(2),
                'credited' => BigDecimal::of($docKeyField === 'invoice_key' ? ($row['credited_bdt'] ?? '0.00') : ($row['debited_bdt'] ?? '0.00'))->toScale(2),
            ];
        }

        $zero = BigDecimal::zero()->toScale(2);
        /** @var array<string, BigDecimal> $settledByDoc */
        $settledByDoc = [];
        $seenSettlements = [];

        foreach ($postedSettlements as $rawSettlement) {
            $row = is_array($rawSettlement) ? $rawSettlement : get_object_vars($rawSettlement);
            $settlementWarehouseId = self::positiveInt($row['warehouse_id'] ?? null, 'Invalid settlement warehouse.');
            if ($settlementWarehouseId !== $warehouseId) {
                throw new DomainException('Settlement belongs to another warehouse.');
            }
            $settlementKey = self::requireUuid($row[$settlementKeyField] ?? null, 'Invalid settlement UUID.');
            if (isset($seenSettlements[$settlementKey])) {
                throw new DomainException('Duplicate settlement in register.');
            }
            $seenSettlements[$settlementKey] = true;

            $docKey = self::requireUuid($row[$docKeyField] ?? null, 'Invalid settlement parent document UUID.');
            $journalEntryId = self::positiveInt($row['journal_entry_id'] ?? null, 'Invalid settlement journal entry ID.');
            $partyId = self::positiveInt($row[$partyField] ?? null, 'Invalid settlement party ID.');
            $settlementDate = SupplierPaymentDocument::validateCalendarDate($row['posting_date'] ?? null);
            $amount = BigDecimal::of(SupplierPaymentDocument::normalizeAmount($row['amount_bdt'] ?? null))->toScale(2);

            if ($settlementDate > $to || isset($reversedSet[$journalEntryId]) || ! isset($docsByKey[$docKey])) {
                continue;
            }
            if ($docsByKey[$docKey]['party_id'] !== $partyId) {
                throw new DomainException('Settlement party does not match parent trade document.');
            }

            $settledByDoc[$docKey] = ($settledByDoc[$docKey] ?? $zero)->plus($amount)->toScale(2);
        }

        $totalAmount = $zero;
        $totalSettled = $zero;
        $totalOutstanding = $zero;
        $activeDocs = 0;
        $reversedDocs = 0;
        /** @var array<int, array{party_id: int, party_code: string, party_name: string, document_count: int, reversed_count: int, amount: BigDecimal, settled: BigDecimal, outstanding: BigDecimal}> $byPartyMap */
        $byPartyMap = [];
        $documents = [];

        foreach ($docsByKey as $docKey => $doc) {
            $isReversed = isset($reversedSet[$doc['journal_entry_id']]);
            $settled = $settledByDoc[$docKey] ?? $zero;
            if ($isReversed && (! $settled->isZero() || ! $doc['credited']->isZero() || ! $doc['refunded']->isZero() || ! $doc['transfer']->isZero())) {
                throw new DomainException('Reversed trade document cannot retain non-reversed settlements.');
            }

            if ($isReversed) {
                $effectiveAmount = $zero;
                $settledAmount = $zero;
                $outstanding = $zero;
                $status = 'reversed';
                $reversedDocs++;
            } else {
                if ($settled->compareTo($doc['posted_amount']) > 0) {
                    throw new DomainException('Settled amount exceeds posted trade document balance.');
                }
                if ($doc['credited']->isNegative() || $doc['credited']->compareTo($doc['posted_amount']) > 0) {
                    throw new DomainException('Credit notes exceed the invoiced amount.');
                }
                $effectiveAmount = $doc['posted_amount']->minus($doc['credited']);
                if ($doc['refunded']->isNegative() || $doc['refunded']->compareTo($doc['credited']) > 0
                    || $doc['refunded']->compareTo($settled->minus($doc['transfer'])) > 0) {
                    throw new DomainException('Invalid refund on trade document.');
                }
                $settledAmount = $settled->minus($doc['refunded']);
                $outstanding = $effectiveAmount->minus($settledAmount)->plus($doc['transfer'])->toScale(2);
                $status = match (true) {
                    $outstanding->isNegative() => $docKeyField === 'bill_key' ? 'supplier_credit' : 'customer_credit',
                    $outstanding->isZero() && $doc['transfer']->isNegative() => 'settled_with_credit',
                    $outstanding->isZero() => $fullySettledStatus,
                    $doc['transfer']->isNegative() => 'partially_settled_with_credit',
                    $settledAmount->isZero() => 'unpaid',
                    default => $partiallySettledStatus,
                };
                $activeDocs++;
            }

            $totalAmount = $totalAmount->plus($effectiveAmount)->toScale(2);
            $totalSettled = $totalSettled->plus($settledAmount)->toScale(2);
            $totalOutstanding = $totalOutstanding->plus($outstanding)->toScale(2);

            $partyId = $doc['party_id'];
            if (! isset($byPartyMap[$partyId])) {
                $byPartyMap[$partyId] = [
                    'party_id' => $partyId,
                    'party_code' => $doc['party_code'],
                    'party_name' => $doc['party_name'],
                    'document_count' => 0,
                    'reversed_count' => 0,
                    'amount' => $zero,
                    'settled' => $zero,
                    'outstanding' => $zero,
                ];
            }
            $byPartyMap[$partyId]['document_count']++;
            if ($isReversed) {
                $byPartyMap[$partyId]['reversed_count']++;
            }
            $byPartyMap[$partyId]['amount'] = $byPartyMap[$partyId]['amount']->plus($effectiveAmount)->toScale(2);
            $byPartyMap[$partyId]['settled'] = $byPartyMap[$partyId]['settled']->plus($settledAmount)->toScale(2);
            $byPartyMap[$partyId]['outstanding'] = $byPartyMap[$partyId]['outstanding']->plus($outstanding)->toScale(2);

            $documents[] = [
                'document_key' => $docKey,
                'party_id' => $partyId,
                'party_code' => $doc['party_code'],
                'party_name' => $doc['party_name'],
                'journal_entry_id' => $doc['journal_entry_id'],
                'posting_date' => $doc['posting_date'],
                'posted_amount_bdt' => (string) $doc['posted_amount'],
                ...($docKeyField === 'invoice_key' ? ['credit_movement_bdt' => (string) $doc['transfer'], 'credited_bdt' => (string) $doc['credited'], 'refunded_bdt' => (string) $doc['refunded']] : ['debited_bdt' => (string) $doc['credited'], 'refunded_bdt' => (string) $doc['refunded'], 'credit_movement_bdt' => (string) $doc['transfer']]),
                'effective_amount_bdt' => (string) $effectiveAmount,
                'settled_bdt' => (string) $settledAmount,
                'outstanding_bdt' => (string) $outstanding,
                'is_reversed' => $isReversed,
                'status' => $status,
            ];
        }

        usort(
            $documents,
            static fn (array $left, array $right): int => [
                $left['posting_date'],
                $left['journal_entry_id'],
                $left['document_key'],
            ] <=> [
                $right['posting_date'],
                $right['journal_entry_id'],
                $right['document_key'],
            ],
        );

        $byParty = [];
        foreach ($byPartyMap as $summary) {
            $byParty[] = [
                'party_id' => $summary['party_id'],
                'party_code' => $summary['party_code'],
                'party_name' => $summary['party_name'],
                'document_count' => $summary['document_count'],
                'reversed_count' => $summary['reversed_count'],
                'total_amount_bdt' => (string) $summary['amount'],
                'total_settled_bdt' => (string) $summary['settled'],
                'total_outstanding_bdt' => (string) $summary['outstanding'],
            ];
        }
        usort(
            $byParty,
            static fn (array $left, array $right): int => [$left['party_code'], $left['party_id']]
                <=> [$right['party_code'], $right['party_id']],
        );

        return [
            'register_kind' => $registerKind,
            'warehouse_id' => $warehouseId,
            'from_date' => $from,
            'to_date' => $to,
            'filter_party_id' => $filterPartyId,
            'total_documents' => count($documents),
            'active_documents' => $activeDocs,
            'reversed_documents' => $reversedDocs,
            'total_amount_bdt' => (string) $totalAmount,
            'total_settled_bdt' => (string) $totalSettled,
            'total_outstanding_bdt' => (string) $totalOutstanding,
            'by_party' => $byParty,
            'documents' => $documents,
        ];
    }

    /**
     * @param  list<string|int|float|null>  $cells
     */
    private static function formatCsvRow(array $cells): string
    {
        $encoded = [];
        foreach ($cells as $cell) {
            $value = $cell === null ? '' : (string) $cell;
            if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $value = "'".$value;
            }
            $encoded[] = '"'.str_replace('"', '""', $value).'"';
        }

        return implode(',', $encoded);
    }

    /**
     * @param  array<int, array{code: string, name: string}>  $partiesById
     * @return array{code: string, name: string}
     */
    private static function requireParty(array $partiesById, int $partyId): array
    {
        if (! isset($partiesById[$partyId])) {
            throw new DomainException('Missing party metadata for trade register document.');
        }

        return $partiesById[$partyId];
    }

    private static function requireUuid(mixed $value, string $message): string
    {
        if (! is_string($value) || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $value) !== 1) {
            throw new DomainException($message);
        }

        return $value;
    }

    private static function positiveInt(mixed $value, string $message): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException($message);
        }

        return $id;
    }
}
