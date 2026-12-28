<?php

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

final class ProductAuditRecorder
{
    public function __construct(private Connection $connection) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    public function record(int $productId, int $actorId, string $action, ?array $before, array $after): void
    {
        try {
            if ($this->connection->transactionLevel() < 1 || $productId < 1 || $actorId < 1
                || ! $this->validSnapshot($after) || ($before !== null && ! $this->validSnapshot($before))) {
                throw new RuntimeException('Invalid audit context.');
            }
            $created = $action === 'created' && $before === null && $after['version'] === 1 && $after['is_active'];
            $classificationChanged = $before !== null && ($after['category_id'] !== $before['category_id'] || $after['brand_id'] !== $before['brand_id']);
            $renamed = $action === 'name_updated' && $before !== null
                && $after['version'] === $before['version'] + 1
                && $after['code'] === $before['code'] && $after['unit'] === $before['unit']
                && $after['name'] !== $before['name'] && $before['is_active'] && $after['is_active'] && ! $classificationChanged;
            $detailsUpdated = $action === 'details_updated' && $before !== null && $classificationChanged
                && $after['version'] === $before['version'] + 1
                && $after['code'] === $before['code'] && $after['unit'] === $before['unit']
                && $before['is_active'] && $after['is_active'];
            $deactivated = $action === 'deactivated' && $before !== null
                && $before['is_active'] && ! $after['is_active']
                && $after['version'] === $before['version'] + 1
                && $after['code'] === $before['code'] && $after['unit'] === $before['unit']
                && $after['name'] === $before['name'] && ! $classificationChanged;
            if (! $created && ! $renamed && ! $deactivated && ! $detailsUpdated) {
                throw new RuntimeException('Invalid audit transition.');
            }
            $saved = $this->connection->table('product_audit_events')->insert([
                'product_id' => $productId,
                'actor_id' => $actorId,
                'action' => $action,
                'after_version' => $after['version'],
                'before_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                'after_values' => json_encode($after, JSON_THROW_ON_ERROR),
                'occurred_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.uP'),
            ]);
            if (! $saved) {
                throw new RuntimeException('Audit not persisted.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Product audit could not be recorded.');
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function validSnapshot(array $snapshot): bool
    {
        if (count($snapshot) !== 7 || ! is_bool($snapshot['is_active'] ?? null) || ! is_int($snapshot['version'] ?? null)
            || $snapshot['version'] < 1 || $snapshot['version'] > 2147483647) {
            return false;
        }
        foreach (['code', 'name', 'unit'] as $field) {
            if (! is_string($snapshot[$field] ?? null) || $snapshot[$field] === '') {
                return false;
            }
        }
        foreach (['category_id', 'brand_id'] as $field) {
            if (! array_key_exists($field, $snapshot)) {
                return false;
            }
            $identity = $snapshot[$field];
            if ($identity !== null && (! is_string($identity) || ! preg_match('/\A[1-9][0-9]{0,18}\z/', $identity)
                || (strlen($identity) === 19 && strcmp($identity, '9223372036854775807') > 0))) {
                return false;
            }
        }

        return true;
    }
}
