<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Warehouse-scoped Stock Adjustment & Damage draft/review document with explicit
 * reason, physical evidence reference, unique product lines, and independent approval
 * (no self-approval).
 */
final readonly class StockAdjustmentDocument
{
    /**
     * @param  list<array{line_key: string, product_id: int, quantity: string, note: string}>  $lines
     */
    private function __construct(
        public string $adjustmentKey,
        public StockAdjustmentKind $adjustmentKind,
        public int $warehouseId,
        public string $adjustmentDate,
        public string $reason,
        public string $evidenceReference,
        public array $lines,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  array<mixed>  $requestedLines
     */
    public static function draft(
        string $adjustmentKey,
        StockAdjustmentKind $adjustmentKind,
        int $warehouseId,
        string $adjustmentDate,
        string $reason,
        string $evidenceReference,
        array $requestedLines,
        int $creatorId,
    ): self {
        self::validateKey($adjustmentKey, 'Invalid stock adjustment UUID.');
        self::validateIds($warehouseId, $creatorId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($adjustmentDate);
        self::validateReasonAndEvidence($reason, $evidenceReference);
        $normalizedLines = self::normalizeLines($requestedLines);

        $hash = self::computeHash(
            $adjustmentKey,
            $adjustmentKind,
            $warehouseId,
            $normalizedDate,
            $reason,
            $evidenceReference,
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $adjustmentKey,
            $adjustmentKind,
            $warehouseId,
            $normalizedDate,
            $reason,
            $evidenceReference,
            $normalizedLines,
            hash('sha256', $creatorId.':'.$hash),
            $workflow,
        );
    }

    /**
     * @param  array<mixed>  $requestedLines
     */
    public function revise(
        int $actorId,
        int $expectedVersion,
        string $adjustmentDate,
        string $reason,
        string $evidenceReference,
        array $requestedLines,
    ): self {
        if ($actorId < 1 || $expectedVersion < 1) {
            throw new DomainException('Invalid stock adjustment revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($adjustmentDate);
        self::validateReasonAndEvidence($reason, $evidenceReference);
        $normalizedLines = self::normalizeLines($requestedLines);

        $hash = self::computeHash(
            $this->adjustmentKey,
            $this->adjustmentKind,
            $this->warehouseId,
            $normalizedDate,
            $reason,
            $evidenceReference,
            $normalizedLines,
        );
        $nextWorkflow = $this->workflow->revise($actorId, $expectedVersion, $hash);
        if ($nextWorkflow === $this->workflow) {
            return $this;
        }

        return new self(
            $this->adjustmentKey,
            $this->adjustmentKind,
            $this->warehouseId,
            $normalizedDate,
            $reason,
            $evidenceReference,
            $normalizedLines,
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

    public function returnToDraft(int $actorId, int $expectedVersion, string $reviewReturnReason): self
    {
        if ($this->workflow->state !== OrderApprovalState::Submitted) {
            throw new DomainException('Only a submitted stock adjustment can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reviewReturnReason)) {
            throw new DomainException('Provide a valid return reason for the stock adjustment draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'adjustment_key',
            'adjustment_kind',
            'warehouse_id',
            'adjustment_date',
            'reason',
            'evidence_reference',
            'lines',
            'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid stock adjustment snapshot.');
        if (! is_string($data['adjustment_key'])
            || ! is_string($data['adjustment_kind'])
            || ! is_int($data['warehouse_id'])
            || ! is_string($data['reason'])
            || ! is_string($data['evidence_reference'])
            || ! is_array($data['lines'])
            || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed stock adjustment snapshot.');
        }

        $kind = StockAdjustmentKind::tryFrom($data['adjustment_kind']);
        if ($kind === null) {
            throw new DomainException('Invalid stock adjustment kind.');
        }
        self::validateKey($data['adjustment_key'], 'Invalid stock adjustment UUID.');
        self::validateIds($data['warehouse_id'], 1);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($data['adjustment_date']);
        self::validateReasonAndEvidence($data['reason'], $data['evidence_reference']);
        $normalizedLines = self::normalizeLines($data['lines']);

        $expectedHash = self::computeHash(
            $data['adjustment_key'],
            $kind,
            $data['warehouse_id'],
            $normalizedDate,
            $data['reason'],
            $data['evidence_reference'],
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['adjustment_key'],
            $kind,
            $data['warehouse_id'],
            $normalizedDate,
            $data['reason'],
            $data['evidence_reference'],
            $normalizedLines,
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
            'adjustment_key' => $this->adjustmentKey,
            'adjustment_kind' => $this->adjustmentKind->value,
            'warehouse_id' => $this->warehouseId,
            'adjustment_date' => $this->adjustmentDate,
            'reason' => $this->reason,
            'evidence_reference' => $this->evidenceReference,
            'creation_hash' => $this->creationFingerprint,
            'lines' => $this->lines,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->adjustmentKey,
            $this->adjustmentKind,
            $this->warehouseId,
            $this->adjustmentDate,
            $this->reason,
            $this->evidenceReference,
            $this->lines,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKey(string $key, string $message): void
    {
        if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
            throw new DomainException($message);
        }
    }

    private static function validateIds(int $warehouseId, int $actorId): void
    {
        if ($warehouseId < 1 || $actorId < 1) {
            throw new DomainException('Invalid stock adjustment warehouse or actor identity.');
        }
    }

    private static function validateReasonAndEvidence(string $reason, string $evidenceReference): void
    {
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid stock adjustment reason.');
        }
        if (! TradeReturnDocument::validConditionNote($evidenceReference)) {
            throw new DomainException('Provide a valid physical evidence reference for the stock adjustment.');
        }
    }

    /**
     * @param  array<mixed>  $requestedLines
     * @return list<array{line_key: string, product_id: int, quantity: string, note: string}>
     */
    private static function normalizeLines(array $requestedLines): array
    {
        if (! array_is_list($requestedLines) || $requestedLines === [] || count($requestedLines) > 1000) {
            throw new DomainException('Stock adjustment requires 1 to 1000 lines.');
        }

        $normalized = [];
        $seenLines = [];
        $seenProducts = [];
        $expectedKeys = ['line_key', 'product_id', 'quantity', 'note'];

        foreach ($requestedLines as $line) {
            if (! is_array($line)
                || count($line) !== count($expectedKeys)
                || array_diff($expectedKeys, array_keys($line)) !== []
                || ! is_string($line['line_key'])
                || ! is_int($line['product_id'])
                || $line['product_id'] < 1
                || ! TradeReturnDocument::validConditionNote($line['note'])) {
                throw new DomainException('Invalid stock adjustment line input.');
            }
            self::validateKey($line['line_key'], 'Invalid stock adjustment line UUID.');
            if (isset($seenLines[$line['line_key']]) || isset($seenProducts[$line['product_id']])) {
                throw new DomainException('Duplicate line key or product in stock adjustment.');
            }

            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Stock adjustment line quantity must be positive.');
            }

            $seenLines[$line['line_key']] = true;
            $seenProducts[$line['product_id']] = true;
            $normalized[] = [
                'line_key' => $line['line_key'],
                'product_id' => $line['product_id'],
                'quantity' => $quantity->decimal(),
                'note' => $line['note'],
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{line_key: string, product_id: int, quantity: string, note: string}>  $lines
     */
    private static function computeHash(
        string $adjustmentKey,
        StockAdjustmentKind $adjustmentKind,
        int $warehouseId,
        string $adjustmentDate,
        string $reason,
        string $evidenceReference,
        array $lines,
    ): string {
        return hash('sha256', json_encode([
            'stock_adjustment',
            $adjustmentKey,
            $adjustmentKind->value,
            $warehouseId,
            $adjustmentDate,
            $reason,
            $evidenceReference,
            $lines,
        ], JSON_THROW_ON_ERROR));
    }
}
