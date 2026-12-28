<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * First-stage Contra Voucher / Internal Cash-Bank Transfer document: distinct
 * source and destination asset ledger accounts, exact two-decimal BDT amount,
 * non-blank reference note, and independent approval (no self-approval).
 */
final readonly class ContraTransferDocument
{
    private function __construct(
        public string $transferKey,
        public int $sourceAccountId,
        public int $destinationAccountId,
        public string $transferDate,
        public string $amountBdt,
        public string $referenceNote,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    public static function draft(
        string $transferKey,
        int $sourceAccountId,
        int $destinationAccountId,
        string $transferDate,
        string $amountBdt,
        string $referenceNote,
        int $creatorId,
    ): self {
        self::validateKey($transferKey);
        self::validateAccounts($sourceAccountId, $destinationAccountId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);
        if (! TradeReturnDocument::validConditionNote($referenceNote)) {
            throw new DomainException('Provide a valid reference note for the contra transfer.');
        }

        $hash = self::computeHash(
            $transferKey,
            $sourceAccountId,
            $destinationAccountId,
            $normalizedDate,
            $normalizedAmount,
            $referenceNote,
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $transferKey,
            $sourceAccountId,
            $destinationAccountId,
            $normalizedDate,
            $normalizedAmount,
            $referenceNote,
            hash('sha256', $creatorId.':'.$hash),
            $workflow,
        );
    }

    public function revise(
        int $actorId,
        int $expectedVersion,
        int $sourceAccountId,
        int $destinationAccountId,
        string $transferDate,
        string $amountBdt,
        string $referenceNote,
    ): self {
        self::validateAccounts($sourceAccountId, $destinationAccountId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($amountBdt);
        if (! TradeReturnDocument::validConditionNote($referenceNote)) {
            throw new DomainException('Provide a valid reference note for the contra transfer.');
        }

        $hash = self::computeHash(
            $this->transferKey,
            $sourceAccountId,
            $destinationAccountId,
            $normalizedDate,
            $normalizedAmount,
            $referenceNote,
        );
        $nextWorkflow = $this->workflow->revise($actorId, $expectedVersion, $hash);
        if ($nextWorkflow === $this->workflow) {
            return $this;
        }

        return new self(
            $this->transferKey,
            $sourceAccountId,
            $destinationAccountId,
            $normalizedDate,
            $normalizedAmount,
            $referenceNote,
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
            throw new DomainException('Only a submitted contra transfer can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the contra transfer draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'transfer_key',
            'source_account_id',
            'destination_account_id',
            'transfer_date',
            'amount_bdt',
            'reference_note',
            'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid contra transfer snapshot.');
        if (! is_string($data['transfer_key'])
            || ! is_int($data['source_account_id'])
            || ! is_int($data['destination_account_id'])
            || ! is_string($data['reference_note'])
            || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed contra transfer snapshot.');
        }

        self::validateKey($data['transfer_key']);
        self::validateAccounts($data['source_account_id'], $data['destination_account_id']);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($data['transfer_date']);
        $normalizedAmount = SupplierPaymentDocument::normalizeAmount($data['amount_bdt']);
        if (! TradeReturnDocument::validConditionNote($data['reference_note'])) {
            throw new DomainException('Invalid contra transfer reference note in snapshot.');
        }

        $expectedHash = self::computeHash(
            $data['transfer_key'],
            $data['source_account_id'],
            $data['destination_account_id'],
            $normalizedDate,
            $normalizedAmount,
            $data['reference_note'],
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['transfer_key'],
            $data['source_account_id'],
            $data['destination_account_id'],
            $normalizedDate,
            $normalizedAmount,
            $data['reference_note'],
            $data['creation_hash'],
            $workflow,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'transfer_key' => $this->transferKey,
            'source_account_id' => $this->sourceAccountId,
            'destination_account_id' => $this->destinationAccountId,
            'transfer_date' => $this->transferDate,
            'amount_bdt' => $this->amountBdt,
            'reference_note' => $this->referenceNote,
            'creation_hash' => $this->creationFingerprint,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->transferKey,
            $this->sourceAccountId,
            $this->destinationAccountId,
            $this->transferDate,
            $this->amountBdt,
            $this->referenceNote,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKey(string $transferKey): void
    {
        if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $transferKey) !== 1) {
            throw new DomainException('Invalid contra transfer UUID.');
        }
    }

    private static function validateAccounts(int $sourceAccountId, int $destinationAccountId): void
    {
        if ($sourceAccountId < 1 || $destinationAccountId < 1 || $sourceAccountId === $destinationAccountId) {
            throw new DomainException('Contra transfer requires distinct source and destination accounts.');
        }
    }

    private static function computeHash(
        string $transferKey,
        int $sourceAccountId,
        int $destinationAccountId,
        string $transferDate,
        string $amountBdt,
        string $referenceNote,
    ): string {
        return hash('sha256', json_encode([
            'contra_transfer',
            $transferKey,
            $sourceAccountId,
            $destinationAccountId,
            $transferDate,
            $amountBdt,
            $referenceNote,
        ], JSON_THROW_ON_ERROR));
    }
}
