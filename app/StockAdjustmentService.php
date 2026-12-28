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
 * Unrouted Warehouse Stock Adjustment & Damage service (draft/review/stock-ledger posting)
 * plus Warehouse Stock Adjustment & Damage Register. Posting remains disabled until
 * an approved StockPostingAuthorization implementation is bound.
 */
final class StockAdjustmentService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?StockPostingAuthorization $stockPostingAuthorization = null,
    ) {}

    /**
     * Create a warehouse-scoped Stock Adjustment or Damage draft with idempotent
     * creation_hash replay protection.
     *
     * @param  array<mixed>  $lines
     * @return array{
     *     adjustment_key: string,
     *     adjustment_kind: string,
     *     warehouse_id: int,
     *     adjustment_date: string,
     *     version: int,
     *     replayed: bool
     * }
     */
    public function createAdjustmentDraft(
        Request $request,
        string $adjustmentKey,
        StockAdjustmentKind $adjustmentKind,
        int $warehouseId,
        string $adjustmentDate,
        string $reason,
        string $evidenceReference,
        array $lines,
    ): array {
        $this->requireUuid($adjustmentKey);
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($adjustmentDate);

        return $this->inTransaction(
            $request,
            'inventory.adjustments.create',
            'Stock adjustment draft was not confirmed. Reconcile using the original adjustment key.',
            function (int $actor) use (
                $adjustmentKey,
                $adjustmentKind,
                $warehouseId,
                $normalizedDate,
                $reason,
                $evidenceReference,
                $lines,
            ): array {
                $this->requireActiveWarehouseAccess($actor, $warehouseId);

                $draft = StockAdjustmentDocument::draft(
                    $adjustmentKey,
                    $adjustmentKind,
                    $warehouseId,
                    $normalizedDate,
                    $reason,
                    $evidenceReference,
                    $lines,
                    $actor,
                );
                $this->lockActiveProducts(array_column($draft->lines, 'product_id'));

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('stock_adjustment_drafts')->insertOrIgnore([
                    'adjustment_key' => $draft->adjustmentKey,
                    'adjustment_kind' => $draft->adjustmentKind->value,
                    'warehouse_id' => $draft->warehouseId,
                    'adjustment_date' => $draft->adjustmentDate,
                    'reason' => $draft->reason,
                    'evidence_reference' => $draft->evidenceReference,
                    'creation_hash' => $draft->creationFingerprint,
                    'content_hash' => $draft->workflow->contentHash,
                    'approved_content_hash' => $draft->workflow->approvedContentHash,
                    'state' => $draft->workflow->state->value,
                    'version' => $draft->workflow->version,
                    'creator_id' => $draft->workflow->creatorId,
                    'last_editor_id' => $draft->workflow->lastEditorId,
                    'submitted_by' => $draft->workflow->submittedBy,
                    'approved_by' => $draft->workflow->approvedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $stored = $this->connection->table('stock_adjustment_drafts')->useWritePdo()
                    ->where('adjustment_key', $adjustmentKey)->lockForUpdate()->first();
                if ($stored === null
                    || $stored->adjustment_kind !== $adjustmentKind->value
                    || $this->identity($stored->warehouse_id) !== $warehouseId
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Stock adjustment draft key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreAdjustmentDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Stock adjustment replay requires reconciliation.');
                    }

                    return [
                        'adjustment_key' => $adjustmentKey,
                        'adjustment_kind' => $restored->adjustmentKind->value,
                        'warehouse_id' => $warehouseId,
                        'adjustment_date' => $restored->adjustmentDate,
                        'version' => $restored->workflow->version,
                        'replayed' => true,
                    ];
                }

                $lineRows = [];
                foreach ($draft->lines as $index => $line) {
                    $lineRows[] = [
                        'adjustment_key' => $adjustmentKey,
                        'position' => $index + 1,
                        'line_key' => $line['line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'note' => $line['note'],
                    ];
                }
                if ($inserted !== 1
                    || ! $this->connection->table('stock_adjustment_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('stock_adjustment_events')->insert([
                        'adjustment_key' => $adjustmentKey,
                        'actor_id' => $actor,
                        'action' => 'created',
                        'reason' => null,
                        'after_version' => 1,
                        'before_values' => null,
                        'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Stock adjustment draft lines or audit failed.');
                }

                return [
                    'adjustment_key' => $adjustmentKey,
                    'adjustment_kind' => $draft->adjustmentKind->value,
                    'warehouse_id' => $warehouseId,
                    'adjustment_date' => $draft->adjustmentDate,
                    'version' => $draft->workflow->version,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  array<mixed>  $lines
     */
    public function reviseAdjustmentDraft(
        Request $request,
        string $adjustmentKey,
        int $expectedVersion,
        string $adjustmentDate,
        string $reason,
        string $evidenceReference,
        array $lines,
    ): StockAdjustmentDocument {
        $this->requireUuid($adjustmentKey);
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock adjustment revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($adjustmentDate);

        return $this->inTransaction(
            $request,
            'inventory.adjustments.edit',
            'Stock adjustment revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use (
                $adjustmentKey,
                $expectedVersion,
                $normalizedDate,
                $reason,
                $evidenceReference,
                $lines,
            ): StockAdjustmentDocument {
                $before = $this->lockAdjustmentDraftForActor($actor, $adjustmentKey);
                $this->requireUnpostedAdjustment($adjustmentKey);
                $after = $before->revise(
                    $actor,
                    $expectedVersion,
                    $normalizedDate,
                    $reason,
                    $evidenceReference,
                    $lines,
                );
                if ($after === $before) {
                    return $before;
                }
                $this->lockActiveProducts(array_column($after->lines, 'product_id'));

                $now = now('UTC');
                $changed = $this->connection->table('stock_adjustment_drafts')
                    ->where('adjustment_key', $adjustmentKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'adjustment_date' => $after->adjustmentDate,
                        'reason' => $after->reason,
                        'evidence_reference' => $after->evidenceReference,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1
                    || $this->connection->table('stock_adjustment_draft_lines')
                        ->where('adjustment_key', $adjustmentKey)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Stock adjustment draft revision update failed.');
                }

                $lineRows = [];
                foreach ($after->lines as $index => $line) {
                    $lineRows[] = [
                        'adjustment_key' => $adjustmentKey,
                        'position' => $index + 1,
                        'line_key' => $line['line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'note' => $line['note'],
                    ];
                }
                if (! $this->connection->table('stock_adjustment_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('stock_adjustment_events')->insert([
                        'adjustment_key' => $adjustmentKey,
                        'actor_id' => $actor,
                        'action' => 'revised',
                        'reason' => null,
                        'after_version' => $after->workflow->version,
                        'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Stock adjustment line replacement or audit failed.');
                }

                return $after;
            },
        );
    }

    public function reviewAdjustmentDraft(
        Request $request,
        string $adjustmentKey,
        int $expectedVersion,
        string $action,
        ?string $reviewReturnReason = null,
    ): StockAdjustmentDocument {
        $this->requireUuid($adjustmentKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true)
            || $expectedVersion < 1
            || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock adjustment review request.');
        }

        return $this->inTransaction(
            $request,
            'inventory.adjustments.'.$action,
            'Stock adjustment review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($adjustmentKey, $expectedVersion, $action, $reviewReturnReason): StockAdjustmentDocument {
                $before = $this->lockAdjustmentDraftForActor($actor, $adjustmentKey);
                $this->requireUnpostedAdjustment($adjustmentKey);

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reviewReturnReason ?? ''),
                };

                $changed = $this->connection->table('stock_adjustment_drafts')
                    ->where('adjustment_key', $adjustmentKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'updated_at' => now('UTC'),
                    ]);
                if ($changed !== 1 || ! $this->connection->table('stock_adjustment_events')->insert([
                    'adjustment_key' => $adjustmentKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reviewReturnReason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Stock adjustment review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post stock ledger movements for an approved Stock Adjustment or Damage document.
     * Remains disabled until an approved StockPostingAuthorization implementation is bound.
     */
    public function postStockAdjustment(
        Request $request,
        string $adjustmentKey,
        int $expectedVersion,
    ): StockAdjustmentPostingPlan {
        $this->requireUuid($adjustmentKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock adjustment posting version.');
        }

        $this->authorizeGateOnly($request, 'inventory.adjustments.post');
        if ($this->stockPostingAuthorization === null) {
            throw new DomainException('Stock adjustment posting is unavailable without approved posting policy.');
        }

        return $this->inTransaction(
            $request,
            'inventory.adjustments.post',
            'Stock adjustment posting was not confirmed. Reconcile the original adjustment.',
            function (int $actor) use ($adjustmentKey, $expectedVersion): StockAdjustmentPostingPlan {
                $adjustment = $this->lockAdjustmentDraftForActor($actor, $adjustmentKey);
                $products = array_column($adjustment->lines, 'product_id');
                $this->lockActiveProducts($products);

                $movementKind = $adjustment->adjustmentKind->movementKind();
                $sourceType = $adjustment->adjustmentKind->sourceType();

                $ledger = $this->connection->table('stock_ledger_entries');
                $existingRows = (clone $ledger)->useWritePdo()
                    ->where('source_type', $sourceType)
                    ->where('source_id', $adjustmentKey)
                    ->where('kind', $movementKind->value)
                    ->lockForUpdate()
                    ->get(['id', 'source_line', 'request_hash']);
                $audit = $this->connection->table('stock_adjustment_postings')->useWritePdo()
                    ->where('adjustment_key', $adjustmentKey)
                    ->lockForUpdate()
                    ->first(['adjustment_version', 'adjustment_hash']);

                $postedHashes = [];
                foreach ($existingRows as $row) {
                    $postedHashes[$row->source_line] = $row->request_hash;
                }

                $plan = StockAdjustmentPostingPlan::prepare($adjustment, $expectedVersion, $actor, $postedHashes);
                if ($plan->replayed) {
                    if ($audit === null
                        || $this->identity($audit->adjustment_version) !== $expectedVersion
                        || ! is_string($audit->adjustment_hash ?? null)
                        || ! hash_equals($adjustment->workflow->contentHash, $audit->adjustment_hash)) {
                        throw new DomainException('Stock adjustment posting audit mismatch.');
                    }
                    foreach ($adjustment->lines as $line) {
                        $this->stockPostingAuthorization->authorize(
                            $this->connection,
                            new StockPostingRequest(
                                $movementKind,
                                $actor,
                                $line['product_id'],
                                $adjustment->warehouseId,
                                $sourceType,
                                $adjustment->adjustmentKey,
                                $line['line_key'],
                                $line['quantity'],
                                null,
                                null,
                            ),
                        );
                    }

                    return $plan;
                }

                if ($audit !== null) {
                    throw new DomainException('Stock adjustment audit exists without ledger entries.');
                }

                foreach ($plan->entries as $entry) {
                    $this->stockPostingAuthorization->authorize($this->connection, $entry);
                }

                $balances = array_fill_keys($products, StockQuantity::from('0', 18));
                $openingBalances = (clone $ledger)->useWritePdo()
                    ->where('warehouse_id', $adjustment->warehouseId)
                    ->whereIn('product_id', $products)
                    ->groupBy('product_id')
                    ->selectRaw("product_id, SUM(CASE WHEN kind IN ('opening','receipt','transfer_receipt') THEN quantity ELSE -quantity END)::text AS balance")
                    ->get();
                foreach ($openingBalances as $opening) {
                    $balances[$this->identity($opening->product_id)] = StockQuantity::from($opening->balance, 18);
                }

                $now = now('UTC');
                foreach ($plan->entries as $entry) {
                    $before = $balances[$entry->productId];
                    $after = $movementKind->increasesOnHand()
                        ? $before->plus($entry->quantity)
                        : $before->minus($entry->quantity);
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
                        throw new RuntimeException('Stock adjustment ledger insert failed.');
                    }
                    $balances[$entry->productId] = $after;
                }

                if (! $this->connection->table('stock_adjustment_postings')->insert([
                    'adjustment_key' => $adjustmentKey,
                    'adjustment_kind' => $adjustment->adjustmentKind->value,
                    'warehouse_id' => $adjustment->warehouseId,
                    'adjustment_version' => $expectedVersion,
                    'adjustment_hash' => $adjustment->workflow->contentHash,
                    'actor_id' => $actor,
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Stock adjustment posting audit failed.');
                }

                return $plan;
            },
            true,
        );
    }

    /**
     * Warehouse-scoped Stock Adjustment & Damage Register derived from posted
     * stock_ledger_entries and stock_adjustment_drafts metadata.
     *
     * @return array<string, mixed>
     */
    public function warehouseAdjustmentRegister(Request $request, int $warehouseId): array
    {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity.');
        }

        return $this->inTransaction(
            $request,
            'inventory.adjustments.view',
            'Warehouse adjustment register is unavailable.',
            function (int $actor) use ($warehouseId): array {
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)->first(['id', 'code', 'name']);
                if ($assignment === null || $warehouse === null) {
                    throw new DomainException('Warehouse access denied.');
                }

                $entries = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->where('warehouse_id', $warehouseId)
                    ->whereIn('source_type', ['stock_damage', 'stock_adjustment_out', 'stock_adjustment_in'])
                    ->orderBy('id')
                    ->get([
                        'id',
                        'source_type',
                        'source_id',
                        'source_line',
                        'kind',
                        'product_id',
                        'warehouse_id',
                        'quantity',
                        'on_hand_before',
                        'on_hand_after',
                        'recorded_at',
                    ]);

                $adjustmentKeys = [];
                $productIds = [];
                foreach ($entries as $entry) {
                    $adjustmentKeys[$entry->source_id] = true;
                    $productIds[$this->identity($entry->product_id)] = true;
                }

                $adjustmentsByKey = [];
                if ($adjustmentKeys !== []) {
                    foreach ($this->connection->table('stock_adjustment_drafts')->useWritePdo()
                        ->where('warehouse_id', $warehouseId)
                        ->whereIn('adjustment_key', array_keys($adjustmentKeys))
                        ->get(['adjustment_key', 'adjustment_kind', 'adjustment_date', 'reason', 'evidence_reference']) as $row) {
                        $adjustmentsByKey[$row->adjustment_key] = [
                            'adjustment_kind' => $row->adjustment_kind,
                            'adjustment_date' => $row->adjustment_date,
                            'reason' => $row->reason,
                            'evidence_reference' => $row->evidence_reference,
                        ];
                    }
                }

                $productsById = $this->loadProductMetadata(array_keys($productIds));

                return [
                    'warehouse' => $warehouse,
                    ...StockAdjustmentReport::warehouseAdjustmentRegister(
                        $warehouseId,
                        $productsById,
                        $adjustmentsByKey,
                        $entries,
                    ),
                ];
            },
        );
    }

    private function lockAdjustmentDraftForActor(int $actor, string $adjustmentKey): StockAdjustmentDocument
    {
        $stored = $this->connection->table('stock_adjustment_drafts')->useWritePdo()
            ->where('adjustment_key', $adjustmentKey)->lockForUpdate()->first();
        if ($stored === null) {
            throw new DomainException('Stock adjustment draft unavailable.');
        }

        $this->requireActiveWarehouseAccess($actor, $this->identity($stored->warehouse_id));

        return $this->restoreAdjustmentDraft($stored);
    }

    private function restoreAdjustmentDraft(object $stored): StockAdjustmentDocument
    {
        $lineRows = $this->connection->table('stock_adjustment_draft_lines')->useWritePdo()
            ->where('adjustment_key', $stored->adjustment_key)->orderBy('position')->get();

        $lines = [];
        foreach ($lineRows as $row) {
            $lines[] = [
                'line_key' => $row->line_key,
                'product_id' => $this->identity($row->product_id),
                'quantity' => $row->quantity,
                'note' => $row->note,
            ];
        }

        return StockAdjustmentDocument::restore([
            'adjustment_key' => $stored->adjustment_key,
            'adjustment_kind' => $stored->adjustment_kind,
            'warehouse_id' => $this->identity($stored->warehouse_id),
            'adjustment_date' => $stored->adjustment_date,
            'reason' => $stored->reason,
            'evidence_reference' => $stored->evidence_reference,
            'creation_hash' => $stored->creation_hash,
            'lines' => $lines,
            'workflow' => [
                'creator_id' => $this->identity($stored->creator_id),
                'last_editor_id' => $this->identity($stored->last_editor_id),
                'content_hash' => $stored->content_hash,
                'state' => $stored->state,
                'version' => $this->identity($stored->version),
                'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
                'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
                'approved_content_hash' => $stored->approved_content_hash,
            ],
        ]);
    }

    private function requireUnpostedAdjustment(string $adjustmentKey): void
    {
        $posted = $this->connection->table('stock_adjustment_postings')->useWritePdo()
            ->where('adjustment_key', $adjustmentKey)->lockForUpdate()->first(['adjustment_key']);
        if ($posted !== null) {
            throw new DomainException('Posted stock adjustment cannot be revised or returned to draft.');
        }
    }

    private function requireActiveWarehouseAccess(int $actor, int $warehouseId): void
    {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
        $warehouse = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)->lockForUpdate()->first(['id', 'is_active']);
        if ($assignment === null || $warehouse === null || $warehouse->is_active !== true) {
            throw new DomainException('Stock adjustment warehouse access denied or inactive.');
        }
    }

    /**
     * @param  list<int>  $productIds
     */
    private function lockActiveProducts(array $productIds): void
    {
        $unique = array_values(array_unique($productIds));
        sort($unique, SORT_NUMERIC);
        $rows = $this->connection->table('products')->useWritePdo()
            ->whereIn('id', $unique)->orderBy('id')->lockForUpdate()->get(['id', 'is_active']);
        if ($rows->count() !== count($unique)) {
            throw new DomainException('Stock adjustment product is unavailable.');
        }
        foreach ($rows as $row) {
            if ($row->is_active !== true) {
                throw new DomainException('Stock adjustment product is inactive.');
            }
        }
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array{code: string, name: string, unit: string}>
     */
    private function loadProductMetadata(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $products = [];
        foreach ($this->connection->table('products')->useWritePdo()
            ->whereIn('id', $productIds)
            ->get(['id', 'code', 'name', 'unit']) as $row) {
            $products[$this->identity($row->id)] = [
                'code' => $row->code,
                'name' => $row->name,
                'unit' => $row->unit,
            ];
        }

        return $products;
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(
        Request $request,
        string $ability,
        string $failureMessage,
        Closure $operation,
        bool $preAuthorizedGate = false,
    ): mixed {
        $actor = $preAuthorizedGate ? $this->authorizeMfaOnly($request) : $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Stock adjustment requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Stock adjustment requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Stock adjustment access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated stock adjustment actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated stock adjustment actor required.');
        }
        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Stock adjustment requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);
        if (! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Stock adjustment requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid stock adjustment UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid stock adjustment record identity.');
        }

        return $id;
    }
}
