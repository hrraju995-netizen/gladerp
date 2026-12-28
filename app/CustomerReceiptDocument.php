<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

/**
 * First-stage Customer Receipt document: one customer, one posted Sales Invoice,
 * and one Cash/Bank ledger account, with partial or full collection up to current due.
 */
final readonly class CustomerReceiptDocument
{
    private function __construct(
        public string $receiptKey,
        public string $invoiceKey,
        public int $customerId,
        public int $warehouseId,
        public int $cashBankAccountId,
        public string $receiptDate,
        public string $amountBdt,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    public static function draft(
        string $receiptKey,
        string $invoiceKey,
        int $customerId,
        int $warehouseId,
        int $cashBankAccountId,
        string $receiptDate,
        string $amountBdt,
        int $creatorId,
    ): self {
        self::validateKeys($receiptKey, $invoiceKey);
        self::validateIds($customerId, $warehouseId, $cashBankAccountId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);
        $hash = self::computeHash(
            $receiptKey,
            $invoiceKey,
            $customerId,
            $warehouseId,
            $cashBankAccountId,
            $normalizedDate,
            $normalizedAmount,
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $receiptKey,
            $invoiceKey,
            $customerId,
            $warehouseId,
            $cashBankAccountId,
            $normalizedDate,
            $normalizedAmount,
            hash('sha256', $creatorId.':'.$hash),
            $workflow,
        );
    }

    public function revise(
        int $actorId,
        int $expectedVersion,
        int $cashBankAccountId,
        string $receiptDate,
        string $amountBdt,
    ): self {
        if ($cashBankAccountId < 1) {
            throw new DomainException('Invalid cash or bank ledger account identity.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);
        $hash = self::computeHash(
            $this->receiptKey,
            $this->invoiceKey,
            $this->customerId,
            $this->warehouseId,
            $cashBankAccountId,
            $normalizedDate,
            $normalizedAmount,
        );
        $nextWorkflow = $this->workflow->revise($actorId, $expectedVersion, $hash);
        if ($nextWorkflow === $this->workflow) {
            return $this;
        }

        return new self(
            $this->receiptKey,
            $this->invoiceKey,
            $this->customerId,
            $this->warehouseId,
            $cashBankAccountId,
            $normalizedDate,
            $normalizedAmount,
            $this->creationFingerprint,
            $nextWorkflow,
        );
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->submit($actorId, $expectedVersion));
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->approve($actorId, $expectedVersion));
    }

    public function returnToDraft(int $actorId, int $expectedVersion, string $reason): self
    {
        if ($this->workflow->state !== OrderApprovalState::Submitted) {
            throw new DomainException('Only a submitted customer receipt can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the receipt draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * Verify this receipt does not exceed the invoice's current outstanding receivable
     * and return the projected remaining invoice balance in two-decimal BDT.
     */
    public function remainingInvoiceOutstandingAfterReceipt(string $currentOutstandingBdt): string
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,33})\.[0-9]{2}\z/', $currentOutstandingBdt) !== 1) {
            throw new DomainException('Current invoice outstanding must be a non-negative two-decimal BDT string.');
        }
        $outstanding = BigDecimal::of($currentOutstandingBdt)->toScale(2);
        $receipt = BigDecimal::of($this->amountBdt)->toScale(2);
        if ($receipt->compareTo($outstanding) > 0) {
            throw new DomainException('Receipt amount exceeds the current outstanding balance of this sales invoice.');
        }

        return (string) $outstanding->minus($receipt)->toScale(2);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'receipt_key', 'invoice_key', 'customer_id', 'warehouse_id', 'cash_bank_account_id',
            'receipt_date', 'amount_bdt', 'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid customer receipt snapshot.');
        if (! is_string($data['receipt_key']) || ! is_string($data['invoice_key'])
            || ! is_int($data['customer_id']) || ! is_int($data['warehouse_id'])
            || ! is_int($data['cash_bank_account_id']) || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed customer receipt snapshot.');
        }

        self::validateKeys($data['receipt_key'], $data['invoice_key']);
        self::validateIds($data['customer_id'], $data['warehouse_id'], $data['cash_bank_account_id']);
        $date = SupplierPaymentDocument::validateCalendarDate($data['receipt_date']);
        $amount = SupplierPaymentDocument::normalizeAmount($data['amount_bdt']);
        $expectedHash = self::computeHash(
            $data['receipt_key'],
            $data['invoice_key'],
            $data['customer_id'],
            $data['warehouse_id'],
            $data['cash_bank_account_id'],
            $date,
            $amount,
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['receipt_key'],
            $data['invoice_key'],
            $data['customer_id'],
            $data['warehouse_id'],
            $data['cash_bank_account_id'],
            $date,
            $amount,
            $data['creation_hash'],
            $workflow,
        );
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'receipt_key' => $this->receiptKey,
            'invoice_key' => $this->invoiceKey,
            'customer_id' => $this->customerId,
            'warehouse_id' => $this->warehouseId,
            'cash_bank_account_id' => $this->cashBankAccountId,
            'receipt_date' => $this->receiptDate,
            'amount_bdt' => $this->amountBdt,
            'creation_hash' => $this->creationFingerprint,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->receiptKey,
            $this->invoiceKey,
            $this->customerId,
            $this->warehouseId,
            $this->cashBankAccountId,
            $this->receiptDate,
            $this->amountBdt,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKeys(string $receiptKey, string $invoiceKey): void
    {
        foreach ([$receiptKey, $invoiceKey] as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid customer receipt or sales invoice UUID.');
            }
        }
    }

    private static function validateIds(int $customerId, int $warehouseId, int $cashBankAccountId): void
    {
        if ($customerId < 1 || $warehouseId < 1 || $cashBankAccountId < 1) {
            throw new DomainException('Invalid customer, warehouse or ledger account identity.');
        }
    }

    private static function computeHash(
        string $receiptKey,
        string $invoiceKey,
        int $customerId,
        int $warehouseId,
        int $cashBankAccountId,
        string $receiptDate,
        string $amountBdt,
    ): string {
        return hash('sha256', json_encode([
            'customer_receipt',
            $receiptKey,
            $invoiceKey,
            $customerId,
            $warehouseId,
            $cashBankAccountId,
            $receiptDate,
            $amountBdt,
        ], JSON_THROW_ON_ERROR));
    }
}
