<?php

declare(strict_types=1);

namespace App;

use DomainException;
use Illuminate\Database\Connection;
use RuntimeException;

/** Transaction-local reservation; never authorizes an actor or document. */
final readonly class OpeningStockCreateKey
{
    public string $fingerprint;

    public function __construct(public int $actorId, public string $key, OpeningStockDocument $draft)
    {
        if ($actorId < 1 || $draft->creatorId !== $actorId || $draft->state !== OpeningStockState::Draft || $draft->version !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
            throw new DomainException('A valid opening stock create key is required.');
        }
        $this->fingerprint = hash('sha256', $actorId.':'.$draft->contentHash());
    }

    /** Null means this transaction owns a new reservation; an existing result must not be recreated. */
    public function reserve(Connection $connection): ?int
    {
        $this->transactionRequired($connection);
        $inserted = $connection->table('opening_stock_create_requests')->insertOrIgnore([
            'actor_id' => $this->actorId, 'request_key' => $this->key,
            'payload_hash' => $this->fingerprint, 'document_id' => null,
        ]);
        $row = $connection->table('opening_stock_create_requests')->useWritePdo()
            ->where('actor_id', $this->actorId)->where('request_key', $this->key)->lockForUpdate()->first(['payload_hash', 'document_id']);
        if ($row === null || ! is_string($row->payload_hash) || ! hash_equals($this->fingerprint, $row->payload_hash)) {
            throw new DomainException('Opening create key conflicts with another payload.');
        }
        if ($inserted === 1 && $row->document_id === null) {
            return null;
        }
        $identity = $row->document_id;
        if ((! is_int($identity) && ! is_string($identity)) || preg_match('/\A[1-9][0-9]*\z/', (string) $identity) !== 1
            || ($id = filter_var($identity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
            throw new RuntimeException('Opening create reservation requires reconciliation.');
        }

        return $id;
    }

    public function complete(Connection $connection, int $documentId): void
    {
        $this->transactionRequired($connection);
        if ($documentId < 1 || $connection->table('opening_stock_create_requests')
            ->where('actor_id', $this->actorId)->where('request_key', $this->key)
            ->where('payload_hash', $this->fingerprint)->whereNull('document_id')
            ->update(['document_id' => $documentId]) !== 1) {
            throw new RuntimeException('Opening create reservation could not be completed.');
        }
    }

    private function transactionRequired(Connection $connection): void
    {
        if ($connection->transactionLevel() < 1) {
            throw new DomainException('Opening create reservation requires a transaction.');
        }
    }
}
