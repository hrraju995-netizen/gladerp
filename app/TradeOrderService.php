<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/** Unrouted quantity-draft persistence source; grants no abilities and performs no posting. */
final class TradeOrderService
{
    public function __construct(private Connection $connection, private Gate $gate) {}

    /** Bounded discovery only; reload before acting. @return array{data: list<array<string, mixed>>, page: int, has_more: bool} */
    public function browse(Request $request, TradeOrderKind $kind, int $page = 1, string $state = 'all',
        ?int $warehouseId = null, ?int $partyId = null, ?string $orderKey = null): array
    {
        $actor = $this->authorize($request, $kind, 'view');
        if ($page < 1 || $page > 10000 || ! in_array($state, ['all', 'draft', 'submitted', 'approved'], true)
            || ($warehouseId !== null && $warehouseId < 1) || ($partyId !== null && $partyId < 1)
            || ($orderKey !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $orderKey) !== 1)) {
            throw new DomainException('Invalid order search.');
        }

        return $this->transaction(function () use ($request, $kind, $actor, $page, $state, $warehouseId, $partyId, $orderKey): array {
            $this->currentActor($request, $kind, 'view', $actor);
            $partyColumn = $kind === TradeOrderKind::Purchase ? 'supplier_id' : 'customer_id';
            $query = $this->connection->table('trade_order_documents')->useWritePdo()->where('kind', $kind->value)
                ->whereExists(function (Builder $scope) use ($actor): void {
                    $scope->select('warehouse_assignments.warehouse_id')->from('warehouse_assignments')
                        ->whereColumn('warehouse_assignments.warehouse_id', 'trade_order_documents.warehouse_id')
                        ->where('warehouse_assignments.user_id', $actor);
                });
            if ($state !== 'all') {
                $query->where('state', $state);
            }
            if ($warehouseId !== null) {
                $query->where('warehouse_id', $warehouseId);
            }
            if ($partyId !== null) {
                $query->where($partyColumn, $partyId);
            }
            if ($orderKey !== null) {
                $query->where('order_key', $orderKey);
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('order_key')->offset(($page - 1) * 25)->limit(26)
                ->get(['order_key', 'warehouse_id', $partyColumn, 'state', 'version']);
            $data = [];
            foreach ($rows->take(25) as $row) {
                $data[] = ['order_key' => $row->order_key, 'warehouse_id' => (string) $this->identity($row->warehouse_id),
                    'party_id' => (string) $this->identity($row->$partyColumn), 'state' => $row->state,
                    'version' => $this->identity($row->version)];
            }

            return ['data' => $data, 'page' => $page, 'has_more' => $rows->count() > 25 && $page < 10000];
        });
    }

