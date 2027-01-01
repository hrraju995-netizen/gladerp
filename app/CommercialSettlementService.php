<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Brick\Math\BigDecimal;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Commercial Bill/Invoice Charge Determination (Discount, VAT, +/- AIT, Freight,
 * Other Charges), itemized GL posting, and Q35 Sales Delivery Release Eligibility service.
 */
final class CommercialSettlementService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?CommercialChargePostingAuthorization $postingAuthorization = null,
        private ?FinancialPostingAuthorization $finance = null,
    ) {}

    /**
     * @return array{
     *     bill_key: string,
     *     payable_bdt: string,
     *     gross_document_bdt: string,
     *     net_settlement_bdt: string,
     *     replayed: bool
     * }
     */
    public function determineItemizedSupplierBillPayable(
        Request $request,
        string $billKey,
        string $discountBdt,
        string $vatTaxBdt,
        string $aitSign,
        string $aitBdt,
        string $freightBdt,
        string $freightTreatment,
        string $otherChargesBdt,
        string $printedTotalBdt,
        string $printedTotalBasis = 'net_settlement',
    ): array {
        $this->authorizeGateOnly($request, 'purchase.bills.determine_charges');
        $this->requireUuid($billKey);

        return $this->inTransaction(
            $request,
            'purchase.bills.determine_charges',
            'Itemized Supplier Bill payable could not be confirmed.',
            true,
            function (int $actor) use (
                $billKey,
                $discountBdt,
                $vatTaxBdt,
                $aitSign,
                $aitBdt,
                $freightBdt,
                $freightTreatment,
                $otherChargesBdt,
                $printedTotalBdt,
                $printedTotalBasis,
            ): array {
                $draft = $this->connection->table('supplier_bill_drafts')->useWritePdo()
                    ->where('bill_key', $billKey)
                    ->lockForUpdate()
                    ->first(['supplier_id', 'warehouse_id', 'state', 'submitted_hash', 'goods_subtotal_bdt']);
                if ($draft === null || $draft->state !== 'approved' || ! is_string($draft->submitted_hash ?? null)) {
                    throw new DomainException('An approved Supplier Bill is required before charge determination.');
                }

                $supplierId = $this->identity($draft->supplier_id);
                $warehouseId = $this->identity($draft->warehouse_id);
                $this->requireWarehouseAndParty($actor, $warehouseId, 'suppliers', $supplierId);

                $breakdown = CommercialChargeBreakdown::evaluate(
                    'supplier_bill',
                    (string) $draft->goods_subtotal_bdt,
                    $discountBdt,
                    $vatTaxBdt,
                    $aitSign,
                    $aitBdt,
                    $freightBdt,
                    $otherChargesBdt,
                    $printedTotalBdt,
                    $printedTotalBasis,
                    $freightTreatment,
                );

                $existing = $this->connection->table('supplier_bill_payables')->useWritePdo()
                    ->where('bill_key', $billKey)
                    ->lockForUpdate()
                    ->first([
                        'approved_bill_hash',
                        'goods_subtotal_bdt',
                        'discount_bdt',
                        'vat_tax_bdt',
                        'ait_sign',
                        'ait_bdt',
                        'freight_bdt',
                        'freight_treatment',
                        'other_charges_bdt',
                        'printed_total_bdt',
                        'printed_total_basis',
                        'payable_bdt',
                    ]);
                if ($existing !== null) {
                    if (hash_equals((string) ($existing->approved_bill_hash ?? ''), $draft->submitted_hash)
                        && (string) $existing->payable_bdt === $breakdown->netSettlementBdt
                        && (string) $existing->discount_bdt === $breakdown->discountBdt
                        && (string) $existing->vat_tax_bdt === $breakdown->vatTaxBdt
                        && (string) $existing->ait_sign === $breakdown->aitSign
                        && (string) $existing->ait_bdt === $breakdown->aitBdt
                        && (string) $existing->freight_bdt === $breakdown->freightBdt
                        && (string) $existing->freight_treatment === $breakdown->freightTreatment
                        && (string) $existing->other_charges_bdt === $breakdown->otherChargesBdt
                        && (string) $existing->printed_total_basis === $breakdown->printedTotalBasis) {
                        return [
                            'bill_key' => $billKey,
                            'payable_bdt' => $breakdown->netSettlementBdt,
                            'gross_document_bdt' => $breakdown->grossDocumentBdt,
                            'net_settlement_bdt' => $breakdown->netSettlementBdt,
                            'replayed' => true,
                        ];
                    }

                    throw new DomainException('Supplier Bill payable already determined with different figures.');
                }

                if (! $this->connection->table('supplier_bill_payables')->insert([
                    'bill_key' => $billKey,
                    'supplier_id' => $supplierId,
                    'warehouse_id' => $warehouseId,
                    'determined_by' => $actor,
                    'approved_bill_hash' => $draft->submitted_hash,
                    ...$breakdown->supplierPayableFields(),
                    'determined_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Supplier Bill itemized payable insert failed.');
                }

                return [
                    'bill_key' => $billKey,
                    'payable_bdt' => $breakdown->netSettlementBdt,
                    'gross_document_bdt' => $breakdown->grossDocumentBdt,
                    'net_settlement_bdt' => $breakdown->netSettlementBdt,
                    'replayed' => false,
                ];
            },
        );
    }

    private function lockedCorrectedBill(string $billKey, int $actor): array
    {
        $draft = $this->connection->table('supplier_bill_drafts')->useWritePdo()->where('bill_key', $billKey)
            ->where('state', 'approved')->whereNotNull('correction_charges')->lockForUpdate()->first(['supplier_id', 'warehouse_id', 'actor_id']);
        if (! $draft) {
            throw new DomainException('Reapproved corrected bill not found.');
        }
        $supplier = $this->identity($draft->supplier_id);
        $warehouse = $this->identity($draft->warehouse_id);
        $this->requireWarehouseAndParty($actor, $warehouse, 'suppliers', $supplier);

        return (new TradeFulfilmentDraftService($this->connection, $this->gate))
            ->verifiedCorrectedBill($billKey, $supplier, $warehouse, $this->identity($draft->actor_id));
    }

    /** @return array{bill:array,posting:?object} */
    public function reviewCorrectedBill(Request $request, string $billKey): array
    {
        $this->requireUuid($billKey);

        return $this->inTransaction($request, 'purchase.bills.post_itemized', 'Corrected bill review unavailable.', false,
            function (int $actor) use ($billKey): array {
                $bill = $this->lockedCorrectedBill($billKey, $actor);
                $posting = $this->connection->table('supplier_bill_postings as p')->useWritePdo()
                    ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'p.journal_entry_id')
                    ->where('p.bill_key', $billKey)->first(['p.journal_entry_id', 'p.posting_date', 'undo.id as reversal_id', 'undo.posting_date as reversal_date', 'undo.reversal_reason']);

                return ['bill' => $bill, 'posting' => $posting];
            });
    }

    private function supplierPostingHash(?string $reviewHash, string $billKey, string $entryKey, int $supplierId,
        int $warehouseId, string $date, bool $separateDiscount, CommercialChargeBreakdown $charges, array $lines): string
    {
        return hash('sha256', json_encode([
            'itemized_supplier_bill_posting', ...($reviewHash !== null ? [$reviewHash] : []),
            $billKey, $entryKey, $supplierId, $warehouseId, $date, $separateDiscount, $charges->snapshot(), $lines,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{reversal_id:int,replayed:bool} */
    public function reverseCorrectedBill(Request $request, string $billKey, int $journalId, string $reviewHash,
        string $entryKey, string $date, string $reason): array
    {
        $this->requireUuid($billKey, $entryKey);
        $date = SupplierPaymentDocument::validateCalendarDate($date);
        $reason = trim($reason);
        if (! $this->finance || $journalId < 1 || ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('A valid reversal reason and posting authorization are required.');
        }

        return $this->inTransaction($request, 'accounting.journals.reverse', 'Reversal not confirmed. Review the original journal before retrying.', false,
            function (int $actor) use ($request, $billKey, $journalId, $reviewHash, $entryKey, $date, $reason): array {
                $this->authorizeGateOnly($request, 'purchase.bills.post_itemized');
                $this->assertPostingDateOpen($date);
                $bill = $this->lockedCorrectedBill($billKey, $actor);
                $posting = $this->connection->table('supplier_bill_postings')->useWritePdo()->where('bill_key', $billKey)
                    ->where('journal_entry_id', $journalId)->lockForUpdate()->first();
                if (! $posting || ! hash_equals($bill['header']->submitted_hash, $reviewHash)
                    || (int) $posting->supplier_id !== $bill['supplier_id'] || (int) $posting->warehouse_id !== $bill['warehouse_id']
                    || $posting->payable_bdt !== $bill['correction']->netSettlementBdt || $date < $posting->posting_date) {
                    throw new DomainException('Check the approved bill, posting and reversal date.');
                }
                $row = $this->connection->table('journal_entries')->useWritePdo()->where('id', $journalId)
                    ->where('kind', 'posting')->where('source_type', 'supplier_bill')->where('source_id', $billKey)
                    ->where('posting_date', $posting->posting_date)->where('posted_by', $posting->posted_by)->lockForUpdate()->first();
                if (! $row) {
                    throw new DomainException('Original supplier journal is missing.');
                }
                $writer = new SalesJournalWriter($this->connection);
                $original = $writer->original($row);
                $lines = array_map(static function (array $line): array {
                    unset($line['line_number']);

                    return $line;
                }, $original->lines);
                $ap = $lines[array_key_last($lines)];
                if ($ap['bill_key'] !== $billKey || $ap['supplier_id'] !== $bill['supplier_id'] || $ap['side'] !== 'credit'
                    || $ap['account_id'] !== (int) $posting->payable_account_id || $ap['amount_bdt'] !== $posting->payable_bdt
                    || $lines[0]['account_id'] !== (int) $posting->debit_account_id) {
                    throw new DomainException('Original payable control line mismatch.');
                }
                $matches = fn (bool $separate): bool => hash_equals($posting->posting_hash, $this->supplierPostingHash(
                    $reviewHash, $billKey, $original->entryKey, $bill['supplier_id'], $bill['warehouse_id'],
                    $original->postingDate, $separate, $bill['correction'], $lines));
                if (! $matches(false) && ! $matches(true)) {
                    throw new DomainException('The posted charge lines do not match the approved bill.');
                }

                $this->finance->authorizeJournalReversal($this->connection, $journalId, $actor, $date, $reason);
                $undo = $original->reverse($journalId + 1, $entryKey, $date, $actor, $reason);
                $existing = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('reverses_entry_id', $journalId)->lockForUpdate()->first();
                if ($existing) {
                    if ((int) $existing->posted_by !== $actor || ! hash_equals($existing->request_hash, $undo->fingerprint())) {
                        throw new DomainException('The bill has already been reversed.');
                    }

                    return ['reversal_id' => $this->identity($existing->id), 'replayed' => true];
                }
                if ($this->connection->table('journal_entry_lines as ap')->useWritePdo()
                    ->join('journal_entries as j', 'j.id', '=', 'ap.journal_entry_id')
                    ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'j.id')
                    ->where('ap.bill_key', $billKey)->where('j.kind', 'posting')->where('j.id', '<>', $journalId)
                    ->where(fn ($q) => $q->whereNull('undo.id')->orWhere('undo.posting_date', '>', $date))->first(['j.id'])) {
                    throw new DomainException('Reverse linked payments, returns and credit transactions before this date.');
                }

                return ['reversal_id' => $writer->insert($undo, now('UTC')), 'replayed' => false];
            });
    }

    /**
     * @return array{bill_key: string, journal_entry_id: string, payable_bdt: string, replayed: bool}
     */
    public function postItemizedSupplierBill(
        Request $request,
        string $billKey,
        string $entryKey,
        string $postingDate,
        bool $separateDiscountLedger = false,
        ?string $reviewHash = null,
    ): array {
        $this->authorizeGateOnly($request, 'purchase.bills.post_itemized');
        $this->requireUuid($billKey, $entryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null) {
            throw new DomainException('Itemized Supplier Bill GL posting is unavailable until CommercialChargePostingAuthorization is bound.');
        }

        return $this->inTransaction(
            $request,
            'purchase.bills.post_itemized',
            'Itemized Supplier Bill posting was not confirmed. Reconcile using the original entry key.',
            true,
            function (int $actor) use ($billKey, $entryKey, $normalizedDate, $separateDiscountLedger, $reviewHash): array {
                $this->assertPostingDateOpen($normalizedDate);
                $draft = $this->connection->table('supplier_bill_drafts')->useWritePdo()
                    ->where('bill_key', $billKey)
                    ->lockForUpdate()
                    ->first(['supplier_id', 'warehouse_id', 'state', 'submitted_hash', 'actor_id', 'correction_charges']);
                if ($draft === null || $draft->state !== 'approved' || ! is_string($draft->submitted_hash ?? null)) {
                    throw new DomainException('An approved Supplier Bill is required before posting.');
                }

                $supplierId = $this->identity($draft->supplier_id);
                $warehouseId = $this->identity($draft->warehouse_id);
                $this->requireWarehouseAndParty($actor, $warehouseId, 'suppliers', $supplierId);

                $corrected = isset($draft->correction_charges);
                if ($corrected !== ($reviewHash !== null) || ($corrected && ! hash_equals($draft->submitted_hash, $reviewHash))) {
                    throw new DomainException('Review the current corrected Supplier Bill before posting.');
                }
                if ($corrected) {
                    $saved = (new TradeFulfilmentDraftService($this->connection, $this->gate))
                        ->verifiedCorrectedBill($billKey, $supplierId, $warehouseId, $this->identity($draft->actor_id));
                }

                $payable = $this->connection->table('supplier_bill_payables')->useWritePdo()
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('supplier_bill_draft_receipts as link')
                        ->join('goods_receipt_reversals as cancelled', 'cancelled.receipt_key', '=', 'link.receipt_key')
                        ->whereColumn('link.bill_key', 'supplier_bill_payables.bill_key'))
                    ->where('bill_key', $billKey)
                    ->where('supplier_id', $supplierId)
                    ->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()
                    ->first([
                        'approved_bill_hash',
                        'goods_subtotal_bdt',
                        'discount_bdt',
                        'vat_tax_bdt',
                        'ait_sign',
                        'ait_bdt',
                        'freight_bdt',
                        'freight_treatment',
                        'other_charges_bdt',
                        'printed_total_bdt',
                        'printed_total_basis',
                        'payable_bdt',
                    ]);
                if ($payable === null || ! hash_equals((string) ($payable->approved_bill_hash ?? ''), $draft->submitted_hash)) {
                    throw new DomainException('A finalized Supplier Bill payable record is required.');
                }

                $breakdown = CommercialChargeBreakdown::evaluate(
                    'supplier_bill',
                    (string) $payable->goods_subtotal_bdt,
                    (string) $payable->discount_bdt,
                    (string) $payable->vat_tax_bdt,
                    (string) $payable->ait_sign,
                    (string) $payable->ait_bdt,
                    (string) $payable->freight_bdt,
                    (string) $payable->other_charges_bdt,
                    (string) $payable->printed_total_bdt,
                    (string) $payable->printed_total_basis,
                    (string) $payable->freight_treatment,
                );
                if (($corrected && $saved['correction']->snapshot() !== $breakdown->snapshot())
                    || $breakdown->netSettlementBdt !== (string) $payable->payable_bdt) {
                    throw new DomainException('Stored Supplier Bill payable mismatch.');
                }

                $accounts = $this->postingAuthorization->resolveItemizedSupplierBillAccounts(
                    $this->connection,
                    $billKey,
                    $breakdown,
                    $actor,
                    $normalizedDate,
                );
                $rawLines = $breakdown->buildJournalLines($accounts, $supplierId, $billKey, $separateDiscountLedger);
                $debitAccountId = $this->identity($accounts['debit_account_id'] ?? null);
                $payableAccountId = $this->identity($accounts['payable_account_id'] ?? null);

                $postingHash = $this->supplierPostingHash($reviewHash, $billKey, $entryKey, $supplierId, $warehouseId,
                    $normalizedDate, $separateDiscountLedger, $breakdown, $rawLines);

                $existing = $this->connection->table('supplier_bill_postings')->useWritePdo()
                    ->where('bill_key', $billKey)
                    ->lockForUpdate()
                    ->first(['journal_entry_id', 'posting_hash', 'payable_bdt']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Supplier Bill is already posted with different details.');
                    }
                    $existingJournalId = $this->identity($existing->journal_entry_id);
                    if ($existing->payable_bdt !== $breakdown->netSettlementBdt || $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingJournalId)->sharedLock()->exists()) {
                        throw new DomainException('The posted Supplier Bill has been reversed or differs from the payable.');
                    }

                    return [
                        'bill_key' => $billKey,
                        'journal_entry_id' => (string) $existingJournalId,
                        'payable_bdt' => SupplierPaymentDocument::normalizeAmount($existing->payable_bdt),
                        'replayed' => true,
                    ];
                }

                $journal = PostedJournalEntry::posting(1, $entryKey, 'supplier_bill', $billKey, $normalizedDate, $actor, $rawLines);
                $journalId = (new SalesJournalWriter($this->connection))->insert($journal, now('UTC'));

                if (! $this->connection->table('supplier_bill_postings')->insert([
                    'bill_key' => $billKey,
                    'supplier_id' => $supplierId,
                    'warehouse_id' => $warehouseId,
                    'journal_entry_id' => $journalId,
                    'debit_account_id' => $debitAccountId,
                    'payable_account_id' => $payableAccountId,
                    'payable_bdt' => $breakdown->netSettlementBdt,
                    'posting_date' => $normalizedDate,
                    'posting_hash' => $postingHash,
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Itemized Supplier Bill posting insert failed.');
                }

                return [
                    'bill_key' => $billKey,
                    'journal_entry_id' => (string) $journalId,
                    'payable_bdt' => $breakdown->netSettlementBdt,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @return array{
     *     invoice_key: string,
     *     receivable_bdt: string,
     *     gross_document_bdt: string,
     *     net_settlement_bdt: string,
     *     replayed: bool
     * }
     */
    public function determineItemizedSalesInvoiceReceivable(
        Request $request,
        string $invoiceKey,
        string $discountBdt,
        string $vatTaxBdt,
        string $aitSign,
        string $aitBdt,
        string $freightBdt,
        string $freightTreatment,
        string $otherChargesBdt,
        string $printedTotalBdt,
        string $printedTotalBasis = 'net_settlement',
    ): array {
        $this->authorizeGateOnly($request, 'sales.invoices.determine_charges');
        $this->requireUuid($invoiceKey);

        return $this->inTransaction(
            $request,
            'sales.invoices.determine_charges',
            'Itemized Sales Invoice receivable could not be confirmed.',
            true,
            function (int $actor) use (
                $invoiceKey,
                $discountBdt,
                $vatTaxBdt,
                $aitSign,
                $aitBdt,
                $freightBdt,
                $freightTreatment,
                $otherChargesBdt,
                $printedTotalBdt,
                $printedTotalBasis,
            ): array {
                $draft = $this->connection->table('sales_invoice_drafts')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)
                    ->lockForUpdate()
                    ->first(['customer_id', 'warehouse_id', 'state', 'approved_content_hash', 'goods_subtotal_bdt']);
                if ($draft === null || $draft->state !== 'approved' || ! is_string($draft->approved_content_hash ?? null)) {
                    throw new DomainException('An approved Sales Invoice is required before charge determination.');
                }

                $customerId = $this->identity($draft->customer_id);
                $warehouseId = $this->identity($draft->warehouse_id);
                $this->requireWarehouseAndParty($actor, $warehouseId, 'customers', $customerId);

                $breakdown = CommercialChargeBreakdown::evaluate(
                    'sales_invoice',
                    (string) $draft->goods_subtotal_bdt,
                    $discountBdt,
                    $vatTaxBdt,
                    $aitSign,
                    $aitBdt,
                    $freightBdt,
                    $otherChargesBdt,
                    $printedTotalBdt,
                    $printedTotalBasis,
                    $freightTreatment,
                );

                $existing = $this->connection->table('sales_invoice_receivables')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)
                    ->lockForUpdate()
                    ->first([
                        'approved_invoice_hash',
                        'goods_subtotal_bdt',
                        'discount_bdt',
                        'vat_tax_bdt',
                        'ait_sign',
                        'ait_bdt',
                        'freight_bdt',
                        'freight_treatment',
                        'other_charges_bdt',
                        'printed_total_basis',
                        'receivable_bdt',
                    ]);
                if ($existing !== null) {
                    if (hash_equals((string) ($existing->approved_invoice_hash ?? ''), $draft->approved_content_hash)
                        && (string) $existing->receivable_bdt === $breakdown->netSettlementBdt
                        && (string) $existing->discount_bdt === $breakdown->discountBdt
                        && (string) $existing->vat_tax_bdt === $breakdown->vatTaxBdt
                        && (string) $existing->ait_sign === $breakdown->aitSign
                        && (string) $existing->ait_bdt === $breakdown->aitBdt
                        && (string) $existing->freight_bdt === $breakdown->freightBdt
                        && (string) $existing->freight_treatment === $breakdown->freightTreatment
                        && (string) $existing->other_charges_bdt === $breakdown->otherChargesBdt
                        && (string) $existing->printed_total_basis === $breakdown->printedTotalBasis) {
                        return [
                            'invoice_key' => $invoiceKey,
                            'receivable_bdt' => $breakdown->netSettlementBdt,
                            'gross_document_bdt' => $breakdown->grossDocumentBdt,
                            'net_settlement_bdt' => $breakdown->netSettlementBdt,
                            'replayed' => true,
                        ];
                    }

                    throw new DomainException('Sales Invoice receivable already determined with different figures.');
                }

                if (! $this->connection->table('sales_invoice_receivables')->insert([
                    'invoice_key' => $invoiceKey,
                    'customer_id' => $customerId,
                    'warehouse_id' => $warehouseId,
                    'determined_by' => $actor,
                    'approved_invoice_hash' => $draft->approved_content_hash,
                    'goods_subtotal_bdt' => $breakdown->goodsSubtotalBdt,
                    'printed_total_bdt' => $breakdown->printedTotalBdt,
                    'receivable_bdt' => $breakdown->netSettlementBdt,
                    'no_discount_confirmed' => $breakdown->discountBdt === '0.00',
                    'no_vat_tax_confirmed' => $breakdown->vatTaxBdt === '0.00',
                    'no_ait_confirmed' => $breakdown->aitSign === 'none',
                    'no_freight_confirmed' => $breakdown->freightTreatment === 'none',
                    'no_other_charges_confirmed' => $breakdown->otherChargesBdt === '0.00',
                    'discount_bdt' => $breakdown->discountBdt,
                    'vat_tax_bdt' => $breakdown->vatTaxBdt,
                    'ait_sign' => $breakdown->aitSign,
                    'ait_bdt' => $breakdown->aitBdt,
                    'freight_bdt' => $breakdown->freightBdt,
                    'freight_treatment' => $breakdown->freightTreatment,
                    'other_charges_bdt' => $breakdown->otherChargesBdt,
                    'printed_total_basis' => $breakdown->printedTotalBasis,
                    'determined_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Sales Invoice itemized receivable insert failed.');
                }

                return [
                    'invoice_key' => $invoiceKey,
                    'receivable_bdt' => $breakdown->netSettlementBdt,
                    'gross_document_bdt' => $breakdown->grossDocumentBdt,
                    'net_settlement_bdt' => $breakdown->netSettlementBdt,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @return array{invoice_key: string, journal_entry_id: string, receivable_bdt: string, replayed: bool}
     */
    public function postItemizedSalesInvoice(
        Request $request,
        string $invoiceKey,
        string $entryKey,
        string $postingDate,
        bool $separateDiscountLedger = false,
    ): array {
        $this->authorizeGateOnly($request, 'sales.invoices.post_itemized');
        $this->requireUuid($invoiceKey, $entryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null) {
            throw new DomainException('Itemized Sales Invoice GL posting is unavailable until CommercialChargePostingAuthorization is bound.');
        }

        return $this->inTransaction(
            $request,
            'sales.invoices.post_itemized',
            'Itemized Sales Invoice posting was not confirmed. Reconcile using the original entry key.',
            true,
            function (int $actor) use ($invoiceKey, $entryKey, $normalizedDate, $separateDiscountLedger): array {
                $this->assertPostingDateOpen($normalizedDate);
                $draft = $this->connection->table('sales_invoice_drafts')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)
                    ->lockForUpdate()
                    ->first(['customer_id', 'warehouse_id', 'state', 'approved_content_hash']);
                if ($draft === null || $draft->state !== 'approved' || ! is_string($draft->approved_content_hash ?? null)) {
                    throw new DomainException('An approved Sales Invoice is required before posting.');
                }

                $customerId = $this->identity($draft->customer_id);
                $warehouseId = $this->identity($draft->warehouse_id);
                $this->requireWarehouseAndParty($actor, $warehouseId, 'customers', $customerId);

                $receivable = $this->connection->table('sales_invoice_receivables')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)
                    ->where('customer_id', $customerId)
                    ->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()
                    ->first([
                        'approved_invoice_hash',
                        'goods_subtotal_bdt',
                        'discount_bdt',
                        'vat_tax_bdt',
                        'ait_sign',
                        'ait_bdt',
                        'freight_bdt',
                        'freight_treatment',
                        'other_charges_bdt',
                        'printed_total_bdt',
                        'printed_total_basis',
                        'receivable_bdt',
                    ]);
                if ($receivable === null || ! hash_equals((string) ($receivable->approved_invoice_hash ?? ''), $draft->approved_content_hash)) {
                    throw new DomainException('A finalized Sales Invoice receivable record is required.');
                }

                $breakdown = CommercialChargeBreakdown::evaluate(
                    'sales_invoice',
                    (string) $receivable->goods_subtotal_bdt,
                    (string) $receivable->discount_bdt,
                    (string) $receivable->vat_tax_bdt,
                    (string) $receivable->ait_sign,
                    (string) $receivable->ait_bdt,
                    (string) $receivable->freight_bdt,
                    (string) $receivable->other_charges_bdt,
                    (string) $receivable->printed_total_bdt,
                    (string) $receivable->printed_total_basis,
                    (string) $receivable->freight_treatment,
                );
                if ($breakdown->netSettlementBdt !== (string) $receivable->receivable_bdt) {
                    throw new DomainException('Stored Sales Invoice receivable mismatch.');
                }

                $accounts = $this->postingAuthorization->resolveItemizedSalesInvoiceAccounts(
                    $this->connection,
                    $invoiceKey,
                    $breakdown,
                    $actor,
                    $normalizedDate,
                );
                $rawLines = $breakdown->buildJournalLines($accounts, $customerId, $invoiceKey, $separateDiscountLedger);
                $receivableAccountId = $this->identity($accounts['receivable_account_id'] ?? null);
                $creditAccountId = $this->identity($accounts['credit_account_id'] ?? null);

                $postingHash = hash('sha256', json_encode([
                    'itemized_sales_invoice_posting',
                    $invoiceKey,
                    $entryKey,
                    $customerId,
                    $warehouseId,
                    $normalizedDate,
                    $separateDiscountLedger,
                    $breakdown->snapshot(),
                    $rawLines,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('sales_invoice_postings')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)
                    ->lockForUpdate()
                    ->first(['journal_entry_id', 'posting_hash', 'receivable_bdt']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Sales Invoice is already posted with different details.');
                    }
                    $existingJournalId = $this->identity($existing->journal_entry_id);
                    if ($this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingJournalId)->sharedLock()->exists()) {
                        throw new DomainException('The posted Sales Invoice has been reversed.');
                    }

                    return [
                        'invoice_key' => $invoiceKey,
                        'journal_entry_id' => (string) $existingJournalId,
                        'receivable_bdt' => SupplierPaymentDocument::normalizeAmount($existing->receivable_bdt),
                        'replayed' => true,
                    ];
                }

                $journalId = $this->insertPostedJournalEntry(
                    $entryKey,
                    'sales_invoice',
                    $invoiceKey,
                    $normalizedDate,
                    $actor,
                    $rawLines,
                );

                if (! $this->connection->table('sales_invoice_postings')->insert([
                    'invoice_key' => $invoiceKey,
                    'customer_id' => $customerId,
                    'warehouse_id' => $warehouseId,
                    'journal_entry_id' => $journalId,
                    'receivable_account_id' => $receivableAccountId,
                    'credit_account_id' => $creditAccountId,
                    'receivable_bdt' => $breakdown->netSettlementBdt,
                    'posting_date' => $normalizedDate,
                    'posting_hash' => $postingHash,
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Itemized Sales Invoice posting insert failed.');
                }

                return [
                    'invoice_key' => $invoiceKey,
                    'journal_entry_id' => (string) $journalId,
                    'receivable_bdt' => $breakdown->netSettlementBdt,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function configureDeliveryPaymentRule(
        Request $request,
        string $orderKey,
        string $orderCommercialValueBdt,
        string $minimumCollectionPercent,
        string $denominatorBasis,
        string $approvedCreditLimitBdt,
        int $approvedBy,
    ): array {
        $actor = $this->authorizeGateOnly($request, 'sales.deliveries.eligibility.manage');
        $this->requireUuid($orderKey);
        if ($approvedBy < 1 || $approvedBy === $actor) {
            throw new DomainException('Delivery payment rule requires a distinct approver.');
        }

        $previewRule = [
            'order_commercial_value_bdt' => $orderCommercialValueBdt,
            'minimum_collection_percent' => $minimumCollectionPercent,
            'denominator_basis' => $denominatorBasis,
            'approved_credit_limit_bdt' => $approvedCreditLimitBdt,
        ];
        $validatedPreview = SalesDeliveryEligibilityEvaluator::evaluate(
            $previewRule,
            '0.00',
            '0.01',
            [],
            '00000000-0000-4000-8000-000000000001',
            1,
        );

        return $this->inTransaction(
            $request,
            'sales.deliveries.eligibility.manage',
            'Sales delivery payment rule was not confirmed.',
            true,
            function (int $confirmedActor) use ($orderKey, $validatedPreview, $approvedBy): array {
                $order = $this->connection->table('trade_order_documents')->useWritePdo()
                    ->where('order_key', $orderKey)
                    ->where('kind', TradeOrderKind::Sales->value)
                    ->lockForUpdate()
                    ->first(['warehouse_id', 'state']);
                if ($order === null || $order->state !== OrderApprovalState::Approved->value) {
                    throw new DomainException('An approved Sales Order is required before setting delivery payment rules.');
                }
                $warehouseId = $this->identity($order->warehouse_id);
                if (! $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $confirmedActor)
                    ->where('warehouse_id', $warehouseId)
                    ->sharedLock()
                    ->exists()) {
                    throw new DomainException('Assigned warehouse access required for Sales Order payment rule.');
                }
                if (! $this->connection->table('users')->useWritePdo()
                    ->where('id', $approvedBy)
                    ->where('account_state', AccountState::Active->value)
                    ->sharedLock()
                    ->exists()) {
                    throw new DomainException('Rule approver account is inactive or missing.');
                }

                $hash = hash('sha256', json_encode([
                    $orderKey,
                    $validatedPreview['order_commercial_value_bdt'],
                    $validatedPreview['minimum_collection_percent'],
                    $validatedPreview['denominator_basis'],
                    $validatedPreview['approved_credit_limit_bdt'],
                    $confirmedActor,
                    $approvedBy,
                ], JSON_THROW_ON_ERROR));

                $now = now('UTC');
                $existing = $this->connection->table('sales_order_delivery_payment_rules')->useWritePdo()
                    ->where('order_key', $orderKey)
                    ->lockForUpdate()
                    ->first(['version', 'content_hash']);

                if ($existing !== null) {
                    if (is_string($existing->content_hash ?? null) && hash_equals($existing->content_hash, $hash)) {
                        return [
                            'order_key' => $orderKey,
                            'version' => $this->identity($existing->version),
                            'order_commercial_value_bdt' => $validatedPreview['order_commercial_value_bdt'],
                            'minimum_collection_percent' => $validatedPreview['minimum_collection_percent'],
                            'denominator_basis' => $validatedPreview['denominator_basis'],
                            'approved_credit_limit_bdt' => $validatedPreview['approved_credit_limit_bdt'],
                            'replayed' => true,
                        ];
                    }

                    $nextVersion = $this->identity($existing->version) + 1;
                    if ($this->connection->table('sales_order_delivery_payment_rules')
                        ->where('order_key', $orderKey)
                        ->where('version', $this->identity($existing->version))
                        ->update([
                            'order_commercial_value_bdt' => $validatedPreview['order_commercial_value_bdt'],
                            'minimum_collection_percent' => $validatedPreview['minimum_collection_percent'],
                            'denominator_basis' => $validatedPreview['denominator_basis'],
                            'approved_credit_limit_bdt' => $validatedPreview['approved_credit_limit_bdt'],
                            'version' => $nextVersion,
                            'configured_by' => $confirmedActor,
                            'approved_by' => $approvedBy,
                            'content_hash' => $hash,
                            'updated_at' => $now,
                        ]) !== 1) {
                        throw new RuntimeException('Delivery payment rule update conflict.');
                    }

                    return [
                        'order_key' => $orderKey,
                        'version' => $nextVersion,
                        'order_commercial_value_bdt' => $validatedPreview['order_commercial_value_bdt'],
                        'minimum_collection_percent' => $validatedPreview['minimum_collection_percent'],
                        'denominator_basis' => $validatedPreview['denominator_basis'],
                        'approved_credit_limit_bdt' => $validatedPreview['approved_credit_limit_bdt'],
                        'replayed' => false,
                    ];
                }

                if (! $this->connection->table('sales_order_delivery_payment_rules')->insert([
                    'order_key' => $orderKey,
                    'order_commercial_value_bdt' => $validatedPreview['order_commercial_value_bdt'],
                    'minimum_collection_percent' => $validatedPreview['minimum_collection_percent'],
                    'denominator_basis' => $validatedPreview['denominator_basis'],
                    'approved_credit_limit_bdt' => $validatedPreview['approved_credit_limit_bdt'],
                    'version' => 1,
                    'configured_by' => $confirmedActor,
                    'approved_by' => $approvedBy,
                    'content_hash' => $hash,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])) {
                    throw new RuntimeException('Delivery payment rule insert failed.');
                }

                return [
                    'order_key' => $orderKey,
                    'version' => 1,
                    'order_commercial_value_bdt' => $validatedPreview['order_commercial_value_bdt'],
                    'minimum_collection_percent' => $validatedPreview['minimum_collection_percent'],
                    'denominator_basis' => $validatedPreview['denominator_basis'],
                    'approved_credit_limit_bdt' => $validatedPreview['approved_credit_limit_bdt'],
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function approveDeliveryEligibilityOverride(
        Request $request,
        string $overrideKey,
        string $deliveryKey,
        int $expectedDeliveryVersion,
        string $maxShortfallBdt,
        int $requestedBy,
        string $reason,
    ): array {
        $actor = $this->authorizeGateOnly($request, 'sales.deliveries.eligibility.override');
        $this->requireUuid($overrideKey, $deliveryKey);
        if ($expectedDeliveryVersion < 1 || $requestedBy < 1 || $requestedBy === $actor) {
            throw new DomainException('Delivery eligibility override requires distinct supervisor authorization.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid override reason.');
        }
        $normalizedShortfall = SupplierPaymentDocument::normalizeAmount($maxShortfallBdt);

        return $this->inTransaction(
            $request,
            'sales.deliveries.eligibility.override',
            'Delivery eligibility override was not confirmed.',
            true,
            function (int $confirmedActor) use (
                $overrideKey,
                $deliveryKey,
                $expectedDeliveryVersion,
                $normalizedShortfall,
                $requestedBy,
                $reason,
            ): array {
                $delivery = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
                    ->where('draft_key', $deliveryKey)
                    ->where('order_kind', TradeOrderKind::Sales->value)
                    ->lockForUpdate()
                    ->first(['warehouse_id', 'version', 'creator_id', 'last_editor_id', 'submitted_by', 'approved_by']);
                if ($delivery === null || $this->identity($delivery->version) !== $expectedDeliveryVersion) {
                    throw new DomainException('Target Sales Delivery draft or version is unavailable.');
                }

                $warehouseId = $this->identity($delivery->warehouse_id);
                if (! $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $confirmedActor)
                    ->where('warehouse_id', $warehouseId)
                    ->sharedLock()
                    ->exists()) {
                    throw new DomainException('Assigned warehouse access required for delivery override.');
                }

                $participants = [
                    $this->identity($delivery->creator_id),
                    $this->identity($delivery->last_editor_id),
                    $delivery->submitted_by === null ? null : $this->identity($delivery->submitted_by),
                    $delivery->approved_by === null ? null : $this->identity($delivery->approved_by),
                ];
                if (in_array($confirmedActor, $participants, true)) {
                    throw new DomainException('Delivery participants cannot override collection eligibility.');
                }

                $trimmedReason = trim($reason);
                $hash = hash('sha256', json_encode([
                    $overrideKey,
                    $deliveryKey,
                    $expectedDeliveryVersion,
                    $normalizedShortfall,
                    $requestedBy,
                    $confirmedActor,
                    $trimmedReason,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('sales_delivery_eligibility_overrides')->useWritePdo()
                    ->where('delivery_key', $deliveryKey)
                    ->lockForUpdate()
                    ->first(['override_key', 'content_hash']);
                if ($existing !== null) {
                    if ($existing->override_key === $overrideKey
                        && is_string($existing->content_hash ?? null)
                        && hash_equals($existing->content_hash, $hash)) {
                        return [
                            'override_key' => $overrideKey,
                            'delivery_key' => $deliveryKey,
                            'delivery_version' => $expectedDeliveryVersion,
                            'max_shortfall_bdt' => $normalizedShortfall,
                            'replayed' => true,
                        ];
                    }

                    throw new DomainException('Delivery eligibility override already exists with different parameters.');
                }

                if (! $this->connection->table('sales_delivery_eligibility_overrides')->insert([
                    'override_key' => $overrideKey,
                    'delivery_key' => $deliveryKey,
                    'delivery_version' => $expectedDeliveryVersion,
                    'max_shortfall_bdt' => $normalizedShortfall,
                    'reason' => $trimmedReason,
                    'requested_by' => $requestedBy,
                    'approved_by' => $confirmedActor,
                    'content_hash' => $hash,
                    'approved_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Delivery eligibility override insert failed.');
                }

                return [
                    'override_key' => $overrideKey,
                    'delivery_key' => $deliveryKey,
                    'delivery_version' => $expectedDeliveryVersion,
                    'max_shortfall_bdt' => $normalizedShortfall,
                    'replayed' => false,
                ];
            },
        );
    }

    /** @return array{order_key: string, collection_key: string, journal_entry_id: string, amount_bdt: string, collection_date: string, replayed: bool} */
    public function recordSalesOrderAdvance(Request $request, string $orderKey, string $voucherKey): array
    {
        $this->authorizeGateOnly($request, 'sales.advances.record');
        $this->requireUuid($orderKey, $voucherKey);

        return $this->inTransaction(
            $request,
            'sales.advances.record',
            'Advance could not be confirmed. Retry with the same voucher.',
            true,
            function (int $actor) use ($orderKey, $voucherKey): array {
                $order = $this->connection->table('trade_order_documents')->useWritePdo()
                    ->where('order_key', $orderKey)->where('kind', TradeOrderKind::Sales->value)
                    ->where('state', OrderApprovalState::Approved->value)
                    ->lockForUpdate()->first(['warehouse_id', 'customer_id']);
                if ($order === null) {
                    throw new DomainException('An approved Sales Order is required.');
                }
                $customerId = $this->identity($order->customer_id);
                $this->requireWarehouseAndParty($actor, $this->identity($order->warehouse_id), 'customers', $customerId);

                $voucher = $this->connection->table('cash_voucher_postings as p')->useWritePdo()
                    ->join('cash_voucher_drafts as d', 'd.voucher_key', '=', 'p.voucher_key')
                    ->join('journal_entries as j', 'j.id', '=', 'p.journal_entry_id')
                    ->join('ledger_accounts as cash', 'cash.id', '=', 'p.cash_bank_account_id')
                    ->where('p.voucher_key', $voucherKey)
                    ->where('p.kind', CashVoucherKind::CreditVoucher->value)
                    ->where('d.state', OrderApprovalState::Approved->value)
                    ->where('d.reference', 'SO-ADV:'.$orderKey)
                    ->where('j.kind', 'posting')->where('j.source_type', 'cash_voucher')
                    ->where('j.source_id', $voucherKey)
                    ->whereColumn('j.balanced_total_bdt', 'p.total_amount_bdt')
                    ->whereColumn('j.posting_date', 'p.posting_date')
                    ->where('p.posting_date', '<=', now('Asia/Dhaka')->toDateString())
                    ->whereIn('cash.code', [config('business.coa.cash_in_hand'), config('business.coa.cash_at_bank')])
                    ->lockForUpdate()->first(['p.journal_entry_id', 'p.total_amount_bdt', 'p.posting_date']);
                if ($voucher === null) {
                    throw new DomainException('Use a posted cash or bank Credit Voucher with this order’s advance reference.');
                }

                $entryId = $this->identity($voucher->journal_entry_id);
                $amount = SupplierPaymentDocument::normalizeAmount($voucher->total_amount_bdt);
                $date = SupplierPaymentDocument::validateCalendarDate($voucher->posting_date);
                $credit = $this->connection->table('journal_entry_lines as line')->useWritePdo()
                    ->join('ledger_accounts as account', 'account.id', '=', 'line.account_id')
                    ->where('line.journal_entry_id', $entryId)->where('line.side', 'credit')
                    ->where('account.classification', LedgerAccountClass::Liabilities->value)
                    ->where('account.code', config('business.coa.customer_advances'))
                    ->sum('line.amount_bdt');
                if (BigDecimal::of($credit)->compareTo($amount) !== 0) {
                    throw new DomainException('Credit the full voucher amount to customer advance liability.');
                }
                if ($this->connection->table('journal_entries')->where('reverses_entry_id', $entryId)->exists()
                    || $this->connection->table('customer_receipt_postings')->where('journal_entry_id', $entryId)->exists()) {
                    throw new DomainException('Reversed or invoice-allocated payments cannot be recorded as advances.');
                }

                $existing = $this->connection->table('sales_order_advance_collections')
                    ->where('journal_entry_id', $entryId)->orWhere('collection_key', $voucherKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ($existing->order_key !== $orderKey || $existing->collection_key !== $voucherKey
                        || $this->identity($existing->customer_id) !== $customerId
                        || $this->identity($existing->journal_entry_id) !== $entryId
                        || $existing->collection_date !== $date || $existing->amount_bdt !== $amount) {
                        throw new DomainException('The voucher conflicts with a recorded advance.');
                    }
                } elseif (! $this->connection->table('sales_order_advance_collections')->insert([
                    'collection_key' => $voucherKey,
                    'order_key' => $orderKey,
                    'customer_id' => $customerId,
                    'journal_entry_id' => $entryId,
                    'amount_bdt' => $amount,
                    'collection_date' => $date,
                    'recorded_by' => $actor,
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Advance insert failed.');
                }

                return [
                    'order_key' => $orderKey,
                    'collection_key' => $voucherKey,
                    'journal_entry_id' => (string) $entryId,
                    'amount_bdt' => $amount,
                    'collection_date' => $date,
                    'replayed' => $existing !== null,
                ];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateSalesDeliveryEligibility(
        Request $request,
        string $orderKey,
        string $deliveryKey,
        string $candidateDeliveryValueBdt,
        string $alreadyDeliveredValueBdt = '0.00',
    ): array {
        $this->authorizeGateOnly($request, 'sales.deliveries.eligibility.view');
        $this->requireUuid($orderKey, $deliveryKey);

        return $this->inTransaction(
            $request,
            'sales.deliveries.eligibility.view',
            'Sales delivery eligibility could not be verified.',
            true,
            function (int $actor) use ($orderKey, $deliveryKey, $candidateDeliveryValueBdt, $alreadyDeliveredValueBdt): array {
                $delivery = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
                    ->where('draft_key', $deliveryKey)
                    ->where('order_key', $orderKey)
                    ->where('order_kind', TradeOrderKind::Sales->value)
                    ->first(['warehouse_id', 'version', 'state']);
                if ($delivery === null) {
                    throw new DomainException('Sales Delivery draft not found for eligibility evaluation.');
                }

                $warehouseId = $this->identity($delivery->warehouse_id);
                if (! $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)
                    ->where('warehouse_id', $warehouseId)
                    ->sharedLock()
                    ->exists()) {
                    throw new DomainException('Assigned warehouse access required to check delivery eligibility.');
                }

                $ruleRow = $this->connection->table('sales_order_delivery_payment_rules')->useWritePdo()
                    ->where('order_key', $orderKey)
                    ->first([
                        'order_commercial_value_bdt',
                        'minimum_collection_percent',
                        'denominator_basis',
                        'approved_credit_limit_bdt',
                    ]);
                if ($ruleRow === null) {
                    throw new DomainException('No approved Sales Order delivery payment rule found.');
                }

                $advances = $this->connection->table('sales_order_advance_collections')->useWritePdo()
                    ->where('order_key', $orderKey)
                    ->get(['journal_entry_id', 'amount_bdt']);
                $receipts = $this->connection->table('customer_receipt_postings')->useWritePdo()
                    ->join('sales_invoice_drafts', 'sales_invoice_drafts.invoice_key', '=', 'customer_receipt_postings.invoice_key')
                    ->where('sales_invoice_drafts.order_key', $orderKey)
                    ->get(['customer_receipt_postings.journal_entry_id', 'customer_receipt_postings.amount_bdt']);

                $rawCollections = [...$advances->all(), ...$receipts->all()];
                $journalIds = [];
                foreach ($rawCollections as $row) {
                    $id = $this->identity($row->journal_entry_id);
                    if (isset($journalIds[$id])) {
                        throw new DomainException('Duplicate collection journal detected. Reconcile before delivery.');
                    }
                    $journalIds[$id] = $id;
                }

                $reversedLookup = [];
                if ($journalIds !== []) {
                    foreach ($this->connection->table('journal_entries')->useWritePdo()
                        ->whereIn('reverses_entry_id', $journalIds)
                        ->pluck('reverses_entry_id') as $reversedId) {
                        $reversedLookup[$this->identity($reversedId)] = true;
                    }
                }

                $collectionRecords = [];
                foreach ($rawCollections as $row) {
                    $entryId = $this->identity($row->journal_entry_id);
                    $collectionRecords[] = [
                        'amount_bdt' => SupplierPaymentDocument::normalizeAmount($row->amount_bdt),
                        'is_reversed' => isset($reversedLookup[$entryId]),
                    ];
                }

                $overrideRow = $this->connection->table('sales_delivery_eligibility_overrides')->useWritePdo()
                    ->where('delivery_key', $deliveryKey)
                    ->first(['delivery_key', 'delivery_version', 'max_shortfall_bdt', 'requested_by', 'approved_by', 'reason']);
                $override = $overrideRow === null ? null : [
                    'delivery_key' => $overrideRow->delivery_key,
                    'delivery_version' => $this->identity($overrideRow->delivery_version),
                    'max_shortfall_bdt' => SupplierPaymentDocument::normalizeAmount($overrideRow->max_shortfall_bdt),
                    'requested_by' => $this->identity($overrideRow->requested_by),
                    'approved_by' => $this->identity($overrideRow->approved_by),
                    'reason' => (string) $overrideRow->reason,
                ];

                $result = SalesDeliveryEligibilityEvaluator::evaluate(
                    [
                        'order_commercial_value_bdt' => SupplierPaymentDocument::normalizeAmount($ruleRow->order_commercial_value_bdt),
                        'minimum_collection_percent' => (string) BigDecimal::of($ruleRow->minimum_collection_percent)->toScale(2),
                        'denominator_basis' => $ruleRow->denominator_basis,
                        'approved_credit_limit_bdt' => (string) $ruleRow->approved_credit_limit_bdt,
                    ],
                    $alreadyDeliveredValueBdt,
                    $candidateDeliveryValueBdt,
                    $collectionRecords,
                    $deliveryKey,
                    $this->identity($delivery->version),
                    $override,
                );

                return [
                    'order_key' => $orderKey,
                    'delivery_key' => $deliveryKey,
                    'delivery_version' => $this->identity($delivery->version),
                    ...$result,
                ];
            },
        );
    }

    /**
     * @param  list<array{
     *     account_id: int,
     *     side: string,
     *     amount_bdt: string,
     *     supplier_id: ?int,
     *     bill_key: ?string,
     *     customer_id: ?int,
     *     invoice_key: ?string
     * }>  $rawLines
     */
    private function insertPostedJournalEntry(
        string $entryKey,
        string $sourceType,
        string $sourceId,
        string $postingDate,
        int $actor,
        array $rawLines,
    ): int {
        $balancedTotal = JournalBalance::balancedTotal(array_map(
            static fn (array $line): array => [
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount' => $line['amount_bdt'],
            ],
            $rawLines,
        ));

        $requestHash = hash('sha256', json_encode([
            $entryKey,
            $sourceType,
            $sourceId,
            $postingDate,
            $balancedTotal,
            $rawLines,
        ], JSON_THROW_ON_ERROR));

        $now = now('UTC');
        $journalId = $this->connection->table('journal_entries')->insertGetId([
            'entry_key' => $entryKey,
            'kind' => 'posting',
            'reverses_entry_id' => null,
            'reversal_reason' => null,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'posting_date' => $postingDate,
            'balanced_total_bdt' => $balancedTotal,
            'request_hash' => $requestHash,
            'posted_by' => $actor,
            'posted_at' => $now,
        ]);
        if (! is_int($journalId) || $journalId < 1) {
            throw new RuntimeException('Commercial posting journal header insert failed.');
        }

        $lineRows = [];
        foreach ($rawLines as $index => $line) {
            $lineRows[] = [
                'journal_entry_id' => $journalId,
                'line_number' => $index + 1,
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount_bdt' => $line['amount_bdt'],
                'supplier_id' => $line['supplier_id'],
                'bill_key' => $line['bill_key'],
                'customer_id' => $line['customer_id'],
                'invoice_key' => $line['invoice_key'],
            ];
        }

        if (! $this->connection->table('journal_entry_lines')->insert($lineRows)) {
            throw new RuntimeException('Commercial posting journal lines insert failed.');
        }

        return $journalId;
    }

    private function assertPostingDateOpen(string $postingDate): void
    {
        $locked = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $postingDate)
            ->where('end_date', '>=', $postingDate)
            ->sharedLock()
            ->exists();
        if ($locked) {
            throw new DomainException('Posting date falls within a locked fiscal period.');
        }
    }

    private function requireWarehouseAndParty(int $actor, int $warehouseId, string $partyTable, int $partyId): void
    {
        $assigned = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)
            ->where('warehouse_id', $warehouseId)
            ->sharedLock()
            ->exists();
        $warehouseActive = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)
            ->where('is_active', true)
            ->sharedLock()
            ->exists();
        $partyActive = $this->connection->table($partyTable)->useWritePdo()
            ->where('id', $partyId)
            ->where('is_active', true)
            ->sharedLock()
            ->exists();

        if (! $assigned || ! $warehouseActive || ! $partyActive) {
            throw new DomainException('Assigned warehouse and active party are required.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(
        Request $request,
        string $ability,
        string $failureMessage,
        bool $preAuthorizedGate,
        Closure $operation,
    ): mixed {
        $actor = $preAuthorizedGate
            ? $this->authorizeMfaOnly($request)
            : $this->authorize($request, $ability);

        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Commercial settlement requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Commercial settlement requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)
                    ->where('account_state', AccountState::Active->value)
                    ->sharedLock()
                    ->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Commercial settlement authorization changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (DomainException|AuthorizationException $error) {
            throw $error;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated commercial settlement actor required.');
        }

        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated commercial settlement actor required.');
        }

        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Commercial settlement requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);
        if (! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Commercial settlement requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$values): void
    {
        foreach ($values as $value) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $value) !== 1) {
                throw new DomainException('Invalid commercial settlement UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid commercial settlement identity.');
        }

        return $id;
    }
}
