<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Draft calculation only. The future persistence adapter must authenticate the
 * actor, authorize the action and warehouse, lock the approved order, verify
 * current effective fulfilment and persist the draft and audit atomically.
 * An object or snapshot is not proof of authorization or database persistence.
 */
final readonly class TradeFulfilmentDraft
{
    public const RETURN_REASON_PATTERN = '/\A(?=[^\x00-\x1f\x7f]*[^\s\p{C}])[^\x00-\x1f\x7f]+\z/u';

    private function __construct(
        public TradeFulfilmentRequest $request,
        public int $creatorId,
        public int $lastEditorId,
        public int $version,
        public string $creationFingerprint,
        public OrderApprovalState $state = OrderApprovalState::Draft,
        public ?int $submittedBy = null,
        public ?int $approvedBy = null,
    ) {}

    /** @param array<mixed> $lines */
    public static function create(string $draftKey, TradeOrderDocument $order, int $actorId, array $lines): self
    {
        self::actor($actorId);

        $request = TradeFulfilmentRequest::forOrder($draftKey, $order, $lines);

        return new self($request, $actorId, $actorId, 1, self::creationHash($actorId, $request));
    }

    /** @param array<mixed> $lines */
    public function revise(TradeOrderDocument $order, int $actorId, int $expectedVersion, array $lines): self
    {
        self::actor($actorId);
        if ($this->state !== OrderApprovalState::Draft || $expectedVersion !== $this->version) {
            throw new DomainException('Fulfilment draft version changed.');
        }
        if ($order->kind !== $this->request->orderKind || $order->orderKey !== $this->request->orderKey
            || $order->warehouseId !== $this->request->warehouseId
            || $order->workflow->version !== $this->request->orderVersion
            || $order->workflow->contentHash !== $this->request->orderContentHash) {
            throw new DomainException('Fulfilment draft requires its original approved order revision.');
        }

        $request = TradeFulfilmentRequest::forOrder($this->request->requestKey, $order, $lines);
        if (hash_equals($this->request->fingerprint(), $request->fingerprint())) {
            return $this;
        }
        if ($this->version >= 2147483647) {
            throw new DomainException('Fulfilment draft version limit reached.');
        }

        return new self($request, $this->creatorId, $actorId, $this->version + 1, $this->creationFingerprint);
    }

    public function review(string $action, int $actor, int $expectedVersion, ?string $reason = null): self
    {
        self::actor($actor);
        if ($expectedVersion !== $this->version || $this->version >= 2147483647) {
            throw new DomainException('Document revision changed.');
        }
        if ($action === 'return' ? ! self::validReturnReason($reason) : $reason !== null) {
            throw new DomainException('Invalid document review reason.');
        }
        $state = match (true) {
            $action === 'submit' && $this->state === OrderApprovalState::Draft => OrderApprovalState::Submitted,
            $action === 'return' && $this->state === OrderApprovalState::Submitted => OrderApprovalState::Draft,
            $action === 'approve' && $this->state === OrderApprovalState::Submitted
                && ! in_array($actor, [$this->creatorId, $this->lastEditorId, $this->submittedBy], true) => OrderApprovalState::Approved,
            default => throw new DomainException('Document review transition denied.'),
        };

        return new self($this->request, $this->creatorId, $this->lastEditorId, $this->version + 1,
            $this->creationFingerprint, $state, $action === 'submit' ? $actor : ($action === 'approve' ? $this->submittedBy : null),
            $action === 'approve' ? $actor : null);
    }

    public static function validReturnReason(?string $reason): bool
    {
        return $reason !== null && mb_strlen($reason) <= 1000 && preg_match(self::RETURN_REASON_PATTERN, $reason) === 1;
    }

    /** Persistence projection only; adapter must record audit and verify order identity. @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'draft_key' => $this->request->requestKey,
            'order_kind' => $this->request->orderKind->value,
            'order_key' => $this->request->orderKey,
            'warehouse_id' => $this->request->warehouseId,
            'order_version' => $this->request->orderVersion,
            'order_content_hash' => $this->request->orderContentHash,
            'lines' => $this->request->lines,
            'creator_id' => $this->creatorId,
            'last_editor_id' => $this->lastEditorId,
            'version' => $this->version,
            'state' => $this->state->value, 'submitted_by' => $this->submittedBy, 'approved_by' => $this->approvedBy,
            'creation_hash' => $this->creationFingerprint,
        ];
    }

    /**
     * Initial insert values only, without timestamps or database access. A caller
     * must authorize, lock and validate the live order and persist all rows and
     * the creation event in one transaction; this is not a save operation.
     *
     * @return array{header: array<string, mixed>, lines: list<array<string, mixed>>, event: array<string, mixed>}
     */
    public function creationRows(): array
    {
        if ($this->version !== 1 || $this->creatorId !== $this->lastEditorId
            || ! hash_equals(self::creationHash($this->creatorId, $this->request), $this->creationFingerprint)) {
            throw new DomainException('Only the original fulfilment draft can be inserted.');
        }
        $header = $this->snapshot();
        unset($header['lines']);
        $lines = [];
        foreach ($this->request->lines as $position => $line) {
            $lines[] = [
                'draft_key' => $this->request->requestKey,
                'order_key' => $this->request->orderKey,
                ...$line,
                'position' => $position + 1,
            ];
        }

        return [
            'header' => $header,
            'lines' => $lines,
            'event' => [
                'draft_key' => $this->request->requestKey,
                'actor_id' => $this->creatorId,
                'action' => 'created',
                'after_version' => 1,
                'before_values' => null,
                'after_values' => json_encode($this->snapshot(), JSON_THROW_ON_ERROR),
            ],
        ];
    }

    /**
     * Trusted storage only. The adapter must independently lock and verify the
     * current order, authorize the actor and warehouse, and check stored identity.
     * Internal consistency does not prove authenticity or fulfilment availability.
     *
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data, TradeOrderDocument $order): self
    {
        $keys = ['draft_key', 'order_kind', 'order_key', 'warehouse_id', 'order_version',
            'order_content_hash', 'lines', 'creator_id', 'last_editor_id', 'version', 'creation_hash', 'state', 'submitted_by', 'approved_by'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []) {
            throw new DomainException('Invalid fulfilment draft snapshot.');
        }
        foreach (['creator_id', 'last_editor_id', 'version', 'warehouse_id', 'order_version'] as $key) {
            if (! is_int($data[$key]) || $data[$key] < 1) {
                throw new DomainException('Invalid fulfilment draft identity or version.');
            }
        }
        if ($data['version'] > 2147483647
            || ($data['version'] === 1 && $data['creator_id'] !== $data['last_editor_id'])
            || ! is_string($data['draft_key']) || ! is_string($data['order_kind'])
            || ! is_string($data['order_key']) || ! is_string($data['order_content_hash'])
            || ! is_string($data['creation_hash']) || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1
            || ! is_array($data['lines']) || ! array_is_list($data['lines'])
            || $data['order_kind'] !== $order->kind->value || $data['order_key'] !== $order->orderKey
            || $data['warehouse_id'] !== $order->warehouseId || $data['order_version'] !== $order->workflow->version
            || ! hash_equals($order->workflow->contentHash, $data['order_content_hash'])) {
            throw new DomainException('Fulfilment draft order or metadata mismatch.');
        }

        $input = [];
        foreach ($data['lines'] as $line) {
            if (! is_array($line) || count($line) !== 3 || ! is_string($line['order_line_key'] ?? null)
                || ! is_int($line['product_id'] ?? null) || ! is_string($line['quantity'] ?? null)) {
                throw new DomainException('Invalid stored fulfilment line.');
            }
            $input[] = ['order_line_key' => $line['order_line_key'], 'quantity' => $line['quantity']];
        }
        $request = TradeFulfilmentRequest::forOrder($data['draft_key'], $order, $input);
        foreach ($request->lines as $index => $line) {
            $stored = $data['lines'][$index];
            if ($line['order_line_key'] !== $stored['order_line_key']
                || $line['product_id'] !== $stored['product_id'] || $line['quantity'] !== $stored['quantity']) {
                throw new DomainException('Fulfilment draft line integrity failed.');
            }
        }
        if ($data['version'] === 1 && ! hash_equals(self::creationHash($data['creator_id'], $request), $data['creation_hash'])) {
            throw new DomainException('Fulfilment draft creation identity mismatch.');
        }

        $state = is_string($data['state']) ? OrderApprovalState::tryFrom($data['state']) : null;
        $submitted = $data['submitted_by'];
        $approved = $data['approved_by'];
        $valid = match ($state) {
            OrderApprovalState::Draft => $submitted === null && $approved === null,
            OrderApprovalState::Submitted => $data['version'] >= 2 && is_int($submitted) && $submitted > 0 && $approved === null,
            OrderApprovalState::Approved => $data['version'] >= 3 && is_int($submitted) && $submitted > 0
                && is_int($approved) && $approved > 0 && ! in_array($approved, [$submitted, $data['creator_id'], $data['last_editor_id']], true),
            default => false,
        };
        if (! $valid) {
            throw new DomainException('Invalid stored document review state.');
        }

        return new self($request, $data['creator_id'], $data['last_editor_id'], $data['version'], $data['creation_hash'], $state, $submitted, $approved);
    }

    /** Binding for a future locked create/retry check, not proof of authorization or idempotency. */
    private static function creationHash(int $actorId, TradeFulfilmentRequest $request): string
    {
        return hash('sha256', $actorId.':'.$request->fingerprint());
    }

    private static function actor(int $actorId): void
    {
        if ($actorId < 1) {
            throw new DomainException('Invalid fulfilment draft actor.');
        }
    }
}
