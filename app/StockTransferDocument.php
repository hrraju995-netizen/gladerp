<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Two-stage Warehouse Stock Transfer draft/review document: single source warehouse,
 * single distinct destination warehouse, unique product lines, and independent approval.
 */
final readonly class StockTransferDocument
{
    /**
     * @param  list<array{line_key: string, product_id: int, quantity: string}>  $lines
     */
    private function __construct(
        public string $transferKey,
        public int $sourceWarehouseId,
        public int $destinationWarehouseId,
        public string $transferDate,
        public array $lines,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  array<mixed>  $requestedLines
     */
    public static function draft(
        string $transferKey,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        string $transferDate,
        array $requestedLines,
        int $creatorId,
    ): self {
        self::validateKey($transferKey, 'Invalid stock transfer UUID.');
        self::validateWarehousesAndActor($sourceWarehouseId, $destinationWarehouseId, $creatorId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);
        $normalizedLines = self::normalizeLines($requestedLines);
        $hash = self::computeHash(
            $transferKey,
            $sourceWarehouseId,
            $destinationWarehouseId,
            $normalizedDate,
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $transferKey,
            $sourceWarehouseId,
            $destinationWarehouseId,
            $normalizedDate,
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
        string $transferDate,
        array $requestedLines,
    ): self {
        if ($actorId < 1 || $expectedVersion < 1) {
            throw new DomainException('Invalid stock transfer revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);
        $normalizedLines = self::normalizeLines($requestedLines);
        $hash = self::computeHash(
            $this->transferKey,
            $this->sourceWarehouseId,
            $this->destinationWarehouseId,
            $normalizedDate,
            $normalizedLines,
        );
        $nextWorkflow = $this->workflow->revise($actorId, $expectedVersion, $hash);
        if ($nextWorkflow === $this->workflow) {
            return $this;
        }

        return new self(
            $this->transferKey,
            $this->sourceWarehouseId,
            $this->destinationWarehouseId,
            $normalizedDate,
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

    public function returnToDraft(int $actorId, int $expectedVersion, string $reason): self
    {
        if ($this->workflow->state !== OrderApprovalState::Submitted) {
            throw new DomainException('Only a submitted stock transfer can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the stock transfer draft.');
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
            'source_warehouse_id',
            'destination_warehouse_id',
            'transfer_date',
            'lines',
            'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid stock transfer snapshot.');
        if (! is_string($data['transfer_key'])
            || ! is_int($data['source_warehouse_id'])
            || ! is_int($data['destination_warehouse_id'])
            || ! is_array($data['lines'])
            || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed stock transfer snapshot.');
        }

        self::validateKey($data['transfer_key'], 'Invalid stock transfer UUID.');
        self::validateWarehousesAndActor($data['source_warehouse_id'], $data['destination_warehouse_id'], 1);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($data['transfer_date']);
        $normalizedLines = self::normalizeLines($data['lines']);

        $expectedHash = self::computeHash(
            $data['transfer_key'],
            $data['source_warehouse_id'],
            $data['destination_warehouse_id'],
            $normalizedDate,
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['transfer_key'],
            $data['source_warehouse_id'],
            $data['destination_warehouse_id'],
            $normalizedDate,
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
            'transfer_key' => $this->transferKey,
            'source_warehouse_id' => $this->sourceWarehouseId,
            'destination_warehouse_id' => $this->destinationWarehouseId,
            'transfer_date' => $this->transferDate,
            'creation_hash' => $this->creationFingerprint,
            'lines' => $this->lines,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->transferKey,
            $this->sourceWarehouseId,
            $this->destinationWarehouseId,
            $this->transferDate,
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

    private static function validateWarehousesAndActor(int $sourceWarehouseId, int $destinationWarehouseId, int $actorId): void
    {
        if ($sourceWarehouseId < 1 || $destinationWarehouseId < 1 || $sourceWarehouseId === $destinationWarehouseId || $actorId < 1) {
            throw new DomainException('Invalid stock transfer warehouse or actor identity.');
        }
    }

    /**
     * @param  array<mixed>  $requestedLines
     * @return list<array{line_key: string, product_id: int, quantity: string}>
     */
    private static function normalizeLines(array $requestedLines): array
    {
        if (! array_is_list($requestedLines) || $requestedLines === [] || count($requestedLines) > 1000) {
            throw new DomainException('Stock transfer requires 1 to 1000 lines.');
        }

        $normalized = [];
        $seenLines = [];
        $seenProducts = [];
        $expectedKeys = ['line_key', 'product_id', 'quantity'];

        foreach ($requestedLines as $line) {
            if (! is_array($line)
                || count($line) !== count($expectedKeys)
                || array_diff($expectedKeys, array_keys($line)) !== []
                || ! is_string($line['line_key'])
                || ! is_int($line['product_id'])
                || $line['product_id'] < 1) {
                throw new DomainException('Invalid stock transfer line input.');
            }
            self::validateKey($line['line_key'], 'Invalid stock transfer line UUID.');
            if (isset($seenLines[$line['line_key']]) || isset($seenProducts[$line['product_id']])) {
                throw new DomainException('Duplicate line key or product in stock transfer.');
            }

            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Stock transfer line quantity must be positive.');
            }

            $seenLines[$line['line_key']] = true;
            $seenProducts[$line['product_id']] = true;
            $normalized[] = [
                'line_key' => $line['line_key'],
                'product_id' => $line['product_id'],
                'quantity' => $quantity->decimal(),
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{line_key: string, product_id: int, quantity: string}>  $lines
     */
    private static function computeHash(
        string $transferKey,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        string $transferDate,
        array $lines,
    ): string {
        return hash('sha256', json_encode([
            'stock_transfer',
            $transferKey,
            $sourceWarehouseId,
            $destinationWarehouseId,
            $transferDate,
            $lines,
        ], JSON_THROW_ON_ERROR));
    }
}
