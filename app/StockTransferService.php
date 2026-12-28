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
 * Unrouted Two-Stage Warehouse Stock Transfer service (Draft/Review/Dispatch Posting and
 * Partial/Full Transfer Receipt Draft/Review/Posting) plus Warehouse Stock Ledger and
 * In-Transit Transfer Reports. Posting remains disabled without an approved StockPostingAuthorization.
 */
final class StockTransferService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?StockPostingAuthorization $stockPostingAuthorization = null,
    ) {}

    /**
     * Create a Stage 1 Stock Transfer draft with source-warehouse scope, active warehouses/products,
     * and idempotent creation_hash replay protection.
     *
     * @param  array<mixed>  $lines
     * @return array{
     *     transfer_key: string,
     *     source_warehouse_id: int,
     *     destination_warehouse_id: int,
     *     transfer_date: string,
     *     version: int,
     *     replayed: bool
     * }
     */
    public function createTransferDraft(
        Request $request,
        string $transferKey,
        int $sourceWarehouseId,
        int $destinationWarehouseId,
        string $transferDate,
        array $lines,
    ): array {
        $this->requireUuid($transferKey);
        if ($sourceWarehouseId < 1 || $destinationWarehouseId < 1 || $sourceWarehouseId === $destinationWarehouseId) {
            throw new DomainException('Invalid source or destination warehouse.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);

        return $this->inTransaction(
            $request,
            'inventory.transfers.create',
            'Stock transfer draft was not confirmed. Reconcile using the original transfer key.',
            function (int $actor) use ($transferKey, $sourceWarehouseId, $destinationWarehouseId, $normalizedDate, $lines): array {
                $this->requireWarehouseAssignment($actor, $sourceWarehouseId);
                $this->lockActiveWarehouses([$sourceWarehouseId, $destinationWarehouseId]);

                $draft = StockTransferDocument::draft(
                    $transferKey,
                    $sourceWarehouseId,
                    $destinationWarehouseId,
                    $normalizedDate,
                    $lines,
                    $actor,
                );
                $this->lockActiveProducts(array_column($draft->lines, 'product_id'));

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('stock_transfer_drafts')->insertOrIgnore([
                    'transfer_key' => $draft->transferKey,
                    'source_warehouse_id' => $draft->sourceWarehouseId,
                    'destination_warehouse_id' => $draft->destinationWarehouseId,
                    'transfer_date' => $draft->transferDate,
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
                $stored = $this->connection->table('stock_transfer_drafts')->useWritePdo()
                    ->where('transfer_key', $transferKey)->lockForUpdate()->first();
                if ($stored === null
                    || $this->identity($stored->source_warehouse_id) !== $sourceWarehouseId
                    || $this->identity($stored->destination_warehouse_id) !== $destinationWarehouseId
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Stock transfer draft key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreTransferDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Stock transfer replay requires reconciliation.');
                    }

                    return [
                        'transfer_key' => $transferKey,
                        'source_warehouse_id' => $sourceWarehouseId,
                        'destination_warehouse_id' => $destinationWarehouseId,
                        'transfer_date' => $restored->transferDate,
                        'version' => $restored->workflow->version,
                        'replayed' => true,
                    ];
                }

                $lineRows = [];
                foreach ($draft->lines as $index => $line) {
                    $lineRows[] = [
                        'transfer_key' => $transferKey,
                        'position' => $index + 1,
                        'line_key' => $line['line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                    ];
                }
                if ($inserted !== 1
                    || ! $this->connection->table('stock_transfer_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('stock_transfer_events')->insert([
                        'transfer_key' => $transferKey,
                        'actor_id' => $actor,
                        'action' => 'created',
                        'reason' => null,
                        'after_version' => 1,
                        'before_values' => null,
                        'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Stock transfer draft lines or audit failed.');
                }

                return [
                    'transfer_key' => $transferKey,
                    'source_warehouse_id' => $sourceWarehouseId,
                    'destination_warehouse_id' => $destinationWarehouseId,
                    'transfer_date' => $draft->transferDate,
                    'version' => $draft->workflow->version,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  array<mixed>  $lines
     */
    public function reviseTransferDraft(
        Request $request,
        string $transferKey,
        int $expectedVersion,
        string $transferDate,
        array $lines,
    ): StockTransferDocument {
        $this->requireUuid($transferKey);
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock transfer revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);

        return $this->inTransaction(
            $request,
            'inventory.transfers.edit',
            'Stock transfer revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($transferKey, $expectedVersion, $normalizedDate, $lines): StockTransferDocument {
                $before = $this->lockTransferDraftForActor($actor, $transferKey);
                $this->requireUndispatchedTransfer($transferKey);
                $after = $before->revise($actor, $expectedVersion, $normalizedDate, $lines);
                if ($after === $before) {
                    return $before;
                }
                $this->lockActiveProducts(array_column($after->lines, 'product_id'));

                $now = now('UTC');
                $changed = $this->connection->table('stock_transfer_drafts')
                    ->where('transfer_key', $transferKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'transfer_date' => $after->transferDate,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1
                    || $this->connection->table('stock_transfer_draft_lines')
                        ->where('transfer_key', $transferKey)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Stock transfer draft revision update failed.');
                }

                $lineRows = [];
                foreach ($after->lines as $index => $line) {
                    $lineRows[] = [
                        'transfer_key' => $transferKey,
                        'position' => $index + 1,
                        'line_key' => $line['line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                    ];
                }
                if (! $this->connection->table('stock_transfer_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('stock_transfer_events')->insert([
                        'transfer_key' => $transferKey,
                        'actor_id' => $actor,
                        'action' => 'revised',
                        'reason' => null,
                        'after_version' => $after->workflow->version,
                        'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Stock transfer line replacement or audit failed.');
                }

                return $after;
            },
        );
    }

    public function reviewTransferDraft(
        Request $request,
        string $transferKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): StockTransferDocument {
        $this->requireUuid($transferKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true) || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock transfer review request.');
        }

        return $this->inTransaction(
            $request,
            'inventory.transfers.'.$action,
            'Stock transfer review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($transferKey, $expectedVersion, $action, $reason): StockTransferDocument {
                $before = $this->lockTransferDraftForActor($actor, $transferKey);
                $this->requireUndispatchedTransfer($transferKey);

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reason ?? ''),
                };

                $changed = $this->connection->table('stock_transfer_drafts')
                    ->where('transfer_key', $transferKey)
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
                if ($changed !== 1 || ! $this->connection->table('stock_transfer_events')->insert([
                    'transfer_key' => $transferKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Stock transfer review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Stage 1 posting: issue stock out of source warehouse into in-transit state.
     * Remains disabled until an approved StockPostingAuthorization implementation is bound.
     */
    public function postTransferDispatch(
        Request $request,
        string $transferKey,
        int $expectedVersion,
    ): StockTransferDispatchPostingPlan {
        $this->requireUuid($transferKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock transfer dispatch posting version.');
        }

        $this->authorizeGateOnly($request, 'inventory.transfers.dispatch_post');
        if ($this->stockPostingAuthorization === null) {
            throw new DomainException('Stock transfer dispatch posting is unavailable without approved posting policy.');
        }

        return $this->inTransaction(
            $request,
            'inventory.transfers.dispatch_post',
            'Stock transfer dispatch posting was not confirmed. Reconcile the original transfer.',
            function (int $actor) use ($transferKey, $expectedVersion): StockTransferDispatchPostingPlan {
                $transfer = $this->lockTransferDraftForActor($actor, $transferKey);
                $products = array_column($transfer->lines, 'product_id');
                $this->lockActiveProducts($products);

                $ledger = $this->connection->table('stock_ledger_entries');
                $existingRows = (clone $ledger)->useWritePdo()
                    ->where('source_type', 'stock_transfer_dispatch')
                    ->where('source_id', $transferKey)
                    ->where('kind', StockMovementKind::TransferDispatch->value)
                    ->lockForUpdate()
                    ->get(['id', 'source_line', 'request_hash']);
                $audit = $this->connection->table('stock_transfer_dispatch_postings')->useWritePdo()
                    ->where('transfer_key', $transferKey)
                    ->lockForUpdate()
                    ->first(['transfer_version', 'transfer_hash']);

                $postedHashes = [];
                foreach ($existingRows as $row) {
                    $postedHashes[$row->source_line] = $row->request_hash;
                }

                $plan = StockTransferDispatchPostingPlan::prepare($transfer, $expectedVersion, $actor, $postedHashes);
                if ($plan->replayed) {
                    if ($audit === null
                        || $this->identity($audit->transfer_version) !== $expectedVersion
                        || ! is_string($audit->transfer_hash ?? null)
                        || ! hash_equals($transfer->workflow->contentHash, $audit->transfer_hash)) {
                        throw new DomainException('Stock transfer dispatch posting audit mismatch.');
                    }
                    foreach ($transfer->lines as $line) {
                        $this->stockPostingAuthorization->authorize(
                            $this->connection,
                            new StockPostingRequest(
                                StockMovementKind::TransferDispatch,
                                $actor,
                                $line['product_id'],
                                $transfer->sourceWarehouseId,
                                'stock_transfer_dispatch',
                                $transfer->transferKey,
                                $line['line_key'],
                                $line['quantity'],
                                $transfer->destinationWarehouseId,
                                null,
                            ),
                        );
                    }

                    return $plan;
                }

                if ($audit !== null) {
                    throw new DomainException('Transfer dispatch audit exists without ledger entries.');
                }

                foreach ($plan->entries as $entry) {
                    $this->stockPostingAuthorization->authorize($this->connection, $entry);
                }

                $balances = array_fill_keys($products, StockQuantity::from('0', 18));
                $openingBalances = (clone $ledger)->useWritePdo()
                    ->where('warehouse_id', $transfer->sourceWarehouseId)
                    ->whereIn('product_id', $products)
                    ->groupBy('product_id')
                    ->selectRaw("product_id, SUM(CASE WHEN kind IN ('opening','receipt','transfer_receipt') THEN quantity ELSE -quantity END)::text AS balance")
                    ->get();
                foreach ($openingBalances as $opening) {
                    $balances[$this->identity($opening->product_id)] = StockQuantity::from($opening->balance, 18);
                }

                $now = now('UTC');
                $postingLines = [];
                foreach ($plan->entries as $entry) {
                    $before = $balances[$entry->productId];
                    $after = $before->minus($entry->quantity);
                    $ledgerId = (clone $ledger)->insertGetId([
                        ...$entry->identity(),
                        'actor_id' => $actor,
                        'product_id' => $entry->productId,
                        'warehouse_id' => $entry->warehouseId,
                        'destination_warehouse_id' => $entry->destinationWarehouseId,
                        'dispatch_id' => null,
                        'request_hash' => $entry->fingerprint(),
                        'quantity' => $entry->quantity->decimal(),
                        'on_hand_before' => $before->decimal(),
                        'on_hand_after' => $after->decimal(),
                        'recorded_at' => $now,
                    ]);
                    if (! is_int($ledgerId) || $ledgerId < 1) {
                        throw new RuntimeException('Transfer dispatch ledger insert failed.');
                    }
                    $balances[$entry->productId] = $after;
                    $postingLines[] = [
                        'transfer_key' => $transferKey,
                        'line_key' => $entry->sourceLine,
                        'product_id' => $entry->productId,
                        'dispatch_ledger_entry_id' => $ledgerId,
                        'dispatched_quantity' => $entry->quantity->decimal(),
                    ];
                }

                if (! $this->connection->table('stock_transfer_dispatch_postings')->insert([
                    'transfer_key' => $transferKey,
                    'source_warehouse_id' => $transfer->sourceWarehouseId,
                    'destination_warehouse_id' => $transfer->destinationWarehouseId,
                    'transfer_version' => $expectedVersion,
                    'transfer_hash' => $transfer->workflow->contentHash,
                    'actor_id' => $actor,
                    'recorded_at' => $now,
                ]) || ! $this->connection->table('stock_transfer_dispatch_posting_lines')->insert($postingLines)) {
                    throw new RuntimeException('Transfer dispatch posting audit failed.');
                }

                return $plan;
            },
            true,
        );
    }

    /**
     * Create a Stage 2 Stock Transfer Receipt draft at the destination warehouse, bounded by
     * remaining unallocated in-transit quantities from the posted dispatch.
     *
     * @param  array<mixed>  $lines
     * @return array{
     *     receipt_key: string,
     *     transfer_key: string,
     *     remaining_in_transit_by_line: array<string, string>,
     *     replayed: bool
     * }
     */
    public function createReceiptDraft(
        Request $request,
        string $receiptKey,
        string $transferKey,
        int $expectedTransferVersion,
        string $receiptDate,
        array $lines,
    ): array {
        $this->requireUuid($receiptKey, $transferKey);
        if ($expectedTransferVersion < 3 || $expectedTransferVersion > 2147483647) {
            throw new DomainException('Invalid posted transfer dispatch version.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);

        return $this->inTransaction(
            $request,
            'inventory.transfers.receipts.create',
            'Stock transfer receipt draft was not confirmed. Reconcile using the original receipt key.',
            function (int $actor) use ($receiptKey, $transferKey, $expectedTransferVersion, $normalizedDate, $lines): array {
                [$sourceWarehouseId, $destinationWarehouseId, $dispatchedLines] = $this->lockPostedDispatchScope(
                    $actor,
                    $transferKey,
                    $expectedTransferVersion,
                );
                $alreadyReceived = $this->activeReceivedQuantitiesForTransfer($transferKey, $dispatchedLines, $receiptKey);

                $draft = StockTransferReceiptDocument::draft(
                    $receiptKey,
                    $transferKey,
                    $expectedTransferVersion,
                    $sourceWarehouseId,
                    $destinationWarehouseId,
                    $normalizedDate,
                    $dispatchedLines,
                    $alreadyReceived,
                    $lines,
                    $actor,
                );
                $remainingByLine = $draft->remainingInTransitByLine($dispatchedLines, $alreadyReceived);

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('stock_transfer_receipt_drafts')->insertOrIgnore([
                    'receipt_key' => $draft->receiptKey,
                    'transfer_key' => $draft->transferKey,
                    'transfer_version' => $draft->transferVersion,
                    'source_warehouse_id' => $draft->sourceWarehouseId,
                    'destination_warehouse_id' => $draft->destinationWarehouseId,
                    'receipt_date' => $draft->receiptDate,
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
                $stored = $this->connection->table('stock_transfer_receipt_drafts')->useWritePdo()
                    ->where('receipt_key', $receiptKey)->lockForUpdate()->first();
                if ($stored === null
                    || $stored->transfer_key !== $transferKey
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Stock transfer receipt key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreReceiptDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Stock transfer receipt replay requires reconciliation.');
                    }

                    return [
                        'receipt_key' => $receiptKey,
                        'transfer_key' => $transferKey,
                        'remaining_in_transit_by_line' => $remainingByLine,
                        'replayed' => true,
                    ];
                }

                $lineRows = [];
                foreach ($draft->lines as $index => $line) {
                    $lineRows[] = [
                        'receipt_key' => $receiptKey,
                        'position' => $index + 1,
                        'transfer_line_key' => $line['transfer_line_key'],
                        'product_id' => $line['product_id'],
                        'dispatch_ledger_entry_id' => $line['dispatch_ledger_entry_id'],
                        'quantity' => $line['quantity'],
                    ];
                }
                if ($inserted !== 1
                    || ! $this->connection->table('stock_transfer_receipt_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('stock_transfer_receipt_events')->insert([
                        'receipt_key' => $receiptKey,
                        'actor_id' => $actor,
                        'action' => 'created',
                        'reason' => null,
                        'after_version' => 1,
                        'before_values' => null,
                        'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Stock transfer receipt lines or audit failed.');
                }

                return [
                    'receipt_key' => $receiptKey,
                    'transfer_key' => $transferKey,
                    'remaining_in_transit_by_line' => $remainingByLine,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  array<mixed>  $lines
     */
    public function reviseReceiptDraft(
        Request $request,
        string $receiptKey,
        int $expectedVersion,
        string $receiptDate,
        array $lines,
    ): StockTransferReceiptDocument {
        $this->requireUuid($receiptKey);
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock transfer receipt revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($receiptDate);

        return $this->inTransaction(
            $request,
            'inventory.transfers.receipts.edit',
            'Stock transfer receipt revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($receiptKey, $expectedVersion, $normalizedDate, $lines): StockTransferReceiptDocument {
                [$before, $dispatchedLines] = $this->lockReceiptDraftWithDispatch($actor, $receiptKey);
                $this->requireUnpostedReceipt($receiptKey);
                $alreadyReceived = $this->activeReceivedQuantitiesForTransfer($before->transferKey, $dispatchedLines, $receiptKey);

                $after = $before->revise($actor, $expectedVersion, $normalizedDate, $dispatchedLines, $alreadyReceived, $lines);
                if ($after === $before) {
                    return $before;
                }

                $now = now('UTC');
                $changed = $this->connection->table('stock_transfer_receipt_drafts')
                    ->where('receipt_key', $receiptKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'receipt_date' => $after->receiptDate,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1
                    || $this->connection->table('stock_transfer_receipt_draft_lines')
                        ->where('receipt_key', $receiptKey)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Stock transfer receipt revision update failed.');
                }

                $lineRows = [];
                foreach ($after->lines as $index => $line) {
                    $lineRows[] = [
                        'receipt_key' => $receiptKey,
                        'position' => $index + 1,
                        'transfer_line_key' => $line['transfer_line_key'],
                        'product_id' => $line['product_id'],
                        'dispatch_ledger_entry_id' => $line['dispatch_ledger_entry_id'],
                        'quantity' => $line['quantity'],
                    ];
                }
                if (! $this->connection->table('stock_transfer_receipt_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('stock_transfer_receipt_events')->insert([
                        'receipt_key' => $receiptKey,
                        'actor_id' => $actor,
                        'action' => 'revised',
                        'reason' => null,
                        'after_version' => $after->workflow->version,
                        'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Stock transfer receipt line replacement or audit failed.');
                }

                return $after;
            },
        );
    }

    public function reviewReceiptDraft(
        Request $request,
        string $receiptKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): StockTransferReceiptDocument {
        $this->requireUuid($receiptKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true) || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock transfer receipt review request.');
        }

        return $this->inTransaction(
            $request,
            'inventory.transfers.receipts.'.$action,
            'Stock transfer receipt review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($receiptKey, $expectedVersion, $action, $reason): StockTransferReceiptDocument {
                [$before, $dispatchedLines] = $this->lockReceiptDraftWithDispatch($actor, $receiptKey);
                $this->requireUnpostedReceipt($receiptKey);
                if ($action !== 'return') {
                    $alreadyReceived = $this->activeReceivedQuantitiesForTransfer($before->transferKey, $dispatchedLines, $receiptKey);
                    $before->remainingInTransitByLine($dispatchedLines, $alreadyReceived);
                }

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reason ?? ''),
                };

                $changed = $this->connection->table('stock_transfer_receipt_drafts')
                    ->where('receipt_key', $receiptKey)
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
                if ($changed !== 1 || ! $this->connection->table('stock_transfer_receipt_events')->insert([
                    'receipt_key' => $receiptKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Stock transfer receipt review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Stage 2 posting: receive partial or full in-transit stock into the destination warehouse.
     * Remains disabled until an approved StockPostingAuthorization implementation is bound.
     */
    public function postTransferReceipt(
        Request $request,
        string $receiptKey,
        int $expectedVersion,
    ): StockTransferReceiptPostingPlan {
        $this->requireUuid($receiptKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid stock transfer receipt posting version.');
        }

        $this->authorizeGateOnly($request, 'inventory.transfers.receipts.post');
        if ($this->stockPostingAuthorization === null) {
            throw new DomainException('Stock transfer receipt posting is unavailable without approved posting policy.');
        }

        return $this->inTransaction(
            $request,
            'inventory.transfers.receipts.post',
            'Stock transfer receipt posting was not confirmed. Reconcile the original receipt.',
            function (int $actor) use ($receiptKey, $expectedVersion): StockTransferReceiptPostingPlan {
                [$receipt, $dispatchedLines] = $this->lockReceiptDraftWithDispatch($actor, $receiptKey);
                $products = array_column($receipt->lines, 'product_id');
                $this->lockActiveProducts($products);

                $dispatchLedgerIds = array_column($dispatchedLines, 'dispatch_ledger_entry_id');
                sort($dispatchLedgerIds, SORT_NUMERIC);
                $dispatchEntries = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->whereIn('id', $dispatchLedgerIds)
                    ->where('kind', StockMovementKind::TransferDispatch->value)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'product_id', 'warehouse_id', 'destination_warehouse_id', 'quantity']);
                if ($dispatchEntries->count() !== count($dispatchLedgerIds)) {
                    throw new DomainException('Posted transfer dispatch ledger rows are incomplete.');
                }

                $postedReceivedByDispatchId = [];
                $postedSums = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->whereIn('dispatch_id', $dispatchLedgerIds)
                    ->where('kind', StockMovementKind::TransferReceipt->value)
                    ->groupBy('dispatch_id')
                    ->selectRaw('dispatch_id, SUM(quantity)::text AS received_quantity')
                    ->get();
                foreach ($postedSums as $sum) {
                    $postedReceivedByDispatchId[$this->identity($sum->dispatch_id)] = StockQuantity::from(
                        $sum->received_quantity,
                        18,
                    )->decimal();
                }

                $alreadyReceivedByLine = [];
                foreach ($dispatchedLines as $dispatchedLine) {
                    $dispatchId = $dispatchedLine['dispatch_ledger_entry_id'];
                    $alreadyReceivedByLine[$dispatchedLine['line_key']] = $postedReceivedByDispatchId[$dispatchId] ?? '0';
                }

                $ledger = $this->connection->table('stock_ledger_entries');
                $existingRows = (clone $ledger)->useWritePdo()
                    ->where('source_type', 'stock_transfer_receipt')
                    ->where('source_id', $receiptKey)
                    ->where('kind', StockMovementKind::TransferReceipt->value)
                    ->lockForUpdate()
                    ->get(['id', 'source_line', 'request_hash']);
                $audit = $this->connection->table('stock_transfer_receipt_postings')->useWritePdo()
                    ->where('receipt_key', $receiptKey)
                    ->lockForUpdate()
                    ->first(['receipt_version', 'receipt_hash']);

                $postedHashes = [];
                foreach ($existingRows as $row) {
                    $postedHashes[$row->source_line] = $row->request_hash;
                }

                $plan = StockTransferReceiptPostingPlan::prepare(
                    $receipt,
                    $expectedVersion,
                    $actor,
                    $dispatchedLines,
                    $alreadyReceivedByLine,
                    $postedHashes,
                );

                if ($plan->replayed) {
                    if ($audit === null
                        || $this->identity($audit->receipt_version) !== $expectedVersion
                        || ! is_string($audit->receipt_hash ?? null)
                        || ! hash_equals($receipt->workflow->contentHash, $audit->receipt_hash)) {
                        throw new DomainException('Stock transfer receipt posting audit mismatch.');
                    }
                    foreach ($receipt->lines as $line) {
                        $this->stockPostingAuthorization->authorize(
                            $this->connection,
                            new StockPostingRequest(
                                StockMovementKind::TransferReceipt,
                                $actor,
                                $line['product_id'],
                                $receipt->destinationWarehouseId,
                                'stock_transfer_receipt',
                                $receipt->receiptKey,
                                $line['transfer_line_key'],
                                $line['quantity'],
                                null,
                                $line['dispatch_ledger_entry_id'],
                            ),
                        );
                    }

                    return $plan;
                }

                if ($audit !== null) {
                    throw new DomainException('Transfer receipt audit exists without ledger entries.');
                }

                foreach ($plan->entries as $entry) {
                    $this->stockPostingAuthorization->authorize($this->connection, $entry);
                }

                $balances = array_fill_keys($products, StockQuantity::from('0', 18));
                $openingBalances = (clone $ledger)->useWritePdo()
                    ->where('warehouse_id', $receipt->destinationWarehouseId)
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
                    $after = $before->plus($entry->quantity);
                    $ledgerId = (clone $ledger)->insertGetId([
                        ...$entry->identity(),
                        'actor_id' => $actor,
                        'product_id' => $entry->productId,
                        'warehouse_id' => $entry->warehouseId,
                        'destination_warehouse_id' => null,
                        'dispatch_id' => $entry->dispatchId,
                        'request_hash' => $entry->fingerprint(),
                        'quantity' => $entry->quantity->decimal(),
                        'on_hand_before' => $before->decimal(),
                        'on_hand_after' => $after->decimal(),
                        'recorded_at' => $now,
                    ]);
                    if (! is_int($ledgerId) || $ledgerId < 1) {
                        throw new RuntimeException('Transfer receipt ledger insert failed.');
                    }
                    $balances[$entry->productId] = $after;
                }

                if (! $this->connection->table('stock_transfer_receipt_postings')->insert([
                    'receipt_key' => $receiptKey,
                    'transfer_key' => $receipt->transferKey,
                    'destination_warehouse_id' => $receipt->destinationWarehouseId,
                    'receipt_version' => $expectedVersion,
                    'receipt_hash' => $receipt->workflow->contentHash,
                    'actor_id' => $actor,
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Transfer receipt posting audit failed.');
                }

                return $plan;
            },
            true,
        );
    }

    /**
     * Warehouse-scoped Stock Ledger & On-Hand report derived from posted stock_ledger_entries.
     *
     * @return array<string, mixed>
     */
    public function warehouseStockLedger(Request $request, int $warehouseId): array
    {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity.');
        }

        return $this->inTransaction(
            $request,
            'inventory.stock_ledger.view',
            'Warehouse stock ledger is unavailable.',
            function (int $actor) use ($warehouseId): array {
                $this->requireWarehouseAssignment($actor, $warehouseId);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)->first(['id', 'code', 'name']);
                if ($warehouse === null) {
                    throw new DomainException('Warehouse unavailable.');
                }

                $entries = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->where('warehouse_id', $warehouseId)
                    ->orderBy('id')
                    ->get([
                        'id',
                        'source_type',
                        'source_id',
                        'source_line',
                        'kind',
                        'product_id',
                        'warehouse_id',
                        'destination_warehouse_id',
                        'dispatch_id',
                        'quantity',
                        'on_hand_before',
                        'on_hand_after',
                        'recorded_at',
                    ]);

                $productIds = [];
                foreach ($entries as $entry) {
                    $productIds[$this->identity($entry->product_id)] = true;
                }

                $productsById = $this->loadProductMetadata(array_keys($productIds));

                return [
                    'warehouse' => $warehouse,
                    ...StockLedgerReport::warehouseStockSummary($warehouseId, $productsById, $entries),
                ];
            },
        );
    }

    /**
     * Warehouse-scoped Two-Stage Transfer In-Transit conservation report.
     *
     * @return array<string, mixed>
     */
    public function inTransitTransfers(Request $request, int $warehouseId): array
    {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity.');
        }

        return $this->inTransaction(
            $request,
            'inventory.transfers.view',
            'In-transit transfer report is unavailable.',
            function (int $actor) use ($warehouseId): array {
                $this->requireWarehouseAssignment($actor, $warehouseId);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)->first(['id', 'code', 'name']);
                if ($warehouse === null) {
                    throw new DomainException('Warehouse unavailable.');
                }

                $dispatches = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->where('kind', StockMovementKind::TransferDispatch->value)
                    ->where(function ($query) use ($warehouseId): void {
                        $query->where('warehouse_id', $warehouseId)
                            ->orWhere('destination_warehouse_id', $warehouseId);
                    })
                    ->orderBy('id')
                    ->get([
                        'id',
                        'source_type',
                        'source_id',
                        'source_line',
                        'kind',
                        'product_id',
                        'warehouse_id',
                        'destination_warehouse_id',
                        'dispatch_id',
                        'quantity',
                        'on_hand_before',
                        'on_hand_after',
                        'recorded_at',
                    ]);

                $dispatchIds = [];
                $warehouseIds = [$warehouseId => true];
                $productIds = [];
                foreach ($dispatches as $dispatch) {
                    $dispatchIds[] = $this->identity($dispatch->id);
                    $warehouseIds[$this->identity($dispatch->warehouse_id)] = true;
                    $warehouseIds[$this->identity($dispatch->destination_warehouse_id)] = true;
                    $productIds[$this->identity($dispatch->product_id)] = true;
                }

                $receipts = $dispatchIds === []
                    ? collect()
                    : $this->connection->table('stock_ledger_entries')->useWritePdo()
                        ->where('kind', StockMovementKind::TransferReceipt->value)
                        ->whereIn('dispatch_id', $dispatchIds)
                        ->orderBy('id')
                        ->get([
                            'id',
                            'source_type',
                            'source_id',
                            'source_line',
                            'kind',
                            'product_id',
                            'warehouse_id',
                            'destination_warehouse_id',
                            'dispatch_id',
                            'quantity',
                            'on_hand_before',
                            'on_hand_after',
                            'recorded_at',
                        ]);

                $warehousesById = [];
                foreach ($this->connection->table('warehouses')->useWritePdo()
                    ->whereIn('id', array_keys($warehouseIds))
                    ->get(['id', 'code', 'name']) as $row) {
                    $warehousesById[$this->identity($row->id)] = [
                        'code' => $row->code,
                        'name' => $row->name,
                    ];
                }
                $productsById = $this->loadProductMetadata(array_keys($productIds));

                return [
                    'warehouse' => $warehouse,
                    ...StockLedgerReport::inTransitReport(
                        $warehousesById,
                        $productsById,
                        [...$dispatches->all(), ...$receipts->all()],
                        $warehouseId,
                    ),
                ];
            },
        );
    }

    private function lockTransferDraftForActor(int $actor, string $transferKey): StockTransferDocument
    {
        $stored = $this->connection->table('stock_transfer_drafts')->useWritePdo()
            ->where('transfer_key', $transferKey)->lockForUpdate()->first();
        if ($stored === null) {
            throw new DomainException('Stock transfer draft unavailable.');
        }

        $sourceWarehouseId = $this->identity($stored->source_warehouse_id);
        $destinationWarehouseId = $this->identity($stored->destination_warehouse_id);
        $this->requireWarehouseAssignment($actor, $sourceWarehouseId);
        $this->lockActiveWarehouses([$sourceWarehouseId, $destinationWarehouseId]);

        return $this->restoreTransferDraft($stored);
    }

    private function restoreTransferDraft(object $stored): StockTransferDocument
    {
        $lineRows = $this->connection->table('stock_transfer_draft_lines')->useWritePdo()
            ->where('transfer_key', $stored->transfer_key)->orderBy('position')->get();

        $lines = [];
        foreach ($lineRows as $row) {
            $lines[] = [
                'line_key' => $row->line_key,
                'product_id' => $this->identity($row->product_id),
                'quantity' => $row->quantity,
            ];
        }

        return StockTransferDocument::restore([
            'transfer_key' => $stored->transfer_key,
            'source_warehouse_id' => $this->identity($stored->source_warehouse_id),
            'destination_warehouse_id' => $this->identity($stored->destination_warehouse_id),
            'transfer_date' => $stored->transfer_date,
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

    /**
     * @return array{
     *     0: int,
     *     1: int,
     *     2: list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>
     * }
     */
    private function lockPostedDispatchScope(
        int $actor,
        string $transferKey,
        int $expectedTransferVersion,
    ): array {
        $dispatch = $this->connection->table('stock_transfer_dispatch_postings')->useWritePdo()
            ->where('transfer_key', $transferKey)->lockForUpdate()->first();
        if ($dispatch === null || $this->identity($dispatch->transfer_version) !== $expectedTransferVersion) {
            throw new DomainException('Matching posted stock transfer dispatch is required.');
        }

        $sourceWarehouseId = $this->identity($dispatch->source_warehouse_id);
        $destinationWarehouseId = $this->identity($dispatch->destination_warehouse_id);
        $this->requireWarehouseAssignment($actor, $destinationWarehouseId);
        $this->lockActiveWarehouses([$sourceWarehouseId, $destinationWarehouseId]);

        $lineRows = $this->connection->table('stock_transfer_dispatch_posting_lines')->useWritePdo()
            ->where('transfer_key', $transferKey)->orderBy('line_key')->get();
        if ($lineRows->isEmpty()) {
            throw new DomainException('Posted stock transfer dispatch lines are missing.');
        }

        $dispatchedLines = [];
        foreach ($lineRows as $row) {
            $dispatchedLines[] = [
                'line_key' => $row->line_key,
                'product_id' => $this->identity($row->product_id),
                'dispatch_ledger_entry_id' => $this->identity($row->dispatch_ledger_entry_id),
                'dispatched_quantity' => StockQuantity::from($row->dispatched_quantity, 18)->decimal(),
            ];
        }

        return [$sourceWarehouseId, $destinationWarehouseId, $dispatchedLines];
    }

    /**
     * @return array{
     *     0: StockTransferReceiptDocument,
     *     1: list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>
     * }
     */
    private function lockReceiptDraftWithDispatch(int $actor, string $receiptKey): array
    {
        $stored = $this->connection->table('stock_transfer_receipt_drafts')->useWritePdo()
            ->where('receipt_key', $receiptKey)->lockForUpdate()->first();
        if ($stored === null) {
            throw new DomainException('Stock transfer receipt draft unavailable.');
        }

        $receipt = $this->restoreReceiptDraft($stored);
        [$sourceWarehouseId, $destinationWarehouseId, $dispatchedLines] = $this->lockPostedDispatchScope(
            $actor,
            $receipt->transferKey,
            $receipt->transferVersion,
        );
        if ($sourceWarehouseId !== $receipt->sourceWarehouseId || $destinationWarehouseId !== $receipt->destinationWarehouseId) {
            throw new DomainException('Stock transfer receipt warehouse scope mismatch.');
        }

        return [$receipt, $dispatchedLines];
    }

    private function restoreReceiptDraft(object $stored): StockTransferReceiptDocument
    {
        $lineRows = $this->connection->table('stock_transfer_receipt_draft_lines')->useWritePdo()
            ->where('receipt_key', $stored->receipt_key)->orderBy('position')->get();

        $lines = [];
        foreach ($lineRows as $row) {
            $lines[] = [
                'transfer_line_key' => $row->transfer_line_key,
                'product_id' => $this->identity($row->product_id),
                'dispatch_ledger_entry_id' => $this->identity($row->dispatch_ledger_entry_id),
                'quantity' => $row->quantity,
            ];
        }

        return StockTransferReceiptDocument::restore([
            'receipt_key' => $stored->receipt_key,
            'transfer_key' => $stored->transfer_key,
            'transfer_version' => $this->identity($stored->transfer_version),
            'source_warehouse_id' => $this->identity($stored->source_warehouse_id),
            'destination_warehouse_id' => $this->identity($stored->destination_warehouse_id),
            'receipt_date' => $stored->receipt_date,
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

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @return array<string, string>
     */
    private function activeReceivedQuantitiesForTransfer(
        string $transferKey,
        array $dispatchedLines,
        ?string $excludingReceiptKey,
    ): array {
        $totals = [];
        foreach ($dispatchedLines as $line) {
            $totals[$line['line_key']] = StockQuantity::from('0', 18);
        }

        $rows = $this->connection->table('stock_transfer_receipt_draft_lines as item')->useWritePdo()
            ->join('stock_transfer_receipt_drafts as receipt', 'receipt.receipt_key', '=', 'item.receipt_key')
            ->where('receipt.transfer_key', $transferKey)
            ->when(
                $excludingReceiptKey !== null,
                fn ($query) => $query->where('receipt.receipt_key', '<>', $excludingReceiptKey),
            )
            ->groupBy('item.transfer_line_key')
            ->selectRaw('item.transfer_line_key, SUM(item.quantity)::text AS received_quantity')
            ->get();

        foreach ($rows as $row) {
            $key = $row->transfer_line_key;
            if (! isset($totals[$key])) {
                throw new DomainException('Stock transfer receipt line references an unknown dispatch line.');
            }
            $totals[$key] = $totals[$key]->plus(StockQuantity::from($row->received_quantity, 18));
        }

        return array_map(static fn (StockQuantity $qty): string => $qty->decimal(), $totals);
    }

    private function requireUndispatchedTransfer(string $transferKey): void
    {
        $posted = $this->connection->table('stock_transfer_dispatch_postings')->useWritePdo()
            ->where('transfer_key', $transferKey)->lockForUpdate()->first(['transfer_key']);
        if ($posted !== null) {
            throw new DomainException('Dispatched stock transfer cannot be revised or returned to draft.');
        }
    }

    private function requireUnpostedReceipt(string $receiptKey): void
    {
        $posted = $this->connection->table('stock_transfer_receipt_postings')->useWritePdo()
            ->where('receipt_key', $receiptKey)->lockForUpdate()->first(['receipt_key']);
        if ($posted !== null) {
            throw new DomainException('Posted stock transfer receipt cannot be revised or returned to draft.');
        }
    }

    private function requireWarehouseAssignment(int $actor, int $warehouseId): void
    {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
        if ($assignment === null) {
            throw new DomainException('Warehouse assignment access denied.');
        }
    }

    /**
     * @param  list<int>  $warehouseIds
     */
    private function lockActiveWarehouses(array $warehouseIds): void
    {
        $unique = array_values(array_unique($warehouseIds));
        sort($unique, SORT_NUMERIC);
        $rows = $this->connection->table('warehouses')->useWritePdo()
            ->whereIn('id', $unique)->orderBy('id')->lockForUpdate()->get(['id', 'is_active']);
        if ($rows->count() !== count($unique)) {
            throw new DomainException('Stock transfer warehouse is unavailable.');
        }
        foreach ($rows as $row) {
            if ($row->is_active !== true) {
                throw new DomainException('Stock transfer warehouse is inactive.');
            }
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
            throw new DomainException('Stock transfer product is unavailable.');
        }
        foreach ($rows as $row) {
            if ($row->is_active !== true) {
                throw new DomainException('Stock transfer product is inactive.');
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
            throw new DomainException('Stock transfer requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Stock transfer requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Stock transfer access changed.');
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
            throw new DomainException('Authenticated stock transfer actor required.');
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
            throw new DomainException('Authenticated stock transfer actor required.');
        }
        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Stock transfer requires current MFA verification.');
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
            throw new DomainException('Stock transfer requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid stock transfer UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid stock transfer record identity.');
        }

        return $id;
    }
}
