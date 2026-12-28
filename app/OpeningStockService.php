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

/** Unrouted persistence source. No stock.openings.* abilities are granted or defined here. */
final class OpeningStockService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?StockPostingAuthorization $postingAuthorization = null,
    ) {}

    /** @return array{data: list<array<string, mixed>>, next_before: ?string} */
    public function browse(Request $request, string $state = 'all', ?int $before = null,
        ?int $warehouseId = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $actor = $this->authorize($request, 'view');
        if (! in_array($state, ['all', 'draft', 'submitted', 'approved'], true)
            || ($before !== null && $before < 1) || ($warehouseId !== null && $warehouseId < 1)
            || (($dateFrom === null) !== ($dateTo === null))) {
            throw new DomainException('Invalid opening list filter.');
        }
        foreach ([$dateFrom, $dateTo] as $date) {
            if ($date !== null && (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) !== 1
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                throw new DomainException('Invalid opening list date.');
            }
        }
        if ($dateFrom !== null && $dateFrom > $dateTo) {
            throw new DomainException('Invalid opening list date range.');
        }

        try {
            $query = $this->connection->table('opening_stock_documents')->useWritePdo()
                ->whereExists(function (Builder $scope) use ($actor): void {
                    $scope->select('warehouse_assignments.warehouse_id')->from('warehouse_assignments')
                        ->whereColumn('warehouse_assignments.warehouse_id', 'opening_stock_documents.warehouse_id')
                        ->where('warehouse_assignments.user_id', $actor);
                })
                ->whereExists(function (Builder $active) use ($actor): void {
                    $active->select('users.id')->from('users')->where('users.id', $actor)->where('users.account_state', 'active');
                });
            if ($state !== 'all') {
                $query->where('state', $state);
            }
            if ($before !== null) {
                $query->where('id', '<', $before);
            }
            if ($warehouseId !== null) {
                $query->where('warehouse_id', $warehouseId);
            }
            if ($dateFrom !== null) {
                $query->where('effective_date', '>=', $dateFrom)->where('effective_date', '<=', $dateTo);
            }
            $rows = $query->orderByDesc('id')->limit(26)->get(['id', 'warehouse_id', 'effective_date', 'state', 'version']);
            $hasMore = $rows->count() > 25;
            $data = [];
            foreach ($rows->take(25) as $row) {
                $data[] = [
                    'id' => (string) $this->identity($row->id),
                    'warehouse_id' => (string) $this->identity($row->warehouse_id),
                    'effective_date' => $row->effective_date,
                    'state' => $row->state,
                    'version' => $this->identity($row->version),
                ];
            }

            return ['data' => $data, 'next_before' => $hasMore ? $data[array_key_last($data)]['id'] : null];
        } catch (Throwable) {
            throw new RuntimeException('Opening document list is unavailable.');
        }
    }

    /** @param array<mixed> $lines
     * @return array{id: string, document: OpeningStockDocument, replayed: bool}
     */
    public function create(Request $request, int $warehouseId, string $date, string $evidence, array $lines, string $requestKey): array
    {
        $actor = $this->authorize($request, 'create');
        $draft = OpeningStockDocument::draft($actor, $warehouseId, $date, $evidence, $lines);
        $key = new OpeningStockCreateKey($actor, $requestKey, $draft);

        return $this->transaction(function () use ($actor, $draft, $key, $request): array {
            $this->scope($actor, $draft->warehouseId, false);
            $existingId = $key->reserve($this->connection);
            if ($existingId !== null) {
                $this->gate->forUser($request->user('web'))->authorize('stock.openings.view');

                return ['id' => (string) $existingId, 'document' => $this->read($existingId, $actor), 'replayed' => true];
            }
            $this->products($draft);
            $this->scope($actor, $draft->warehouseId, true);
            $id = $this->connection->table('opening_stock_documents')->insertGetId([
                ...$this->header($draft), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            if (! is_int($id) || $id < 1) {
                throw new RuntimeException('Opening document creation failed.');
            }
            $this->writeLines($id, $draft);
            $this->audit($id, $actor, null, $draft);
            $key->complete($this->connection, $id);

            return ['id' => (string) $id, 'document' => $draft, 'replayed' => false];
        });
    }

    /** @return array{id: string, document: OpeningStockDocument} */
    public function load(Request $request, int $id): array
    {
        $actor = $this->authorize($request, 'view');

        return $this->transaction(function () use ($actor, $id): array {
            $document = $this->read($id, $actor);

            return ['id' => (string) $id, 'document' => $document];
        });
    }

    /** @param array<mixed> $lines
     * @return array{id: string, document: OpeningStockDocument}
     */
    public function revise(Request $request, int $id, int $version, int $warehouseId, string $date, string $evidence, array $lines): array
    {
        return $this->change($request, $id, 'edit', fn (OpeningStockDocument $document, int $actor): OpeningStockDocument => $document->revise($actor, $version, $warehouseId, $date, $evidence, $lines));
    }

    /** @return array{id: string, document: OpeningStockDocument} */
    public function submit(Request $request, int $id, int $version): array
    {
        return $this->change($request, $id, 'submit', fn (OpeningStockDocument $document, int $actor): OpeningStockDocument => $document->submit($actor, $version));
    }

    /** @return array{id: string, document: OpeningStockDocument} */
    public function approve(Request $request, int $id, int $version): array
    {
        return $this->change($request, $id, 'approve', fn (OpeningStockDocument $document, int $actor): OpeningStockDocument => $document->approve($actor, $version));
    }

    /** @return array{id: string, document: OpeningStockDocument} */
    public function returnToDraft(Request $request, int $id, int $version, string $reason): array
    {
        return $this->change($request, $id, 'return', fn (OpeningStockDocument $document, int $actor): OpeningStockDocument => $document->returnToDraft($actor, $version, $reason));
    }

    /**
     * Post an approved Opening Stock document to stock_ledger_entries with idempotency protection.
     *
     * @return array{id: string, document: OpeningStockDocument, posted: bool, entries_count: int, replayed: bool}
     */
    public function post(Request $request, int $id, int $expectedVersion): array
    {
        $actor = $this->authorize($request, 'post');
        if ($id < 1 || $expectedVersion < 3 || $this->postingAuthorization === null) {
            throw new DomainException('Opening stock posting is unavailable.');
        }

        return $this->transaction(function () use ($actor, $id, $expectedVersion): array {
            $document = $this->read($id, $actor);
            if ($document->state !== OpeningStockState::Approved || $document->version !== $expectedVersion) {
                throw new DomainException('Approved opening stock document at the current version is required.');
            }

            $this->products($document);
            $this->scope($actor, $document->warehouseId, true);

            $entries = [];
            foreach ($document->lines as $index => $line) {
                $entries[] = new StockPostingRequest(
                    StockMovementKind::Opening,
                    $actor,
                    $line['product_id'],
                    $document->warehouseId,
                    'opening_stock',
                    (string) $id,
                    (string) ($index + 1),
                    $line['quantity'],
                    null,
                    null,
                );
            }

            $ledger = $this->connection->table('stock_ledger_entries');
            $existingRows = (clone $ledger)->useWritePdo()
                ->where('source_type', 'opening_stock')
                ->where('source_id', (string) $id)
                ->where('kind', StockMovementKind::Opening->value)
                ->lockForUpdate()
                ->get(['source_line', 'request_hash']);

            foreach ($entries as $entry) {
                $this->postingAuthorization->authorize($this->connection, $entry);
            }

            if ($existingRows->isNotEmpty()) {
                $stored = [];
                foreach ($existingRows as $row) {
                    $stored[(string) $row->source_line] = (string) $row->request_hash;
                }
                if (count($stored) !== count($entries)) {
                    throw new DomainException('Opening stock posting conflict detected.');
                }
                foreach ($entries as $entry) {
                    $hash = $stored[$entry->sourceLine] ?? null;
                    if ($hash === null || ! hash_equals($hash, $entry->fingerprint())) {
                        throw new DomainException('Opening stock posting replay mismatch.');
                    }
                }

                return [
                    'id' => (string) $id,
                    'document' => $document,
                    'posted' => true,
                    'entries_count' => count($entries),
                    'replayed' => true,
                ];
            }

            $productIds = array_column($document->lines, 'product_id');
            $balances = array_fill_keys($productIds, StockQuantity::from('0', 18));
            $currentRows = (clone $ledger)->useWritePdo()
                ->where('warehouse_id', $document->warehouseId)
                ->whereIn('product_id', $productIds)
                ->groupBy('product_id')
                ->selectRaw("product_id, SUM(CASE WHEN kind IN ('opening','receipt','transfer_receipt') THEN quantity ELSE -quantity END)::text AS balance")
                ->get();
            foreach ($currentRows as $currentRow) {
                $balances[$this->identity($currentRow->product_id)] = StockQuantity::from((string) $currentRow->balance, 18);
            }

            $now = now('UTC');
            foreach ($entries as $entry) {
                $before = $balances[$entry->productId];
                $after = $before->plus($entry->quantity);
                $ledgerId = (clone $ledger)->insertGetId([
                    ...$entry->identity(),
                    'actor_id' => $actor,
                    'product_id' => $entry->productId,
                    'warehouse_id' => $entry->warehouseId,
                    'destination_warehouse_id' => null,
                    'dispatch_id' => null,
                    'request_hash' => $entry->fingerprint(),
                    'quantity' => $entry->quantity->decimal(),
                    'on_hand_before' => $before->decimal(),
                    'on_hand_after' => $after->decimal(),
                    'recorded_at' => $now,
                ]);
                if (! is_int($ledgerId) || $ledgerId < 1) {
                    throw new RuntimeException('Opening stock ledger insert failed.');
                }
                $balances[$entry->productId] = $after;
            }

            return [
                'id' => (string) $id,
                'document' => $document,
                'posted' => true,
                'entries_count' => count($entries),
                'replayed' => false,
            ];
        });
    }

    private function authorize(Request $request, string $action): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated opening stock actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize('stock.openings.'.$action);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Opening stock requires current MFA verification.');
        }

        return $actor;
    }

    /** @return array{id: string, document: OpeningStockDocument} */
    private function change(Request $request, int $id, string $action, Closure $transition): array
    {
        $actor = $this->authorize($request, $action);

        return $this->transaction(function () use ($actor, $id, $transition, $action): array {
            $before = $this->read($id, $actor);
            if ($this->connection->table('stock_ledger_entries')->useWritePdo()
                ->where('source_type', 'opening_stock')->where('source_id', (string) $id)->exists()) {
                throw new DomainException('Posted opening documents cannot be changed.');
            }
            $after = $transition($before, $actor);
            if ($after === $before) {
                return ['id' => (string) $id, 'document' => $before];
            }
            $this->scope($actor, $after->warehouseId, false);
            if ($action !== 'return') {
                $this->products($after);
                $this->scope($actor, $after->warehouseId, true);
            }
            if ($this->connection->table('opening_stock_documents')->where('id', $id)->where('version', $before->version)
                ->update([...$this->header($after), 'updated_at' => now('UTC')]) !== 1) {
                throw new RuntimeException('Opening document version conflict.');
            }
            if ($after->lines !== $before->lines) {
                if ($this->connection->table('opening_stock_lines')->where('document_id', $id)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Opening line replacement conflict.');
                }
                $this->writeLines($id, $after);
            }
            $this->audit($id, $actor, $before, $after);

            return ['id' => (string) $id, 'document' => $after];
        });
    }

    private function read(int $id, int $actor): OpeningStockDocument
    {
        if ($id < 1) {
            throw new DomainException('Invalid opening document identity.');
        }
        $row = $this->connection->table('opening_stock_documents')->useWritePdo()->where('id', $id)->lockForUpdate()->first();
        if ($row === null) {
            throw new DomainException('Opening document unavailable.');
        }
        $data = (array) $row;
        foreach (['creator_id', 'last_editor_id', 'warehouse_id', 'version', 'submitted_by', 'approved_by'] as $field) {
            $data[$field] = $data[$field] === null ? null : $this->identity($data[$field]);
        }
        $this->scope($actor, $data['warehouse_id'], false);
        unset($data['id'], $data['created_at'], $data['updated_at']);
        $rows = $this->connection->table('opening_stock_lines')->useWritePdo()->where('document_id', $id)
            ->orderBy('position')->limit(1001)->get(['product_id', 'quantity', 'position']);
        $data['lines'] = [];
        foreach ($rows as $position => $line) {
            if ($this->identity($line->position) !== $position + 1) {
                throw new DomainException('Opening line sequence is invalid.');
            }
            $data['lines'][] = ['product_id' => $this->identity($line->product_id), 'quantity' => $line->quantity];
        }

        return OpeningStockDocument::restore($data);
    }

    private function scope(int $actor, int $warehouseId, bool $active): void
    {
        if (! $this->connection->table('users')->useWritePdo()->where('id', $actor)->where('account_state', 'active')->exists()
            || ! $this->connection->table('warehouse_assignments')->useWritePdo()->where('user_id', $actor)->where('warehouse_id', $warehouseId)->exists()) {
            throw new DomainException('Opening stock warehouse access denied.');
        }
        $query = $this->connection->table('warehouses')->useWritePdo()->where('id', $warehouseId);
        if ($active) {
            $query->lockForUpdate();
        }
        $warehouse = $query->first(['is_active']);
        if ($warehouse === null || ($active && $warehouse->is_active !== true)) {
            throw new DomainException('Opening stock warehouse unavailable.');
        }
    }

    private function products(OpeningStockDocument $document): void
    {
        $ids = array_column($document->lines, 'product_id');
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            $product = $this->connection->table('products')->useWritePdo()->where('id', $id)->lockForUpdate()->first(['is_active']);
            if ($product === null || $product->is_active !== true) {
                throw new DomainException('Opening stock product unavailable.');
            }
        }
    }

    /** @return array<string, mixed> */
    private function header(OpeningStockDocument $document): array
    {
        $data = $document->snapshot();
        unset($data['lines']);

        return $data;
    }

    private function writeLines(int $id, OpeningStockDocument $document): void
    {
        $rows = [];
        foreach ($document->lines as $position => $line) {
            $rows[] = ['document_id' => $id, 'position' => $position + 1, ...$line];
        }
        if (! $this->connection->table('opening_stock_lines')->insert($rows)) {
            throw new RuntimeException('Opening lines were not saved.');
        }
    }

    private function audit(int $id, int $actor, ?OpeningStockDocument $before, OpeningStockDocument $after): void
    {
        $event = $after->events[array_key_last($after->events)];
        if (! $this->connection->table('opening_stock_events')->insert([
            'document_id' => $id, 'actor_id' => $actor, 'action' => $event['action'], 'after_version' => $after->version,
            'before_values' => $before === null ? null : json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
            'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR), 'reason' => $event['reason'], 'recorded_at' => now('UTC'),
        ])) {
            throw new RuntimeException('Opening audit was not saved.');
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) {
            throw new DomainException('Invalid opening identity.');
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($id)) {
            throw new DomainException('Invalid opening identity.');
        }

        return $id;
    }

    /** @return array{id: string, document: OpeningStockDocument} */
    private function transaction(Closure $operation): array
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new DomainException('Opening stock requires its own transaction.');
        }
        try {
            return $this->connection->transaction(function () use ($operation): array {
                if ($this->connection->getDriverName() !== 'pgsql'
                    || ($this->connection->selectOne('SHOW transaction_isolation')->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Opening stock requires PostgreSQL READ COMMITTED.');
                }

                return $operation();
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Opening stock operation was not confirmed. Reload and reconcile before retrying.');
        }
    }
}
