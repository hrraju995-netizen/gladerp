<?php

declare(strict_types=1);

namespace App;

use Illuminate\Database\Connection;

/**
 * Unbound financial posting policy: no concrete implementation or container binding exists
 * until Chart of Accounts mappings, valuation policy, fiscal period rules and posting roles
 * are explicitly approved by the owner. Never assume account codes or default accounts.
 */
interface FinancialPostingAuthorization
{
    /**
     * Resolve and authorize the approved debit ledger account and Accounts Payable control
     * ledger account for a payable-determined Supplier Bill within the active transaction.
     *
     * @return array{debit_account_id: int, payable_account_id: int}
     */
    public function resolveSupplierBillPosting(
        Connection $connection,
        string $billKey,
        int $actorId,
        string $postingDate,
    ): array;

    /**
     * Authorize posting an approved single-bill Supplier Payment against an approved Cash/Bank
     * asset ledger account within the active transaction.
     */
    public function authorizeSupplierPaymentPosting(
        Connection $connection,
        string $paymentKey,
        string $billKey,
        int $cashBankAccountId,
        int $actorId,
        string $postingDate,
    ): void;

    /**
     * Authorize creating an immutable linked reversal journal entry within the active transaction.
     */
    public function authorizeJournalReversal(
        Connection $connection,
        int $journalEntryId,
        int $actorId,
        string $reversalDate,
        string $reason,
    ): void;

    /**
     * Authorize posting an independently approved manual Journal Voucher draft within
     * the active transaction after COA and opening/manual-journal policies are approved.
     */
    public function authorizeManualJournalPosting(
        Connection $connection,
        int $journalDraftId,
        int $actorId,
        string $postingDate,
    ): void;

    /**
     * Resolve and authorize the approved Accounts Receivable control ledger account and
     * Income credit ledger account for a receivable-determined Sales Invoice within the active transaction.
     *
     * @return array{receivable_account_id: int, credit_account_id: int}
     */
    public function resolveSalesInvoicePosting(
        Connection $connection,
        string $invoiceKey,
        int $actorId,
        string $postingDate,
    ): array;

    /**
     * Authorize posting an approved single-invoice Customer Receipt against an approved
     * Cash/Bank asset ledger account within the active transaction.
     */
    public function authorizeCustomerReceiptPosting(
        Connection $connection,
        string $receiptKey,
        string $invoiceKey,
        int $cashBankAccountId,
        int $actorId,
        string $postingDate,
    ): void;
}
