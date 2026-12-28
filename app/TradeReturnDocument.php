<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * First-stage Trade Return document linked to a single posted Goods Receipt (Purchase Return)
 * or posted Sales Delivery (Sales Return), bounded by remaining returnable quantities per line
 * at the original fulfilment warehouse with independent approval (no self-approval).
 */
final readonly class TradeReturnDocument
{
    public const CONDITION_NOTE_PATTERN = '/\A(?=[^\p{C}]*[^\s\p{C}])[^\p{C}]+\z/u';

    /**
     * @param  list<array{
     *     order_line_key: string,
     *     product_id: int,
     *     quantity: string,
     *     condition_note: string
     * }>  $lines
     */
    private function __construct(
        public string $returnKey,
        public TradeOrderKind $orderKind,
        public string $fulfilmentKey,
        public int $fulfilmentVersion,
        public string $orderKey,
        public int $partyId,
        public int $warehouseId,
        public string $returnDate,
        public string $reason,
        public array $lines,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  array<string, string>  $alreadyReturnedByLine
     * @param  array<mixed>  $requestedLines
     */
    public static function draft(
        string $returnKey,
        TradeOrderKind $orderKind,
        string $fulfilmentKey,
        int $fulfilmentVersion,
        string $orderKey,
        int $partyId,
        int $warehouseId,
        string $returnDate,
        string $reason,
        array $fulfilledLines,
        array $alreadyReturnedByLine,
        array $requestedLines,
        int $creatorId,
    ): self {
        self::validateKeys($returnKey, $fulfilmentKey, $orderKey);
        self::validateIds($fulfilmentVersion, $partyId, $warehouseId, $creatorId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($returnDate);
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the trade return document.');
        }

        $normalizedLines = self::normalizeAndValidateLines($fulfilledLines, $alreadyReturnedByLine, $requestedLines);
        $hash = self::computeHash(
            $returnKey,
            $orderKind,
            $fulfilmentKey,
            $fulfilmentVersion,
            $orderKey,
            $partyId,
            $warehouseId,
            $normalizedDate,
            $reason,
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $returnKey,
            $orderKind,
            $fulfilmentKey,
            $fulfilmentVersion,
            $orderKey,
            $partyId,
            $warehouseId,
            $normalizedDate,
            $reason,
            $normalizedLines,
            hash('sha256', $creatorId.':'.$hash),
            $workflow,
        );
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  array<string, string>  $alreadyReturnedByLineExcludingSelf
     * @param  array<mixed>  $requestedLines
     */
    public function revise(
        int $actorId,
        int $expectedVersion,
        string $returnDate,
        string $reason,
        array $fulfilledLines,
        array $alreadyReturnedByLineExcludingSelf,
        array $requestedLines,
    ): self {
        if ($actorId < 1 || $expectedVersion < 1) {
            throw new DomainException('Invalid trade return revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($returnDate);
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the trade return revision.');
        }

        $normalizedLines = self::normalizeAndValidateLines(
            $fulfilledLines,
            $alreadyReturnedByLineExcludingSelf,
            $requestedLines,
        );
        $hash = self::computeHash(
            $this->returnKey,
            $this->orderKind,
            $this->fulfilmentKey,
            $this->fulfilmentVersion,
            $this->orderKey,
            $this->partyId,
            $this->warehouseId,
            $normalizedDate,
            $reason,
            $normalizedLines,
        );
        $nextWorkflow = $this->workflow->revise($actorId, $expectedVersion, $hash);
        if ($nextWorkflow === $this->workflow) {
            return $this;
        }

        return new self(
            $this->returnKey,
            $this->orderKind,
            $this->fulfilmentKey,
            $this->fulfilmentVersion,
            $this->orderKey,
            $this->partyId,
            $this->warehouseId,
            $normalizedDate,
            $reason,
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
            throw new DomainException('Only a submitted trade return can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reviewReturnReason)) {
            throw new DomainException('Provide a valid review return reason for the trade return draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  array<string, string>  $alreadyReturnedByLineExcludingSelf
     * @return array<string, string>
     */
    public function remainingReturnableByLine(
        array $fulfilledLines,
        array $alreadyReturnedByLineExcludingSelf,
    ): array {
        $catalog = self::validateFulfilledCatalog($fulfilledLines, $alreadyReturnedByLineExcludingSelf);
        $returnedNow = [];
        foreach ($this->lines as $line) {
            $key = $line['order_line_key'];
            if (! isset($catalog[$key]) || $catalog[$key]['product_id'] !== $line['product_id']) {
                throw new DomainException('Trade return line does not match the posted fulfilment.');
            }
            $returnedNow[$key] = StockQuantity::from($line['quantity'], 18);
        }

        $remaining = [];
        foreach ($catalog as $key => $info) {
            $used = $info['already_returned'];
            if (isset($returnedNow[$key])) {
                $used = $used->plus($returnedNow[$key]);
            }
            $remaining[$key] = $info['fulfilled']->minus($used)->decimal();
        }

        return $remaining;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'return_key',
            'order_kind',
            'fulfilment_key',
            'fulfilment_version',
            'order_key',
            'party_id',
            'warehouse_id',
            'return_date',
            'reason',
            'lines',
            'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid trade return snapshot.');
        if (! is_string($data['return_key'])
            || ! is_string($data['order_kind'])
            || ! is_string($data['fulfilment_key'])
            || ! is_int($data['fulfilment_version'])
            || ! is_string($data['order_key'])
            || ! is_int($data['party_id'])
            || ! is_int($data['warehouse_id'])
            || ! is_string($data['reason'])
            || ! is_array($data['lines'])
            || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed trade return snapshot.');
        }

        $orderKind = TradeOrderKind::tryFrom($data['order_kind']);
        if ($orderKind === null) {
            throw new DomainException('Invalid trade return order kind.');
        }
        self::validateKeys($data['return_key'], $data['fulfilment_key'], $data['order_key']);
        self::validateIds($data['fulfilment_version'], $data['party_id'], $data['warehouse_id'], 1);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($data['return_date']);
        if (! SupplierPaymentDocument::validReturnReason($data['reason'])) {
            throw new DomainException('Invalid trade return reason in snapshot.');
        }

        if (! array_is_list($data['lines']) || $data['lines'] === [] || count($data['lines']) > 1000) {
            throw new DomainException('Trade return snapshot requires 1 to 1000 lines.');
        }

        $normalizedLines = [];
        $seenLines = [];
        $lineKeys = ['order_line_key', 'product_id', 'quantity', 'condition_note'];
        foreach ($data['lines'] as $line) {
            if (! is_array($line)
                || count($line) !== count($lineKeys)
                || array_diff($lineKeys, array_keys($line)) !== []
                || ! is_string($line['order_line_key'])
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['order_line_key']) !== 1
                || isset($seenLines[$line['order_line_key']])
                || ! is_int($line['product_id']) || $line['product_id'] < 1
                || ! self::validConditionNote($line['condition_note'])) {
                throw new DomainException('Invalid trade return snapshot line.');
            }
            $qty = StockQuantity::from($line['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Trade return snapshot quantity must be positive.');
            }
            $seenLines[$line['order_line_key']] = true;
            $normalizedLines[] = [
                'order_line_key' => $line['order_line_key'],
                'product_id' => $line['product_id'],
                'quantity' => $qty->decimal(),
                'condition_note' => $line['condition_note'],
            ];
        }

        $expectedHash = self::computeHash(
            $data['return_key'],
            $orderKind,
            $data['fulfilment_key'],
            $data['fulfilment_version'],
            $data['order_key'],
            $data['party_id'],
            $data['warehouse_id'],
            $normalizedDate,
            $data['reason'],
            $normalizedLines,
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['return_key'],
            $orderKind,
            $data['fulfilment_key'],
            $data['fulfilment_version'],
            $data['order_key'],
            $data['party_id'],
            $data['warehouse_id'],
            $normalizedDate,
            $data['reason'],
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
            'return_key' => $this->returnKey,
            'order_kind' => $this->orderKind->value,
            'fulfilment_key' => $this->fulfilmentKey,
            'fulfilment_version' => $this->fulfilmentVersion,
            'order_key' => $this->orderKey,
            'party_id' => $this->partyId,
            'warehouse_id' => $this->warehouseId,
            'return_date' => $this->returnDate,
            'reason' => $this->reason,
            'creation_hash' => $this->creationFingerprint,
            'lines' => $this->lines,
            ...$this->workflow->snapshot(),
        ];
    }

    public static function validConditionNote(mixed $note): bool
    {
        return is_string($note)
            && mb_strlen($note) <= 250
            && preg_match(self::CONDITION_NOTE_PATTERN, $note) === 1;
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->returnKey,
            $this->orderKind,
            $this->fulfilmentKey,
            $this->fulfilmentVersion,
            $this->orderKey,
            $this->partyId,
            $this->warehouseId,
            $this->returnDate,
            $this->reason,
            $this->lines,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKeys(string $returnKey, string $fulfilmentKey, string $orderKey): void
    {
        foreach ([$returnKey, $fulfilmentKey, $orderKey] as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid trade return, fulfilment or order UUID.');
            }
        }
    }

    private static function validateIds(
        int $fulfilmentVersion,
        int $partyId,
        int $warehouseId,
        int $actorId,
    ): void {
        if ($fulfilmentVersion < 3
            || $fulfilmentVersion > 2147483647
            || $partyId < 1
            || $warehouseId < 1
            || $actorId < 1) {
            throw new DomainException('Invalid fulfilment revision, party, warehouse or actor identity.');
        }
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  array<string, string>  $alreadyReturnedByLine
     * @return array<string, array{
     *     product_id: int,
     *     fulfilled: StockQuantity,
     *     already_returned: StockQuantity,
     *     available: StockQuantity
     * }>
     */
    private static function validateFulfilledCatalog(array $fulfilledLines, array $alreadyReturnedByLine): array
    {
        if (! array_is_list($fulfilledLines) || $fulfilledLines === [] || count($fulfilledLines) > 1000) {
            throw new DomainException('Posted fulfilment lines are required.');
        }
        if (count($alreadyReturnedByLine) !== count($fulfilledLines)) {
            throw new DomainException('Complete prior return totals are required for fulfilment lines.');
        }

        $catalog = [];
        foreach ($fulfilledLines as $line) {
            if (! is_array($line)
                || ! is_string($line['order_line_key'] ?? null)
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['order_line_key']) !== 1
                || ! is_int($line['product_id'] ?? null) || $line['product_id'] < 1
                || isset($catalog[$line['order_line_key']])) {
                throw new DomainException('Invalid posted fulfilment line reference.');
            }
            $key = $line['order_line_key'];
            $fulfilled = StockQuantity::from($line['quantity'] ?? null, 18);
            if ($fulfilled->isZero()) {
                throw new DomainException('Fulfilled quantity must be positive.');
            }
            if (! array_key_exists($key, $alreadyReturnedByLine)) {
                throw new DomainException('Missing prior return total for fulfilment line.');
            }
            $alreadyReturned = StockQuantity::from($alreadyReturnedByLine[$key], 18);
            $available = $fulfilled->minus($alreadyReturned);

            $catalog[$key] = [
                'product_id' => $line['product_id'],
                'fulfilled' => $fulfilled,
                'already_returned' => $alreadyReturned,
                'available' => $available,
            ];
        }

        return $catalog;
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  array<string, string>  $alreadyReturnedByLine
     * @param  array<mixed>  $requestedLines
     * @return list<array{order_line_key: string, product_id: int, quantity: string, condition_note: string}>
     */
    private static function normalizeAndValidateLines(
        array $fulfilledLines,
        array $alreadyReturnedByLine,
        array $requestedLines,
    ): array {
        $catalog = self::validateFulfilledCatalog($fulfilledLines, $alreadyReturnedByLine);
        if (! array_is_list($requestedLines) || $requestedLines === [] || count($requestedLines) > count($catalog)) {
            throw new DomainException('Trade return requires between 1 and '.count($catalog).' lines.');
        }

        $requestedByKey = [];
        $expectedKeys = ['order_line_key', 'quantity', 'condition_note'];
        foreach ($requestedLines as $line) {
            if (! is_array($line)
                || count($line) !== count($expectedKeys)
                || array_diff($expectedKeys, array_keys($line)) !== []
                || ! is_string($line['order_line_key'])) {
                throw new DomainException('Invalid trade return line input.');
            }
            $key = $line['order_line_key'];
            if (! isset($catalog[$key]) || isset($requestedByKey[$key])) {
                throw new DomainException('Unknown or duplicate trade return line.');
            }
            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Trade return line quantity must be positive.');
            }
            $catalog[$key]['available']->minus($quantity);

            if (! self::validConditionNote($line['condition_note'])) {
                throw new DomainException('Provide a valid condition note for each returned line.');
            }

            $requestedByKey[$key] = [
                'order_line_key' => $key,
                'product_id' => $catalog[$key]['product_id'],
                'quantity' => $quantity->decimal(),
                'condition_note' => $line['condition_note'],
            ];
        }

        $normalized = [];
        foreach ($fulfilledLines as $fulfilledLine) {
            $key = $fulfilledLine['order_line_key'];
            if (isset($requestedByKey[$key])) {
                $normalized[] = $requestedByKey[$key];
            }
        }

        return $normalized;
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string, condition_note: string}>  $lines
     */
    private static function computeHash(
        string $returnKey,
        TradeOrderKind $orderKind,
        string $fulfilmentKey,
        int $fulfilmentVersion,
        string $orderKey,
        int $partyId,
        int $warehouseId,
        string $returnDate,
        string $reason,
        array $lines,
    ): string {
        return hash('sha256', json_encode([
            'trade_return',
            $returnKey,
            $orderKind->value,
            $fulfilmentKey,
            $fulfilmentVersion,
            $orderKey,
            $partyId,
            $warehouseId,
            $returnDate,
            $reason,
            $lines,
        ], JSON_THROW_ON_ERROR));
    }
}
