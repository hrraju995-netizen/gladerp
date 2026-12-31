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
 * Returns post stock under the fulfilment lock. Sales returns restore inventory
 * and reverse the corresponding delivery cost in the same transaction.
 */
final class TradeReturnService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?StockPostingAuthorization $stockPostingAuthorization = null,
        private ?FinancialPostingAuthorization $financialAuthorization = null,
    ) {}

    /**
     * Create a Purchase Return (against posted Goods Receipt) or Sales Return (against posted
     * Sales Delivery) draft bounded by remaining returnable quantities.
     *
     * @param  array<mixed>  $lines
     * @return array{
     *     return_key: string,
     *     order_kind: string,
     *     fulfilment_key: string,
     *     remaining_returnable_by_line: array<string, string>,
     *     replayed: bool
     * }
     */
    public function createReturnDraft(
        Request $request,
        TradeOrderKind $kind,
        string $returnKey,
        string $orderKey,
        string $fulfilmentKey,
        int $expectedFulfilmentVersion,
        string $returnDate,
        string $reason,
        array $lines,
    ): array {
        $this->requireUuid($returnKey, $orderKey, $fulfilmentKey);
        if ($expectedFulfilmentVersion < 3 || $expectedFulfilmentVersion > 2147483647) {
            throw new DomainException('Invalid posted fulfilment version for trade return.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($returnDate);
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason.');
        }

        return $this->inTransaction(
            $request,
            $this->abilityPrefix($kind).'create',
            'Trade return draft was not confirmed. Reconcile using the original return key.',
            function (int $actor) use (
                $kind,
                $returnKey,
                $orderKey,
                $fulfilmentKey,
                $expectedFulfilmentVersion,
                $normalizedDate,
                $reason,
                $lines,
            ): array {
                [$partyId, $warehouseId, $fulfilledLines] = $this->lockPostedFulfilmentScope(
                    $actor,
                    $kind,
                    $orderKey,
                    $fulfilmentKey,
                    $expectedFulfilmentVersion,
                );
                $alreadyReturned = $this->activeReturnedQuantitiesForFulfilment(
                    $kind,
                    $fulfilmentKey,
                    $fulfilledLines,
                    $returnKey,
                );

                $draft = TradeReturnDocument::draft(
                    $returnKey,
                    $kind,
                    $fulfilmentKey,
                    $expectedFulfilmentVersion,
                    $orderKey,
                    $partyId,
                    $warehouseId,
                    $normalizedDate,
                    $reason,
                    $fulfilledLines,
                    $alreadyReturned,
                    $lines,
                    $actor,
                );
                $remainingByLine = $draft->remainingReturnableByLine($fulfilledLines, $alreadyReturned);

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('trade_return_drafts')->insertOrIgnore([
                    'return_key' => $draft->returnKey,
                    'order_kind' => $draft->orderKind->value,
                    'fulfilment_key' => $draft->fulfilmentKey,
                    'fulfilment_version' => $draft->fulfilmentVersion,
                    'order_key' => $draft->orderKey,
                    'supplier_id' => $kind === TradeOrderKind::Purchase ? $draft->partyId : null,
                    'customer_id' => $kind === TradeOrderKind::Sales ? $draft->partyId : null,
                    'warehouse_id' => $draft->warehouseId,
                    'return_date' => $draft->returnDate,
                    'reason' => $draft->reason,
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
                $stored = $this->connection->table('trade_return_drafts')->useWritePdo()
                    ->where('return_key', $returnKey)->lockForUpdate()->first();
                if ($stored === null
                    || $stored->order_kind !== $kind->value
                    || $stored->fulfilment_key !== $fulfilmentKey
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Trade return draft key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreReturnDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Trade return replay requires reconciliation.');
                    }

                    return [
                        'return_key' => $returnKey,
                        'order_kind' => $kind->value,
                        'fulfilment_key' => $fulfilmentKey,
                        'remaining_returnable_by_line' => $remainingByLine,
                        'replayed' => true,
                    ];
                }

                $lineRows = [];
                foreach ($draft->lines as $index => $line) {
                    $lineRows[] = [
                        'return_key' => $returnKey,
                        'position' => $index + 1,
                        'order_line_key' => $line['order_line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'condition_note' => $line['condition_note'],
                    ];
                }
                if ($inserted !== 1
                    || ! $this->connection->table('trade_return_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('trade_return_events')->insert([
                        'return_key' => $returnKey,
                        'actor_id' => $actor,
                        'action' => 'created',
                        'reason' => null,
                        'after_version' => 1,
                        'before_values' => null,
                        'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Trade return draft lines or audit failed.');
                }

                return [
                    'return_key' => $returnKey,
                    'order_kind' => $kind->value,
                    'fulfilment_key' => $fulfilmentKey,
                    'remaining_returnable_by_line' => $remainingByLine,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  array<mixed>  $lines
     */
    public function reviseReturnDraft(
        Request $request,
        TradeOrderKind $kind,
        string $returnKey,
        int $expectedVersion,
        string $returnDate,
        string $reason,
        array $lines,
    ): TradeReturnDocument {
        $this->requireUuid($returnKey);
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid trade return revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($returnDate);
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason.');
        }

        return $this->inTransaction(
            $request,
            $this->abilityPrefix($kind).'edit',
            'Trade return revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($kind, $returnKey, $expectedVersion, $normalizedDate, $reason, $lines): TradeReturnDocument {
                [$before, $fulfilledLines] = $this->lockReturnDraftWithFulfilment($actor, $kind, $returnKey);
                $this->requireUnpostedReturn($returnKey);
                $alreadyReturned = $this->activeReturnedQuantitiesForFulfilment(
                    $kind,
                    $before->fulfilmentKey,
                    $fulfilledLines,
                    $returnKey,
                );

                $after = $before->revise(
                    $actor,
                    $expectedVersion,
                    $normalizedDate,
                    $reason,
                    $fulfilledLines,
                    $alreadyReturned,
                    $lines,
                );
                if ($after === $before) {
                    return $before;
                }

                $now = now('UTC');
                $changed = $this->connection->table('trade_return_drafts')
                    ->where('return_key', $returnKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'return_date' => $after->returnDate,
                        'reason' => $after->reason,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1
                    || $this->connection->table('trade_return_draft_lines')
                        ->where('return_key', $returnKey)->delete() !== count($before->lines)) {
                    throw new RuntimeException('Trade return draft revision update failed.');
                }

                $lineRows = [];
                foreach ($after->lines as $index => $line) {
                    $lineRows[] = [
                        'return_key' => $returnKey,
                        'position' => $index + 1,
                        'order_line_key' => $line['order_line_key'],
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'condition_note' => $line['condition_note'],
                    ];
                }
                if (! $this->connection->table('trade_return_draft_lines')->insert($lineRows)
                    || ! $this->connection->table('trade_return_events')->insert([
                        'return_key' => $returnKey,
                        'actor_id' => $actor,
                        'action' => 'revised',
                        'reason' => null,
                        'after_version' => $after->workflow->version,
                        'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                    throw new RuntimeException('Trade return line replacement or audit failed.');
                }

                return $after;
            },
        );
    }

    public function reviewReturnDraft(
        Request $request,
        TradeOrderKind $kind,
        string $returnKey,
        int $expectedVersion,
        string $action,
        ?string $reviewReturnReason = null,
    ): TradeReturnDocument {
        $this->requireUuid($returnKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true)
            || $expectedVersion < 1
            || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid trade return review request.');
        }

        return $this->inTransaction(
            $request,
            $this->abilityPrefix($kind).$action,
            'Trade return review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($kind, $returnKey, $expectedVersion, $action, $reviewReturnReason): TradeReturnDocument {
                [$before, $fulfilledLines] = $this->lockReturnDraftWithFulfilment($actor, $kind, $returnKey);
                $this->requireUnpostedReturn($returnKey);
                if ($action !== 'return') {
                    $alreadyReturned = $this->activeReturnedQuantitiesForFulfilment(
                        $kind,
                        $before->fulfilmentKey,
                        $fulfilledLines,
                        $returnKey,
                    );
                    $before->remainingReturnableByLine($fulfilledLines, $alreadyReturned);
                }

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reviewReturnReason ?? ''),
                };

                $changed = $this->connection->table('trade_return_drafts')
                    ->where('return_key', $returnKey)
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
                if ($changed !== 1 || ! $this->connection->table('trade_return_events')->insert([
                    'return_key' => $returnKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reviewReturnReason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Trade return review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post stock ledger entries for an approved Purchase Return (Issue) or Sales Return (Receipt).
     * Remains disabled until an approved StockPostingAuthorization implementation is bound.
     */
    public function postTradeReturn(
        Request $request,
        TradeOrderKind $kind,
        string $returnKey,
        int $expectedVersion,
    ): TradeReturnPostingPlan {
        $this->requireUuid($returnKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid trade return posting version.');
        }

        $ability = $this->abilityPrefix($kind).'post';
        $this->authorizeGateOnly($request, $ability);
        if ($this->stockPostingAuthorization === null) {
            throw new DomainException('Trade return stock posting is unavailable without approved posting policy.');
        }

        return $this->inTransaction(
            $request,
            $ability,
            'Trade return stock posting was not confirmed. Reconcile the original return.',
            function (int $actor) use ($kind, $returnKey, $expectedVersion): TradeReturnPostingPlan {
                [$return, $fulfilledLines] = $this->lockReturnDraftWithFulfilment($actor, $kind, $returnKey);
                $products = array_column($return->lines, 'product_id');
                $this->lockActiveProducts($products);

                $movementKind = TradeReturnPostingPlan::movementKindFor($kind);
                $sourceType = TradeReturnPostingPlan::sourceTypeFor($kind);

                $alreadyReturnedByLine = [];
                foreach ($fulfilledLines as $fulfilledLine) {
                    $alreadyReturnedByLine[$fulfilledLine['order_line_key']] = '0';
                }
                $postedSums = $this->connection->table('stock_ledger_entries as sle')->useWritePdo()
                    ->join('trade_return_postings as trp', static function ($join): void {
                        $join->whereRaw('"trp"."return_key"::text = "sle"."source_id"');
                    })
                    ->where('trp.fulfilment_key', $return->fulfilmentKey)
                    ->where('trp.order_kind', $kind->value)
                    ->whereNotIn('sle.source_id',
                        $this->connection->table('stock_ledger_entries as cancelled')->select('cancelled.source_id')
                            ->where('cancelled.source_type', $kind === TradeOrderKind::Purchase ? PurchaseReturnReversal::STOCK : SalesReturnReversal::STOCK))
                    ->where('sle.source_type', $sourceType)
                    ->where('sle.kind', $movementKind->value)
                    ->groupBy('sle.source_line')
                    ->selectRaw('sle.source_line, SUM(sle.quantity)::text AS returned_quantity')
                    ->get();
                foreach ($postedSums as $sum) {
                    if (! array_key_exists($sum->source_line, $alreadyReturnedByLine)) {
                        throw new DomainException('Posted trade return references an unknown fulfilment line.');
                    }
                    $alreadyReturnedByLine[$sum->source_line] = StockQuantity::from($sum->returned_quantity, 18)->decimal();
                }

                $ledger = $this->connection->table('stock_ledger_entries');
                $existingRows = (clone $ledger)->useWritePdo()
                    ->where('source_type', $sourceType)
                    ->where('source_id', $returnKey)
                    ->where('kind', $movementKind->value)
                    ->lockForUpdate()
                    ->get(['id', 'source_line', 'request_hash']);
                $audit = $this->connection->table('trade_return_postings')->useWritePdo()
                    ->where('return_key', $returnKey)
                    ->lockForUpdate()
                    ->first(['return_version', 'return_hash']);

                $postedHashes = [];
                foreach ($existingRows as $row) {
                    $postedHashes[$row->source_line] = $row->request_hash;
                }

                $plan = TradeReturnPostingPlan::prepare(
                    $return,
                    $expectedVersion,
                    $actor,
                    $fulfilledLines,
                    $alreadyReturnedByLine,
                    $postedHashes,
                );

                if ($plan->replayed) {
                    if ($kind === TradeOrderKind::Purchase && $this->connection->table('purchase_return_reversals')->useWritePdo()
                        ->where('return_key', $returnKey)->first(['return_key'])) {
                        throw new DomainException('A reversed purchase return cannot be reposted.');
                    }
                    if ($audit === null
                        || $this->identity($audit->return_version) !== $expectedVersion
                        || ! is_string($audit->return_hash ?? null)
                        || ! hash_equals($return->workflow->contentHash, $audit->return_hash)) {
                        throw new DomainException('Trade return posting audit mismatch.');
                    }
                    foreach ($return->lines as $line) {
                        $this->stockPostingAuthorization->authorize(
                            $this->connection,
                            new StockPostingRequest(
                                $movementKind,
                                $actor,
                                $line['product_id'],
                                $return->warehouseId,
                                $sourceType,
                                $return->returnKey,
                                $line['order_line_key'],
                                $line['quantity'],
                                null,
                                null,
                            ),
                        );
                    }

                    return $kind === TradeOrderKind::Sales
                        ? (new SalesDeliveryCogs($this->connection, new StockValuationService($this->connection, $this->gate)))
                            ->replayReturn($plan, $returnKey, $actor)
                            ->withCreditNote((new CustomerCreditNote($this->connection))->record($return, $actor, now('UTC'), true))
                        : (new SupplierDebitNote($this->connection))->record($plan, $return, $actor, now('UTC'));
                }

                if ($audit !== null) {
                    throw new DomainException('Trade return audit exists without ledger entries.');
                }

                foreach ($plan->entries as $entry) {
                    $this->stockPostingAuthorization->authorize($this->connection, $entry);
                }

                $balances = array_fill_keys($products, StockQuantity::from('0', 18));
                $openingBalances = (clone $ledger)->useWritePdo()
                    ->where('warehouse_id', $return->warehouseId)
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
                        throw new RuntimeException('Trade return ledger insert failed.');
                    }
                    $balances[$entry->productId] = $after;
                }

                if (! $this->connection->table('trade_return_postings')->insert([
                    'return_key' => $returnKey,
                    'order_kind' => $kind->value,
                    'fulfilment_key' => $return->fulfilmentKey,
                    'order_key' => $return->orderKey,
                    'warehouse_id' => $return->warehouseId,
                    'return_version' => $expectedVersion,
                    'return_hash' => $return->workflow->contentHash,
                    'actor_id' => $actor,
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Trade return posting audit failed.');
                }

                return $kind === TradeOrderKind::Sales
                    ? (new SalesDeliveryCogs($this->connection, new StockValuationService($this->connection, $this->gate)))
                        ->postReturn($plan, $return, $fulfilledLines, $actor, $now)
                        ->withCreditNote((new CustomerCreditNote($this->connection))->record($return, $actor, $now, false))
                    : (new SupplierDebitNote($this->connection))->record($plan, $return, $actor, $now);
            },
            true,
        );
    }

    /** @return array{cogs_reversal_id:int,credit_note_reversal_id:?int,replayed:bool} */
    public function reverseSalesReturn(Request $request, string $returnKey, string $key, string $reason): array
    {
        return $this->reverseReturn($request, TradeOrderKind::Sales, $returnKey, $key, $reason);
    }

    /** @return array{debit_note_reversal_id:?int,replayed:bool} */
    public function reversePurchaseReturn(Request $request, string $returnKey, string $key, string $reason): array
    {
        return $this->reverseReturn($request, TradeOrderKind::Purchase, $returnKey, $key, $reason);
    }

    /** @return array<string,int|bool|null> */
    private function reverseReturn(Request $request, TradeOrderKind $kind, string $returnKey, string $key, string $reason): array
    {
        $this->requireUuid($returnKey, $key);
        $this->authorizeGateOnly($request, 'accounting.journals.reverse');
        if (! $this->stockPostingAuthorization || ! $this->financialAuthorization || ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('A valid reason and posting policies are required.');
        }

        return $this->inTransaction($request, $this->abilityPrefix($kind).'post', 'Return reversal was not confirmed.',
            function (int $actor) use ($request, $kind, $returnKey, $key, $reason): array {
                $this->authorizeGateOnly($request, 'accounting.journals.reverse');
                [$return] = $this->lockReturnDraftWithFulfilment($actor, $kind, $returnKey);
                $this->lockActiveProducts(array_column($return->lines, 'product_id'));
                foreach ($return->lines as $line) {
                    $this->stockPostingAuthorization->authorize($this->connection, new StockPostingRequest(
                        $kind === TradeOrderKind::Purchase ? StockMovementKind::Receipt : StockMovementKind::Issue,
                        $actor, $line['product_id'], $return->warehouseId,
                        $kind === TradeOrderKind::Purchase ? PurchaseReturnReversal::STOCK : SalesReturnReversal::STOCK, $returnKey, $line['order_line_key'], $line['quantity'],
                    ));
                }

                if ($kind === TradeOrderKind::Purchase) {
                    return (new PurchaseReturnReversal($this->connection, $this->financialAuthorization))->post($return, $actor, $key, trim($reason));
                }

                return (new SalesReturnReversal($this->connection, $this->financialAuthorization))->post($return, $actor, $key, trim($reason));
            });
    }

    /**
     * Fulfilment-scoped Purchase Return or Sales Return reconciliation report.
     *
     * @return array<string, mixed>
     */
    public function fulfilmentReturnReport(
        Request $request,
        TradeOrderKind $kind,
        string $orderKey,
        string $fulfilmentKey,
    ): array {
        $this->requireUuid($orderKey, $fulfilmentKey);

        return $this->inTransaction(
            $request,
            $this->abilityPrefix($kind).'view',
            'Trade return report is unavailable.',
            function (int $actor) use ($kind, $orderKey, $fulfilmentKey): array {
                [$partyId, $warehouseId, $fulfilledLines] = $this->lockPostedFulfilmentScope(
                    $actor,
                    $kind,
                    $orderKey,
                    $fulfilmentKey,
                    null,
                );

                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)->first(['id', 'code', 'name']);
                $partyTable = $kind === TradeOrderKind::Purchase ? 'suppliers' : 'customers';
                $party = $this->connection->table($partyTable)->useWritePdo()
                    ->where('id', $partyId)->first(['id', 'code', 'name']);
                if ($warehouse === null || $party === null) {
                    throw new DomainException('Warehouse or party metadata unavailable.');
                }

                $movementKind = TradeReturnPostingPlan::movementKindFor($kind);
                $sourceType = TradeReturnPostingPlan::sourceTypeFor($kind);

                $returnEntries = $this->connection->table('stock_ledger_entries as sle')->useWritePdo()
                    ->join('trade_return_postings as trp', static function ($join): void {
                        $join->whereRaw('"trp"."return_key"::text = "sle"."source_id"');
                    })
                    ->where('trp.fulfilment_key', $fulfilmentKey)
                    ->where('trp.order_kind', $kind->value)
                    ->whereNotIn('sle.source_id',
                        $this->connection->table('stock_ledger_entries as cancelled')->select('cancelled.source_id')
                            ->where('cancelled.source_type', $kind === TradeOrderKind::Purchase ? PurchaseReturnReversal::STOCK : SalesReturnReversal::STOCK))
                    ->where('sle.source_type', $sourceType)
                    ->where('sle.kind', $movementKind->value)
                    ->orderBy('sle.id')
                    ->get([
                        'sle.id',
                        'sle.source_type',
                        'sle.source_id',
                        'sle.source_line',
                        'sle.kind',
                        'sle.product_id',
                        'sle.warehouse_id',
                        'sle.quantity',
                        'sle.recorded_at',
                    ]);

                $productIds = array_values(array_unique(array_column($fulfilledLines, 'product_id')));
                $productsById = $this->loadProductMetadata($productIds);

                return [
                    'order_key' => $orderKey,
                    'fulfilment_key' => $fulfilmentKey,
                    'debit_notes' => $kind === TradeOrderKind::Purchase
                        ? $this->connection->table('trade_return_postings as t')->useWritePdo()
                            ->join('journal_entries as n', fn ($join) => $join->whereRaw('t.return_key::text = n.source_id'))
                            ->join('journal_entry_lines as ap', 'ap.journal_entry_id', '=', 'n.id')
                            ->where('t.fulfilment_key', $fulfilmentKey)->where('t.order_key', $orderKey)
                            ->where('t.warehouse_id', $warehouseId)->where('t.order_kind', 'purchase')
                            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as undo')->whereColumn('undo.reverses_entry_id', 'n.id'))
                            ->where('n.kind', 'posting')->where('n.source_type', SupplierDebitNote::SOURCE)->where('ap.supplier_id', $partyId)
                            ->orderByDesc('n.id')->get(['t.return_key', 'n.id', 'n.entry_key', 'ap.bill_key', 'ap.amount_bdt'])->all()
                        : [],
                    'reversals' => $kind === TradeOrderKind::Sales
                        ? $this->connection->table('trade_return_postings as t')->useWritePdo()
                            ->join('journal_entries as r', fn ($join) => $join->whereRaw('t.return_key::text = r.source_id'))
                            ->where('t.fulfilment_key', $fulfilmentKey)->where('t.order_key', $orderKey)
                            ->where('t.warehouse_id', $warehouseId)->where('t.order_kind', 'sales')
                            ->where('r.kind', 'reversal')->where('r.source_type', SalesDeliveryCogs::RETURN_SOURCE)
                            ->orderByDesc('r.id')->get(['t.return_key', 'r.id', 'r.posting_date', 'r.reversal_reason'])->all()
                        : $this->connection->table('trade_return_postings as t')->useWritePdo()
                            ->join('purchase_return_reversals as r', 'r.return_key', '=', 't.return_key')
                            ->where('t.fulfilment_key', $fulfilmentKey)->where('t.order_key', $orderKey)
                            ->where('t.warehouse_id', $warehouseId)->where('t.order_kind', 'purchase')
                            ->orderByDesc('r.recorded_at')->get(['t.return_key', 'r.journal_entry_id as id', 'r.posting_date', 'r.reversal_reason'])->all(),
                    'warehouse' => $warehouse,
                    'party' => $party,
                    ...TradeReturnReport::fulfilmentReturnSummary(
                        $kind,
                        $productsById,
                        $fulfilledLines,
                        $returnEntries,
                    ),
                ];
            },
        );
    }

    /**
     * @return array{
     *     0: int,
     *     1: int,
     *     2: list<array{order_line_key: string, product_id: int, quantity: string}>
     * }
     */
    private function lockPostedFulfilmentScope(
        int $actor,
        TradeOrderKind $kind,
        string $orderKey,
        string $fulfilmentKey,
        ?int $expectedFulfilmentVersion,
    ): array {
        $order = $this->connection->table('trade_order_documents')->useWritePdo()
            ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
        if ($order === null || $order->state !== OrderApprovalState::Approved->value) {
            throw new DomainException('Approved trade order required for return.');
        }

        $warehouseId = $this->identity($order->warehouse_id);
        $partyId = $this->identity($kind === TradeOrderKind::Purchase ? $order->supplier_id : $order->customer_id);
        $this->requireWarehouseAndPartyAccess($actor, $kind, $warehouseId, $partyId);

        $fulfilment = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
            ->where('draft_key', $fulfilmentKey)
            ->where('order_key', $orderKey)
            ->where('order_kind', $kind->value)
            ->lockForUpdate()
            ->first();
        if ($fulfilment === null
            || $this->identity($fulfilment->warehouse_id) !== $warehouseId
            || $fulfilment->state !== OrderApprovalState::Approved->value) {
            throw new DomainException('Approved trade fulfilment required for return.');
        }

        $posting = $kind === TradeOrderKind::Purchase
            ? $this->connection->table('goods_receipt_postings')->useWritePdo()
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('goods_receipt_reversals as undo')->whereColumn('undo.receipt_key', 'goods_receipt_postings.receipt_key'))
                ->where('receipt_key', $fulfilmentKey)->where('order_key', $orderKey)->lockForUpdate()->first(['receipt_version'])
            : $this->connection->table('sales_delivery_postings')->useWritePdo()
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('stock_ledger_entries as undo')
                    ->whereRaw('undo.source_id = sales_delivery_postings.delivery_key::text')->where('undo.source_type', SalesDeliveryReversal::STOCK))
                ->where('delivery_key', $fulfilmentKey)->where('order_key', $orderKey)->lockForUpdate()->first(['delivery_version']);

        $postedVersion = $posting === null
            ? null
            : $this->identity($kind === TradeOrderKind::Purchase ? $posting->receipt_version : $posting->delivery_version);
        if ($postedVersion === null
            || ($expectedFulfilmentVersion !== null && $postedVersion !== $expectedFulfilmentVersion)) {
            throw new DomainException('Matching posted Goods Receipt or Sales Delivery is required.');
        }

        $lineRows = $this->connection->table('trade_fulfilment_draft_lines')->useWritePdo()
            ->where('draft_key', $fulfilmentKey)->orderBy('position')
            ->get(['order_line_key', 'product_id', 'quantity']);
        if ($lineRows->isEmpty()) {
            throw new DomainException('Posted fulfilment lines are missing.');
        }

        $fulfilledLines = [];
        foreach ($lineRows as $row) {
            $fulfilledLines[] = [
                'order_line_key' => $row->order_line_key,
                'product_id' => $this->identity($row->product_id),
                'quantity' => StockQuantity::from($row->quantity, 18)->decimal(),
            ];
        }

        return [$partyId, $warehouseId, $fulfilledLines];
    }

    /**
     * @return array{
     *     0: TradeReturnDocument,
     *     1: list<array{order_line_key: string, product_id: int, quantity: string}>
     * }
     */
    private function lockReturnDraftWithFulfilment(
        int $actor,
        TradeOrderKind $kind,
        string $returnKey,
    ): array {
        $stored = $this->connection->table('trade_return_drafts')->useWritePdo()
            ->where('return_key', $returnKey)->where('order_kind', $kind->value)->lockForUpdate()->first();
        if ($stored === null) {
            throw new DomainException('Trade return draft unavailable.');
        }

        $return = $this->restoreReturnDraft($stored);
        [$partyId, $warehouseId, $fulfilledLines] = $this->lockPostedFulfilmentScope(
            $actor,
            $kind,
            $return->orderKey,
            $return->fulfilmentKey,
            $return->fulfilmentVersion,
        );
        if ($partyId !== $return->partyId || $warehouseId !== $return->warehouseId) {
            throw new DomainException('Trade return warehouse or party scope mismatch.');
        }

        return [$return, $fulfilledLines];
    }

    private function restoreReturnDraft(object $stored): TradeReturnDocument
    {
        $kind = TradeOrderKind::from($stored->order_kind);
        $partyId = $this->identity($kind === TradeOrderKind::Purchase ? $stored->supplier_id : $stored->customer_id);

        $lineRows = $this->connection->table('trade_return_draft_lines')->useWritePdo()
            ->where('return_key', $stored->return_key)->orderBy('position')->get();

        $lines = [];
        foreach ($lineRows as $row) {
            $lines[] = [
                'order_line_key' => $row->order_line_key,
                'product_id' => $this->identity($row->product_id),
                'quantity' => $row->quantity,
                'condition_note' => $row->condition_note,
            ];
        }

        return TradeReturnDocument::restore([
            'return_key' => $stored->return_key,
            'order_kind' => $kind->value,
            'fulfilment_key' => $stored->fulfilment_key,
            'fulfilment_version' => $this->identity($stored->fulfilment_version),
            'order_key' => $stored->order_key,
            'party_id' => $partyId,
            'warehouse_id' => $this->identity($stored->warehouse_id),
            'return_date' => $stored->return_date,
            'reason' => $stored->reason,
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
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @return array<string, string>
     */
    private function activeReturnedQuantitiesForFulfilment(
        TradeOrderKind $kind,
        string $fulfilmentKey,
        array $fulfilledLines,
        ?string $excludingReturnKey,
    ): array {
        $totals = [];
        foreach ($fulfilledLines as $line) {
            $totals[$line['order_line_key']] = StockQuantity::from('0', 18);
        }

        $rows = $this->connection->table('trade_return_draft_lines as item')->useWritePdo()
            ->join('trade_return_drafts as tr', 'tr.return_key', '=', 'item.return_key')
            ->where('tr.fulfilment_key', $fulfilmentKey)
            ->where('tr.order_kind', $kind->value)
            ->whereNotExists(
                fn ($cancelled) => $cancelled->selectRaw('1')->from('stock_ledger_entries as undo')
                    ->where('undo.source_type', $kind === TradeOrderKind::Purchase ? PurchaseReturnReversal::STOCK : SalesReturnReversal::STOCK)->whereRaw('undo.source_id = tr.return_key::text')
            )
            ->when(
                $excludingReturnKey !== null,
                fn ($query) => $query->where('tr.return_key', '<>', $excludingReturnKey),
            )
            ->groupBy('item.order_line_key')
            ->selectRaw('item.order_line_key, SUM(item.quantity)::text AS returned_quantity')
            ->get();

        foreach ($rows as $row) {
            $key = $row->order_line_key;
            if (! isset($totals[$key])) {
                throw new DomainException('Trade return line references an unknown fulfilment line.');
            }
            $totals[$key] = $totals[$key]->plus(StockQuantity::from($row->returned_quantity, 18));
        }

        return array_map(static fn (StockQuantity $qty): string => $qty->decimal(), $totals);
    }

    private function requireUnpostedReturn(string $returnKey): void
    {
        $posted = $this->connection->table('trade_return_postings')->useWritePdo()
            ->where('return_key', $returnKey)->lockForUpdate()->first(['return_key']);
        if ($posted !== null) {
            throw new DomainException('Posted trade return cannot be revised or returned to draft.');
        }
    }

    private function requireWarehouseAndPartyAccess(
        int $actor,
        TradeOrderKind $kind,
        int $warehouseId,
        int $partyId,
    ): void {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
        $warehouse = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)->sharedLock()->first(['is_active']);
        $partyTable = $kind === TradeOrderKind::Purchase ? 'suppliers' : 'customers';
        $party = $this->connection->table($partyTable)->useWritePdo()
            ->where('id', $partyId)->sharedLock()->first(['is_active']);
        if ($assignment === null
            || $warehouse === null || $warehouse->is_active !== true
            || $party === null || $party->is_active !== true) {
            throw new DomainException('Warehouse or party is inactive or unavailable.');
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
            throw new DomainException('Trade return product is unavailable.');
        }
        foreach ($rows as $row) {
            if ($row->is_active !== true) {
                throw new DomainException('Trade return product is inactive.');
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

    private function abilityPrefix(TradeOrderKind $kind): string
    {
        return $kind === TradeOrderKind::Purchase ? 'purchase.returns.' : 'sales.returns.';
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
            throw new DomainException('Trade return requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Trade return requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Trade return access changed.');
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
            throw new DomainException('Authenticated trade return actor required.');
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
            throw new DomainException('Authenticated trade return actor required.');
        }
        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Trade return requires current MFA verification.');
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
            throw new DomainException('Trade return requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid trade return UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid trade return record identity.');
        }

        return $id;
    }
}
