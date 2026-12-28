<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Pure lifecycle calculation, not authentication, persistence or posting authority.
 * Future adapters must compute the fingerprint from validated, locked order contents,
 * verify current actor/permissions/MFA/scope and enforce downstream-document constraints.
 * Caller-supplied actor IDs and hashes are not proof of any of those conditions.
 */
final readonly class OrderApprovalWorkflow
{
    /** @param list<array{action: string, actor_id: int, version: int, content_hash: string}> $events */
    private function __construct(
        public int $creatorId,
        public int $lastEditorId,
        public string $contentHash,
        public OrderApprovalState $state,
        public int $version,
        public ?int $submittedBy,
        public ?int $approvedBy,
        public ?string $approvedContentHash,
        public array $events,
    ) {}

    public static function draft(int $creatorId, string $contentHash): self
    {
        self::actor($creatorId);
        self::fingerprint($contentHash);

        return new self($creatorId, $creatorId, $contentHash, OrderApprovalState::Draft, 1, null, null, null,
            [['action' => 'created', 'actor_id' => $creatorId, 'version' => 1, 'content_hash' => $contentHash]]);
    }

    public function revise(int $actorId, int $expectedVersion, string $contentHash): self
    {
        $this->check($actorId, $expectedVersion, OrderApprovalState::Draft);
        self::fingerprint($contentHash);
        if (hash_equals($this->contentHash, $contentHash)) {
            return $this;
        }

        return $this->transition('revised', $actorId, OrderApprovalState::Draft, $actorId, $contentHash, null, null, null);
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        $this->check($actorId, $expectedVersion, OrderApprovalState::Draft);

        return $this->transition('submitted', $actorId, OrderApprovalState::Submitted, $this->lastEditorId,
            $this->contentHash, $actorId, null, null);
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        $this->check($actorId, $expectedVersion, OrderApprovalState::Submitted);
        if (in_array($actorId, [$this->creatorId, $this->lastEditorId, $this->submittedBy], true)) {
            throw new DomainException('Order approval requires an independent actor.');
        }

        return $this->transition('approved', $actorId, OrderApprovalState::Approved, $this->lastEditorId,
            $this->contentHash, $this->submittedBy, $actorId, $this->contentHash);
    }

    /** Reopening eligibility after any downstream processing belongs to the future authorized adapter. */
    public function returnToDraft(int $actorId, int $expectedVersion): self
    {
        self::actor($actorId);
        if ($this->version !== $expectedVersion || $this->state === OrderApprovalState::Draft) {
            throw new DomainException('Order state or version changed.');
        }

        return $this->transition('returned', $actorId, OrderApprovalState::Draft, $this->lastEditorId,
            $this->contentHash, null, null, null);
    }

    /** Workflow metadata only; persist new events separately in the same transaction. @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'creator_id' => $this->creatorId, 'last_editor_id' => $this->lastEditorId,
            'content_hash' => $this->contentHash, 'state' => $this->state->value, 'version' => $this->version,
            'submitted_by' => $this->submittedBy, 'approved_by' => $this->approvedBy,
            'approved_content_hash' => $this->approvedContentHash,
        ];
    }

    /** @var list<string> */
    private const array WORKFLOW_KEYS = [
        'creator_id',
        'last_editor_id',
        'content_hash',
        'state',
        'version',
        'submitted_by',
        'approved_by',
        'approved_content_hash',
    ];

    /**
     * Validate that a document snapshot array contains either the exact allowlisted
     * document keys plus nested `workflow` array, or the exact allowlisted document
     * keys plus flat workflow fields (from `snapshot()`).
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $documentKeys
     */
    public static function assertDocumentKeys(array $data, array $documentKeys, string $invalidMessage): void
    {
        if (array_key_exists('workflow', $data)) {
            $required = [...$documentKeys, 'workflow'];
            if (count($data) !== count($required)
                || array_diff($required, array_keys($data)) !== []
                || ! is_array($data['workflow'])) {
                throw new DomainException($invalidMessage);
            }

            return;
        }

        $required = [...$documentKeys, ...self::WORKFLOW_KEYS];
        if (count($data) !== count($required) || array_diff($required, array_keys($data)) !== []) {
            throw new DomainException($invalidMessage);
        }
    }

    /**
     * Extract the 8 workflow fields from either a nested `workflow` key or flat header fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function extractFrom(array $data): array
    {
        if (array_key_exists('workflow', $data)) {
            if (! is_array($data['workflow'])) {
                throw new DomainException('Invalid order workflow snapshot.');
            }

            return $data['workflow'];
        }

        $extracted = [];
        foreach (self::WORKFLOW_KEYS as $key) {
            if (! array_key_exists($key, $data)) {
                throw new DomainException('Invalid order workflow snapshot.');
            }
            $extracted[$key] = $data[$key];
        }

        return $extracted;
    }

    /**
     * Restore a document's embedded workflow from either nested or flat storage arrays.
     *
     * @param  array<string, mixed>  $data
     */
    public static function restoreFromDocument(array $data, string $expectedContentHash): self
    {
        return self::restore(self::extractFrom($data), $expectedContentHash);
    }

    /**
     * Trusted storage only, never HTTP input. The adapter must independently compute
     * expectedContentHash from the locked order contents, including order identity/type.
     * This detects inconsistent metadata, not malicious storage or authorization failures.
     *
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data, string $expectedContentHash): self
    {
        self::fingerprint($expectedContentHash);
        $keys = ['creator_id', 'last_editor_id', 'content_hash', 'state', 'version',
            'submitted_by', 'approved_by', 'approved_content_hash'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []) {
            throw new DomainException('Invalid order workflow snapshot.');
        }
        foreach (['creator_id', 'last_editor_id', 'version'] as $key) {
            if (! is_int($data[$key]) || $data[$key] < 1) {
                throw new DomainException('Invalid order workflow identity or version.');
            }
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            if ($data[$key] !== null && (! is_int($data[$key]) || $data[$key] < 1)) {
                throw new DomainException('Invalid order approval identity.');
            }
        }
        if ($data['version'] > 2147483647 || ! is_string($data['state'])
            || ! is_string($data['content_hash']) || ! hash_equals($expectedContentHash, $data['content_hash'])) {
            throw new DomainException('Order workflow content or version mismatch.');
        }
        $state = OrderApprovalState::tryFrom($data['state']);
        $valid = match ($state) {
            OrderApprovalState::Draft => $data['submitted_by'] === null && $data['approved_by'] === null
                && $data['approved_content_hash'] === null
                && ($data['version'] !== 1 || $data['creator_id'] === $data['last_editor_id']),
            OrderApprovalState::Submitted => $data['version'] >= 2 && $data['submitted_by'] !== null
                && $data['approved_by'] === null && $data['approved_content_hash'] === null,
            OrderApprovalState::Approved => $data['version'] >= 3 && $data['submitted_by'] !== null
                && $data['approved_by'] !== null && $data['approved_content_hash'] === $expectedContentHash
                && ! in_array($data['approved_by'], [$data['creator_id'], $data['last_editor_id'], $data['submitted_by']], true),
            default => false,
        };
        if (! $valid) {
            throw new DomainException('Invalid order approval state.');
        }

        return new self($data['creator_id'], $data['last_editor_id'], $expectedContentHash, $state,
            $data['version'], $data['submitted_by'], $data['approved_by'], $data['approved_content_hash'], []);
    }

    private function check(int $actorId, int $expectedVersion, OrderApprovalState $state): void
    {
        self::actor($actorId);
        if ($this->state !== $state || $this->version !== $expectedVersion) {
            throw new DomainException('Order state or version changed.');
        }
    }

    private static function actor(int $actorId): void
    {
        if ($actorId < 1) {
            throw new DomainException('Invalid order actor.');
        }
    }

    private static function fingerprint(string $contentHash): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $contentHash) !== 1) {
            throw new DomainException('Invalid order content fingerprint.');
        }
    }

    private function transition(string $action, int $actorId, OrderApprovalState $state, int $editorId,
        string $hash, ?int $submitter, ?int $approver, ?string $approvedHash): self
    {
        if ($this->version >= 2147483647) {
            throw new DomainException('Order version limit reached.');
        }
        $version = $this->version + 1;
        $event = ['action' => $action, 'actor_id' => $actorId, 'version' => $version, 'content_hash' => $hash];

        return new self($this->creatorId, $editorId, $hash, $state, $version, $submitter, $approver,
            $approvedHash, [...$this->events, $event]);
    }
}
