<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Quantity/approval source only, not a priced, issued or persisted commercial order.
 * partyId denotes a supplier for Purchase and a customer for Sales; the future
 * adapter must verify the party/product identities, active state and permissions.
 * orderKey is an internal stable UUID, not an approved business numbering scheme.
 */
final readonly class TradeOrderDocument
{
    /** @param list<array{line_key: string, product_id: int, quantity: string}> $lines */
    private function __construct(
        public TradeOrderKind $kind,
        public string $orderKey,
        public int $partyId,
        public int $warehouseId,
        public array $lines,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /** @param array<mixed> $lines */
    public static function draft(TradeOrderKind $kind, string $orderKey, int $creatorId, int $partyId, array $lines, int $warehouseId): self
    {
        self::key($orderKey);
        self::warehouse($warehouseId);
        $normalized = self::content($partyId, $lines);
        $hash = self::hash($kind, $orderKey, $partyId, $normalized, $warehouseId);

        return new self($kind, $orderKey, $partyId, $warehouseId, $normalized, OrderApprovalWorkflow::draft($creatorId, $hash));
    }

    /** @param array<mixed> $lines */
    public function revise(int $actorId, int $expectedVersion, int $partyId, array $lines, int $warehouseId): self
    {
        self::warehouse($warehouseId);
        $normalized = self::content($partyId, $lines);
        $workflow = $this->workflow->revise($actorId, $expectedVersion, self::hash($this->kind, $this->orderKey, $partyId, $normalized, $warehouseId));
        if ($workflow === $this->workflow) {
            return $this;
        }

        return new self($this->kind, $this->orderKey, $partyId, $warehouseId, $normalized, $workflow);
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->submit($actorId, $expectedVersion));
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->approve($actorId, $expectedVersion));
    }

    /** Future adapter must reject incompatible downstream processing before reopening. */
    public function returnToDraft(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * Calculation only. fulfilled must come from independently verified, locked
     * effective receipt/delivery records, never an HTTP-supplied cumulative total.
     */
    public function remaining(string $lineKey, StockQuantity $fulfilled): StockQuantity
    {
        if ($this->workflow->state !== OrderApprovalState::Approved
            || $this->workflow->approvedContentHash !== $this->workflow->contentHash) {
            throw new DomainException('An approved order revision is required.');
        }
        foreach ($this->lines as $line) {
            if ($line['line_key'] === $lineKey) {
                return StockQuantity::from($line['quantity'], 18)->minus($fulfilled);
            }
        }

        throw new DomainException('Order line is unavailable.');
    }

    /** Does not create a Goods Receipt or Delivery, reserve stock or provide idempotency. */
    public function remainingAfter(string $lineKey, StockQuantity $fulfilled, StockQuantity $additional): StockQuantity
    {
        if ($additional->isZero()) {
            throw new DomainException('Receipt or delivery quantity must be positive.');
        }

        return $this->remaining($lineKey, $fulfilled)->minus($additional);
    }

    /** Storage projection only; workflow events must be persisted separately. @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'kind' => $this->kind->value, 'order_key' => $this->orderKey,
            'party_id' => $this->partyId, 'warehouse_id' => $this->warehouseId, 'lines' => $this->lines,
            'workflow' => $this->workflow->snapshot(),
        ];
    }

    /**
     * Trusted storage only, never an HTTP restoration endpoint. Recompute the
     * fingerprint from validated contents rather than trusting stored hash fields.
     * Consistency is not authenticity: the adapter must verify record identity,
     * freshness, current permissions and downstream constraints under a lock.
     *
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $keys = ['kind', 'order_key', 'party_id', 'warehouse_id', 'lines', 'workflow'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []
            || ! is_string($data['kind']) || ! is_string($data['order_key'])
            || ! is_int($data['party_id']) || ! is_int($data['warehouse_id']) || ! is_array($data['lines']) || ! is_array($data['workflow'])) {
            throw new DomainException('Invalid trade order snapshot.');
        }
        $kind = TradeOrderKind::tryFrom($data['kind']);
        if ($kind === null) {
            throw new DomainException('Invalid trade order kind.');
        }
        self::key($data['order_key']);
        self::warehouse($data['warehouse_id']);
        $lines = self::content($data['party_id'], $data['lines']);
        $hash = self::hash($kind, $data['order_key'], $data['party_id'], $lines, $data['warehouse_id']);
        $workflow = OrderApprovalWorkflow::restore($data['workflow'], $hash);

        return new self($kind, $data['order_key'], $data['party_id'], $data['warehouse_id'], $lines, $workflow);
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self($this->kind, $this->orderKey, $this->partyId, $this->warehouseId, $this->lines, $workflow);
    }

    private static function warehouse(int $warehouseId): void
    {
        if ($warehouseId < 1) {
            throw new DomainException('A single warehouse is required.');
        }
    }

    private static function key(string $key): void
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
            throw new DomainException('Invalid internal order identity.');
        }
    }

    /** @param array<mixed> $lines
     * @return list<array{line_key: string, product_id: int, quantity: string}>
     */
    private static function content(int $partyId, array $lines): array
    {
        if ($partyId < 1 || ! array_is_list($lines) || $lines === [] || count($lines) > 1000) {
            throw new DomainException('Order requires a party and 1 to 1000 lines.');
        }
        $seen = [];
        $normalized = [];
        foreach ($lines as $line) {
            if (! is_array($line) || count($line) !== 3 || ! is_string($line['line_key'] ?? null)
                || ! is_int($line['product_id'] ?? null) || $line['product_id'] < 1 || ! array_key_exists('quantity', $line)) {
                throw new DomainException('Invalid order line.');
            }
            self::key($line['line_key']);
            if (isset($seen[$line['line_key']])) {
                throw new DomainException('Duplicate order line identity.');
            }
            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Ordered quantity must be positive.');
            }
            $seen[$line['line_key']] = true;
            $normalized[] = ['line_key' => $line['line_key'], 'product_id' => $line['product_id'], 'quantity' => $quantity->decimal()];
        }

        return $normalized;
    }

    /** @param list<array{line_key: string, product_id: int, quantity: string}> $lines */
    private static function hash(TradeOrderKind $kind, string $orderKey, int $partyId, array $lines, int $warehouseId): string
    {
        return hash('sha256', json_encode([$kind->value, $orderKey, $partyId, $lines, $warehouseId], JSON_THROW_ON_ERROR));
    }
}
