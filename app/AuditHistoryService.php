<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Unrouted read-only Q30 Audit History service with explicit audit.history.view
 * permission enforcement, bounded pagination, and redacted event snapshots.
 */
final class AuditHistoryService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * @return array{
     *     stream: string,
     *     stream_label: string,
     *     page: int,
     *     has_more: bool,
     *     filters: array{entity_key: ?string, actor_id: ?int, from_date: ?string, to_date: ?string},
     *     events: list<array<string, mixed>>
     * }
     */
    public function browseStream(
        Request $request,
        AuditEventStream $stream,
        int $page = 1,
        ?string $entityKey = null,
        ?int $actorId = null,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        if ($page < 1 || $page > 10000) {
            throw new DomainException('Invalid audit history page.');
        }
        if ($actorId !== null && $actorId < 1) {
            throw new DomainException('Invalid audit actor filter.');
        }

        $normalizedEntityKey = $this->normalizeEntityFilter($stream, $entityKey);
        $from = $fromDate === null ? null : SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = $toDate === null ? null : SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from !== null && $to !== null && $from > $to) {
            throw new DomainException('Audit history start date cannot follow end date.');
        }

        return $this->inTransaction(
            $request,
            'Audit history could not be verified.',
            function () use ($stream, $page, $normalizedEntityKey, $actorId, $from, $to): array {
                $entityColumn = $stream->entityColumn();
                $columns = [
                    'id',
                    $entityColumn,
                    'actor_id',
                    'action',
                    'after_version',
                    'before_values',
                    'after_values',
                    'recorded_at',
                ];
                if ($stream->hasReasonColumn()) {
                    $columns[] = 'reason';
                }

                $query = $this->connection->table($stream->table())->useWritePdo();
                if ($normalizedEntityKey !== null) {
                    $query->where(
                        $entityColumn,
                        $stream->isSingletonEntity() ? (int) $normalizedEntityKey : $normalizedEntityKey,
                    );
                }
                if ($actorId !== null) {
                    $query->where('actor_id', $actorId);
                }
                if ($from !== null) {
                    $query->where('recorded_at', '>=', $from.' 00:00:00+06');
                }
                if ($to !== null) {
                    $query->where('recorded_at', '<=', $to.' 23:59:59.999999+06');
                }

                $rows = $query->orderByDesc('id')
                    ->offset(($page - 1) * 25)
                    ->limit(26)
                    ->get($columns);

                $visibleRows = $rows->take(25)->all();
                $actorIds = [];
                foreach ($visibleRows as $row) {
                    $actorIds[$this->identity($row->actor_id)] = true;
                }

                $actorNamesById = [];
                if ($actorIds !== []) {
                    foreach ($this->connection->table('users')->useWritePdo()
                        ->whereIn('id', array_keys($actorIds))
                        ->get(['id', 'name']) as $userRow) {
                        $actorNamesById[$this->identity($userRow->id)] = (string) $userRow->name;
                    }
                }

                return [
                    'stream' => $stream->value,
                    'stream_label' => $stream->label(),
                    'page' => $page,
                    'has_more' => $page < 10000 && $rows->count() > 25,
                    'filters' => [
                        'entity_key' => $normalizedEntityKey,
                        'actor_id' => $actorId,
                        'from_date' => $from,
                        'to_date' => $to,
                    ],
                    'events' => AuditHistoryReport::formatStreamEvents($stream, $visibleRows, $actorNamesById),
                ];
            },
        );
    }

    private function normalizeEntityFilter(AuditEventStream $stream, ?string $entityKey): ?string
    {
        if ($entityKey === null || $entityKey === '') {
            return null;
        }
        if ($stream->isSingletonEntity()) {
            if ($entityKey !== '1') {
                throw new DomainException('Singleton audit stream accepts only entity key 1.');
            }

            return '1';
        }
        if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $entityKey) !== 1) {
            throw new DomainException('Invalid audit entity UUID filter.');
        }

        return $entityKey;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $failureMessage, Closure $operation): mixed
    {
        $actor = $this->authorize($request);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Audit history requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Audit history requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request) !== $actor) {
                    throw new DomainException('Audit history access changed.');
                }

                return $operation();
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorize(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated audit history actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize('audit.history.view');
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Audit history requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid audit history record identity.');
        }

        return $id;
    }
}
