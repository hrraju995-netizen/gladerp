<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

/**
 * First-stage Supplier Payment document: one supplier, one posted Supplier Bill,
 * and one Cash/Bank ledger account, with partial or full settlement up to current due.
 */
final readonly class SupplierPaymentDocument
{
    public const AMOUNT_PATTERN = '/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,33})(?:\.([0-9]{1,2}))?\z/';

    public const UUID_V4_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public const RETURN_REASON_PATTERN = '/\A(?=[^\p{C}]*[^\s\p{C}])[^\p{C}]+\z/u';

    private function __construct(
        public string $paymentKey,
        public string $billKey,
        public int $supplierId,
        public int $warehouseId,
        public int $cashBankAccountId,
        public string $paymentDate,
        public string $amountBdt,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    public static function normalizeAmount(mixed $value): string
    {
        if (! is_string($value) || preg_match(self::AMOUNT_PATTERN, $value, $parts) !== 1) {
            throw new DomainException('Enter a positive payment amount in BDT with up to two decimal places.');
        }

        return $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    public static function validateCalendarDate(mixed $date): string
    {
        if (! is_string($date)
            || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new DomainException('Invalid payment or posting calendar date.');
        }

        return $date;
    }

    public static function validReturnReason(?string $reason): bool
    {
        return $reason !== null && mb_strlen($reason) <= 1000 && preg_match(self::RETURN_REASON_PATTERN, $reason) === 1;
    }

    public static function draft(
        string $paymentKey,
        string $billKey,
        int $supplierId,
        int $warehouseId,
        int $cashBankAccountId,
        string $paymentDate,
        string $amountBdt,
        int $creatorId,
    ): self {
        self::validateKeys($paymentKey, $billKey);
        self::validateIds($supplierId, $warehouseId, $cashBankAccountId);
        $normalizedDate = self::validateCalendarDate($paymentDate);
        $normalizedAmount = self::normalizeAmount($amountBdt);
        $hash = self::computeHash($paymentKey, $billKey, $supplierId, $warehouseId, $cashBankAccountId, $normalizedDate, $normalizedAmount);
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $paymentKey,
            $billKey,
            $supplierId,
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
        string $paymentDate,
        string $amountBdt,
    ): self {
        if ($cashBankAccountId < 1) {
            throw new DomainException('Invalid cash or bank ledger account identity.');
        }
        $normalizedDate = self::validateCalendarDate($paymentDate);
        $normalizedAmount = self::normalizeAmount($amountBdt);
        $hash = self::computeHash(
            $this->paymentKey,
            $this->billKey,
            $this->supplierId,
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
            $this->paymentKey,
            $this->billKey,
            $this->supplierId,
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
            throw new DomainException('Only a submitted supplier payment can be returned to draft.');
        }
        if (! self::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the payment draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * Verify this payment does not exceed the bill's current outstanding payable and return
     * the projected remaining bill balance in two-decimal BDT.
     */
    public function remainingBillOutstandingAfterPayment(string $currentOutstandingBdt): string
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,33})\.[0-9]{2}\z/', $currentOutstandingBdt) !== 1) {
            throw new DomainException('Current bill outstanding must be a non-negative two-decimal BDT string.');
        }
        $outstanding = BigDecimal::of($currentOutstandingBdt)->toScale(2);
        $payment = BigDecimal::of($this->amountBdt)->toScale(2);
        if ($payment->compareTo($outstanding) > 0) {
            throw new DomainException('Payment amount exceeds the current outstanding balance of this supplier bill.');
        }

        return (string) $outstanding->minus($payment)->toScale(2);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'payment_key', 'bill_key', 'supplier_id', 'warehouse_id', 'cash_bank_account_id',
            'payment_date', 'amount_bdt', 'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid supplier payment snapshot.');
        if (! is_string($data['payment_key']) || ! is_string($data['bill_key'])
            || ! is_int($data['supplier_id']) || ! is_int($data['warehouse_id'])
            || ! is_int($data['cash_bank_account_id']) || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed supplier payment snapshot.');
        }

        self::validateKeys($data['payment_key'], $data['bill_key']);
        self::validateIds($data['supplier_id'], $data['warehouse_id'], $data['cash_bank_account_id']);
        $date = self::validateCalendarDate($data['payment_date']);
        $amount = self::normalizeAmount($data['amount_bdt']);
        $expectedHash = self::computeHash(
            $data['payment_key'],
            $data['bill_key'],
            $data['supplier_id'],
            $data['warehouse_id'],
            $data['cash_bank_account_id'],
            $date,
            $amount,
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['payment_key'],
            $data['bill_key'],
            $data['supplier_id'],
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
            'payment_key' => $this->paymentKey,
            'bill_key' => $this->billKey,
            'supplier_id' => $this->supplierId,
            'warehouse_id' => $this->warehouseId,
            'cash_bank_account_id' => $this->cashBankAccountId,
            'payment_date' => $this->paymentDate,
            'amount_bdt' => $this->amountBdt,
            'creation_hash' => $this->creationFingerprint,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->paymentKey,
            $this->billKey,
            $this->supplierId,
            $this->warehouseId,
            $this->cashBankAccountId,
            $this->paymentDate,
            $this->amountBdt,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKeys(string $paymentKey, string $billKey): void
    {
        foreach ([$paymentKey, $billKey] as $key) {
            if (preg_match(self::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid supplier payment or bill UUID.');
            }
        }
    }

    private static function validateIds(int $supplierId, int $warehouseId, int $cashBankAccountId): void
    {
        if ($supplierId < 1 || $warehouseId < 1 || $cashBankAccountId < 1) {
            throw new DomainException('Invalid supplier, warehouse or ledger account identity.');
        }
    }

    private static function computeHash(
        string $paymentKey,
        string $billKey,
        int $supplierId,
        int $warehouseId,
        int $cashBankAccountId,
        string $paymentDate,
        string $amountBdt,
    ): string {
        return hash('sha256', json_encode([
            'supplier_payment',
            $paymentKey,
            $billKey,
            $supplierId,
            $warehouseId,
            $cashBankAccountId,
            $paymentDate,
            $amountBdt,
        ], JSON_THROW_ON_ERROR));
    }
}