    /**
     * orderKey is the stable create/retry identity, not a business document number.
     * Retry the same key and original content after an uncertain outcome.
     *
     * @param  array<mixed>  $lines
     * @return array{document: TradeOrderDocument, replayed: bool}
     */
    public function create(Request $request, TradeOrderKind $kind, string $orderKey, int $partyId, int $warehouseId, array $lines): array
    {
        $actor = $this->authorize($request, $kind, 'create');
        $draft = TradeOrderDocument::draft($kind, $orderKey, $actor, $partyId, $lines, $warehouseId);
        $creationHash = hash('sha256', $actor.':'.$draft->workflow->contentHash);

        return $this->transaction(function () use ($request, $kind, $actor, $draft, $creationHash): array {
            $this->currentActor($request, $kind, 'create', $actor);
            $this->scope($actor, $draft->warehouseId, false);
            $inserted = $this->connection->table('trade_order_documents')->insertOrIgnore([
                'order_key' => $draft->orderKey, 'kind' => $kind->value,
                'supplier_id' => $kind === TradeOrderKind::Purchase ? $draft->partyId : null,
                'customer_id' => $kind === TradeOrderKind::Sales ? $draft->partyId : null,
                'warehouse_id' => $draft->warehouseId, 'creation_hash' => $creationHash,
                ...$draft->workflow->snapshot(), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $row = $this->connection->table('trade_order_documents')->useWritePdo()
                ->where('order_key', $draft->orderKey)->lockForUpdate()->first();
            if ($row === null || $row->kind !== $kind->value || ! is_string($row->creation_hash)
                || ! hash_equals($creationHash, $row->creation_hash) || $this->identity($row->creator_id) !== $actor) {
                throw new DomainException('Order create identity conflicts with another request.');
            }
            if ($inserted === 0) {
                $this->gate->forUser($request->user('web'))->authorize($kind->value.'.orders.view');

                return ['document' => $this->restore($row, $actor), 'replayed' => true];
            }
            if ($inserted !== 1) {
                throw new RuntimeException('Order creation was not confirmed.');
            }
            $this->activeReferences($draft);
            $this->scope($actor, $draft->warehouseId, true);
            $rows = [];
            foreach ($draft->lines as $position => $line) {
                $rows[] = ['order_key' => $draft->orderKey, 'position' => $position + 1, ...$line];
            }
            if (! $this->connection->table('trade_order_lines')->insert($rows)
                || ! $this->connection->table('trade_order_events')->insert([
                    'order_key' => $draft->orderKey, 'actor_id' => $actor, 'action' => 'created', 'after_version' => 1,
                    'before_values' => null, 'after_values' => json_encode($draft->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                throw new RuntimeException('Order lines or audit were not saved.');
            }

            return ['document' => $draft, 'replayed' => false];
        });
    }

    public function load(Request $request, TradeOrderKind $kind, string $orderKey): TradeOrderDocument
    {
        $actor = $this->authorize($request, $kind, 'view');
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $orderKey) !== 1) {
            throw new DomainException('Invalid order identity.');
        }

        return $this->transaction(function () use ($request, $kind, $orderKey, $actor): TradeOrderDocument {
            $this->currentActor($request, $kind, 'view', $actor);
            $row = $this->connection->table('trade_order_documents')->useWritePdo()
                ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new DomainException('Order unavailable.');
            }

            return $this->restore($row, $actor);
        });
    }

    /** @param array<mixed> $lines */
    public function revise(Request $request, TradeOrderKind $kind, string $orderKey, int $version, int $partyId, int $warehouseId, array $lines): TradeOrderDocument
    {
        return $this->change($request, $kind, $orderKey, 'edit', fn (TradeOrderDocument $document, int $actor): TradeOrderDocument => $document->revise($actor, $version, $partyId, $lines, $warehouseId));
    }

    public function submit(Request $request, TradeOrderKind $kind, string $orderKey, int $version): TradeOrderDocument
    {
        return $this->change($request, $kind, $orderKey, 'submit', fn (TradeOrderDocument $document, int $actor): TradeOrderDocument => $document->submit($actor, $version));
    }

    public function approve(Request $request, TradeOrderKind $kind, string $orderKey, int $version): TradeOrderDocument
    {
        return $this->change($request, $kind, $orderKey, 'approve', fn (TradeOrderDocument $document, int $actor): TradeOrderDocument => $document->approve($actor, $version));
    }

    /** Only unapproved submissions can return; approved reopening requires downstream-document checks. */
    public function returnToDraft(Request $request, TradeOrderKind $kind, string $orderKey, int $version): TradeOrderDocument
    {
        return $this->change($request, $kind, $orderKey, 'return', static function (TradeOrderDocument $document, int $actor) use ($version): TradeOrderDocument {
            if ($document->workflow->state !== OrderApprovalState::Submitted) {
                throw new DomainException('Only a submitted order can be returned for correction.');
            }

            return $document->returnToDraft($actor, $version);
        });
    }

    private function change(Request $request, TradeOrderKind $kind, string $orderKey, string $action, Closure $transition): TradeOrderDocument
    {
        $actor = $this->authorize($request, $kind, $action);
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $orderKey) !== 1) {
            throw new DomainException('Invalid order identity.');
        }

        return $this->transaction(function () use ($request, $kind, $orderKey, $action, $actor, $transition): TradeOrderDocument {
            $this->currentActor($request, $kind, $action, $actor);
            $row = $this->connection->table('trade_order_documents')->useWritePdo()
                ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new DomainException('Order unavailable.');
            }
            $before = $this->restore($row, $actor);
            $after = $transition($before, $actor);
            if ($after === $before) {
                return $before;
            }
            $this->scope($actor, $after->warehouseId, $action !== 'return');
            if ($action !== 'return') {
                $this->activeReferences($after);
            }
            if ($this->connection->table('trade_order_documents')->where('order_key', $orderKey)
                ->where('kind', $kind->value)->where('version', $before->workflow->version)->update([
                    'warehouse_id' => $after->warehouseId,
                    'supplier_id' => $kind === TradeOrderKind::Purchase ? $after->partyId : null,
                    'customer_id' => $kind === TradeOrderKind::Sales ? $after->partyId : null,
                    ...$after->workflow->snapshot(), 'updated_at' => now('UTC'),
                ]) !== 1) {
                throw new RuntimeException('Order version conflict.');
            }
            if ($after->lines !== $before->lines) {
                if ($this->connection->table('trade_order_lines')->where('order_key', $orderKey)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Order line replacement conflict.');
                }
                $lines = [];
                foreach ($after->lines as $position => $line) {
                    $lines[] = ['order_key' => $orderKey, 'position' => $position + 1, ...$line];
                }
                if (! $this->connection->table('trade_order_lines')->insert($lines)) {
                    throw new RuntimeException('Order lines were not saved.');
                }
            }
            $event = $after->workflow->events[array_key_last($after->workflow->events)];
            if (! $this->connection->table('trade_order_events')->insert([
                'order_key' => $orderKey, 'actor_id' => $actor, 'action' => $event['action'],
                'after_version' => $after->workflow->version,
                'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR), 'recorded_at' => now('UTC'),
            ])) {
                throw new RuntimeException('Order audit was not saved.');
            }

            return $after;
        });
    }

    private function authorize(Request $request, TradeOrderKind $kind, string $action): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated order actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($kind->value.'.orders.'.$action);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Order access requires current MFA verification.');
        }

        return $actor;
    }

    private function currentActor(Request $request, TradeOrderKind $kind, string $action, int $actor): void
    {
        $user = $this->connection->table('users')->useWritePdo()->where('id', $actor)
            ->where('account_state', 'active')->sharedLock()->first(['id']);
        if ($user === null || $this->authorize($request, $kind, $action) !== $actor) {
            throw new DomainException('Current order access denied.');
        }
    }

    private function scope(int $actor, int $warehouseId, bool $active): void
    {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
        $warehouse = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)->sharedLock()->first(['is_active']);
        if ($assignment === null || $warehouse === null || ($active && $warehouse->is_active !== true)) {
            throw new DomainException('Order warehouse access denied.');
        }
    }

    private function activeReferences(TradeOrderDocument $document): void
    {
        $table = $document->kind === TradeOrderKind::Purchase ? 'suppliers' : 'customers';
        $party = $this->connection->table($table)->useWritePdo()->where('id', $document->partyId)->sharedLock()->first(['is_active']);
        if ($party === null || $party->is_active !== true) {
            throw new DomainException('Order party unavailable.');
        }
        $ids = array_values(array_unique(array_column($document->lines, 'product_id')));
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            $product = $this->connection->table('products')->useWritePdo()->where('id', $id)->sharedLock()->first(['is_active']);
            if ($product === null || $product->is_active !== true) {
                throw new DomainException('Order product unavailable.');
            }
        }
    }

    private function restore(object $row, int $actor): TradeOrderDocument
    {
        $warehouseId = $this->identity($row->warehouse_id);
        $this->scope($actor, $warehouseId, false);
        $kind = is_string($row->kind) ? TradeOrderKind::tryFrom($row->kind) : null;
        if ($kind === null || ($kind === TradeOrderKind::Purchase && $row->customer_id !== null)
            || ($kind === TradeOrderKind::Sales && $row->supplier_id !== null)) {
            throw new DomainException('Invalid stored order party.');
        }
        $partyId = $this->identity($kind === TradeOrderKind::Purchase ? $row->supplier_id : $row->customer_id);
        $rows = $this->connection->table('trade_order_lines')->useWritePdo()->where('order_key', $row->order_key)
            ->orderBy('position')->limit(1001)->get(['line_key', 'product_id', 'quantity', 'position']);
        $lines = [];
        foreach ($rows as $position => $line) {
            if ($this->identity($line->position) !== $position + 1) {
                throw new DomainException('Invalid order line sequence.');
            }
            $lines[] = ['line_key' => $line->line_key, 'product_id' => $this->identity($line->product_id), 'quantity' => $line->quantity];
        }
        $workflow = [];
        foreach (['creator_id', 'last_editor_id', 'version', 'submitted_by', 'approved_by'] as $field) {
            $workflow[$field] = $row->$field === null ? null : $this->identity($row->$field);
        }
        foreach (['state', 'content_hash', 'approved_content_hash'] as $field) {
            $workflow[$field] = $row->$field;
        }

        return TradeOrderDocument::restore([
            'kind' => $kind->value, 'order_key' => $row->order_key, 'party_id' => $partyId,
            'warehouse_id' => $warehouseId, 'lines' => $lines, 'workflow' => $workflow,
        ]);
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid order record identity.');
        }

        return $id;
    }

    /** Own transaction, no automatic retry of an uncertain create outcome. */
    private function transaction(Closure $operation): mixed
    {
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Orders require a dedicated PostgreSQL transaction.');
        }
        $rejection = null;
        try {
            return $this->connection->transaction(function () use ($operation, &$rejection): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Orders require READ COMMITTED.');
                }

                try {
                    return $operation();
                } catch (DomainException $exception) {
                    $rejection = $exception;
                    throw $exception;
                }
            }, 1);
        } catch (Throwable $exception) {
            /** Preserve only the operation's rejection returned through completed transaction cleanup. */
            if ($rejection !== null && $exception === $rejection && $this->connection->transactionLevel() === 0) {
                throw $rejection;
            }

            throw new RuntimeException('Order operation was not confirmed. Reconcile using the original order key before retrying.');
        }
    }
}
