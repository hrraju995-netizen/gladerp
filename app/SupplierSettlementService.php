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
 * Unrouted Supplier Bill ledger posting, single-bill Supplier Payment draft/approval/posting,
 * linked journal reversal and Supplier Statement service.
 */
final class SupplierSettlementService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?FinancialPostingAuthorization $postingAuthorization = null,
    ) {}

    /**
     * Post a payable-determined Supplier Bill to the immutable General Ledger using accounts
     * supplied and authorized by FinancialPostingAuthorization.
     *
     * @return array{bill_key: string, journal_entry_id: string, payable_bdt: string, replayed: bool}
     */
    public function postSupplierBill(Request $request, string $billKey, string $entryKey, string $postingDate): array
    {
        $this->requireUuid($billKey, $entryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null) {
            throw new DomainException('Supplier Bill ledger posting is unavailable until COA mapping is approved.');
        }

        return $this->inTransaction(
            $request,
            'purchase.bills.post',
            'Supplier Bill posting was not confirmed. Reconcile using the original entry key.',
            function (int $actor) use ($billKey, $entryKey, $normalizedDate): array {
                $this->assertPostingDateOpen($normalizedDate);
                $draft = $this->connection->table('supplier_bill_drafts')->useWritePdo()
                    ->where('bill_key', $billKey)->lockForUpdate()->first(['supplier_id', 'warehouse_id', 'state', 'submitted_hash', 'correction_charges']);
                if (isset($draft->correction_charges)) {
                    throw new DomainException('Use corrected bill posting to review the approved charges.');
                }
                if ($draft === null || $draft->state !== 'approved' || ! is_string($draft->submitted_hash ?? null)) {
                    throw new DomainException('An approved Supplier Bill is required before posting.');
                }
                $supplierId = $this->identity($draft->supplier_id);
                $warehouseId = $this->identity($draft->warehouse_id);
                $this->requireWarehouseAndPartyAccess($actor, $warehouseId, $supplierId);

                $payable = $this->connection->table('supplier_bill_payables')->useWritePdo()
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('supplier_bill_draft_receipts as link')
                        ->join('goods_receipt_reversals as cancelled', 'cancelled.receipt_key', '=', 'link.receipt_key')
                        ->whereColumn('link.bill_key', 'supplier_bill_payables.bill_key'))
                    ->where('bill_key', $billKey)->where('supplier_id', $supplierId)->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()->first([
                        'payable_bdt', 'printed_total_bdt', 'goods_subtotal_bdt', 'approved_bill_hash',
                        'no_discount_confirmed', 'no_vat_tax_confirmed', 'no_ait_confirmed',
                        'no_freight_confirmed', 'no_other_charges_confirmed',
                    ]);
                if ($payable === null
                    || ! is_string($payable->approved_bill_hash ?? null)
                    || ! hash_equals($draft->submitted_hash, $payable->approved_bill_hash)
                    || $payable->payable_bdt !== $payable->goods_subtotal_bdt
                    || $payable->payable_bdt !== $payable->printed_total_bdt
                    || $payable->no_discount_confirmed !== true
                    || $payable->no_vat_tax_confirmed !== true
                    || $payable->no_ait_confirmed !== true
                    || $payable->no_freight_confirmed !== true
                    || $payable->no_other_charges_confirmed !== true) {
                    throw new DomainException('A finalized first-stage Supplier Bill payable is required before posting.');
                }

                $payableAmount = SupplierPaymentDocument::normalizeAmount($payable->payable_bdt);
                $mapping = $this->postingAuthorization->resolveSupplierBillPosting($this->connection, $billKey, $actor, $normalizedDate);
                $debitAccountId = $this->identity($mapping['debit_account_id'] ?? null);
                $payableAccountId = $this->identity($mapping['payable_account_id'] ?? null);
                if ($debitAccountId === $payableAccountId) {
                    throw new DomainException('Supplier Bill debit and payable accounts must be distinct.');
                }

                $postingHash = hash('sha256', json_encode([
                    'supplier_bill_posting',
                    $billKey,
                    $entryKey,
                    $supplierId,
                    $warehouseId,
                    $debitAccountId,
                    $payableAccountId,
                    $payableAmount,
                    $normalizedDate,
                    $payable->approved_bill_hash,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('supplier_bill_postings')->useWritePdo()
                    ->where('bill_key', $billKey)->lockForUpdate()->first(['journal_entry_id', 'posting_hash', 'payable_bdt']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Supplier Bill is already posted with different details.');
                    }
                    $existingJournalId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingJournalId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted Supplier Bill has been reversed.');
                    }

                    return [
                        'bill_key' => $billKey,
                        'journal_entry_id' => (string) $existingJournalId,
                        'payable_bdt' => SupplierPaymentDocument::normalizeAmount($existing->payable_bdt),
                        'replayed' => true,
                    ];
                }

                $this->requireSettlementAccounts([$debitAccountId => ['1210'], $payableAccountId => ['2100']]);

                $rawLines = [
                    ['account_id' => $debitAccountId, 'side' => 'debit', 'amount_bdt' => $payableAmount, 'supplier_id' => null, 'bill_key' => null],
                    ['account_id' => $payableAccountId, 'side' => 'credit', 'amount_bdt' => $payableAmount, 'supplier_id' => $supplierId, 'bill_key' => $billKey],
                ];
                $journalId = $this->insertPostedJournalEntry($entryKey, 'supplier_bill', $billKey, $normalizedDate, $actor, $rawLines);

                if (! $this->connection->table('supplier_bill_postings')->insert([
                    'bill_key' => $billKey,
                    'supplier_id' => $supplierId,
                    'warehouse_id' => $warehouseId,
                    'journal_entry_id' => $journalId,
                    'debit_account_id' => $debitAccountId,
                    'payable_account_id' => $payableAccountId,
                    'payable_bdt' => $payableAmount,
                    'posting_date' => $normalizedDate,
                    'posting_hash' => $postingHash,
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Supplier Bill posting record failed.');
                }

                return [
                    'bill_key' => $billKey,
                    'journal_entry_id' => (string) $journalId,
                    'payable_bdt' => $payableAmount,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * Create a single-bill Supplier Payment draft bounded by the bill's current outstanding balance.
     *
     * @return array{payment_key: string, bill_key: string, amount_bdt: string, projected_outstanding_bdt: string, replayed: bool}
     */
    public function createPaymentDraft(
        Request $request,
        string $paymentKey,
        string $billKey,
        int $cashBankAccountId,
        string $paymentDate,
        string $amountBdt,
    ): array {
        $this->requireUuid($paymentKey, $billKey);
        if ($cashBankAccountId < 1) {
            throw new DomainException('Invalid cash or bank ledger account.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($paymentDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);

        return $this->inTransaction(
            $request,
            'purchase.payments.create',
            'Supplier Payment draft was not confirmed. Reconcile using the original payment key.',
            function (int $actor) use ($paymentKey, $billKey, $cashBankAccountId, $normalizedDate, $normalizedAmount): array {
                $postedBill = $this->lockActivePostedBill($actor, $billKey);
                $this->requirePaymentAccounts($postedBill['payable_account_id'], $cashBankAccountId);

                $draft = SupplierPaymentDocument::draft(
                    $paymentKey,
                    $billKey,
                    $postedBill['supplier_id'],
                    $postedBill['warehouse_id'],
                    $cashBankAccountId,
                    $normalizedDate,
                    $normalizedAmount,
                    $actor,
                );
                $outstanding = $this->currentBillOutstandingBdt($billKey, $postedBill['payable_bdt']);
                $projectedRemaining = $draft->remainingBillOutstandingAfterPayment($outstanding);

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('supplier_payment_drafts')->insertOrIgnore([
                    ...$snapshot,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $stored = $this->connection->table('supplier_payment_drafts')->useWritePdo()
                    ->where('payment_key', $paymentKey)->lockForUpdate()->first();
                if ($stored === null
                    || $stored->bill_key !== $billKey
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Supplier Payment draft key conflicts with another document.');
                }
                if ($inserted === 0) {
                    $restored = $this->restorePaymentDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Supplier Payment replay requires reconciliation.');
                    }

                    return [
                        'payment_key' => $paymentKey,
                        'bill_key' => $billKey,
                        'amount_bdt' => $restored->amountBdt,
                        'projected_outstanding_bdt' => $projectedRemaining,
                        'replayed' => true,
                    ];
                }

                if ($inserted !== 1 || ! $this->connection->table('supplier_payment_events')->insert([
                    'payment_key' => $paymentKey,
                    'actor_id' => $actor,
                    'action' => 'created',
                    'reason' => null,
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Supplier Payment draft audit failed.');
                }

                return [
                    'payment_key' => $paymentKey,
                    'bill_key' => $billKey,
                    'amount_bdt' => $draft->amountBdt,
                    'projected_outstanding_bdt' => $projectedRemaining,
                    'replayed' => false,
                ];
            },
        );
    }

    public function revisePaymentDraft(
        Request $request,
        string $paymentKey,
        int $expectedVersion,
        int $cashBankAccountId,
        string $paymentDate,
        string $amountBdt,
    ): SupplierPaymentDocument {
        $this->requireUuid($paymentKey);
        if ($cashBankAccountId < 1 || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid Supplier Payment revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($paymentDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);

        return $this->inTransaction(
            $request,
            'purchase.payments.edit',
            'Supplier Payment revision was not confirmed. Check the payment draft state before retrying.',
            function (int $actor) use ($paymentKey, $expectedVersion, $cashBankAccountId, $normalizedDate, $normalizedAmount): SupplierPaymentDocument {
                [$before, $postedBill] = $this->lockPaymentDraftAndActiveBill($actor, $paymentKey);
                $this->requireUnpostedPayment($paymentKey);

                $this->requirePaymentAccounts($postedBill['payable_account_id'], $cashBankAccountId);

                $after = $before->revise($actor, $expectedVersion, $cashBankAccountId, $normalizedDate, $normalizedAmount);
                $outstanding = $this->currentBillOutstandingBdt($before->billKey, $postedBill['payable_bdt']);
                $after->remainingBillOutstandingAfterPayment($outstanding);
                if ($after === $before) {
                    return $before;
                }

                $now = now('UTC');
                $changed = $this->connection->table('supplier_payment_drafts')
                    ->where('payment_key', $paymentKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'cash_bank_account_id' => $after->cashBankAccountId,
                        'payment_date' => $after->paymentDate,
                        'amount_bdt' => $after->amountBdt,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1 || ! $this->connection->table('supplier_payment_events')->insert([
                    'payment_key' => $paymentKey,
                    'actor_id' => $actor,
                    'action' => 'revised',
                    'reason' => null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Supplier Payment revision update failed.');
                }

                return $after;
            },
        );
    }

    public function reviewPaymentDraft(
        Request $request,
        string $paymentKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): SupplierPaymentDocument {
        $this->requireUuid($paymentKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true) || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid Supplier Payment review request.');
        }

        return $this->inTransaction(
            $request,
            'purchase.payments.'.$action,
            'Supplier Payment review was not confirmed. Check the payment draft state before retrying.',
            function (int $actor) use ($paymentKey, $expectedVersion, $action, $reason): SupplierPaymentDocument {
                [$before, $postedBill] = $this->lockPaymentDraftAndActiveBill($actor, $paymentKey);
                $this->requireUnpostedPayment($paymentKey);
                if ($action !== 'return') {
                    $outstanding = $this->currentBillOutstandingBdt($before->billKey, $postedBill['payable_bdt']);
                    $before->remainingBillOutstandingAfterPayment($outstanding);
                }

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reason ?? ''),
                };

                $changed = $this->connection->table('supplier_payment_drafts')
                    ->where('payment_key', $paymentKey)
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
                if ($changed !== 1 || ! $this->connection->table('supplier_payment_events')->insert([
                    'payment_key' => $paymentKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Supplier Payment review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post an approved single-bill Supplier Payment against the bill's posted payable control
     * account and the payment's Cash/Bank asset account. Retries do not deduct a second time.
     *
     * @return array{
     *     payment_key: string,
     *     bill_key: string,
     *     journal_entry_id: string,
     *     amount_bdt: string,
     *     bill_outstanding_bdt: string,
     *     replayed: bool
     * }
     */
    public function postSupplierPayment(
        Request $request,
        string $paymentKey,
        int $expectedVersion,
        string $entryKey,
        string $postingDate,
    ): array {
        $this->requireUuid($paymentKey, $entryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null || $expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Supplier Payment posting is unavailable.');
        }

        return $this->inTransaction(
            $request,
            'purchase.payments.post',
            'Supplier Payment posting was not confirmed. Reconcile using the original payment key.',
            function (int $actor) use ($paymentKey, $expectedVersion, $entryKey, $normalizedDate): array {
                $this->assertPostingDateOpen($normalizedDate);
                [$payment, $postedBill] = $this->lockPaymentDraftAndActiveBill($actor, $paymentKey);
                if ($payment->workflow->state !== OrderApprovalState::Approved || $payment->workflow->version !== $expectedVersion) {
                    throw new DomainException('Supplier Payment must be approved at the expected version before posting.');
                }
                $this->postingAuthorization->authorizeSupplierPaymentPosting(
                    $this->connection,
                    $paymentKey,
                    $payment->billKey,
                    $payment->cashBankAccountId,
                    $actor,
                    $normalizedDate,
                );

                $payableAccountId = $postedBill['payable_account_id'];
                if ($payableAccountId === $payment->cashBankAccountId) {
                    throw new DomainException('Payable control and cash/bank accounts must be distinct.');
                }

                $postingHash = hash('sha256', json_encode([
                    'supplier_payment_posting',
                    $paymentKey,
                    $expectedVersion,
                    $payment->workflow->approvedContentHash,
                    $entryKey,
                    $payment->billKey,
                    $payment->supplierId,
                    $payment->warehouseId,
                    $payableAccountId,
                    $payment->cashBankAccountId,
                    $payment->amountBdt,
                    $normalizedDate,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('supplier_payment_postings')->useWritePdo()
                    ->where('payment_key', $paymentKey)->lockForUpdate()->first(['journal_entry_id', 'posting_hash']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Supplier Payment is already posted with different details.');
                    }
                    $existingJournalId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingJournalId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted Supplier Payment has been reversed.');
                    }
                    $currentOutstanding = $this->currentBillOutstandingBdt($payment->billKey, $postedBill['payable_bdt']);

                    return [
                        'payment_key' => $paymentKey,
                        'bill_key' => $payment->billKey,
                        'journal_entry_id' => (string) $existingJournalId,
                        'amount_bdt' => $payment->amountBdt,
                        'bill_outstanding_bdt' => $currentOutstanding,
                        'replayed' => true,
                    ];
                }

                $this->requirePaymentAccounts($payableAccountId, $payment->cashBankAccountId);

                $outstandingBefore = $this->currentBillOutstandingBdt($payment->billKey, $postedBill['payable_bdt']);
                $outstandingAfter = $payment->remainingBillOutstandingAfterPayment($outstandingBefore);

                $rawLines = [
                    [
                        'account_id' => $payableAccountId,
                        'side' => 'debit',
                        'amount_bdt' => $payment->amountBdt,
                        'supplier_id' => $payment->supplierId,
                        'bill_key' => $payment->billKey,
                    ],
                    [
                        'account_id' => $payment->cashBankAccountId,
                        'side' => 'credit',
                        'amount_bdt' => $payment->amountBdt,
                        'supplier_id' => null,
                        'bill_key' => null,
                    ],
                ];
                $journalId = $this->insertPostedJournalEntry($entryKey, 'supplier_payment', $paymentKey, $normalizedDate, $actor, $rawLines);

                if (! $this->connection->table('supplier_payment_postings')->insert([
                    'payment_key' => $paymentKey,
                    'bill_key' => $payment->billKey,
                    'supplier_id' => $payment->supplierId,
                    'warehouse_id' => $payment->warehouseId,
                    'journal_entry_id' => $journalId,
                    'payable_account_id' => $payableAccountId,
                    'cash_bank_account_id' => $payment->cashBankAccountId,
                    'amount_bdt' => $payment->amountBdt,
                    'posting_date' => $normalizedDate,
                    'posting_hash' => $postingHash,
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Supplier Payment posting record failed.');
                }

                return [
                    'payment_key' => $paymentKey,
                    'bill_key' => $payment->billKey,
                    'journal_entry_id' => (string) $journalId,
                    'amount_bdt' => $payment->amountBdt,
                    'bill_outstanding_bdt' => $outstandingAfter,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * Create an immutable linked reversal journal entry without editing or deleting posted rows.
     *
     * @return array{original_entry_id: string, reversal_entry_id: string, balanced_total_bdt: string, replayed: bool}
     */
    public function reversePostedJournalEntry(
        Request $request,
        int $journalEntryId,
        string $reversalEntryKey,
        string $reversalDate,
        string $reason,
        ?string $refundKey = null,
        ?string $applicationKey = null,
        bool $supplierCredit = false,
    ): array {
        $this->requireUuid($reversalEntryKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($reversalDate);
        $trimmedReason = trim($reason);
        if ($journalEntryId < 1 || $this->postingAuthorization === null || $trimmedReason === ''
            || mb_strlen($trimmedReason) > 1000 || preg_match('/[[:cntrl:]]/u', $trimmedReason) !== 0) {
            throw new DomainException('Journal reversal is unavailable or invalid.');
        }

        return $this->inTransaction(
            $request,
            'accounting.journals.reverse',
            'Journal reversal was not confirmed. Check the original entry before retrying.',
            function (int $actor) use ($journalEntryId, $reversalEntryKey, $normalizedDate, $trimmedReason, $refundKey, $applicationKey, $supplierCredit): array {
                $this->assertPostingDateOpen($normalizedDate);
                $originalRow = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('id', $journalEntryId)->lockForUpdate()->first();
                if ($originalRow === null || $originalRow->kind !== 'posting') {
                    throw new DomainException('An original posted journal entry is required for reversal.');
                }
                if ($normalizedDate < $originalRow->posting_date) {
                    throw new DomainException('Reversal date cannot precede the original posting date.');
                }

                if (in_array($originalRow->source_type, [SupplierDebitNote::SOURCE, SupplierDebitNote::RECEIPT_ADJUSTMENT, CustomerCreditNote::SOURCE, SalesDeliveryCogs::RETURN_SOURCE, SalesDeliveryCogs::SOURCE], true)) {
                    throw new DomainException('Return and cost journals require a linked correction.');
                }
                $creditLines = null;
                $linkedKey = $applicationKey ?? $refundKey;
                $isApplication = $originalRow->source_type === CustomerCreditApplication::SOURCE;
                if ($supplierCredit || in_array($originalRow->source_type, [SupplierCredit::REFUND, SupplierCredit::APPLICATION], true)) {
                    if (! $supplierCredit || $linkedKey === null || ($applicationKey !== null && $refundKey !== null)
                        || $originalRow->source_type !== ($applicationKey !== null ? SupplierCredit::APPLICATION : SupplierCredit::REFUND)
                        || $originalRow->entry_key !== $linkedKey) {
                        throw new DomainException('Use the matching supplier credit correction.');
                    }
                    $creditLines = $this->loadEntryLines($journalEntryId);
                    $this->lockSupplierCreditScope($originalRow, $creditLines, $actor);
                } elseif ($linkedKey !== null || $isApplication || $originalRow->source_type === CustomerCreditRefund::SOURCE) {
                    if ($linkedKey === null || ($applicationKey !== null && $refundKey !== null)
                        || $originalRow->source_type !== ($applicationKey !== null ? CustomerCreditApplication::SOURCE : CustomerCreditRefund::SOURCE)
                        || $originalRow->entry_key !== $linkedKey || $normalizedDate > now('Asia/Dhaka')->format('Y-m-d')) {
                        throw new DomainException('Use the matching credit transaction to record its reversal.');
                    }
                    $creditLines = $this->loadEntryLines($journalEntryId);
                    $this->lockCustomerCreditScope($originalRow, $creditLines, $actor);
                }
                if ($originalRow->source_type === 'supplier_bill') {
                    $billPosting = $this->connection->table('supplier_bill_postings')->useWritePdo()
                        ->where('bill_key', $originalRow->source_id)->where('journal_entry_id', $journalEntryId)
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('supplier_bill_drafts as corrected')
                            ->whereColumn('corrected.bill_key', 'supplier_bill_postings.bill_key')->whereNotNull('corrected.correction_charges'))
                        ->lockForUpdate()->first(['supplier_id', 'warehouse_id', 'payable_bdt']);
                    if ($billPosting === null) {
                        throw new DomainException('Posted Supplier Bill link is missing.');
                    }
                    $this->requireWarehouseAssignment($actor, $this->identity($billPosting->warehouse_id));
                } elseif ($originalRow->source_type === 'supplier_payment') {
                    $paymentLookup = $this->connection->table('supplier_payment_postings')->useWritePdo()
                        ->where('payment_key', $originalRow->source_id)->first(['bill_key']);
                    if ($paymentLookup === null || ! is_string($paymentLookup->bill_key ?? null)) {
                        throw new DomainException('Posted Supplier Payment link is missing.');
                    }
                    $this->connection->table('supplier_bill_postings')->useWritePdo()
                        ->where('bill_key', $paymentLookup->bill_key)->lockForUpdate()->first(['bill_key']);
                    $paymentPosting = $this->connection->table('supplier_payment_postings')->useWritePdo()
                        ->where('payment_key', $originalRow->source_id)->lockForUpdate()->first(['bill_key', 'warehouse_id']);
                    if ($paymentPosting === null || $paymentPosting->bill_key !== $paymentLookup->bill_key) {
                        throw new DomainException('Posted Supplier Payment link is missing.');
                    }
                    $this->requireWarehouseAssignment($actor, $this->identity($paymentPosting->warehouse_id));
                    $credits = new SupplierCredit($this->connection);
                    if ($credits->refunds([$paymentLookup->bill_key]) !== [] || $credits->movements([$paymentLookup->bill_key]) !== []) {
                        throw new DomainException('Reconcile supplier credit before reversing the payment.');
                    }
                } elseif ($originalRow->source_type === 'sales_invoice') {
                    $invoicePosting = $this->connection->table('sales_invoice_postings')->useWritePdo()
                        ->where('invoice_key', $originalRow->source_id)->lockForUpdate()->first(['customer_id', 'warehouse_id', 'receivable_bdt']);
                    if ($invoicePosting === null) {
                        throw new DomainException('Posted Sales Invoice link is missing.');
                    }
                    $this->requireWarehouseAssignment($actor, $this->identity($invoicePosting->warehouse_id));
                } elseif ($originalRow->source_type === 'customer_receipt') {
                    $receiptLookup = $this->connection->table('customer_receipt_postings')->useWritePdo()
                        ->where('receipt_key', $originalRow->source_id)->first(['invoice_key']);
                    if ($receiptLookup === null || ! is_string($receiptLookup->invoice_key ?? null)) {
                        throw new DomainException('Posted Customer Receipt link is missing.');
                    }
                    $this->connection->table('sales_invoice_postings')->useWritePdo()
                        ->where('invoice_key', $receiptLookup->invoice_key)->lockForUpdate()->first(['invoice_key']);
                    $receiptPosting = $this->connection->table('customer_receipt_postings')->useWritePdo()
                        ->where('receipt_key', $originalRow->source_id)->lockForUpdate()->first(['invoice_key', 'warehouse_id']);
                    if ($receiptPosting === null || $receiptPosting->invoice_key !== $receiptLookup->invoice_key) {
                        throw new DomainException('Posted Customer Receipt link is missing.');
                    }
                    $this->requireWarehouseAssignment($actor, $this->identity($receiptPosting->warehouse_id));
                    if ((new CustomerCreditRefund($this->connection))->totals([$receiptLookup->invoice_key]) !== []
                        || (new CustomerCreditApplication($this->connection))->movements([$receiptLookup->invoice_key]) !== []) {
                        throw new DomainException('Reconcile linked refunds or credit applications before reversing this receipt.');
                    }
                }

                $this->postingAuthorization->authorizeJournalReversal(
                    $this->connection,
                    $journalEntryId,
                    $actor,
                    $normalizedDate,
                    $trimmedReason,
                );

                $existingReversal = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('reverses_entry_id', $journalEntryId)->lockForUpdate()
                    ->first(['id', 'entry_key', 'posting_date', 'reversal_reason', 'balanced_total_bdt', 'posted_by']);
                if ($existingReversal !== null) {
                    if (($supplierCredit && ((int) $existingReversal->posted_by !== $actor || $existingReversal->balanced_total_bdt !== $originalRow->balanced_total_bdt))
                        || $existingReversal->entry_key !== $reversalEntryKey
                        || $existingReversal->posting_date !== $normalizedDate
                        || $existingReversal->reversal_reason !== $trimmedReason) {
                        throw new DomainException('Journal entry has already been reversed.');
                    }

                    return [
                        'original_entry_id' => (string) $journalEntryId,
                        'reversal_entry_id' => (string) $this->identity($existingReversal->id),
                        'balanced_total_bdt' => SupplierPaymentDocument::normalizeAmount($existingReversal->balanced_total_bdt),
                        'replayed' => true,
                    ];
                }

                if ($originalRow->source_type === 'supplier_bill' && ($this->activeSettledAmountForBill($originalRow->source_id)->isPositive()
                    || (new SupplierDebitNote($this->connection))->totals([$originalRow->source_id]) !== []
                    || (new SupplierCredit($this->connection))->movements([$originalRow->source_id]) !== [])) {
                    throw new DomainException('Reverse active Supplier Payments before reversing the posted Supplier Bill.');
                }
                if ($originalRow->source_type === 'sales_invoice' && ($this->activeSettledAmountForInvoice($originalRow->source_id)->isPositive()
                    || (new CustomerCreditNote($this->connection))->totals([$originalRow->source_id]) !== []
                    || (new CustomerCreditApplication($this->connection))->movements([$originalRow->source_id]) !== [])) {
                    throw new DomainException('Reverse active Customer Receipts before reversing the posted Sales Invoice.');
                }

                if ($supplierCredit && $normalizedDate !== now('Asia/Dhaka')->format('Y-m-d')) {
                    throw new DomainException('Reverse supplier credit on the current business date.');
                }
                if ($originalRow->source_type === SupplierCredit::APPLICATION) {
                    $target = $creditLines[0]['bill_key'];
                    $credits = new SupplierCredit($this->connection);
                    $net = $credits->movements([$target])[$target] ?? null;
                    $refunds = $credits->refunds([$target])[$target] ?? '0.00';
                    if ($net === null || $this->activeSettledAmountForBill($target)->minus($net)->minus($refunds)->compareTo($creditLines[0]['amount_bdt']) < 0) {
                        throw new DomainException('Reverse dependent supplier refunds or credit transfers first.');
                    }
                }
                if ($isApplication) {
                    $this->assertApplicationCanBeRestored($creditLines[1]['invoice_key'], $creditLines[1]['amount_bdt']);
                }
                $originalLines = $creditLines ?? $this->loadEntryLines($journalEntryId);
                $originalEntry = PostedJournalEntry::restore(
                    $journalEntryId,
                    $originalRow->entry_key,
                    $originalRow->kind,
                    null,
                    null,
                    $originalRow->source_type,
                    $originalRow->source_id,
                    $originalRow->posting_date,
                    $this->identity($originalRow->posted_by),
                    $originalLines,
                );

                $flippedLines = [];
                foreach ($originalEntry->lines as $line) {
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

                $reversalId = $this->insertJournalEntryRow(
                    $reversalEntryKey,
                    'reversal',
                    $journalEntryId,
                    $trimmedReason,
                    $originalEntry->sourceType,
                    $originalEntry->sourceId,
                    $normalizedDate,
                    $actor,
                    $flippedLines,
                );

                return [
                    'original_entry_id' => (string) $journalEntryId,
                    'reversal_entry_id' => (string) $reversalId,
                    'balanced_total_bdt' => $originalEntry->balancedTotalBdt,
                    'replayed' => false,
                ];
            },
        );
    }

    /** @return array<string,string|bool> */
    public function applyDebitNote(Request $request, string $from, string $to, string $note, string $key, string $amount, string $date): array
    {
        $this->requireUuid($from, $to, $note, $key);
        $amount = SupplierPaymentDocument::normalizeAmount($amount);
        $date = SupplierPaymentDocument::validateCalendarDate($date);

        return $this->inTransaction($request, 'purchase.debit-notes.apply', 'Credit application not confirmed. Check the original key.',
            function (int $actor) use ($from, $to, $note, $key, $amount, $date): array {
                $keys = [$from, $to];
                sort($keys, SORT_STRING);
                $bills = [];
                foreach ($keys as $bill) {
                    $bills[$bill] = $this->lockActivePostedBill($actor, $bill);
                }

                return (new SupplierCredit($this->connection))->apply($bills[$from], $bills[$to], $from, $to, $note, $key, $amount, $date, $actor);
            });
    }

    /** @return array<string,string|bool> */
    public function refundDebitNote(Request $request, string $bill, string $note, string $key, string $method, string $amount, string $date): array
    {
        $this->requireUuid($bill, $note, $key);
        $amount = SupplierPaymentDocument::normalizeAmount($amount);
        $date = SupplierPaymentDocument::validateCalendarDate($date);

        return $this->inTransaction($request, 'purchase.refunds.post', 'Supplier refund not confirmed. Check the original key.',
            function (int $actor) use ($bill, $note, $key, $method, $amount, $date): array {
                $posted = $this->lockActivePostedBill($actor, $bill);

                return (new SupplierCredit($this->connection))->refund($posted, $bill, $note, $key, $method, $amount, $date, $actor);
            });
    }

    /**
     * Derive a supplier's statement and per-bill outstanding balances from posted GL entries.
     *
     * @return array<string, mixed>
     */
    public function supplierStatement(Request $request, int $supplierId): array
    {
        if ($supplierId < 1) {
            throw new DomainException('Invalid supplier identity.');
        }

        return $this->inTransaction(
            $request,
            'accounting.payables.view',
            'Supplier statement is unavailable.',
            function (int $actor) use ($supplierId): array {
                $entryIds = $this->connection->table('journal_entry_lines')->useWritePdo()
                    ->join('supplier_bill_postings as bill', 'bill.bill_key', '=', 'journal_entry_lines.bill_key')
                    ->join('warehouse_assignments as assignment', 'assignment.warehouse_id', '=', 'bill.warehouse_id')
                    ->whereColumn('bill.supplier_id', 'journal_entry_lines.supplier_id')
                    ->where('journal_entry_lines.supplier_id', $supplierId)->where('assignment.user_id', $actor)
                    ->distinct()->orderBy('journal_entry_lines.journal_entry_id')
                    ->pluck('journal_entry_lines.journal_entry_id')->map(fn (mixed $id): int => $this->identity($id))->all();
                if ($entryIds === []) {
                    return [];
                }
                $supplier = $this->connection->table('suppliers')->useWritePdo()
                    ->where('id', $supplierId)->sharedLock()->first(['id', 'code', 'name']);
                if ($supplier === null) {
                    throw new DomainException('Supplier unavailable.');
                }

                $hydrated = $this->hydratePostedEntries($entryIds);
                $statement = GeneralLedgerReport::supplierStatement($supplierId, $hydrated['accounts'], $hydrated['entries']);
                $controlIds = array_keys(array_filter($hydrated['accounts'], static fn (array $account): bool => $account['code'] === '2100'));
                if (count($controlIds) !== 1 || count($hydrated['entries']) !== count($entryIds)) {
                    throw new DomainException('Cannot reconcile the supplier journals to account 2100.');
                }
                $controlId = $controlIds[0];
                foreach ($hydrated['entries'] as $entry) {
                    foreach ($entry->lines as $line) {
                        if (($line['account_id'] === $controlId) !== ($line['supplier_id'] === $supplierId)) {
                            throw new DomainException('Supplier attribution differs from the control account.');
                        }
                    }
                }
                $control = GeneralLedgerReport::accountStatement($controlId, $hydrated['accounts'], $hydrated['entries']);
                $signedBalance = ($control['closing_side'] === 'debit' ? '-' : '').$control['closing_balance_bdt'];
                if ($signedBalance !== $statement['closing_payable_bdt']) {
                    throw new DomainException('Supplier payable differs from the scoped General Ledger balance.');
                }

                return [
                    'supplier' => $supplier,
                    ...$statement,
                    'control_debit_bdt' => $control['debit_movement_bdt'],
                    'control_credit_bdt' => $control['credit_movement_bdt'],
                    'control_balance_bdt' => $signedBalance,
                ];
            },
        );
    }

    /**
     * Derive a single ledger account's running statement from posted General Ledger entries.
     *
     * @return array<string, mixed>
     */
    public function accountStatement(Request $request, int $accountId): array
    {
        if ($accountId < 1) {
            throw new DomainException('Invalid ledger account identity.');
        }

        return $this->inTransaction(
            $request,
            'accounting.ledger.view',
            'Account statement is unavailable.',
            function () use ($accountId): array {
                $account = $this->connection->table('ledger_accounts')->useWritePdo()
                    ->where('id', $accountId)->where('kind', 'ledger')->sharedLock()->first(['id', 'code', 'name', 'classification']);
                if ($account === null) {
                    throw new DomainException('Ledger account unavailable.');
                }

                $entryIds = $this->connection->table('journal_entry_lines')->useWritePdo()
                    ->where('account_id', $accountId)->distinct()->orderBy('journal_entry_id')
                    ->pluck('journal_entry_id')->map(fn (mixed $id): int => $this->identity($id))->all();
                $hydrated = $this->hydratePostedEntries($entryIds);
                $hydrated['accounts'][$accountId] = [
                    'code' => $account->code,
                    'name' => $account->name,
                    'classification' => LedgerAccountClass::from($account->classification),
                ];

                return GeneralLedgerReport::accountStatement($accountId, $hydrated['accounts'], $hydrated['entries']);
            },
        );
    }

    /**
     * Derive Trial Balance, Profit & Loss and Balance Sheet directly from posted GL entries.
     *
     * @return array{
     *     trial_balance: array<string, mixed>,
     *     profit_and_loss: array<string, mixed>,
     *     balance_sheet: array<string, mixed>
     * }
     */
    public function financialStatements(Request $request): array
    {
        return $this->inTransaction(
            $request,
            'accounting.reports.view',
            'Financial statements are unavailable.',
            function (): array {
                $entryIds = $this->connection->table('journal_entries')->useWritePdo()
                    ->orderBy('id')->pluck('id')->map(fn (mixed $id): int => $this->identity($id))->all();
                $hydrated = $this->hydratePostedEntries($entryIds);

                return [
                    'trial_balance' => GeneralLedgerReport::trialBalance($hydrated['accounts'], $hydrated['entries']),
                    'profit_and_loss' => GeneralLedgerReport::profitAndLoss($hydrated['accounts'], $hydrated['entries']),
                    'balance_sheet' => GeneralLedgerReport::balanceSheet($hydrated['accounts'], $hydrated['entries']),
                ];
            },
        );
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

    /**
     * Lock the posted bill before the payment draft so every settlement operation uses one lock order.
     *
     * @return array{SupplierPaymentDocument, array{supplier_id: int, warehouse_id: int, payable_account_id: int, payable_bdt: string, journal_entry_id: int}}
     */
    private function lockPaymentDraftAndActiveBill(int $actor, string $paymentKey): array
    {
        $lookup = $this->connection->table('supplier_payment_drafts')->useWritePdo()
            ->where('payment_key', $paymentKey)->first(['bill_key']);
        if ($lookup === null || ! is_string($lookup->bill_key ?? null)) {
            throw new DomainException('Supplier Payment draft unavailable.');
        }

        $postedBill = $this->lockActivePostedBill($actor, $lookup->bill_key);
        $stored = $this->connection->table('supplier_payment_drafts')->useWritePdo()
            ->where('payment_key', $paymentKey)->lockForUpdate()->first();
        if ($stored === null || $stored->bill_key !== $lookup->bill_key) {
            throw new DomainException('Supplier Payment draft unavailable.');
        }

        return [$this->restorePaymentDraft($stored), $postedBill];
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

    private function requireUnpostedPayment(string $paymentKey): void
    {
        $posted = $this->connection->table('supplier_payment_postings')->useWritePdo()
            ->where('payment_key', $paymentKey)->sharedLock()->first(['payment_key']);
        if ($posted !== null) {
            throw new DomainException('Posted Supplier Payment cannot be modified.');
        }
    }

    /**
     * @return array{supplier_id: int, warehouse_id: int, payable_account_id: int, payable_bdt: string, journal_entry_id: int}
     */
    private function lockActivePostedBill(int $actor, string $billKey): array
    {
        $postedBill = $this->connection->table('supplier_bill_postings')->useWritePdo()
            ->where('bill_key', $billKey)->lockForUpdate()
            ->first(['supplier_id', 'warehouse_id', 'payable_account_id', 'payable_bdt', 'journal_entry_id']);
        if ($postedBill === null) {
            throw new DomainException('A posted Supplier Bill is required.');
        }
        $supplierId = $this->identity($postedBill->supplier_id);
        $warehouseId = $this->identity($postedBill->warehouse_id);
        $journalEntryId = $this->identity($postedBill->journal_entry_id);
        $this->requireWarehouseAndPartyAccess($actor, $warehouseId, $supplierId);

        $reversed = $this->connection->table('journal_entries')->useWritePdo()
            ->where('reverses_entry_id', $journalEntryId)->sharedLock()->first(['id']);
        if ($reversed !== null) {
            throw new DomainException('The posted Supplier Bill has been reversed.');
        }

        return [
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouseId,
            'payable_account_id' => $this->identity($postedBill->payable_account_id),
            'payable_bdt' => SupplierPaymentDocument::normalizeAmount($postedBill->payable_bdt),
            'journal_entry_id' => $journalEntryId,
        ];
    }

    private function currentBillOutstandingBdt(string $billKey, string $postedPayableBdt): string
    {
        $billed = BigDecimal::of($postedPayableBdt)->toScale(2);
        $settled = $this->activeSettledAmountForBill($billKey);
        $debited = BigDecimal::of((new SupplierDebitNote($this->connection))->totals([$billKey])[$billKey] ?? '0.00');
        $credits = new SupplierCredit($this->connection);
        $refunded = BigDecimal::of($credits->refunds([$billKey])[$billKey] ?? '0.00');
        $transfer = $credits->movements([$billKey])[$billKey] ?? '0.00';
        $outstanding = $billed->minus($settled)->minus($debited)->plus($refunded)->plus($transfer)->toScale(2);
        if ($settled->compareTo($billed) > 0 || $debited->compareTo($billed) > 0) {
            throw new DomainException('Posted settlements exceed the posted Supplier Bill payable.');
        }

        return (string) BigDecimal::max($outstanding, '0.00');
    }

    private function activeSettledAmountForBill(string $billKey): BigDecimal
    {
        $rows = $this->connection->table('supplier_payment_postings as p')->useWritePdo()
            ->leftJoin('journal_entries as rev', 'rev.reverses_entry_id', '=', 'p.journal_entry_id')
            ->where('p.bill_key', $billKey)
            ->whereNull('rev.id')
            ->get(['p.amount_bdt']);

        $settled = BigDecimal::zero()->toScale(2);
        foreach ($rows as $row) {
            $settled = $settled->plus(BigDecimal::of(SupplierPaymentDocument::normalizeAmount($row->amount_bdt)))->toScale(2);
        }

        return $settled;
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

    private function requirePaymentAccounts(int $payableAccountId, int $cashBankAccountId): void
    {
        if ($payableAccountId === $cashBankAccountId) {
            throw new DomainException('Payable control and cash/bank accounts must be distinct.');
        }
        $this->requireSettlementAccounts([$payableAccountId => ['2100'], $cashBankAccountId => ['1110', '1120']]);
    }

    /** @param array<int, list<string>> $allowedCodesById */
    private function requireSettlementAccounts(array $allowedCodesById): void
    {
        ksort($allowedCodesById, SORT_NUMERIC);
        foreach ($allowedCodesById as $id => $allowedCodes) {
            $row = $this->connection->table('ledger_accounts')->useWritePdo()
                ->where('id', $id)->where('kind', 'ledger')->sharedLock()->first(['id', 'code', 'classification']);
            if ($row === null || ! in_array($row->code, $allowedCodes, true)) {
                throw new DomainException('The selected ledger code is not approved for this settlement line.');
            }
            $expectedClass = $row->code === '2100' ? LedgerAccountClass::Liabilities : LedgerAccountClass::Assets;
            if ($row->classification !== $expectedClass->value) {
                throw new DomainException('The settlement ledger classification does not match its approved code.');
            }
        }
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
        return $this->insertJournalEntryRow($entryKey, 'posting', null, null, $sourceType, $sourceId, $postingDate, $actor, $rawLines);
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
    private function insertJournalEntryRow(
        string $entryKey,
        string $kind,
        ?int $reversesEntryId,
        ?string $reversalReason,
        string $sourceType,
        string $sourceId,
        string $postingDate,
        int $actor,
        array $rawLines,
    ): int {
        $provisionalId = $reversesEntryId === null ? 1 : $reversesEntryId + 1;
        $validated = PostedJournalEntry::restore(
            $provisionalId,
            $entryKey,
            $kind,
            $reversesEntryId,
            $reversalReason,
            $sourceType,
            $sourceId,
            $postingDate,
            $actor,
            $rawLines,
        );

        $entryId = $this->connection->table('journal_entries')->insertGetId([
            'entry_key' => $validated->entryKey,
            'kind' => $validated->kind,
            'reverses_entry_id' => $validated->reversesEntryId,
            'reversal_reason' => $validated->reversalReason,
            'source_type' => $validated->sourceType,
            'source_id' => $validated->sourceId,
            'posting_date' => $validated->postingDate,
            'balanced_total_bdt' => $validated->balancedTotalBdt,
            'request_hash' => $validated->fingerprint(),
            'posted_by' => $actor,
            'posted_at' => now('UTC'),
        ]);
        if (! is_int($entryId) || $entryId < 1 || ($reversesEntryId !== null && $entryId <= $reversesEntryId)) {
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
     * @return list<array{
     *     account_id: int,
     *     side: 'debit'|'credit',
     *     amount_bdt: string,
     *     supplier_id: ?int,
     *     bill_key: ?string,
     *     customer_id: ?int,
     *     invoice_key: ?string
     * }>
     */
    private function loadEntryLines(int $journalEntryId): array
    {
        $rows = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->where('journal_entry_id', $journalEntryId)->orderBy('line_number')->get();
        $lines = [];
        foreach ($rows as $index => $row) {
            if ($this->identity($row->line_number) !== $index + 1) {
                throw new DomainException('Stored journal line sequence is invalid.');
            }
            $lines[] = [
                'account_id' => $this->identity($row->account_id),
                'side' => $row->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($row->amount_bdt),
                'supplier_id' => ($row->supplier_id ?? null) === null ? null : $this->identity($row->supplier_id),
                'bill_key' => $row->bill_key ?? null,
                'customer_id' => ($row->customer_id ?? null) === null ? null : $this->identity($row->customer_id),
                'invoice_key' => $row->invoice_key ?? null,
            ];
        }

        return $lines;
    }

    private function restorePaymentDraft(object $stored): SupplierPaymentDocument
    {
        return SupplierPaymentDocument::restore([
            'payment_key' => $stored->payment_key,
            'bill_key' => $stored->bill_key,
            'supplier_id' => $this->identity($stored->supplier_id),
            'warehouse_id' => $this->identity($stored->warehouse_id),
            'cash_bank_account_id' => $this->identity($stored->cash_bank_account_id),
            'payment_date' => $stored->payment_date,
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

    private function requireWarehouseAndPartyAccess(int $actor, int $warehouseId, int $supplierId): void
    {
        $this->requireWarehouseAssignment($actor, $warehouseId);
        $warehouse = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)->sharedLock()->first(['is_active']);
        $supplier = $this->connection->table('suppliers')->useWritePdo()
            ->where('id', $supplierId)->sharedLock()->first(['is_active']);
        if ($warehouse === null || $warehouse->is_active !== true || $supplier === null || $supplier->is_active !== true) {
            throw new DomainException('Warehouse or supplier is inactive or unavailable.');
        }
    }

    /** @param list<array<string,mixed>> $lines */
    private function lockSupplierCreditScope(object $entry, array $lines, int $actor): void
    {
        $note = explode(':', $entry->source_id, 2)[0];
        $this->requireUuid($note, $entry->entry_key);
        if ($entry->source_id !== $note.':'.$entry->entry_key || count($lines) !== 2
            || $lines[0]['side'] !== 'debit' || $lines[1]['side'] !== 'credit'
            || $lines[1]['supplier_id'] === null || $lines[1]['bill_key'] === null
            || $lines[0]['customer_id'] !== null || $lines[1]['customer_id'] !== null) {
            throw new DomainException('Invalid supplier credit journal.');
        }
        $original = PostedJournalEntry::posting((int) $entry->id, $entry->entry_key, $entry->source_type,
            $entry->source_id, $entry->posting_date, $this->identity($entry->posted_by), $lines);
        if ($original->balancedTotalBdt !== $entry->balanced_total_bdt || ! hash_equals($original->fingerprint(), $entry->request_hash)) {
            throw new DomainException('Supplier credit journal requires reconciliation.');
        }

        $ap = $lines[1];
        $bills = [$ap['bill_key'] => $ap['account_id']];
        if ($entry->source_type === SupplierCredit::APPLICATION) {
            if ($lines[0]['supplier_id'] !== $ap['supplier_id'] || $lines[0]['bill_key'] === null || $lines[0]['bill_key'] === $ap['bill_key']) {
                throw new DomainException('Invalid supplier credit transfer.');
            }
            $bills[$lines[0]['bill_key']] = $lines[0]['account_id'];
        } elseif ($lines[0]['supplier_id'] !== null || $lines[0]['account_id'] === $ap['account_id']) {
            throw new DomainException('Invalid supplier refund journal.');
        }
        ksort($bills, SORT_STRING);
        foreach ($bills as $billKey => $accountId) {
            $bill = $this->lockActivePostedBill($actor, $billKey);
            if ($bill['supplier_id'] !== $ap['supplier_id'] || $bill['payable_account_id'] !== $accountId) {
                throw new DomainException('Supplier bill scope mismatch.');
            }
        }
        if ($entry->source_type === SupplierCredit::REFUND) {
            $this->requireSettlementAccounts([$lines[0]['account_id'] => [config('business.coa.cash_in_hand'), config('business.coa.cash_at_bank')]]);
        }
        $allocation = $this->connection->table('journal_entries as note')->useWritePdo()
            ->join('journal_entry_lines as ap', 'ap.journal_entry_id', '=', 'note.id')
            ->where('note.kind', 'posting')->where('note.entry_key', $note)->where('note.source_type', SupplierDebitNote::SOURCE)
            ->where('note.posting_date', '<=', $entry->posting_date)
            ->where('ap.supplier_id', $ap['supplier_id'])->where('ap.bill_key', $ap['bill_key'])
            ->where('ap.account_id', $ap['account_id'])->where('ap.side', 'debit')->where('ap.amount_bdt', '>=', $ap['amount_bdt'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as undo')->whereColumn('undo.reverses_entry_id', 'note.id'))
            ->sharedLock()->first(['note.id']);
        if (! $allocation) {
            throw new DomainException('Active supplier debit note required.');
        }
    }

    /** @param list<array<string,mixed>> $lines */
    private function lockCustomerCreditScope(object $entry, array $lines, int $actor): void
    {
        $noteKey = explode(':', $entry->source_id, 2)[0];
        $this->requireUuid($noteKey, $entry->entry_key);
        $application = $entry->source_type === CustomerCreditApplication::SOURCE;
        if ($entry->source_id !== $noteKey.':'.$entry->entry_key || count($lines) !== 2
            || $lines[0]['side'] !== 'debit' || $lines[0]['invoice_key'] === null || $lines[0]['customer_id'] === null
            || $lines[1]['side'] !== 'credit' || $lines[1]['supplier_id'] !== null
            || ($application && ($lines[1]['customer_id'] !== $lines[0]['customer_id'] || $lines[1]['invoice_key'] === null
                || $lines[1]['invoice_key'] === $lines[0]['invoice_key']))
            || (! $application && ($lines[1]['customer_id'] !== null || $lines[0]['account_id'] === $lines[1]['account_id']))) {
            throw new DomainException('Invalid customer credit journal.');
        }
        $original = PostedJournalEntry::posting((int) $entry->id, $entry->entry_key, $entry->source_type,
            $entry->source_id, $entry->posting_date, $this->identity($entry->posted_by), $lines);
        if ($original->balancedTotalBdt !== $entry->balanced_total_bdt || ! hash_equals($original->fingerprint(), $entry->request_hash)) {
            throw new DomainException('Credit journal requires reconciliation.');
        }

        $ar = $lines[0];
        $accounts = [$ar['invoice_key'] => $ar['account_id']];
        if ($application) {
            $accounts[$lines[1]['invoice_key']] = $lines[1]['account_id'];
        }
        ksort($accounts, SORT_STRING);
        $invoiceIds = [];
        foreach ($accounts as $invoiceKey => $accountId) {
            $invoice = $this->connection->table('sales_invoice_postings')->useWritePdo()
                ->where('invoice_key', $invoiceKey)->lockForUpdate()
                ->first(['customer_id', 'warehouse_id', 'receivable_account_id', 'journal_entry_id']);
            if (! $invoice || (int) $invoice->customer_id !== $ar['customer_id'] || (int) $invoice->receivable_account_id !== $accountId) {
                throw new DomainException('Credit invoice scope mismatch.');
            }
            $this->requireWarehouseAssignment($actor, $this->identity($invoice->warehouse_id));
            $invoiceIds[] = $this->identity($invoice->journal_entry_id);
        }
        $note = $this->connection->table('journal_entries as note')->useWritePdo()
            ->join('journal_entry_lines as allocation', 'allocation.journal_entry_id', '=', 'note.id')
            ->where('note.entry_key', $noteKey)->where('note.kind', 'posting')->where('note.source_type', CustomerCreditNote::SOURCE)
            ->where('allocation.invoice_key', $ar['invoice_key'])->where('allocation.customer_id', $ar['customer_id'])
            ->where('allocation.account_id', $ar['account_id'])->where('allocation.side', 'credit')
            ->where('allocation.amount_bdt', '>=', $ar['amount_bdt'])->sharedLock()->first(['note.id']);
        if (! $note || $this->connection->table('journal_entries')->useWritePdo()
            ->whereIn('reverses_entry_id', [$note->id, ...$invoiceIds])->first(['id'])) {
            throw new DomainException('Active credit note and invoice required.');
        }
    }

    /** An invoice cannot fund more refunds and outgoing credits than its remaining receipts and incoming credits. */
    private function assertApplicationCanBeRestored(string $target, string $amount): void
    {
        $net = (new CustomerCreditApplication($this->connection))->movements([$target])[$target] ?? null;
        $refunds = (new CustomerCreditRefund($this->connection))->totals([$target])[$target] ?? '0.00';
        if ($net === null || $this->activeSettledAmountForInvoice($target)->minus($net)->minus($refunds)->compareTo($amount) < 0) {
            throw new DomainException('Reconcile dependent refunds or credit transfers before reversing this application.');
        }
    }

    private function requireWarehouseAssignment(int $actor, int $warehouseId): void
    {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
        if ($assignment === null) {
            throw new DomainException('Warehouse assignment access denied.');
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
            throw new DomainException('Financial settlement requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Financial settlement requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Financial settlement access changed.');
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
            throw new DomainException('Authenticated settlement actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Financial settlement requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid settlement UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid settlement record identity.');
        }

        return $id;
    }
}
