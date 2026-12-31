<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Brick\Math\BigDecimal;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Unrouted Sales Invoice draft/review/receivable/GL posting, single-invoice Customer Receipt
 * draft/approval/posting, and Customer Receivable Statement/Aging service.
 */
final class CustomerSettlementService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?FinancialPostingAuthorization $postingAuthorization = null,
    ) {}

    /**
     * Create a Sales Invoice draft against a single posted Sales Delivery, bounded by
     * remaining uninvoiced delivered quantities on each line.
     *
     * @param  array<mixed>  $lines
     * @return array{
     *     invoice_key: string,
     *     delivery_key: string,
     *     goods_subtotal_bdt: string,
     *     unrounded_subtotal_bdt: string,
     *     remaining_by_line: array<string, string>,
     *     replayed: bool
     * }
     */
    public function createSalesInvoiceDraft(
        Request $request,
        string $invoiceKey,
        string $orderKey,
        string $deliveryKey,
        int $expectedDeliveryVersion,
        string $invoiceDate,
        array $lines,
    ): array {
        $this->requireUuid($invoiceKey, $orderKey, $deliveryKey);
        if ($expectedDeliveryVersion < 1 || $expectedDeliveryVersion > 2147483647) {
            throw new DomainException('Invalid Sales Delivery version.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($invoiceDate);

        return $this->inTransaction(
            $request,
            'sales.invoices.create',
            'Sales Invoice draft was not confirmed. Reconcile using the original invoice key.',
            function (int $actor) use ($invoiceKey, $orderKey, $deliveryKey, $expectedDeliveryVersion, $normalizedDate, $lines): array {
                [$customerId, $warehouseId, $deliveryLines] = $this->lockPostedDeliveryScope(
                    $actor,
                    $orderKey,
                    $deliveryKey,
                    $expectedDeliveryVersion,
                );
                $alreadyInvoiced = $this->activeInvoicedQuantitiesForDelivery($deliveryKey, $deliveryLines, $invoiceKey);

                $draft = SalesInvoiceDocument::draft(
                    $invoiceKey,
                    $deliveryKey,
                    $expectedDeliveryVersion,
                    $orderKey,
                    $customerId,
                    $warehouseId,
                    $normalizedDate,
                    $deliveryLines,
                    $alreadyInvoiced,
                    $lines,
                    $actor,
                );
                $remainingByLine = $draft->remainingDeliveryQuantities($deliveryLines, $alreadyInvoiced);

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('sales_invoice_drafts')->insertOrIgnore([
                    'invoice_key' => $draft->invoiceKey,
                    'delivery_key' => $draft->deliveryKey,
                    'delivery_version' => $draft->deliveryVersion,
                    'order_key' => $draft->orderKey,
                    'customer_id' => $draft->customerId,
                    'warehouse_id' => $draft->warehouseId,
                    'invoice_date' => $draft->invoiceDate,
                    'unrounded_subtotal_bdt' => $draft->unroundedSubtotalBdt,
                    'goods_subtotal_bdt' => $draft->goodsSubtotalBdt,
                    'creation_hash' => $draft->creationFingerprint,
                    'content_hash' => $draft->workflow->contentHash,
                    'approved_content_hash' => $draft->workflow->approvedContentHash,
                    'state' => $draft->workflow->state->value,
                    'version' => $draft->workflow->version,
                    'creator_id' => $draft->workflow->creatorId,
                    'last_editor_id' => $draft->workflow->lastEditorId,
                    'submitted_by' => $draft->workflow->submittedBy,
                    'approved_by' => $draft->workflow->approvedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $stored = $this->connection->table('sales_invoice_drafts')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)->lockForUpdate()->first();
                if ($stored === null
                    || $stored->delivery_key !== $deliveryKey
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Sales Invoice draft key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreInvoiceDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Sales Invoice replay requires reconciliation.');
                    }

                    return [
                        'invoice_key' => $invoiceKey,
                        'delivery_key' => $deliveryKey,
                        'goods_subtotal_bdt' => $restored->goodsSubtotalBdt,
                        'unrounded_subtotal_bdt' => $restored->unroundedSubtotalBdt,
                        'remaining_by_line' => $remainingByLine,
                        'replayed' => true,
                    ];
                }

                $lineRows = [];
                foreach ($draft->lines as $index => $line) {
                    $lineRows[] = [
                        'invoice_key' => $invoiceKey,
                        'position' => $index + 1,
                        'order_line_key' => $line['order_line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'unit_price_bdt' => $line['unit_price_bdt'],
                        'unrounded_amount_bdt' => $line['unrounded_amount_bdt'],
                    ];
                }
                if ($inserted !== 1
                    || ! $this->connection->table('sales_invoice_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('sales_invoice_events')->insert([
                        'invoice_key' => $invoiceKey,
                        'actor_id' => $actor,
                        'action' => 'created',
                        'reason' => null,
                        'after_version' => 1,
                        'before_values' => null,
                        'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Sales Invoice draft lines or audit failed.');
                }

                return [
                    'invoice_key' => $invoiceKey,
                    'delivery_key' => $deliveryKey,
                    'goods_subtotal_bdt' => $draft->goodsSubtotalBdt,
                    'unrounded_subtotal_bdt' => $draft->unroundedSubtotalBdt,
                    'remaining_by_line' => $remainingByLine,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  array<mixed>  $lines
     */
    public function reviseSalesInvoiceDraft(
        Request $request,
        string $invoiceKey,
        int $expectedVersion,
        string $invoiceDate,
        array $lines,
    ): SalesInvoiceDocument {
        $this->requireUuid($invoiceKey);
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid Sales Invoice revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($invoiceDate);

        return $this->inTransaction(
            $request,
            'sales.invoices.edit',
            'Sales Invoice revision was not confirmed. Check the invoice draft state before retrying.',
            function (int $actor) use ($invoiceKey, $expectedVersion, $normalizedDate, $lines): SalesInvoiceDocument {
                [$before, $deliveryLines] = $this->lockInvoiceDraftWithDelivery($actor, $invoiceKey);
                $this->requireUnfinalizedInvoice($invoiceKey);
                $alreadyInvoiced = $this->activeInvoicedQuantitiesForDelivery($before->deliveryKey, $deliveryLines, $invoiceKey);

                $after = $before->revise($actor, $expectedVersion, $normalizedDate, $deliveryLines, $alreadyInvoiced, $lines);
                if ($after === $before) {
                    return $before;
                }

                $now = now('UTC');
                $changed = $this->connection->table('sales_invoice_drafts')
                    ->where('invoice_key', $invoiceKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'invoice_date' => $after->invoiceDate,
                        'unrounded_subtotal_bdt' => $after->unroundedSubtotalBdt,
                        'goods_subtotal_bdt' => $after->goodsSubtotalBdt,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1
                    || $this->connection->table('sales_invoice_draft_lines')
                        ->where('invoice_key', $invoiceKey)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Sales Invoice draft revision update failed.');
                }

                $lineRows = [];
                foreach ($after->lines as $index => $line) {
                    $lineRows[] = [
                        'invoice_key' => $invoiceKey,
                        'position' => $index + 1,
                        'order_line_key' => $line['order_line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'unit_price_bdt' => $line['unit_price_bdt'],
                        'unrounded_amount_bdt' => $line['unrounded_amount_bdt'],
                    ];
                }
                if (! $this->connection->table('sales_invoice_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('sales_invoice_events')->insert([
                        'invoice_key' => $invoiceKey,
                        'actor_id' => $actor,
                        'action' => 'revised',
                        'reason' => null,
                        'after_version' => $after->workflow->version,
                        'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Sales Invoice line replacement or audit failed.');
                }

                return $after;
            },
        );
    }

    public function reviewSalesInvoiceDraft(
        Request $request,
        string $invoiceKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): SalesInvoiceDocument {
        $this->requireUuid($invoiceKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true) || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid Sales Invoice review request.');
        }

        return $this->inTransaction(
            $request,
            'sales.invoices.'.$action,
            'Sales Invoice review was not confirmed. Check the invoice draft state before retrying.',
            function (int $actor) use ($invoiceKey, $expectedVersion, $action, $reason): SalesInvoiceDocument {
                [$before, $deliveryLines] = $this->lockInvoiceDraftWithDelivery($actor, $invoiceKey);
                $this->requireUnfinalizedInvoice($invoiceKey);
                if ($action !== 'return') {
                    $alreadyInvoiced = $this->activeInvoicedQuantitiesForDelivery($before->deliveryKey, $deliveryLines, $invoiceKey);
                    $before->remainingDeliveryQuantities($deliveryLines, $alreadyInvoiced);
                }

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reason ?? ''),
                };

                $changed = $this->connection->table('sales_invoice_drafts')
                    ->where('invoice_key', $invoiceKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'updated_at' => now('UTC'),
                    ]);
                if ($changed !== 1 || ! $this->connection->table('sales_invoice_events')->insert([
                    'invoice_key' => $invoiceKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Sales Invoice review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Separate step after invoice approval and before GL posting: confirm zero deferred
     * charges and exact match between printed invoice total and rounded goods subtotal.
     *
     * @param  array<array-key, mixed>  $chargeConfirmations
     * @return array{status: int, replayed: bool, receivable_evaluation: SupplierBillPayable, invoice_key: string}
     */
    public function determineSalesInvoiceReceivable(
        Request $request,
        string $invoiceKey,
        ?string $printedTotalBdt,
        array $chargeConfirmations,
    ): array {
        $this->requireUuid($invoiceKey);
        SupplierBillPayable::validateInputs($printedTotalBdt, $chargeConfirmations);

        return $this->inTransaction(
            $request,
            'sales.invoices.determine_receivable',
            'Sales Invoice receivable determination was not confirmed.',
            function (int $actor) use ($invoiceKey, $printedTotalBdt, $chargeConfirmations): array {
                $stored = $this->connection->table('sales_invoice_drafts')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Sales Invoice draft unavailable.');
                }
                $invoice = $this->restoreInvoiceDraft($stored);
                $this->requireWarehouseAndCustomerAccess($actor, $invoice->warehouseId, $invoice->customerId);
                if ($invoice->workflow->state !== OrderApprovalState::Approved
                    || $invoice->workflow->approvedContentHash === null) {
                    throw new DomainException('An approved Sales Invoice is required before receivable determination.');
                }

                $evaluation = $invoice->evaluateReceivable($printedTotalBdt, $chargeConfirmations);
                if (! $evaluation->isFinalized()) {
                    return [
                        'status' => 409,
                        'replayed' => false,
                        'receivable_evaluation' => $evaluation,
                        'invoice_key' => $invoiceKey,
                    ];
                }

                $receivables = $this->connection->table('sales_invoice_receivables')->useWritePdo();
                $record = [
                    'invoice_key' => $invoiceKey,
                    'customer_id' => $invoice->customerId,
                    'warehouse_id' => $invoice->warehouseId,
                    'determined_by' => $actor,
                    'approved_invoice_hash' => $invoice->workflow->approvedContentHash,
                    'goods_subtotal_bdt' => $evaluation->goodsSubtotalBdt,
                    'printed_total_bdt' => $evaluation->printedTotalBdt,
                    'receivable_bdt' => $evaluation->payableBdt,
                    'no_discount_confirmed' => true,
                    'no_vat_tax_confirmed' => true,
                    'no_ait_confirmed' => true,
                    'no_freight_confirmed' => true,
                    'no_other_charges_confirmed' => true,
                    'determined_at' => now('UTC'),
                ];
                if ($receivables->insertOrIgnore($record) === 1) {
                    return [
                        'status' => 201,
                        'replayed' => false,
                        'receivable_evaluation' => $evaluation,
                        'invoice_key' => $invoiceKey,
                    ];
                }

                $existing = $receivables->where('invoice_key', $invoiceKey)
                    ->where('customer_id', $invoice->customerId)
                    ->where('warehouse_id', $invoice->warehouseId)
                    ->first([
                        'goods_subtotal_bdt', 'printed_total_bdt', 'receivable_bdt', 'approved_invoice_hash',
                        'no_discount_confirmed', 'no_vat_tax_confirmed', 'no_ait_confirmed',
                        'no_freight_confirmed', 'no_other_charges_confirmed',
                    ]);
                if ($existing === null
                    || ! is_string($existing->approved_invoice_hash ?? null)
                    || ! hash_equals($invoice->workflow->approvedContentHash, $existing->approved_invoice_hash)
                    || ($existing->goods_subtotal_bdt ?? null) !== $evaluation->payableBdt
                    || ($existing->printed_total_bdt ?? null) !== $evaluation->payableBdt
                    || ($existing->receivable_bdt ?? null) !== $evaluation->payableBdt
                    || ($existing->no_discount_confirmed ?? null) !== true
                    || ($existing->no_vat_tax_confirmed ?? null) !== true
                    || ($existing->no_ait_confirmed ?? null) !== true
                    || ($existing->no_freight_confirmed ?? null) !== true
                    || ($existing->no_other_charges_confirmed ?? null) !== true) {
                    throw new DomainException('Sales Invoice receivable determination conflicts with existing record.');
                }

                return [
                    'status' => 200,
                    'replayed' => true,
                    'receivable_evaluation' => $evaluation,
                    'invoice_key' => $invoiceKey,
                ];
            },
        );
    }

    /**
     * Post a receivable-determined Sales Invoice to the immutable General Ledger using
     * accounts supplied and authorized by FinancialPostingAuthorization.
     *
     * @return array{invoice_key: string, journal_entry_id: string, receivable_bdt: string, replayed: bool}
     */
    public function postSalesInvoice(Request $request, string $invoiceKey, string $entryKey, string $postingDate): array
    {
        $this->requireUuid($invoiceKey, $entryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null) {
            throw new DomainException('Sales Invoice ledger posting is unavailable until COA mapping is approved.');
        }

        return $this->inTransaction(
            $request,
            'sales.invoices.post',
            'Sales Invoice posting was not confirmed. Reconcile using the original entry key.',
            function (int $actor) use ($invoiceKey, $entryKey, $normalizedDate): array {
                $this->assertPostingDateOpen($normalizedDate);
                $draft = $this->connection->table('sales_invoice_drafts')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)->lockForUpdate()
                    ->first(['customer_id', 'warehouse_id', 'state', 'approved_content_hash']);
                if ($draft === null || $draft->state !== 'approved' || ! is_string($draft->approved_content_hash ?? null)) {
                    throw new DomainException('An approved Sales Invoice is required before posting.');
                }
                $customerId = $this->identity($draft->customer_id);
                $warehouseId = $this->identity($draft->warehouse_id);
                $this->requireWarehouseAndCustomerAccess($actor, $warehouseId, $customerId);

                $receivable = $this->connection->table('sales_invoice_receivables')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)->where('customer_id', $customerId)
                    ->where('warehouse_id', $warehouseId)->lockForUpdate()->first([
                        'receivable_bdt', 'printed_total_bdt', 'goods_subtotal_bdt', 'approved_invoice_hash',
                        'no_discount_confirmed', 'no_vat_tax_confirmed', 'no_ait_confirmed',
                        'no_freight_confirmed', 'no_other_charges_confirmed',
                    ]);
                if ($receivable === null
                    || ! is_string($receivable->approved_invoice_hash ?? null)
                    || ! hash_equals($draft->approved_content_hash, $receivable->approved_invoice_hash)
                    || $receivable->receivable_bdt !== $receivable->goods_subtotal_bdt
                    || $receivable->receivable_bdt !== $receivable->printed_total_bdt
                    || $receivable->no_discount_confirmed !== true
                    || $receivable->no_vat_tax_confirmed !== true
                    || $receivable->no_ait_confirmed !== true
                    || $receivable->no_freight_confirmed !== true
                    || $receivable->no_other_charges_confirmed !== true) {
                    throw new DomainException('A finalized first-stage Sales Invoice receivable is required before posting.');
                }

                $receivableAmount = SupplierPaymentDocument::normalizeAmount($receivable->receivable_bdt);
                $mapping = $this->postingAuthorization->resolveSalesInvoicePosting($this->connection, $invoiceKey, $actor, $normalizedDate);
                $receivableAccountId = $this->identity($mapping['receivable_account_id'] ?? null);
                $creditAccountId = $this->identity($mapping['credit_account_id'] ?? null);
                if ($receivableAccountId === $creditAccountId) {
                    throw new DomainException('Sales Invoice receivable and credit accounts must be distinct.');
                }

                $postingHash = hash('sha256', json_encode([
                    'sales_invoice_posting',
                    $invoiceKey,
                    $entryKey,
                    $customerId,
                    $warehouseId,
                    $receivableAccountId,
                    $creditAccountId,
                    $receivableAmount,
                    $normalizedDate,
                    $receivable->approved_invoice_hash,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('sales_invoice_postings')->useWritePdo()
                    ->where('invoice_key', $invoiceKey)->lockForUpdate()
                    ->first(['journal_entry_id', 'posting_hash', 'receivable_bdt']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Sales Invoice is already posted with different details.');
                    }
                    $existingJournalId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingJournalId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted Sales Invoice has been reversed.');
                    }

                    return [
                        'invoice_key' => $invoiceKey,
                        'journal_entry_id' => (string) $existingJournalId,
                        'receivable_bdt' => SupplierPaymentDocument::normalizeAmount($existing->receivable_bdt),
                        'replayed' => true,
                    ];
                }

                $accounts = $this->lockLedgerAccounts([$receivableAccountId, $creditAccountId]);
                if ($accounts[$receivableAccountId] !== LedgerAccountClass::Assets
                    || $accounts[$creditAccountId] !== LedgerAccountClass::Income) {
                    throw new DomainException('Sales Invoice must debit an asset receivable account and credit an income account.');
                }

                $rawLines = [
                    [
                        'account_id' => $receivableAccountId,
                        'side' => 'debit',
                        'amount_bdt' => $receivableAmount,
                        'customer_id' => $customerId,
                        'invoice_key' => $invoiceKey,
                    ],
                    [
                        'account_id' => $creditAccountId,
                        'side' => 'credit',
                        'amount_bdt' => $receivableAmount,
                        'customer_id' => null,
                        'invoice_key' => null,
                    ],
                ];
                $journalId = $this->insertPostedJournalEntry($entryKey, 'sales_invoice', $invoiceKey, $normalizedDate, $actor, $rawLines);

                if (! $this->connection->table('sales_invoice_postings')->insert([
                    'invoice_key' => $invoiceKey,
                    'customer_id' => $customerId,
                    'warehouse_id' => $warehouseId,
                    'journal_entry_id' => $journalId,
                    'receivable_account_id' => $receivableAccountId,
                    'credit_account_id' => $creditAccountId,
                    'receivable_bdt' => $receivableAmount,
                    'posting_date' => $normalizedDate,
                    'posting_hash' => $postingHash,
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Sales Invoice posting record failed.');
                }

                return [
                    'invoice_key' => $invoiceKey,
                    'journal_entry_id' => (string) $journalId,
                    'receivable_bdt' => $receivableAmount,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * Create a single-invoice Customer Receipt draft bounded by the invoice's current due balance.
     *
     * @return array{receipt_key: string, invoice_key: string, amount_bdt: string, projected_outstanding_bdt: string, replayed: bool}
     */
    public function createReceiptDraft(
        Request $request,
        string $receiptKey,
        string $invoiceKey,
        int $cashBankAccountId,
        string $receiptDate,
        string $amountBdt,
    ): array {
        $this->requireUuid($receiptKey, $invoiceKey);
        if ($cashBankAccountId < 1) {
            throw new DomainException('Invalid cash or bank ledger account.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);

        return $this->inTransaction(
            $request,
            'sales.receipts.create',
            'Customer Receipt draft was not confirmed. Reconcile using the original receipt key.',
            function (int $actor) use ($receiptKey, $invoiceKey, $cashBankAccountId, $normalizedDate, $normalizedAmount): array {
                $postedInvoice = $this->lockActivePostedInvoice($actor, $invoiceKey);
                $accounts = $this->lockLedgerAccounts([$cashBankAccountId]);
                if ($accounts[$cashBankAccountId] !== LedgerAccountClass::Assets
                    || $cashBankAccountId === $postedInvoice['receivable_account_id']) {
                    throw new DomainException('Receipt destination must be a cash or bank asset account distinct from receivable control.');
                }

                $draft = CustomerReceiptDocument::draft(
                    $receiptKey,
                    $invoiceKey,
                    $postedInvoice['customer_id'],
                    $postedInvoice['warehouse_id'],
                    $cashBankAccountId,
                    $normalizedDate,
                    $normalizedAmount,
                    $actor,
                );
                $outstanding = $this->currentInvoiceOutstandingBdt($invoiceKey, $postedInvoice['receivable_bdt']);
                $projectedRemaining = $draft->remainingInvoiceOutstandingAfterReceipt($outstanding);

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('customer_receipt_drafts')->insertOrIgnore([
                    ...$snapshot,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $stored = $this->connection->table('customer_receipt_drafts')->useWritePdo()
                    ->where('receipt_key', $receiptKey)->lockForUpdate()->first();
                if ($stored === null
                    || $stored->invoice_key !== $invoiceKey
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Customer Receipt draft key conflicts with another document.');
                }
                if ($inserted === 0) {
                    $restored = $this->restoreReceiptDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Customer Receipt replay requires reconciliation.');
                    }

                    return [
                        'receipt_key' => $receiptKey,
                        'invoice_key' => $invoiceKey,
                        'amount_bdt' => $restored->amountBdt,
                        'projected_outstanding_bdt' => $projectedRemaining,
                        'replayed' => true,
                    ];
                }

                if ($inserted !== 1 || ! $this->connection->table('customer_receipt_events')->insert([
                    'receipt_key' => $receiptKey,
                    'actor_id' => $actor,
                    'action' => 'created',
                    'reason' => null,
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Customer Receipt draft audit failed.');
                }

                return [
                    'receipt_key' => $receiptKey,
                    'invoice_key' => $invoiceKey,
                    'amount_bdt' => $draft->amountBdt,
                    'projected_outstanding_bdt' => $projectedRemaining,
                    'replayed' => false,
                ];
            },
        );
    }

    public function reviseReceiptDraft(
        Request $request,
        string $receiptKey,
        int $expectedVersion,
        int $cashBankAccountId,
        string $receiptDate,
        string $amountBdt,
    ): CustomerReceiptDocument {
        $this->requireUuid($receiptKey);
        if ($cashBankAccountId < 1 || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid Customer Receipt revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);

        return $this->inTransaction(
            $request,
            'sales.receipts.edit',
            'Customer Receipt revision was not confirmed. Check the receipt draft state before retrying.',
            function (int $actor) use ($receiptKey, $expectedVersion, $cashBankAccountId, $normalizedDate, $normalizedAmount): CustomerReceiptDocument {
                [$before, $postedInvoice] = $this->lockReceiptDraftAndActiveInvoice($actor, $receiptKey);
                $this->requireUnpostedReceipt($receiptKey);

                $accounts = $this->lockLedgerAccounts([$cashBankAccountId]);
                if ($accounts[$cashBankAccountId] !== LedgerAccountClass::Assets
                    || $cashBankAccountId === $postedInvoice['receivable_account_id']) {
                    throw new DomainException('Receipt destination must be a cash or bank asset account distinct from receivable control.');
                }

                $after = $before->revise($actor, $expectedVersion, $cashBankAccountId, $normalizedDate, $normalizedAmount);
                $outstanding = $this->currentInvoiceOutstandingBdt($before->invoiceKey, $postedInvoice['receivable_bdt']);
                $after->remainingInvoiceOutstandingAfterReceipt($outstanding);
                if ($after === $before) {
                    return $before;
                }

                $now = now('UTC');
                $changed = $this->connection->table('customer_receipt_drafts')
                    ->where('receipt_key', $receiptKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'cash_bank_account_id' => $after->cashBankAccountId,
                        'receipt_date' => $after->receiptDate,
                        'amount_bdt' => $after->amountBdt,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1 || ! $this->connection->table('customer_receipt_events')->insert([
                    'receipt_key' => $receiptKey,
                    'actor_id' => $actor,
                    'action' => 'revised',
                    'reason' => null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Customer Receipt revision update failed.');
                }

                return $after;
            },
        );
    }

    public function reviewReceiptDraft(
        Request $request,
        string $receiptKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): CustomerReceiptDocument {
        $this->requireUuid($receiptKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true) || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid Customer Receipt review request.');
        }

        return $this->inTransaction(
            $request,
            'sales.receipts.'.$action,
            'Customer Receipt review was not confirmed. Check the receipt draft state before retrying.',
            function (int $actor) use ($receiptKey, $expectedVersion, $action, $reason): CustomerReceiptDocument {
                [$before, $postedInvoice] = $this->lockReceiptDraftAndActiveInvoice($actor, $receiptKey);
                $this->requireUnpostedReceipt($receiptKey);
                if ($action !== 'return') {
                    $outstanding = $this->currentInvoiceOutstandingBdt($before->invoiceKey, $postedInvoice['receivable_bdt']);
                    $before->remainingInvoiceOutstandingAfterReceipt($outstanding);
                }

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reason ?? ''),
                };

                $changed = $this->connection->table('customer_receipt_drafts')
                    ->where('receipt_key', $receiptKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'updated_at' => now('UTC'),
                    ]);
                if ($changed !== 1 || ! $this->connection->table('customer_receipt_events')->insert([
                    'receipt_key' => $receiptKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Customer Receipt review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post an approved single-invoice Customer Receipt against the invoice's posted receivable
     * control account and the receipt's Cash/Bank asset account. Retries do not duplicate posting.
     *
     * @return array{
     *     receipt_key: string,
     *     invoice_key: string,
     *     journal_entry_id: string,
     *     amount_bdt: string,
     *     invoice_outstanding_bdt: string,
     *     replayed: bool
     * }
     */
    public function postCustomerReceipt(
        Request $request,
        string $receiptKey,
        int $expectedVersion,
        string $entryKey,
        string $postingDate,
    ): array {
        $this->requireUuid($receiptKey, $entryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null || $expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Customer Receipt posting is unavailable.');
        }

        return $this->inTransaction(
            $request,
            'sales.receipts.post',
            'Customer Receipt posting was not confirmed. Reconcile using the original receipt key.',
            function (int $actor) use ($receiptKey, $expectedVersion, $entryKey, $normalizedDate): array {
                $this->assertPostingDateOpen($normalizedDate);
                [$receipt, $postedInvoice] = $this->lockReceiptDraftAndActiveInvoice($actor, $receiptKey);
                if ($receipt->workflow->state !== OrderApprovalState::Approved || $receipt->workflow->version !== $expectedVersion) {
                    throw new DomainException('Customer Receipt must be approved at the expected version before posting.');
                }
                $this->postingAuthorization->authorizeCustomerReceiptPosting(
                    $this->connection,
                    $receiptKey,
                    $receipt->invoiceKey,
                    $receipt->cashBankAccountId,
                    $actor,
                    $normalizedDate,
                );

                $receivableAccountId = $postedInvoice['receivable_account_id'];
                if ($receivableAccountId === $receipt->cashBankAccountId) {
                    throw new DomainException('Receivable control and cash/bank accounts must be distinct.');
                }

                $postingHash = hash('sha256', json_encode([
                    'customer_receipt_posting',
                    $receiptKey,
                    $expectedVersion,
                    $receipt->workflow->approvedContentHash,
                    $entryKey,
                    $receipt->invoiceKey,
                    $receipt->customerId,
                    $receipt->warehouseId,
                    $receivableAccountId,
                    $receipt->cashBankAccountId,
                    $receipt->amountBdt,
                    $normalizedDate,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('customer_receipt_postings')->useWritePdo()
                    ->where('receipt_key', $receiptKey)->lockForUpdate()->first(['journal_entry_id', 'posting_hash']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Customer Receipt is already posted with different details.');
                    }
                    $existingJournalId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingJournalId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted Customer Receipt has been reversed.');
                    }
                    $currentOutstanding = $this->currentInvoiceOutstandingBdt($receipt->invoiceKey, $postedInvoice['receivable_bdt']);

                    return [
                        'receipt_key' => $receiptKey,
                        'invoice_key' => $receipt->invoiceKey,
                        'journal_entry_id' => (string) $existingJournalId,
                        'amount_bdt' => $receipt->amountBdt,
                        'invoice_outstanding_bdt' => $currentOutstanding,
                        'replayed' => true,
                    ];
                }

                $accounts = $this->lockLedgerAccounts([$receivableAccountId, $receipt->cashBankAccountId]);
                if ($accounts[$receivableAccountId] !== LedgerAccountClass::Assets
                    || $accounts[$receipt->cashBankAccountId] !== LedgerAccountClass::Assets) {
                    throw new DomainException('Invalid receivable or cash/bank ledger account classification.');
                }

                $outstandingBefore = $this->currentInvoiceOutstandingBdt($receipt->invoiceKey, $postedInvoice['receivable_bdt']);
                $outstandingAfter = $receipt->remainingInvoiceOutstandingAfterReceipt($outstandingBefore);

                $rawLines = [
                    [
                        'account_id' => $receipt->cashBankAccountId,
                        'side' => 'debit',
                        'amount_bdt' => $receipt->amountBdt,
                        'customer_id' => null,
                        'invoice_key' => null,
                    ],
                    [
                        'account_id' => $receivableAccountId,
                        'side' => 'credit',
                        'amount_bdt' => $receipt->amountBdt,
                        'customer_id' => $receipt->customerId,
                        'invoice_key' => $receipt->invoiceKey,
                    ],
                ];
                $journalId = $this->insertPostedJournalEntry($entryKey, 'customer_receipt', $receiptKey, $normalizedDate, $actor, $rawLines);

                if (! $this->connection->table('customer_receipt_postings')->insert([
                    'receipt_key' => $receiptKey,
                    'invoice_key' => $receipt->invoiceKey,
                    'customer_id' => $receipt->customerId,
                    'warehouse_id' => $receipt->warehouseId,
                    'journal_entry_id' => $journalId,
                    'receivable_account_id' => $receivableAccountId,
                    'cash_bank_account_id' => $receipt->cashBankAccountId,
                    'amount_bdt' => $receipt->amountBdt,
                    'posting_date' => $normalizedDate,
                    'posting_hash' => $postingHash,
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Customer Receipt posting record failed.');
                }

                return [
                    'receipt_key' => $receiptKey,
                    'invoice_key' => $receipt->invoiceKey,
                    'journal_entry_id' => (string) $journalId,
                    'amount_bdt' => $receipt->amountBdt,
                    'invoice_outstanding_bdt' => $outstandingAfter,
                    'replayed' => false,
                ];
            },
        );
    }

    /** @return array<string,string|bool> */
    public function applyCreditNote(Request $request, string $from, string $to, string $note, string $key, string $amount, string $date): array
    {
        $this->requireUuid($from, $to, $note, $key);
        $amount = SupplierPaymentDocument::normalizeAmount($amount);
        $date = SupplierPaymentDocument::validateCalendarDate($date);

        return $this->inTransaction($request, 'sales.credit-notes.apply', 'Credit application not confirmed. Check the original key.',
            function (int $actor) use ($from, $to, $note, $key, $amount, $date): array {
                $keys = [$from, $to];
                sort($keys, SORT_STRING);
                $invoices = [];
                foreach ($keys as $invoiceKey) {
                    $invoices[$invoiceKey] = $this->lockActivePostedInvoice($actor, $invoiceKey);
                }

                return (new CustomerCreditApplication($this->connection))->post($invoices, $from, $to, $note, $key, $amount, $date, $actor);
            });
    }

    /** @return array<string,string|bool> */
    public function refundCreditNote(Request $request, string $invoiceKey, string $noteKey, string $refundKey, string $method, string $amount, string $date): array
    {
        $this->requireUuid($invoiceKey, $noteKey, $refundKey);
        $amount = SupplierPaymentDocument::normalizeAmount($amount);
        $date = SupplierPaymentDocument::validateCalendarDate($date);

        return $this->inTransaction($request, 'sales.refunds.post', 'Refund not confirmed. Reconcile the original refund key.',
            function (int $actor) use ($invoiceKey, $noteKey, $refundKey, $method, $amount, $date): array {
                $invoice = $this->lockActivePostedInvoice($actor, $invoiceKey);

                return (new CustomerCreditRefund($this->connection))->post($invoice, $invoiceKey, $noteKey, $refundKey, $method, $amount, $date, $actor);
            });
    }

    /**
     * Derive a customer's statement and per-invoice outstanding balances from posted GL entries.
     *
     * @return array<string, mixed>
     */
    public function customerStatement(Request $request, int $customerId): array
    {
        if ($customerId < 1) {
            throw new DomainException('Invalid customer identity.');
        }

        return $this->inTransaction(
            $request,
            'accounting.receivables.view',
            'Customer statement is unavailable.',
            function () use ($customerId): array {
                $customer = $this->connection->table('customers')->useWritePdo()
                    ->where('id', $customerId)->sharedLock()->first();
                if ($customer === null) {
                    throw new DomainException('Customer unavailable.');
                }

                $entryIds = $this->connection->table('journal_entry_lines')->useWritePdo()
                    ->where('customer_id', $customerId)->distinct()->orderBy('journal_entry_id')
                    ->pluck('journal_entry_id')->map(fn (mixed $id): int => $this->identity($id))->all();
                $hydrated = $this->hydratePostedEntries($entryIds);

                return [
                    'customer' => $customer,
                    ...GeneralLedgerReport::customerStatement($customerId, $hydrated['accounts'], $hydrated['entries']),
                ];
            },
        );
    }

    /**
     * Derive Customer Receivable Aging (0-30, 31-60, 61-90, 91+ days) as of the supplied date.
     *
     * @return array{
     *     as_of_date: string,
     *     fiscal_period: FiscalPeriod,
     *     receivable_aging: array<string, mixed>
     * }
     */
    public function receivableAgingReport(Request $request, string $asOfDate): array
    {
        $normalizedCutoff = SupplierPaymentDocument::validateCalendarDate($asOfDate);

        return $this->inTransaction(
            $request,
            'accounting.receivables.view',
            'Customer receivable aging report is unavailable.',
            function () use ($normalizedCutoff): array {
                $entryIds = $this->connection->table('journal_entries')->useWritePdo()
                    ->orderBy('id')->pluck('id')->map(fn (mixed $id): int => $this->identity($id))->all();
                $hydrated = $this->hydratePostedEntries($entryIds);

                return [
                    'as_of_date' => $normalizedCutoff,
                    'fiscal_period' => FiscalPeriod::forDate($normalizedCutoff),
                    'receivable_aging' => GeneralLedgerReport::customerReceivableAging($normalizedCutoff, $hydrated['accounts'], $hydrated['entries']),
                ];
            },
        );
    }

    /**
     * @return array{int, int, list<array{order_line_key: string, product_id: int, quantity: string}>}
     */
    private function lockPostedDeliveryScope(int $actor, string $orderKey, string $deliveryKey, int $expectedDeliveryVersion): array
    {
        $orderRow = $this->connection->table('trade_order_documents')->useWritePdo()
            ->where('order_key', $orderKey)->where('kind', TradeOrderKind::Sales->value)
            ->lockForUpdate()->first();
        if ($orderRow === null
            || $orderRow->state !== OrderApprovalState::Approved->value
            || ! is_string($orderRow->approved_content_hash ?? null)
            || $orderRow->approved_content_hash !== $orderRow->content_hash
            || $orderRow->supplier_id !== null) {
            throw new DomainException('Approved Sales Order unavailable.');
        }

        $customerId = $this->identity($orderRow->customer_id);
        $warehouseId = $this->identity($orderRow->warehouse_id);
        $this->requireWarehouseAndCustomerAccess($actor, $warehouseId, $customerId);

        $deliveryRow = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
            ->where('draft_key', $deliveryKey)->where('order_key', $orderKey)
            ->where('order_kind', TradeOrderKind::Sales->value)->lockForUpdate()->first();
        if ($deliveryRow === null
            || $deliveryRow->state !== OrderApprovalState::Approved->value
            || $this->identity($deliveryRow->version) !== $expectedDeliveryVersion
            || $this->identity($deliveryRow->warehouse_id) !== $warehouseId) {
            throw new DomainException('Matching approved Sales Delivery unavailable.');
        }

        $posting = $this->connection->table('sales_delivery_postings')->useWritePdo()
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('stock_ledger_entries as undo')
                ->whereRaw('undo.source_id = sales_delivery_postings.delivery_key::text')->where('undo.source_type', SalesDeliveryReversal::STOCK))
            ->where('delivery_key', $deliveryKey)->where('order_key', $orderKey)
            ->sharedLock()->first(['delivery_key', 'delivery_version', 'delivery_hash']);
        if ($posting === null || $this->identity($posting->delivery_version) !== $expectedDeliveryVersion) {
            throw new DomainException('A matching posted Sales Delivery is required before invoicing.');
        }

        $deliveryLines = $this->loadDeliveryLines($deliveryKey, $orderKey);

        return [$customerId, $warehouseId, $deliveryLines];
    }

    /**
     * @return array{SalesInvoiceDocument, list<array{order_line_key: string, product_id: int, quantity: string}>}
     */
    private function lockInvoiceDraftWithDelivery(int $actor, string $invoiceKey): array
    {
        $lookup = $this->connection->table('sales_invoice_drafts')->useWritePdo()
            ->where('invoice_key', $invoiceKey)->first(['order_key', 'delivery_key', 'delivery_version']);
        if ($lookup === null
            || ! is_string($lookup->order_key ?? null)
            || ! is_string($lookup->delivery_key ?? null)) {
            throw new DomainException('Sales Invoice draft unavailable.');
        }

        [$customerId, $warehouseId, $deliveryLines] = $this->lockPostedDeliveryScope(
            $actor,
            $lookup->order_key,
            $lookup->delivery_key,
            $this->identity($lookup->delivery_version),
        );

        $stored = $this->connection->table('sales_invoice_drafts')->useWritePdo()
            ->where('invoice_key', $invoiceKey)->lockForUpdate()->first();
        if ($stored === null
            || $stored->order_key !== $lookup->order_key
            || $stored->delivery_key !== $lookup->delivery_key
            || $this->identity($stored->customer_id) !== $customerId
            || $this->identity($stored->warehouse_id) !== $warehouseId) {
            throw new DomainException('Sales Invoice draft unavailable.');
        }

        return [$this->restoreInvoiceDraft($stored), $deliveryLines];
    }

    /**
     * @return list<array{order_line_key: string, product_id: int, quantity: string}>
     */
    private function loadDeliveryLines(string $deliveryKey, string $orderKey): array
    {
        $rows = $this->connection->table('trade_fulfilment_draft_lines')->useWritePdo()
            ->where('draft_key', $deliveryKey)->where('order_key', $orderKey)
            ->orderBy('position')->limit(1001)->get(['order_line_key', 'product_id', 'quantity', 'position']);
        $lines = [];
        foreach ($rows as $index => $line) {
            if ($this->identity($line->position) !== $index + 1) {
                throw new DomainException('Invalid posted delivery line sequence.');
            }
            $lines[] = [
                'order_line_key' => $line->order_line_key,
                'product_id' => $this->identity($line->product_id),
                'quantity' => StockQuantity::from($line->quantity, 18)->decimal(),
            ];
        }
        if ($lines === []) {
            throw new DomainException('Posted sales delivery lines missing.');
        }

        return $lines;
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $deliveryLines
     * @return array<string, string>
     */
    private function activeInvoicedQuantitiesForDelivery(
        string $deliveryKey,
        array $deliveryLines,
        ?string $excludeInvoiceKey = null,
    ): array {
        $totals = array_fill_keys(array_column($deliveryLines, 'order_line_key'), '0.000000');
        $rows = $this->connection->table('sales_invoice_draft_lines as l')->useWritePdo()
            ->join('sales_invoice_drafts as d', 'd.invoice_key', '=', 'l.invoice_key')
            ->leftJoin('sales_invoice_postings as p', 'p.invoice_key', '=', 'd.invoice_key')
            ->leftJoin('journal_entries as rev', 'rev.reverses_entry_id', '=', 'p.journal_entry_id')
            ->where('d.delivery_key', $deliveryKey)
            ->whereNull('rev.id')
            ->when($excludeInvoiceKey !== null, fn ($query) => $query->where('d.invoice_key', '!=', $excludeInvoiceKey))
            ->groupBy('l.order_line_key')
            ->selectRaw('l.order_line_key, SUM(l.quantity)::text AS total')
            ->get();

        foreach ($rows as $row) {
            if (! array_key_exists($row->order_line_key, $totals)) {
                throw new DomainException('Invoiced quantity references unknown delivery line.');
            }
            $totals[$row->order_line_key] = StockQuantity::from($row->total, 18)->decimal();
        }

        return $totals;
    }

    private function requireUnfinalizedInvoice(string $invoiceKey): void
    {
        $determined = $this->connection->table('sales_invoice_receivables')->useWritePdo()
            ->where('invoice_key', $invoiceKey)->sharedLock()->first(['invoice_key']);
        $posted = $this->connection->table('sales_invoice_postings')->useWritePdo()
            ->where('invoice_key', $invoiceKey)->sharedLock()->first(['invoice_key']);
        if ($determined !== null || $posted !== null) {
            throw new DomainException('Sales Invoice with confirmed receivable or posting cannot be modified.');
        }
    }

    private function restoreInvoiceDraft(object $stored): SalesInvoiceDocument
    {
        $rows = $this->connection->table('sales_invoice_draft_lines')->useWritePdo()
            ->where('invoice_key', $stored->invoice_key)->orderBy('position')->limit(1001)
            ->get(['order_line_key', 'product_id', 'quantity', 'unit_price_bdt', 'unrounded_amount_bdt', 'position']);
        $lines = [];
        foreach ($rows as $index => $line) {
            if ($this->identity($line->position) !== $index + 1) {
                throw new DomainException('Invalid sales invoice line sequence.');
            }
            $lines[] = [
                'order_line_key' => $line->order_line_key,
                'product_id' => $this->identity($line->product_id),
                'quantity' => $line->quantity,
                'unit_price_bdt' => $line->unit_price_bdt,
                'unrounded_amount_bdt' => $line->unrounded_amount_bdt,
            ];
        }

        return SalesInvoiceDocument::restore([
            'invoice_key' => $stored->invoice_key,
            'delivery_key' => $stored->delivery_key,
            'delivery_version' => $this->identity($stored->delivery_version),
            'order_key' => $stored->order_key,
            'customer_id' => $this->identity($stored->customer_id),
            'warehouse_id' => $this->identity($stored->warehouse_id),
            'invoice_date' => $stored->invoice_date,
            'lines' => $lines,
            'unrounded_subtotal_bdt' => $stored->unrounded_subtotal_bdt,
            'goods_subtotal_bdt' => SupplierPaymentDocument::normalizeAmount($stored->goods_subtotal_bdt),
            'creation_hash' => $stored->creation_hash,
            'workflow' => [
                'creator_id' => $this->identity($stored->creator_id),
                'last_editor_id' => $this->identity($stored->last_editor_id),
                'content_hash' => $stored->content_hash,
                'state' => $stored->state,
                'version' => $this->identity($stored->version),
                'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
                'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
                'approved_content_hash' => $stored->approved_content_hash,
            ],
        ]);
    }

    /**
     * Lock the posted invoice before the receipt draft so every settlement operation uses one lock order.
     *
     * @return array{CustomerReceiptDocument, array{customer_id: int, warehouse_id: int, receivable_account_id: int, receivable_bdt: string, journal_entry_id: int}}
     */
    private function lockReceiptDraftAndActiveInvoice(int $actor, string $receiptKey): array
    {
        $lookup = $this->connection->table('customer_receipt_drafts')->useWritePdo()
            ->where('receipt_key', $receiptKey)->first(['invoice_key']);
        if ($lookup === null || ! is_string($lookup->invoice_key ?? null)) {
            throw new DomainException('Customer Receipt draft unavailable.');
        }

        $postedInvoice = $this->lockActivePostedInvoice($actor, $lookup->invoice_key);
        $stored = $this->connection->table('customer_receipt_drafts')->useWritePdo()
            ->where('receipt_key', $receiptKey)->lockForUpdate()->first();
        if ($stored === null || $stored->invoice_key !== $lookup->invoice_key) {
            throw new DomainException('Customer Receipt draft unavailable.');
        }

        return [$this->restoreReceiptDraft($stored), $postedInvoice];
    }

    /**
     * @return array{customer_id: int, warehouse_id: int, receivable_account_id: int, receivable_bdt: string, journal_entry_id: int}
     */
    private function lockActivePostedInvoice(int $actor, string $invoiceKey): array
    {
        $postedInvoice = $this->connection->table('sales_invoice_postings')->useWritePdo()
            ->where('invoice_key', $invoiceKey)->lockForUpdate()
            ->first(['customer_id', 'warehouse_id', 'receivable_account_id', 'receivable_bdt', 'journal_entry_id']);
        if ($postedInvoice === null) {
            throw new DomainException('A posted Sales Invoice is required.');
        }
        $customerId = $this->identity($postedInvoice->customer_id);
        $warehouseId = $this->identity($postedInvoice->warehouse_id);
        $journalEntryId = $this->identity($postedInvoice->journal_entry_id);
        $this->requireWarehouseAndCustomerAccess($actor, $warehouseId, $customerId);

        $reversed = $this->connection->table('journal_entries')->useWritePdo()
            ->where('reverses_entry_id', $journalEntryId)->sharedLock()->first(['id']);
        if ($reversed !== null) {
            throw new DomainException('The posted Sales Invoice has been reversed.');
        }

        return [
            'customer_id' => $customerId,
            'warehouse_id' => $warehouseId,
            'receivable_account_id' => $this->identity($postedInvoice->receivable_account_id),
            'receivable_bdt' => SupplierPaymentDocument::normalizeAmount($postedInvoice->receivable_bdt),
            'journal_entry_id' => $journalEntryId,
        ];
    }

    private function requireUnpostedReceipt(string $receiptKey): void
    {
        $posted = $this->connection->table('customer_receipt_postings')->useWritePdo()
            ->where('receipt_key', $receiptKey)->sharedLock()->first(['receipt_key']);
        if ($posted !== null) {
            throw new DomainException('Posted Customer Receipt cannot be modified.');
        }
    }

    private function currentInvoiceOutstandingBdt(string $invoiceKey, string $postedReceivableBdt): string
    {
        $invoiced = BigDecimal::of($postedReceivableBdt)->toScale(2);
        $settled = $this->activeSettledAmountForInvoice($invoiceKey);
        $credit = (new CustomerCreditNote($this->connection))->totals([$invoiceKey])[$invoiceKey] ?? '0.00';
        $refunded = (new CustomerCreditRefund($this->connection))->totals([$invoiceKey])[$invoiceKey] ?? '0.00';
        $movement = (new CustomerCreditApplication($this->connection))->movements([$invoiceKey])[$invoiceKey] ?? '0.00';
        $outstanding = $invoiced->minus($settled)->minus($credit)->plus($refunded)->plus($movement)->toScale(2);
        if ($settled->compareTo($invoiced) > 0 || $invoiced->compareTo($credit) < 0) {
            throw new DomainException('Posted settlements exceed the posted Sales Invoice receivable.');
        }

        return (string) BigDecimal::max($outstanding, '0.00');
    }

    private function activeSettledAmountForInvoice(string $invoiceKey): BigDecimal
    {
        $rows = $this->connection->table('customer_receipt_postings as r')->useWritePdo()
            ->leftJoin('journal_entries as rev', 'rev.reverses_entry_id', '=', 'r.journal_entry_id')
            ->where('r.invoice_key', $invoiceKey)
            ->whereNull('rev.id')
            ->get(['r.amount_bdt']);

        $settled = BigDecimal::zero()->toScale(2);
        foreach ($rows as $row) {
            $settled = $settled->plus(BigDecimal::of(SupplierPaymentDocument::normalizeAmount($row->amount_bdt)))->toScale(2);
        }

        return $settled;
    }

    private function restoreReceiptDraft(object $stored): CustomerReceiptDocument
    {
        return CustomerReceiptDocument::restore([
            'receipt_key' => $stored->receipt_key,
            'invoice_key' => $stored->invoice_key,
            'customer_id' => $this->identity($stored->customer_id),
            'warehouse_id' => $this->identity($stored->warehouse_id),
            'cash_bank_account_id' => $this->identity($stored->cash_bank_account_id),
            'receipt_date' => $stored->receipt_date,
            'amount_bdt' => SupplierPaymentDocument::normalizeAmount($stored->amount_bdt),
            'creation_hash' => $stored->creation_hash,
            'workflow' => [
                'creator_id' => $this->identity($stored->creator_id),
                'last_editor_id' => $this->identity($stored->last_editor_id),
                'content_hash' => $stored->content_hash,
                'state' => $stored->state,
                'version' => $this->identity($stored->version),
                'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
                'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
                'approved_content_hash' => $stored->approved_content_hash,
            ],
        ]);
    }

    private function assertPostingDateOpen(string $postingDate): void
    {
        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $postingDate)
            ->where('end_date', '>=', $postingDate)
            ->sharedLock()
            ->get(['start_date', 'end_date']);

        FiscalPeriod::assertOpen($postingDate, $locks);
    }

    /**
     * @param  list<int>  $accountIds
     * @return array<int, LedgerAccountClass>
     */
    private function lockLedgerAccounts(array $accountIds): array
    {
        $unique = array_values(array_unique($accountIds));
        sort($unique, SORT_NUMERIC);
        $classifications = [];

        foreach ($unique as $id) {
            $row = $this->connection->table('ledger_accounts')->useWritePdo()
                ->where('id', $id)->where('kind', 'ledger')->sharedLock()->first(['id', 'classification']);
            if ($row === null) {
                throw new DomainException('Ledger posting requires an existing leaf ledger account.');
            }
            $classifications[$id] = LedgerAccountClass::from($row->classification);
        }

        return $classifications;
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
    private function insertPostedJournalEntry(
        string $entryKey,
        string $sourceType,
        string $sourceId,
        string $postingDate,
        int $actor,
        array $rawLines,
    ): int {
        $validated = PostedJournalEntry::posting(
            1,
            $entryKey,
            $sourceType,
            $sourceId,
            $postingDate,
            $actor,
            $rawLines,
        );

        $entryId = $this->connection->table('journal_entries')->insertGetId([
            'entry_key' => $validated->entryKey,
            'kind' => $validated->kind,
            'reverses_entry_id' => null,
            'reversal_reason' => null,
            'source_type' => $validated->sourceType,
            'source_id' => $validated->sourceId,
            'posting_date' => $validated->postingDate,
            'balanced_total_bdt' => $validated->balancedTotalBdt,
            'request_hash' => $validated->fingerprint(),
            'posted_by' => $actor,
            'posted_at' => now('UTC'),
        ]);
        if (! is_int($entryId) || $entryId < 1) {
            throw new RuntimeException('Invalid posted journal entry identity.');
        }

        $lineRows = [];
        foreach ($validated->lines as $line) {
            $lineRows[] = [
                'journal_entry_id' => $entryId,
                'line_number' => $line['line_number'],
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
            throw new RuntimeException('Posted journal lines insert failed.');
        }

        return $entryId;
    }

    /**
     * @param  list<int>  $entryIds
     * @return array{
     *     accounts: array<int, array{code: string, name: string, classification: LedgerAccountClass}>,
     *     entries: list<PostedJournalEntry>
     * }
     */
    private function hydratePostedEntries(array $entryIds): array
    {
        if ($entryIds === []) {
            return ['accounts' => [], 'entries' => []];
        }

        $entryRows = $this->connection->table('journal_entries')->useWritePdo()
            ->whereIn('id', $entryIds)->orderBy('id')->get();
        $lineRows = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->whereIn('journal_entry_id', $entryIds)->orderBy('journal_entry_id')->orderBy('line_number')->get();

        $linesByEntry = [];
        $accountIds = [];
        foreach ($lineRows as $row) {
            $entryId = $this->identity($row->journal_entry_id);
            $accountId = $this->identity($row->account_id);
            $accountIds[$accountId] = true;
            $linesByEntry[$entryId][] = [
                'account_id' => $accountId,
                'side' => $row->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($row->amount_bdt),
                'supplier_id' => ($row->supplier_id ?? null) === null ? null : $this->identity($row->supplier_id),
                'bill_key' => $row->bill_key ?? null,
                'customer_id' => ($row->customer_id ?? null) === null ? null : $this->identity($row->customer_id),
                'invoice_key' => $row->invoice_key ?? null,
            ];
        }

        $accountsById = [];
        foreach ($this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', array_keys($accountIds))->get(['id', 'code', 'name', 'classification']) as $account) {
            $accountsById[$this->identity($account->id)] = [
                'code' => $account->code,
                'name' => $account->name,
                'classification' => LedgerAccountClass::from($account->classification),
            ];
        }

        $entries = [];
        foreach ($entryRows as $row) {
            $entryId = $this->identity($row->id);
            $entries[] = PostedJournalEntry::restore(
                $entryId,
                $row->entry_key,
                $row->kind,
                $row->reverses_entry_id === null ? null : $this->identity($row->reverses_entry_id),
                $row->reversal_reason,
                $row->source_type,
                $row->source_id,
                $row->posting_date,
                $this->identity($row->posted_by),
                $linesByEntry[$entryId] ?? [],
            );
        }

        return ['accounts' => $accountsById, 'entries' => $entries];
    }

    private function requireWarehouseAndCustomerAccess(int $actor, int $warehouseId, int $customerId): void
    {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
        $warehouse = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)->sharedLock()->first(['is_active']);
        $customer = $this->connection->table('customers')->useWritePdo()
            ->where('id', $customerId)->sharedLock()->first(['is_active']);
        if ($assignment === null || $warehouse === null || $warehouse->is_active !== true
            || $customer === null || $customer->is_active !== true) {
            throw new DomainException('Warehouse or customer is inactive or unavailable.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $ability, string $failureMessage, Closure $operation): mixed
    {
        $actor = $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Customer settlement requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Customer settlement requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Customer settlement access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated customer settlement actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Customer settlement requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid customer settlement UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid customer settlement record identity.');
        }

        return $id;
    }
}
