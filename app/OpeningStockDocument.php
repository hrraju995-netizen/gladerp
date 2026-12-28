<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Immutable workflow calculation only, not an authenticated or persisted document.
 * A future service must authorize each action against a locked current snapshot.
 * No conversion to StockPostingRequest is provided while posting gates are unresolved.
 */
final readonly class OpeningStockDocument
{
    /**
     * @param  list<array{product_id: int, quantity: string}>  $lines
     * @param  list<array{action: string, actor_id: int, version: int, content_hash: string, reason: ?string}>  $events
     */
    private function __construct(
        public int $creatorId,
        public int $lastEditorId,
        public int $warehouseId,
        public string $effectiveDate,
        public string $evidenceReference,
        public array $lines,
        public OpeningStockState $state,
        public int $version,
        public ?int $submittedBy,
        public ?int $approvedBy,
        public ?string $approvedContentHash,
        public array $events,
    ) {}

    /** @param array<mixed> $lines */
    public static function draft(int $creatorId, int $warehouseId, string $effectiveDate, string $evidenceReference, array $lines): self
    {
        self::actor($creatorId);
        $normalized = self::content($warehouseId, $effectiveDate, $evidenceReference, $lines);
        $hash = self::hash($warehouseId, $effectiveDate, $evidenceReference, $normalized);

        return new self($creatorId, $creatorId, $warehouseId, $effectiveDate, $evidenceReference, $normalized,
            OpeningStockState::Draft, 1, null, null, null,
            [['action' => 'created', 'actor_id' => $creatorId, 'version' => 1, 'content_hash' => $hash, 'reason' => null]]);
    }

    /** @param array<mixed> $lines */
    public function revise(int $actorId, int $expectedVersion, int $warehouseId, string $effectiveDate, string $evidenceReference, array $lines): self
    {
        $this->check($actorId, $expectedVersion, OpeningStockState::Draft);
        $normalized = self::content($warehouseId, $effectiveDate, $evidenceReference, $lines);
        if (self::hash($warehouseId, $effectiveDate, $evidenceReference, $normalized) === $this->contentHash()) {
            return $this;
        }

        return $this->transition('revised', $actorId, OpeningStockState::Draft, $actorId,
            $warehouseId, $effectiveDate, $evidenceReference, $normalized, null, null, null);
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        $this->check($actorId, $expectedVersion, OpeningStockState::Draft);

        return $this->transition('submitted', $actorId, OpeningStockState::Submitted, $this->lastEditorId,
            $this->warehouseId, $this->effectiveDate, $this->evidenceReference, $this->lines, $actorId, null, null);
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        $this->check($actorId, $expectedVersion, OpeningStockState::Submitted);
        if (in_array($actorId, [$this->creatorId, $this->lastEditorId, $this->submittedBy], true)) {
            throw new DomainException('Opening stock requires an independent approver.');
        }

        return $this->transition('approved', $actorId, OpeningStockState::Approved, $this->lastEditorId,
            $this->warehouseId, $this->effectiveDate, $this->evidenceReference, $this->lines,
            $this->submittedBy, $actorId, $this->contentHash());
    }

    /** Only a future authorized service may reopen an unposted document and persist its history. */
    public function returnToDraft(int $actorId, int $expectedVersion, string $reason): self
    {
        self::actor($actorId);
        if ($expectedVersion !== $this->version || $this->state === OpeningStockState::Draft) {
            throw new DomainException('Opening stock state or version changed.');
        }
        self::text($reason, 500, 'A return reason is required.');

        return $this->transition('returned', $actorId, OpeningStockState::Draft, $this->lastEditorId,
            $this->warehouseId, $this->effectiveDate, $this->evidenceReference, $this->lines, null, null, null, $reason);
    }

    public function contentHash(): string
    {
        return self::hash($this->warehouseId, $this->effectiveDate, $this->evidenceReference, $this->lines);
    }

    /** Persistence projection; historical events are stored separately. @return array<string, mixed> */
    public function snapshot(): array
    {
        return ['creator_id' => $this->creatorId, 'last_editor_id' => $this->lastEditorId,
            'warehouse_id' => $this->warehouseId, 'effective_date' => $this->effectiveDate,
            'evidence_reference' => $this->evidenceReference, 'lines' => $this->lines,
            'state' => $this->state->value, 'version' => $this->version,
            'submitted_by' => $this->submittedBy, 'approved_by' => $this->approvedBy,
            'approved_content_hash' => $this->approvedContentHash, 'content_hash' => $this->contentHash()];
    }

    /** Trusted storage only, never request input. Integrity is not authorization. @param array<string, mixed> $data */
    public static function restore(array $data): self
    {
        $keys = ['creator_id', 'last_editor_id', 'warehouse_id', 'effective_date', 'evidence_reference', 'lines',
            'state', 'version', 'submitted_by', 'approved_by', 'approved_content_hash', 'content_hash'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []) {
            throw new DomainException('Invalid opening stock snapshot.');
        }
        foreach (['creator_id', 'last_editor_id', 'warehouse_id', 'version'] as $key) {
            if (! is_int($data[$key]) || $data[$key] < 1) {
                throw new DomainException('Invalid opening stock snapshot identity.');
            }
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            if ($data[$key] !== null && (! is_int($data[$key]) || $data[$key] < 1)) {
                throw new DomainException('Invalid opening stock approval identity.');
            }
        }
        if ($data['version'] > 2147483647 || ! is_string($data['state']) || ! is_string($data['effective_date'])
            || ! is_string($data['evidence_reference']) || ! is_array($data['lines']) || ! is_string($data['content_hash'])) {
            throw new DomainException('Invalid opening stock snapshot fields.');
        }
        $state = OpeningStockState::tryFrom($data['state']);
        $lines = self::content($data['warehouse_id'], $data['effective_date'], $data['evidence_reference'], $data['lines']);
        $hash = self::hash($data['warehouse_id'], $data['effective_date'], $data['evidence_reference'], $lines);
        if ($state === null || ! hash_equals($hash, $data['content_hash'])) {
            throw new DomainException('Opening stock content integrity failed.');
        }
        $valid = match ($state) {
            OpeningStockState::Draft => $data['submitted_by'] === null && $data['approved_by'] === null && $data['approved_content_hash'] === null,
            OpeningStockState::Submitted => $data['submitted_by'] !== null && $data['approved_by'] === null && $data['approved_content_hash'] === null,
            OpeningStockState::Approved => $data['submitted_by'] !== null && $data['approved_by'] !== null
                && $data['approved_content_hash'] === $hash
                && ! in_array($data['approved_by'], [$data['creator_id'], $data['last_editor_id'], $data['submitted_by']], true),
        };
        if (! $valid) {
            throw new DomainException('Invalid opening stock approval state.');
        }

        return new self($data['creator_id'], $data['last_editor_id'], $data['warehouse_id'], $data['effective_date'],
            $data['evidence_reference'], $lines, $state, $data['version'], $data['submitted_by'],
            $data['approved_by'], $data['approved_content_hash'], []);
    }

    private function check(int $actorId, int $expectedVersion, OpeningStockState $state): void
    {
        self::actor($actorId);
        if ($this->state !== $state || $this->version !== $expectedVersion) {
            throw new DomainException('Opening stock state or version changed.');
        }
    }

    private static function actor(int $actorId): void
    {
        if ($actorId < 1) {
            throw new DomainException('Invalid opening stock actor.');
        }
    }

    private static function text(string $value, int $maximumBytes, string $message): void
    {
        if (strlen($value) > $maximumBytes || preg_match('/(*UCP)\S/u', $value) !== 1 || str_contains($value, "\0")) {
            throw new DomainException($message);
        }
    }

    /** @param array<mixed> $lines
     * @return list<array{product_id: int, quantity: string}>
     */
    private static function content(int $warehouseId, string $date, string $evidence, array $lines): array
    {
        if ($warehouseId < 1 || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1
            || substr($date, 0, 4) === '0000') {
            throw new DomainException('Invalid opening stock warehouse or date.');
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Dhaka'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('Invalid opening stock warehouse or date.');
        }
        self::text($evidence, 255, 'An opening evidence reference is required.');
        if (! array_is_list($lines) || $lines === [] || count($lines) > 1000) {
            throw new DomainException('Opening stock requires 1 to 1000 product lines.');
        }
        $normalized = [];
        $seen = [];
        foreach ($lines as $line) {
            if (! is_array($line) || count($line) !== 2 || ! is_int($line['product_id'] ?? null)
                || $line['product_id'] < 1 || ! array_key_exists('quantity', $line) || isset($seen[$line['product_id']])) {
                throw new DomainException('Invalid or duplicate opening stock product line.');
            }
            $quantity = StockQuantity::from($line['quantity'], 18);
            if ($quantity->isZero()) {
                throw new DomainException('Opening stock lines must have positive quantities.');
            }
            $seen[$line['product_id']] = true;
            $normalized[] = ['product_id' => $line['product_id'], 'quantity' => $quantity->decimal()];
        }

        return $normalized;
    }

    /** @param list<array{product_id: int, quantity: string}> $lines */
    private static function hash(int $warehouseId, string $date, string $evidence, array $lines): string
    {
        return hash('sha256', json_encode([$warehouseId, $date, $evidence, $lines], JSON_THROW_ON_ERROR));
    }

    /** @param list<array{product_id: int, quantity: string}> $lines */
    private function transition(string $action, int $actorId, OpeningStockState $state, int $editorId,
        int $warehouseId, string $date, string $evidence, array $lines, ?int $submitter, ?int $approver,
        ?string $approvedHash, ?string $reason = null): self
    {
        if ($this->version >= 2147483647) {
            throw new DomainException('Opening stock version limit reached.');
        }
        $version = $this->version + 1;
        $event = ['action' => $action, 'actor_id' => $actorId, 'version' => $version,
            'content_hash' => self::hash($warehouseId, $date, $evidence, $lines), 'reason' => $reason];

        return new self($this->creatorId, $editorId, $warehouseId, $date, $evidence, $lines, $state,
            $version, $submitter, $approver, $approvedHash, [...$this->events, $event]);
    }
}
