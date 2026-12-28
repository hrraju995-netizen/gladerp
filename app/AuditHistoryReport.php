<?php

declare(strict_types=1);

namespace App;

use DomainException;
use stdClass;

/**
 * Pure read-only audit event formatter with recursive secret/hash redaction and
 * changed-field extraction for authorized Q30 audit history inspection.
 */
final class AuditHistoryReport
{
    public const REDACTED_KEY_PATTERN = '/(password|secret|token|recovery|hash|fingerprint)/i';

    public static function redactPayload(mixed $payload): mixed
    {
        if (! is_array($payload)) {
            return $payload;
        }

        if (array_is_list($payload)) {
            return array_map(
                static fn (mixed $item): mixed => self::redactPayload($item),
                $payload,
            );
        }

        $redacted = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match(self::REDACTED_KEY_PATTERN, $key) === 1) {
                continue;
            }
            $redacted[$key] = self::redactPayload($value);
        }

        return $redacted;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public static function changedFields(?array $before, array $after): array
    {
        if ($before === null) {
            $keys = array_values(array_map('strval', array_keys($after)));
            sort($keys, SORT_STRING);

            return $keys;
        }

        $allKeys = array_values(array_unique([
            ...array_map('strval', array_keys($before)),
            ...array_map('strval', array_keys($after)),
        ]));
        $changed = [];
        foreach ($allKeys as $key) {
            $hadBefore = array_key_exists($key, $before);
            $hasAfter = array_key_exists($key, $after);
            if (! $hadBefore || ! $hasAfter || $before[$key] !== $after[$key]) {
                $changed[] = $key;
            }
        }
        sort($changed, SORT_STRING);

        return $changed;
    }

    /**
     * @param  iterable<array<string, mixed>|stdClass>  $rows
     * @param  array<int, string>  $actorNamesById
     * @return list<array{
     *     event_id: int,
     *     stream: string,
     *     entity_key: string,
     *     action: string,
     *     after_version: int,
     *     actor_id: int,
     *     actor_name: string,
     *     reason: ?string,
     *     changed_fields: list<string>,
     *     recorded_at: string
     * }>
     */
    public static function formatStreamEvents(
        AuditEventStream $stream,
        iterable $rows,
        array $actorNamesById,
    ): array {
        $entityColumn = $stream->entityColumn();
        $events = [];

        foreach ($rows as $rawRow) {
            $row = is_array($rawRow) ? $rawRow : get_object_vars($rawRow);
            $eventId = self::positiveInt($row['id'] ?? null, 'Invalid audit event identity.');
            $actorId = self::positiveInt($row['actor_id'] ?? null, 'Invalid audit actor identity.');
            $afterVersion = self::positiveInt($row['after_version'] ?? null, 'Invalid audit version.');

            $action = $row['action'] ?? null;
            if (! is_string($action) || $action === '') {
                throw new DomainException('Invalid audit action.');
            }

            $entityRaw = $row[$entityColumn] ?? null;
            if ($stream->isSingletonEntity()) {
                $entityKey = (string) self::positiveInt($entityRaw, 'Invalid singleton entity identity.');
            } elseif (is_string($entityRaw) && $entityRaw !== '') {
                $entityKey = $entityRaw;
            } else {
                throw new DomainException('Invalid audit entity reference.');
            }

            $beforeDecoded = self::decodeSnapshot($row['before_values'] ?? null, true);
            $afterDecoded = self::decodeSnapshot($row['after_values'] ?? null, false);
            $beforeRedacted = $beforeDecoded === null ? null : self::redactPayload($beforeDecoded);
            $afterRedacted = self::redactPayload($afterDecoded);

            $reason = $stream->hasReasonColumn() && is_string($row['reason'] ?? null)
                ? $row['reason']
                : null;

            $events[] = [
                'event_id' => $eventId,
                'stream' => $stream->value,
                'entity_key' => $entityKey,
                'action' => $action,
                'after_version' => $afterVersion,
                'actor_id' => $actorId,
                'actor_name' => $actorNamesById[$actorId] ?? 'User #'.$actorId,
                'reason' => $reason,
                'changed_fields' => self::changedFields($beforeRedacted, $afterRedacted),
                'recorded_at' => is_string($row['recorded_at'] ?? null) && $row['recorded_at'] !== ''
                    ? $row['recorded_at']
                    : '1970-01-01T00:00:00Z',
            ];
        }

        return $events;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeSnapshot(mixed $raw, bool $nullable): ?array
    {
        if ($raw === null) {
            if ($nullable) {
                return null;
            }

            throw new DomainException('Audit event after_values snapshot is required.');
        }

        $decoded = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $raw;
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new DomainException('Audit event snapshot must be a JSON object.');
        }

        return $decoded;
    }

    private static function positiveInt(mixed $value, string $message): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException($message);
        }

        return $id;
    }
}
