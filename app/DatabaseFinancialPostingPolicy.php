<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use DomainException;
use Illuminate\Database\Connection;

/**
 * Concrete COA-backed FinancialPostingAuthorization policy enforcing active actor,
 * open July-June fiscal period, approved source state, and canonical account codes.
 */
final class DatabaseFinancialPostingPolicy implements FinancialPostingAuthorization
{
    /** @var array<string, string> */
    private array $coaCodes;

    /**
     * @param  array<string, string>  $coaCodes
     */
    public function __construct(array $coaCodes = [])
    {
        $this->coaCodes = [
            'cash_in_hand' => '1110',
            'cash_at_bank' => '1120',
            'accounts_receivable' => '1130',
            'inventory_control' => '1210',
            'accounts_payable' => '2100',
            'sales_revenue' => '4100',
            ...$coaCodes,
        ];
    }

    /**
     * @return array{debit_account_id: int, payable_account_id: int}
     */
    public function resolveSupplierBillPosting(
        Connection $connection,
        string $billKey,
        int $actorId,
        string $postingDate,
    ): array {
        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);

        $approved = $connection->table('supplier_bill_drafts')->useWritePdo()
            ->where('bill_key', $billKey)
            ->where('state', OrderApprovalState::Approved->value)
            ->exists();
        if (! $approved) {
            throw new DomainException('Approved supplier bill is required before GL account resolution.');
        }

        return [
            'debit_account_id' => $this->resolveLedgerAccountId($connection, $this->coaCodes['inventory_control'], LedgerAccountClass::Assets),
            'payable_account_id' => $this->resolveLedgerAccountId($connection, $this->coaCodes['accounts_payable'], LedgerAccountClass::Liabilities),
        ];
    }

    public function authorizeSupplierPaymentPosting(
        Connection $connection,
        string $paymentKey,
        string $billKey,
        int $cashBankAccountId,
        int $actorId,
        string $postingDate,
    ): void {
        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);
        $this->assertCashOrBankAccount($connection, $cashBankAccountId);

        $approved = $connection->table('supplier_payment_drafts')->useWritePdo()
            ->where('payment_key', $paymentKey)
            ->where('bill_key', $billKey)
            ->where('state', OrderApprovalState::Approved->value)
            ->exists();
        if (! $approved) {
            throw new DomainException('Approved supplier payment draft is required before posting.');
        }
    }

    public function authorizeJournalReversal(
        Connection $connection,
        int $journalEntryId,
        int $actorId,
        string $reversalDate,
        string $reason,
    ): void {
        if ($journalEntryId < 1 || ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Valid journal entry and reversal reason are required.');
        }

        $normalizedDate = $this->assertActiveActorAndOpenPeriod($connection, $actorId, $reversalDate);
        $original = $connection->table('journal_entries')->useWritePdo()
            ->where('id', $journalEntryId)
            ->where('kind', 'posting')
            ->first(['id', 'posting_date']);
        if ($original === null) {
            throw new DomainException('Original posted journal entry was not found.');
        }
        if (is_string($original->posting_date ?? null) && $normalizedDate < $original->posting_date) {
            throw new DomainException('Journal reversal date cannot precede original posting date.');
        }
    }

    public function authorizeManualJournalPosting(
        Connection $connection,
        int $journalDraftId,
        int $actorId,
        string $postingDate,
    ): void {
        if ($journalDraftId < 1) {
            throw new DomainException('Invalid manual journal draft identity.');
        }

        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);
        $draft = $connection->table('journal_drafts')->useWritePdo()
            ->where('id', $journalDraftId)
            ->first(['id', 'state', 'created_by', 'submitted_by', 'approved_by']);
        if ($draft === null
            || $draft->state !== OrderApprovalState::Approved->value
            || $draft->approved_by === null
            || (string) $draft->approved_by === (string) $draft->created_by
            || (string) $draft->approved_by === (string) $draft->submitted_by) {
            throw new DomainException('Independently approved manual journal draft is required.');
        }
    }

    /**
     * @return array{receivable_account_id: int, credit_account_id: int}
     */
    public function resolveSalesInvoicePosting(
        Connection $connection,
        string $invoiceKey,
        int $actorId,
        string $postingDate,
    ): array {
        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);

        $approved = $connection->table('sales_invoice_drafts')->useWritePdo()
            ->where('invoice_key', $invoiceKey)
            ->where('state', OrderApprovalState::Approved->value)
            ->exists();
        if (! $approved) {
            throw new DomainException('Approved sales invoice is required before GL account resolution.');
        }

        return [
            'receivable_account_id' => $this->resolveLedgerAccountId($connection, $this->coaCodes['accounts_receivable'], LedgerAccountClass::Assets),
            'credit_account_id' => $this->resolveLedgerAccountId($connection, $this->coaCodes['sales_revenue'], LedgerAccountClass::Income),
        ];
    }

    public function authorizeCustomerReceiptPosting(
        Connection $connection,
        string $receiptKey,
        string $invoiceKey,
        int $cashBankAccountId,
        int $actorId,
        string $postingDate,
    ): void {
        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);
        $this->assertCashOrBankAccount($connection, $cashBankAccountId);

        $approved = $connection->table('customer_receipt_drafts')->useWritePdo()
            ->where('receipt_key', $receiptKey)
            ->where('invoice_key', $invoiceKey)
            ->where('state', OrderApprovalState::Approved->value)
            ->exists();
        if (! $approved) {
            throw new DomainException('Approved customer receipt draft is required before posting.');
        }
    }

    private function assertActiveActorAndOpenPeriod(Connection $connection, int $actorId, string $postingDate): string
    {
        if ($actorId < 1) {
            throw new DomainException('Posting actor identity is invalid.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);

        $actorActive = $connection->table('users')->useWritePdo()
            ->where('id', $actorId)
            ->where('account_state', AccountState::Active->value)
            ->exists();
        if (! $actorActive) {
            throw new DomainException('Posting actor account is not active.');
        }

        $locks = $connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $normalizedDate)
            ->where('end_date', '>=', $normalizedDate)
            ->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($normalizedDate, $locks);

        return $normalizedDate;
    }

    private function assertCashOrBankAccount(Connection $connection, int $cashBankAccountId): void
    {
        if ($cashBankAccountId < 1) {
            throw new DomainException('Invalid cash or bank ledger account.');
        }
        $row = $connection->table('ledger_accounts')->useWritePdo()
            ->where('id', $cashBankAccountId)
            ->where('kind', 'ledger')
            ->first(['id', 'code', 'classification']);
        $allowedCodes = [$this->coaCodes['cash_in_hand'], $this->coaCodes['cash_at_bank']];
        if ($row === null
            || $row->classification !== LedgerAccountClass::Assets->value
            || ! in_array($row->code, $allowedCodes, true)) {
            throw new DomainException('Selected cash or bank account is not an approved settlement asset ledger account.');
        }
    }

    private function resolveLedgerAccountId(
        Connection $connection,
        string $code,
        LedgerAccountClass $expectedClass,
    ): int {
        $row = $connection->table('ledger_accounts')->useWritePdo()
            ->where('code', $code)
            ->where('kind', 'ledger')
            ->first(['id', 'classification']);
        if ($row === null || $row->classification !== $expectedClass->value) {
            throw new DomainException("Required Chart of Accounts code {$code} ({$expectedClass->value}) is not configured.");
        }

        $id = filter_var($row->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($id)) {
            throw new DomainException("Invalid ledger account identity for code {$code}.");
        }

        return $id;
    }
}
