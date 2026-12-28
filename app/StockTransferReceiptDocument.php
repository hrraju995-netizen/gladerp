<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Stage 2 Warehouse Stock Transfer Receipt draft/review document linked to a single
 * posted Stock Transfer Dispatch, supporting partial or full receipts bounded strictly
 * by remaining in-transit quantities per dispatch line (no automatic loss write-off).
 */
final readonly class StockTransferReceiptDocument
{
    /**
     * @param  list<array{
     *     transfer_line_key: string,
     *     product_id: int,
     *     dispatch_ledger_entry_id: int,
     *     quantity: string
     * }>  $lines
     */
    private function __construct(
        public string $receiptKey,
        public string $transferKey,
        public int $transferVersion,
        public int $sourceWarehouseId,
        public int $destinationWarehouseId,
        public string $receiptDate,
        public array $lines,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @param  array<string, string>  $alreadyReceivedByLine
     * @param  array<mixed>  $requestedLines
     */
    public static function draft(
        string $receiptKey,
        string $transferKey,
        int $transferVersion,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        string $receiptDate,
        array $dispatchedLines,
        array $alreadyReceivedByLine,
        array $requestedLines,
        int $creatorId,
    ): self {
        self::validateKeys($receiptKey, $transferKey);
        self::validateIds($transferVersion, $sourceWarehouseId, $destinationWarehouseId, $creatorId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);
        $normalizedLines = self::normalizeAndValidateLines($dispatchedLines, $alreadyReceivedByLine, $requestedLines);
        $hash = self::computeHash(
            $receiptKey,
            $transferKey,
            $transferVersion,
            $sourceWarehouseId,
            $destinationWarehouseId,
            $normalizedDate,
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $receiptKey,
            $transferKey,
            $transferVersion,
            $sourceWarehouseId,
            $destinationWarehouseId,
            $normalizedDate,
            $normalizedLines,
            hash('sha256', $creatorId.':'.$hash),
            $workflow,
        );
    }

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @param  array<string, string>  $alreadyReceivedByLineExcludingSelf
     * @param  array<mixed>  $requestedLines
     */
    public function revise(
        int $actorId,
        int $expectedVersion,
        string $receiptDate,
        array $dispatchedLines,
        array $alreadyReceivedByLineExcludingSelf,
        array $requestedLines,
    ): self {
        if ($actorId < 1 || $expectedVersion < 1) {
            throw new DomainException('Invalid stock transfer receipt revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);
        $normalizedLines = self::normalizeAndValidateLines(
            $dispatchedLines,
            $alreadyReceivedByLineExcludingSelf,
            $requestedLines,
        );
        $hash = self::computeHash(
            $this->receiptKey,
            $this->transferKey,
            $this->transferVersion,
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
            $this->receiptKey,
            $this->transferKey,
            $this->transferVersion,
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
            throw new DomainException('Only a submitted stock transfer receipt can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the stock transfer receipt draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @param  array<string, string>  $alreadyReceivedByLineExcludingSelf
     * @return array<string, string>
     */
    public function remainingInTransitByLine(
        array $dispatchedLines,
        array $alreadyReceivedByLineExcludingSelf,
    ): array {
        $catalog = self::validateDispatchedCatalog($dispatchedLines, $alreadyReceivedByLineExcludingSelf);
        $receivedNow = [];
        foreach ($this->lines as $line) {
            $key = $line['transfer_line_key'];
            if (! isset($catalog[$key])
                || $catalog[$key]['product_id'] !== $line['product_id']
                || $catalog[$key]['dispatch_ledger_entry_id'] !== $line['dispatch_ledger_entry_id']) {
                throw new DomainException('Transfer receipt line does not match the posted dispatch.');
            }
            $receivedNow[$key] = StockQuantity::from($line['quantity'], 18);
        }

        $remaining = [];
        foreach ($catalog as $key => $info) {
            $used = $info['already_received'];
            if (isset($receivedNow[$key])) {
                $used = $used->plus($receivedNow[$key]);
            }
            $remaining[$key] = $info['dispatched']->minus($used)->decimal();
        }

        return $remaining;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'receipt_key',
            'transfer_key',
            'transfer_version',
            'source_warehouse_id',
            'destination_warehouse_id',
            'receipt_date',
            'lines',
            'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid stock transfer receipt snapshot.');
        if (! is_string($data['receipt_key'])
            || ! is_string($data['transfer_key'])
            || ! is_int($data['transfer_version'])
            || ! is_int($data['source_warehouse_id'])
            || ! is_int($data['destination_warehouse_id'])
            || ! is_array($data['lines'])
            || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed stock transfer receipt snapshot.');
        }

        self::validateKeys($data['receipt_key'], $data['transfer_key']);
        self::validateIds(
            $data['transfer_version'],
            $data['source_warehouse_id'],
            $data['destination_warehouse_id'],
            1,
        );
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($data['receipt_date']);

        if (! array_is_list($data['lines']) || $data['lines'] === [] || count($data['lines']) > 1000) {
            throw new DomainException('Stock transfer receipt snapshot requires 1 to 1000 lines.');
        }

        $normalizedLines = [];
        $seenLines = [];
        $lineKeys = ['transfer_line_key', 'product_id', 'dispatch_ledger_entry_id', 'quantity'];
        foreach ($data['lines'] as $line) {
            if (! is_array($line)
                || count($line) !== count($lineKeys)
                || array_diff($lineKeys, array_keys($line)) !== []
                || ! is_string($line['transfer_line_key'])
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['transfer_line_key']) !== 1
                || isset($seenLines[$line['transfer_line_key']])
                || ! is_int($line['product_id']) || $line['product_id'] < 1
                || ! is_int($line['dispatch_ledger_entry_id']) || $line['dispatch_ledger_entry_id'] < 1) {
                throw new DomainException('Invalid stock transfer receipt snapshot line.');
            }
            $qty = StockQuantity::from($line['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Stock transfer receipt snapshot quantity must be positive.');
            }
            $seenLines[$line['transfer_line_key']] = true;
            $normalizedLines[] = [
                'transfer_line_key' => $line['transfer_line_key'],
                'product_id' => $line['product_id'],
                'dispatch_ledger_entry_id' => $line['dispatch_ledger_entry_id'],
                'quantity' => $qty->decimal(),
            ];
        }

        $expectedHash = self::computeHash(
            $data['receipt_key'],
            $data['transfer_key'],
            $data['transfer_version'],
            $data['source_warehouse_id'],
            $data['destination_warehouse_id'],
            $normalizedDate,
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['receipt_key'],
            $data['transfer_key'],
            $data['transfer_version'],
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
            'receipt_key' => $this->receiptKey,
            'transfer_key' => $this->transferKey,
            'transfer_version' => $this->transferVersion,
            'source_warehouse_id' => $this->sourceWarehouseId,
            'destination_warehouse_id' => $this->destinationWarehouseId,
            'receipt_date' => $this->receiptDate,
            'creation_hash' => $this->creationFingerprint,
            'lines' => $this->lines,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->receiptKey,
            $this->transferKey,
            $this->transferVersion,
            $this->sourceWarehouseId,
            $this->destinationWarehouseId,
            $this->receiptDate,
            $this->lines,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKeys(string $receiptKey, string $transferKey): void
    {
        foreach ([$receiptKey, $transferKey] as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid stock transfer receipt or dispatch UUID.');
            }
        }
    }

    private static function validateIds(
        int $transferVersion,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        int $actorId,
    ): void {
        if ($transferVersion < 3
            || $transferVersion > 2147483647
            || $sourceWarehouseId < 1
            || $destinationWarehouseId < 1
            || $sourceWarehouseId === $destinationWarehouseId
            || $actorId < 1) {
            throw new DomainException('Invalid transfer revision, warehouse or actor identity.');
        }
    }

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @param  array<string, string>  $alreadyReceivedByLine
     * @return array<string, array{
     *     product_id: int,
     *     dispatch_ledger_entry_id: int,
     *     dispatched: StockQuantity,
     *     already_received: StockQuantity,
     *     available: StockQuantity
     * }>
     */
    private static function validateDispatchedCatalog(array $dispatchedLines, array $alreadyReceivedByLine): array
    {
        if (! array_is_list($dispatchedLines) || $dispatchedLines === [] || count($dispatchedLines) > 1000) {
            throw new DomainException('Posted stock transfer dispatch lines are required.');
        }
        if (count($alreadyReceivedByLine) !== count($dispatchedLines)) {
            throw new DomainException('Complete prior receipt totals are required for transfer lines.');
        }

        $catalog = [];
        foreach ($dispatchedLines as $line) {
            if (! is_array($line)
                || ! is_string($line['line_key'] ?? null)
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['line_key']) !== 1
                || ! is_int($line['product_id'] ?? null) || $line['product_id'] < 1
                || ! is_int($line['dispatch_ledger_entry_id'] ?? null) || $line['dispatch_ledger_entry_id'] < 1
                || isset($catalog[$line['line_key']])) {
                throw new DomainException('Invalid posted transfer dispatch line reference.');
            }
            $key = $line['line_key'];
            $dispatched = StockQuantity::from($line['dispatched_quantity'] ?? null, 18);
            if ($dispatched->isZero()) {
                throw new DomainException('Dispatched transfer quantity must be positive.');
            }
            if (! array_key_exists($key, $alreadyReceivedByLine)) {
                throw new DomainException('Missing prior received total for transfer line.');
            }
            $alreadyReceived = StockQuantity::from($alreadyReceivedByLine[$key], 18);
            $available = $dispatched->minus($alreadyReceived);

            $catalog[$key] = [
                'product_id' => $line['product_id'],
                'dispatch_ledger_entry_id' => $line['dispatch_ledger_entry_id'],
                'dispatched' => $dispatched,
                'already_received' => $alreadyReceived,
                'available' => $available,
            ];
        }

        return $catalog;
    }

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @param  array<string, string>  $alreadyReceivedByLine
     * @param  array<mixed>  $requestedLines
     * @return list<array{transfer_line_key: string, product_id: int, dispatch_ledger_entry_id: int, quantity: string}>
     */
    private static function normalizeAndValidateLines(
        array $dispatchedLines,
        array $alreadyReceivedByLine,
        array $requestedLines,
    ): array {
        $catalog = self::validateDispatchedCatalog($dispatchedLines, $alreadyReceivedByLine);
        if (! array_is_list($requestedLines) || $requestedLines === [] || count($requestedLines) > count($catalog)) {
            throw new DomainException('Transfer receipt requires between 1 and '.count($catalog).' lines.');
        }

        $requestedByKey = [];
        $expectedKeys = ['transfer_line_key', 'quantity'];
        foreach ($requestedLines as $line) {
            if (! is_array($line)
                || count($line) !== count($expectedKeys)
                || array_diff($expectedKeys, array_keys($line)) !== []
                || ! is_string($line['transfer_line_key'])) {
                throw new DomainException('Invalid stock transfer receipt line input.');
            }
            $key = $line['transfer_line_key'];
            if (! isset($catalog[$key]) || isset($requestedByKey[$key])) {
                throw new DomainException('Unknown or duplicate transfer receipt line.');
            }
            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Transfer receipt line quantity must be positive.');
            }
            $catalog[$key]['available']->minus($quantity);

            $requestedByKey[$key] = [
                'transfer_line_key' => $key,
                'product_id' => $catalog[$key]['product_id'],
                'dispatch_ledger_entry_id' => $catalog[$key]['dispatch_ledger_entry_id'],
                'quantity' => $quantity->decimal(),
            ];
        }

        $normalized = [];
        foreach ($dispatchedLines as $dispatchedLine) {
            $key = $dispatchedLine['line_key'];
            if (isset($requestedByKey[$key])) {
                $normalized[] = $requestedByKey[$key];
            }
        }

        return $normalized;
    }

    /**
     * @param  list<array{transfer_line_key: string, product_id: int, dispatch_ledger_entry_id: int, quantity: string}>  $lines
     */
    private static function computeHash(
        string $receiptKey,
        string $transferKey,
        int $transferVersion,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        string $receiptDate,
        array $lines,
    ): string {
        return hash('sha256', json_encode([
            'stock_transfer_receipt',
            $receiptKey,
            $transferKey,
            $transferVersion,
            $sourceWarehouseId,
            $destinationWarehouseId,
            $receiptDate,
            $lines,
        ], JSON_THROW_ON_ERROR));
    }
}
