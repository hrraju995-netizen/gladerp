<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

final class TradeFulfilmentDraftService
{
    public function __construct(private Connection $connection, private Gate $gate,
        private ?StockPostingAuthorization $postingAuthorization = null, private ?FinancialPostingAuthorization $finance = null) {}

    /** Unrouted. The posting policy must independently verify period, costing and posting authority. */
    public function postGoodsReceipt(Request $request, string $orderKey, string $receiptKey, int $expectedVersion): GoodsReceiptPostingPlan
    {
        $kind = TradeOrderKind::Purchase;
        $this->authorizeGateOnly($request, $kind, 'post');
        foreach ([$orderKey, $receiptKey] as $key) {
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
                throw new DomainException('Invalid receipt posting identity.');
            }
        }
        if ($this->postingAuthorization === null || $expectedVersion < 1 || $this->connection->transactionLevel() !== 0
            || $this->connection->getDriverName() !== 'pgsql') {
            throw new DomainException('Goods Receipt posting is unavailable.');
        }
        $actor = $this->authorizeMfaOnly($request);

        try {
            return $this->connection->transaction(function () use ($request, $orderKey, $receiptKey, $expectedVersion, $actor, $kind): GoodsReceiptPostingPlan {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Receipt posting requires READ COMMITTED.');
                }
                $account = $this->connection->table('users')->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if (! $account || $this->authorize($request, $kind, 'post') !== $actor) {
                    throw new DomainException('Posting access changed.');
                }
                $header = $this->connection->table('trade_order_documents')->where('order_key', $orderKey)
                    ->where('kind', $kind->value)->lockForUpdate()->first();
                if (! $header || ! $this->connection->table('warehouse_assignments')->where('user_id', $actor)
                    ->where('warehouse_id', $header->warehouse_id)->sharedLock()->first(['warehouse_id'])) {
                    throw new DomainException('Purchase Order unavailable.');
                }
                $order = $this->restoreOrder($header, $kind);
                $row = $this->connection->table('trade_fulfilment_drafts')->where('draft_key', $receiptKey)
                    ->where('order_key', $orderKey)->where('order_kind', $kind->value)->lockForUpdate()->first();
                if (! $row) {
                    throw new DomainException('Goods Receipt unavailable.');
                }
                $receipt = $this->restoreDraft($row, $order);
                if ($receipt->state !== OrderApprovalState::Approved || $receipt->version !== $expectedVersion) {
                    throw new DomainException('Goods Receipt approval or version changed.');
                }
                $lines = $receipt->request->lines;
                $products = array_unique(array_column($lines, 'product_id'));
                sort($products, SORT_REGULAR);
                foreach ($products as $product) {
                    if (! $this->connection->table('products')->where('id', $product)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                        throw new DomainException('Receipt product unavailable.');
                    }
                }
                if (! $this->connection->table('warehouses')->where('id', $order->warehouseId)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('Receipt warehouse unavailable.');
                }
                $expected = [];
                foreach ($lines as $line) {
                    $entry = new StockPostingRequest(StockMovementKind::Receipt, $actor, $line['product_id'],
                        $order->warehouseId, 'goods_receipt', $receiptKey, $line['order_line_key'], $line['quantity']);
                    $this->postingAuthorization->authorize($this->connection, $entry);
                    $expected[$entry->sourceLine] = $entry;
                }
                $ledger = $this->connection->table('stock_ledger_entries')->useWritePdo();
                $receipts = (clone $ledger)->where('kind', 'receipt')->where('source_type', 'goods_receipt');
                $storedLines = (clone $ledger)->where('source_type', 'goods_receipt')->where('source_id', $receiptKey)
                    ->limit(count($expected) + 1)->get(['source_line', 'kind', 'actor_id', 'product_id', 'warehouse_id',
                        'quantity', 'destination_warehouse_id', 'dispatch_id', 'request_hash']);
                $hashes = [];
                foreach ($storedLines as $stored) {
                    $entry = $expected[$stored->source_line] ?? null;
                    if ($entry === null || isset($hashes[$stored->source_line]) || $stored->kind !== $entry->kind->value
                        || $this->identity($stored->actor_id) !== $entry->actorId || $this->identity($stored->product_id) !== $entry->productId
                        || $this->identity($stored->warehouse_id) !== $entry->warehouseId || $stored->quantity !== $entry->quantity->decimal()
                        || $stored->destination_warehouse_id !== null || $stored->dispatch_id !== null
                        || ! is_string($stored->request_hash) || ! hash_equals($entry->fingerprint(), $stored->request_hash)) {
                        throw new DomainException('Stored ledger entry differs from the approved receipt.');
                    }
                    $hashes[$stored->source_line] = $stored->request_hash;
                }
                $totals = array_fill_keys(array_column($lines, 'order_line_key'), '0');
                $orderReceipts = $this->connection->table('trade_fulfilment_drafts')->where('order_key', $orderKey)
                    ->where('order_kind', $kind->value)->selectRaw('draft_key::text');
                foreach ($receipts->whereNotIn('source_id', $this->connection->table('goods_receipt_reversals')->selectRaw('receipt_key::text'))
                    ->whereIn('source_id', $orderReceipts)->whereIn('source_line', array_keys($totals))
                    ->groupBy('source_line')->selectRaw('source_line, SUM(quantity)::text AS total')->get() as $total) {
                    $totals[$total->source_line] = $total->total;
                }
                $plan = GoodsReceiptPostingPlan::prepare($order, $receipt, $expectedVersion, $actor, $totals, $hashes);
                $audit = $this->connection->table('goods_receipt_postings')->useWritePdo()->where('receipt_key', $receiptKey)
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('goods_receipt_reversals as undo')->whereColumn('undo.receipt_key', 'goods_receipt_postings.receipt_key'))->first();
                if ($plan->replayed) {
                    if (! $audit || $this->identity($audit->actor_id) !== $actor || $audit->order_key !== $orderKey
                        || $this->identity($audit->receipt_version) !== $expectedVersion || $audit->receipt_hash !== $receipt->request->fingerprint()) {
                        throw new DomainException('Receipt posting audit mismatch.');
                    }

                    return $plan;
                }
                if ($audit !== null) {
                    throw new DomainException('Posting audit exists without receipt entries.');
                }
                $balances = array_fill_keys($products, StockQuantity::from('0', 18));
                $openingBalances = (clone $ledger)->where('warehouse_id', $order->warehouseId)->whereIn('product_id', $products)
                    ->groupBy('product_id')->selectRaw("product_id, SUM(CASE WHEN kind IN ('opening','receipt','transfer_receipt') THEN quantity ELSE -quantity END)::text AS balance")->get();
                foreach ($openingBalances as $opening) {
                    $balances[$this->identity($opening->product_id)] = StockQuantity::from($opening->balance, 18);
                }
                $now = now('UTC');
                foreach ($plan->entries as $entry) {
                    $before = $balances[$entry->productId];
                    $after = $before->plus($entry->quantity);
                    if (! (clone $ledger)->insert([...$entry->identity(), 'actor_id' => $actor, 'product_id' => $entry->productId,
                        'warehouse_id' => $entry->warehouseId, 'request_hash' => $entry->fingerprint(), 'quantity' => $entry->quantity->decimal(),
                        'on_hand_before' => $before->decimal(), 'on_hand_after' => $after->decimal(), 'recorded_at' => $now])) {
                        throw new RuntimeException('Receipt ledger insert failed.');
                    }
                    $balances[$entry->productId] = $after;
                }
                if (! $this->connection->table('goods_receipt_postings')->insert(['receipt_key' => $receiptKey,
                    'order_key' => $orderKey, 'actor_id' => $actor, 'receipt_version' => $expectedVersion,
                    'receipt_hash' => $receipt->request->fingerprint(), 'recorded_at' => $now])) {
                    throw new RuntimeException('Receipt posting audit failed.');
                }

                return $plan;
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Goods Receipt posting was not confirmed. Reconcile the original receipt.');
        }
    }

    /** Stock issues, delivery audit and COGS share one transaction. */
    public function postSalesDelivery(Request $request, string $orderKey, string $deliveryKey, int $expectedVersion): SalesDeliveryPostingPlan
    {
        $kind = TradeOrderKind::Sales;
        $this->authorizeGateOnly($request, $kind, 'post');
        foreach ([$orderKey, $deliveryKey] as $key) {
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
                throw new DomainException('Invalid delivery posting identity.');
            }
        }
        if ($this->postingAuthorization === null || $expectedVersion < 1 || $this->connection->transactionLevel() !== 0
            || $this->connection->getDriverName() !== 'pgsql') {
            throw new DomainException('Sales Delivery posting is unavailable.');
        }
        $actor = $this->authorizeMfaOnly($request);

        try {
            return $this->connection->transaction(function () use ($request, $orderKey, $deliveryKey, $expectedVersion, $actor, $kind): SalesDeliveryPostingPlan {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Delivery posting requires READ COMMITTED.');
                }
                $account = $this->connection->table('users')->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if (! $account || $this->authorize($request, $kind, 'post') !== $actor) {
                    throw new DomainException('Posting access changed.');
                }
                $header = $this->connection->table('trade_order_documents')->where('order_key', $orderKey)
                    ->where('kind', $kind->value)->lockForUpdate()->first();
                if (! $header || ! $this->connection->table('warehouse_assignments')->where('user_id', $actor)
                    ->where('warehouse_id', $header->warehouse_id)->sharedLock()->first(['warehouse_id'])) {
                    throw new DomainException('Sales Order unavailable.');
                }
                $order = $this->restoreOrder($header, $kind);
                if ($order->workflow->state !== OrderApprovalState::Approved
                    || $order->workflow->approvedContentHash !== $order->workflow->contentHash) {
                    throw new DomainException('Sales Order must remain approved before delivery posting.');
                }
                $row = $this->connection->table('trade_fulfilment_drafts')->where('draft_key', $deliveryKey)
                    ->where('order_key', $orderKey)->where('order_kind', $kind->value)->lockForUpdate()->first();
                if (! $row) {
                    throw new DomainException('Sales Delivery unavailable.');
                }
                $delivery = $this->restoreDraft($row, $order);
                if ($delivery->state !== OrderApprovalState::Approved || $delivery->version !== $expectedVersion) {
                    throw new DomainException('Sales Delivery approval or version changed.');
                }
                $lines = $delivery->request->lines;
                $products = array_unique(array_column($lines, 'product_id'));
                sort($products, SORT_REGULAR);
                foreach ($products as $product) {
                    if (! $this->connection->table('products')->where('id', $product)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                        throw new DomainException('Delivery product unavailable.');
                    }
                }
                if (! $this->connection->table('warehouses')->where('id', $order->warehouseId)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('Delivery warehouse unavailable.');
                }
                $expected = [];
                foreach ($lines as $line) {
                    $entry = new StockPostingRequest(
                        StockMovementKind::Issue,
                        $actor,
                        $line['product_id'],
                        $order->warehouseId,
                        'delivery',
                        $deliveryKey,
                        $line['order_line_key'],
                        $line['quantity'],
                    );
                    $this->postingAuthorization->authorize($this->connection, $entry);
                    $expected[$entry->sourceLine] = $entry;
                }
                $ledger = $this->connection->table('stock_ledger_entries')->useWritePdo();
                $issues = (clone $ledger)->where('kind', 'issue')->where('source_type', 'delivery');
                $storedLines = (clone $ledger)->where('source_type', 'delivery')->where('source_id', $deliveryKey)
                    ->limit(count($expected) + 1)->get([
                        'source_line', 'kind', 'actor_id', 'product_id', 'warehouse_id',
                        'quantity', 'destination_warehouse_id', 'dispatch_id', 'request_hash',
                    ]);
                $hashes = [];
                foreach ($storedLines as $stored) {
                    $entry = $expected[$stored->source_line] ?? null;
                    if ($entry === null || isset($hashes[$stored->source_line]) || $stored->kind !== $entry->kind->value
                        || $this->identity($stored->actor_id) !== $entry->actorId || $this->identity($stored->product_id) !== $entry->productId
                        || $this->identity($stored->warehouse_id) !== $entry->warehouseId || $stored->quantity !== $entry->quantity->decimal()
                        || $stored->destination_warehouse_id !== null || $stored->dispatch_id !== null
                        || ! is_string($stored->request_hash) || ! hash_equals($entry->fingerprint(), $stored->request_hash)) {
                        throw new DomainException('Stored ledger entry differs from the approved delivery.');
                    }
                    $hashes[$stored->source_line] = $stored->request_hash;
                }
                $totals = array_fill_keys(array_column($lines, 'order_line_key'), '0');
                $orderDeliveries = $this->connection->table('trade_fulfilment_drafts')->where('order_key', $orderKey)
                    ->where('order_kind', $kind->value)->selectRaw('draft_key::text');
                foreach ($issues->whereNotIn('source_id', $this->connection->table('stock_ledger_entries as undo')->select('undo.source_id')->where('undo.source_type', SalesDeliveryReversal::STOCK))
                    ->whereIn('source_id', $orderDeliveries)->whereIn('source_line', array_keys($totals))
                    ->groupBy('source_line')->selectRaw('source_line, SUM(quantity)::text AS total')->get() as $total) {
                    $totals[$total->source_line] = $total->total;
                }
                $plan = SalesDeliveryPostingPlan::prepare($order, $delivery, $expectedVersion, $actor, $totals, $hashes);
                $audit = $this->connection->table('sales_delivery_postings')->useWritePdo()->where('delivery_key', $deliveryKey)->first();
                $costing = new SalesDeliveryCogs($this->connection, new StockValuationService($this->connection, $this->gate));
                if ($plan->replayed) {
                    if (! $audit || $this->identity($audit->actor_id) !== $actor || $audit->order_key !== $orderKey
                        || $this->identity($audit->delivery_version) !== $expectedVersion || $audit->delivery_hash !== $delivery->request->fingerprint()) {
                        throw new DomainException('Delivery posting audit mismatch.');
                    }

                    return $costing->replay($plan, $deliveryKey, $actor);
                }
                if ($audit !== null) {
                    throw new DomainException('Posting audit exists without delivery entries.');
                }
                $balances = array_fill_keys($products, StockQuantity::from('0', 18));
                $openingBalances = (clone $ledger)->where('warehouse_id', $order->warehouseId)->whereIn('product_id', $products)
                    ->groupBy('product_id')->selectRaw("product_id, SUM(CASE WHEN kind IN ('opening','receipt','transfer_receipt') THEN quantity ELSE -quantity END)::text AS balance")->get();
                foreach ($openingBalances as $opening) {
                    $balances[$this->identity($opening->product_id)] = StockQuantity::from($opening->balance, 18);
                }
                $now = now('UTC');
                foreach ($plan->entries as $entry) {
                    $before = $balances[$entry->productId];
                    $after = $before->minus($entry->quantity);
                    if (! (clone $ledger)->insert([
                        ...$entry->identity(),
                        'actor_id' => $actor,
                        'product_id' => $entry->productId,
                        'warehouse_id' => $entry->warehouseId,
                        'request_hash' => $entry->fingerprint(),
                        'quantity' => $entry->quantity->decimal(),
                        'on_hand_before' => $before->decimal(),
                        'on_hand_after' => $after->decimal(),
                        'recorded_at' => $now,
                    ])) {
                        throw new RuntimeException('Delivery ledger insert failed.');
                    }
                    $balances[$entry->productId] = $after;
                }
                if (! $this->connection->table('sales_delivery_postings')->insert([
                    'delivery_key' => $deliveryKey,
                    'order_key' => $orderKey,
                    'actor_id' => $actor,
                    'delivery_version' => $expectedVersion,
                    'delivery_hash' => $delivery->request->fingerprint(),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Delivery posting audit failed.');
                }

                return $costing->post($plan, $deliveryKey, $order->warehouseId, $actor, $now->copy()->setTimezone('Asia/Dhaka'));
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Sales Delivery posting was not confirmed. Reconcile the original delivery.');
        }
    }

    /** Bounded discovery; each draft must be loaded and authorized again before editing. @return array{data: list<array<string, mixed>>, page: int, has_more: bool} */
    public function browse(Request $request, TradeOrderKind $kind, string $orderKey, int $page = 1,
        ?OrderApprovalState $filterState = null, bool $postedOnly = false): array
    {
        $actor = $this->authorize($request, $kind, 'view');
        if ($page < 1 || $page > 10000 || ($postedOnly && ($kind !== TradeOrderKind::Purchase || $filterState !== OrderApprovalState::Approved))
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $orderKey) !== 1) {
            throw new DomainException('Invalid fulfilment search.');
        }
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Fulfilment drafts require a dedicated PostgreSQL transaction.');
        }
        try {
            return $this->connection->transaction(function () use ($request, $kind, $orderKey, $page, $actor, $filterState, $postedOnly): array {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Fulfilment drafts require READ COMMITTED.');
                }
                $user = $this->connection->table('users')->useWritePdo()->where('id', $actor)
                    ->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $kind, 'view') !== $actor) {
                    throw new DomainException('Current fulfilment access denied.');
                }
                $order = $this->connection->table('trade_order_documents')->useWritePdo()
                    ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
                if ($order === null) {
                    throw new DomainException('Order unavailable.');
                }
                $warehouseId = $this->identity($order->warehouse_id);
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()->where('id', $warehouseId)->sharedLock()->first(['id']);
                if ($assignment === null || $warehouse === null || ! is_string($order->content_hash)) {
                    throw new DomainException('Fulfilment warehouse access denied.');
                }
                $orderVersion = $this->identity($order->version);
                $query = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
                    ->where('order_key', $orderKey)->where('order_kind', $kind->value)->where('warehouse_id', $warehouseId);
                if ($filterState !== null) {
                    $query->where('state', $filterState->value);
                }
                if ($postedOnly) {
                    $posting = $this->connection->table('goods_receipt_postings')->select('receipt_key')
                        ->whereColumn('receipt_key', 'trade_fulfilment_drafts.draft_key')
                        ->whereColumn('goods_receipt_postings.order_key', 'trade_fulfilment_drafts.order_key')
                        ->whereColumn('receipt_version', 'trade_fulfilment_drafts.version')
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('goods_receipt_reversals as undo')->whereColumn('undo.receipt_key', 'goods_receipt_postings.receipt_key'));
                    $query->whereExists($posting);
                }
                $rows = $query->orderByDesc('created_at')->orderByDesc('draft_key')->offset(($page - 1) * 25)->limit(26)
                    ->get(['draft_key', 'state', 'version', 'order_version', 'order_content_hash']);
                $data = [];
                foreach ($rows->take(25) as $row) {
                    if (! is_string($row->draft_key)
                        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $row->draft_key) !== 1) {
                        throw new DomainException('Invalid stored draft identity.');
                    }
                    $revision = $this->identity($row->order_version);
                    $state = OrderApprovalState::from($row->state);
                    $data[] = ['draft_key' => $row->draft_key, 'state' => $state->value, 'version' => $this->identity($row->version), 'order_version' => $revision,
                        'requires_review' => $order->state !== 'approved' || $order->approved_content_hash !== $order->content_hash
                            || $revision !== $orderVersion || ! is_string($row->order_content_hash)
                            || ! hash_equals($order->content_hash, $row->order_content_hash)];
                }

                return ['data' => $data, 'page' => $page, 'has_more' => $rows->count() > 25 && $page < 10000];
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Fulfilment draft list is unavailable.');
        }
    }

    /**
     * A retry must use the original key, order revision and lines. No automatic
     * retry occurs after an uncertain transaction result.
     *
     * @param  array<mixed>  $lines
     * @return array{draft_key: string, replayed: bool}
     */
    public function create(Request $request, TradeOrderKind $kind, string $orderKey, int $expectedOrderVersion, string $draftKey, array $lines): array
    {
        $actor = $this->authorize($request, $kind);
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $orderKey) !== 1
            || $expectedOrderVersion < 1 || $expectedOrderVersion > 2147483647) {
            throw new DomainException('Invalid order identity or version.');
        }
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Fulfilment drafts require a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $kind, $orderKey, $expectedOrderVersion, $draftKey, $lines, $actor): array {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Fulfilment drafts require READ COMMITTED.');
                }
                $user = $this->connection->table('users')->useWritePdo()->where('id', $actor)
                    ->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $kind) !== $actor) {
                    throw new DomainException('Current fulfilment access denied.');
                }
                $row = $this->connection->table('trade_order_documents')->useWritePdo()
                    ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
                if ($row === null || $this->identity($row->version) !== $expectedOrderVersion) {
                    throw new DomainException('Order unavailable or changed.');
                }
                $warehouseId = $this->identity($row->warehouse_id);
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()->where('id', $warehouseId)
                    ->sharedLock()->first(['is_active']);
                if ($assignment === null || $warehouse === null || $warehouse->is_active !== true) {
                    throw new DomainException('Fulfilment warehouse access denied.');
                }
                $order = $this->restoreOrder($row, $kind);
                $draft = TradeFulfilmentDraft::create($draftKey, $order, $actor, $lines);
                $rows = $draft->creationRows();
                $inserted = $this->connection->table('trade_fulfilment_drafts')->insertOrIgnore([
                    ...$rows['header'], 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $stored = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
                    ->where('draft_key', $draftKey)->lockForUpdate()->first();
                if ($stored === null || $stored->order_key !== $orderKey || $stored->order_kind !== $kind->value
                    || $this->identity($stored->warehouse_id) !== $warehouseId || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash) || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Fulfilment draft identity conflicts with another request.');
                }
                if ($inserted === 0) {
                    $this->verifyReplay($stored, $draft, $rows);

                    return ['draft_key' => $draftKey, 'replayed' => true];
                }
                if ($inserted !== 1 || ! $this->connection->table('trade_fulfilment_draft_lines')->insert($rows['lines'])
                    || ! $this->connection->table('trade_fulfilment_draft_events')->insert([
                        ...$rows['event'], 'recorded_at' => now('UTC'),
                    ])) {
                    throw new RuntimeException('Fulfilment draft or audit was not saved.');
                }

                return ['draft_key' => $draftKey, 'replayed' => false];
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Fulfilment draft operation was not confirmed. Reconcile using the original draft key.');
        }
    }

    /** Load only an accessible draft tied to the current approved order revision. */
    public function load(Request $request, TradeOrderKind $kind, string $orderKey, string $draftKey): TradeFulfilmentDraft
    {
        return $this->loadDetails($request, $kind, $orderKey, $draftKey)['document'];
    }

    /** @return array{document: TradeFulfilmentDraft, last_return: array{version: int, reason: string}|null, posting_recorded: ?bool} */
    public function loadDetails(Request $request, TradeOrderKind $kind, string $orderKey, string $draftKey): array
    {
        return $this->withLockedDocument($request, $kind, $orderKey, $draftKey, 'view',
            fn (TradeOrderDocument $order, TradeFulfilmentDraft $document): array => $this->documentDetails($order, $document));
    }

    /** Source only. An allocation key identifies one receipt allocation, not an invoice number. */
    public function allocateSupplierBill(Request $request, string $orderKey, string $receiptKey, int $receiptVersion,
        string $allocationKey, array $lines): array
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $allocationKey) !== 1) {
            throw new DomainException('Invalid bill allocation identity.');
        }

        return $this->withLockedDocument($request, TradeOrderKind::Purchase, $orderKey, $receiptKey, 'allocate_bill',
            function (TradeOrderDocument $order, TradeFulfilmentDraft $document, int $actor) use ($receiptVersion, $allocationKey, $lines): array {
                $reference = $this->postedReference($order, $document);
                if ($reference === null || $reference->receiptVersion !== $receiptVersion) {
                    throw new DomainException('A matching posted receipt revision is required.');
                }

                return $this->recordBillAllocation($reference, $actor, $allocationKey, $lines);
            });
    }

    private function compatibleBillAllocations(TradeOrderDocument $order, int $actor, bool $history = false): Builder
    {
        return $this->scopedBillAllocations($order->partyId, $order->warehouseId, $actor, $history);
    }

    private function scopedBillAllocations(int $supplierId, int $warehouseId, int $actor, bool $history): Builder
    {
        return $this->connection->table('supplier_bill_allocations as a')->useWritePdo()
            ->join('goods_receipt_postings as p', 'p.receipt_key', '=', 'a.receipt_key')
            ->unless($history, fn ($query) => $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('goods_receipt_reversals as undo')->whereColumn('undo.receipt_key', 'p.receipt_key')))
            ->join('trade_order_documents as o', 'o.order_key', '=', 'p.order_key')
            ->join('trade_fulfilment_drafts as receipt', 'receipt.draft_key', '=', 'p.receipt_key')
            ->whereColumn('receipt.order_key', 'o.order_key')->whereColumn('receipt.order_kind', 'o.kind')
            ->whereColumn('receipt.warehouse_id', 'o.warehouse_id')->whereColumn('receipt.state', 'o.state')
            ->whereColumn('receipt.version', 'p.receipt_version')->whereColumn('receipt.order_version', 'o.version')
            ->whereColumn('receipt.order_content_hash', 'o.approved_content_hash')
            ->whereColumn('a.receipt_version', 'p.receipt_version')->where('a.actor_id', $actor)
            ->where('o.kind', 'purchase')->where('o.state', 'approved')
            ->where('o.supplier_id', $supplierId)->where('o.warehouse_id', $warehouseId);
    }

    private function replacementAllocations(TradeOrderDocument $order, int $actor, string $receipt, string $bill): Builder
    {
        return $this->compatibleBillAllocations($order, $actor)
            ->where('o.order_key', $order->orderKey)->where('a.receipt_key', '<>', $receipt)
            ->where($this->allocationAmountQuery(), '>', 0)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('supplier_bill_draft_receipts as used')
                ->where(fn ($match) => $match->whereColumn('used.allocation_key', 'a.allocation_key')
                    ->orWhere(fn ($same) => $same->where('used.bill_key', $bill)->whereColumn('used.receipt_key', 'a.receipt_key'))));
    }

    /** @return array{receipt_key:string,eligible:bool,required:bool,options:list<object>,original?:array<string,mixed>} */
    public function receiptReplacements(Request $request, string $orderKey, string $receipt): array
    {
        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'allocate_bill',
            function (TradeOrderDocument $order, int $actor) use ($receipt): array {
                $links = $this->connection->table('supplier_bill_draft_receipts as link')->useWritePdo()
                    ->join('goods_receipt_postings as p', 'p.receipt_key', '=', 'link.receipt_key')
                    ->join('supplier_bill_drafts as d', 'd.bill_key', '=', 'link.bill_key')
                    ->leftJoin('supplier_bill_postings as posted', 'posted.bill_key', '=', 'd.bill_key')
                    ->leftJoin('goods_receipt_reversals as undo', 'undo.receipt_key', '=', 'p.receipt_key')
                    ->where('p.order_key', $order->orderKey)->where('link.receipt_key', $receipt)->whereNull('undo.receipt_key')
                    ->limit(2)->get(['d.bill_key', 'd.state', 'd.submitted_hash', 'd.actor_id', 'd.submitted_by', 'd.supplier_id', 'd.warehouse_id', 'posted.bill_key as posted_bill']);
                $link = $links->first();
                if ($links->count() !== 1 || $link->posted_bill !== null || $link->state !== 'approved'
                    || (int) $link->actor_id !== $actor || (int) $link->submitted_by !== $actor
                    || (int) $link->supplier_id !== $order->partyId || (int) $link->warehouse_id !== $order->warehouseId) {
                    return ['receipt_key' => $receipt, 'eligible' => false, 'required' => false, 'options' => []];
                }
                $allocations = $this->connection->table('supplier_bill_draft_receipts as a')->useWritePdo()
                    ->where('a.bill_key', $link->bill_key)->select('a.receipt_key', 'a.allocation_key')
                    ->selectSub($this->allocationAmountQuery(), 'amount_bdt')->get();
                $options = $this->replacementAllocations($order, $actor, $receipt, $link->bill_key)
                    ->select('a.allocation_key', 'a.receipt_key', 'p.recorded_at as received_at')
                    ->selectSub($this->allocationAmountQuery(), 'amount_bdt')
                    ->orderByDesc('p.recorded_at')->orderBy('a.allocation_key')->get();

                $result = ['receipt_key' => $receipt, 'eligible' => true, 'required' => $allocations->count() === 1, 'options' => $options->all()];
                if ($options->isEmpty()) {
                    return $result;
                }
                $original = $allocations->firstWhere('receipt_key', $receipt);
                $before = SupplierBillPayable::subtotalFromUnroundedAmounts($allocations->pluck('amount_bdt'));
                if (! $original || $before['goods_subtotal_bdt'] === null) {
                    throw new DomainException('Incomplete bill for comparison.');
                }
                $retained = BigDecimal::of($before['unrounded_subtotal_bdt'])->minus($original->amount_bdt);
                $items = $this->replacementItems([$original, ...$options]);
                $charges = $this->replacementCharges($link, $before['goods_subtotal_bdt']);
                $result['original'] = ['bill_key' => $link->bill_key, 'items' => $items[$original->allocation_key],
                    'charges' => $charges === null ? null : [
                        'discount_bdt' => $charges->discountBdt, 'vat_tax_bdt' => $charges->vatTaxBdt,
                        'ait_sign' => $charges->aitSign, 'ait_bdt' => $charges->aitBdt,
                        'freight_bdt' => $charges->freightBdt, 'other_charges_bdt' => $charges->otherChargesBdt,
                        'payable_bdt' => $charges->netSettlementBdt,
                    ],
                    'amount_bdt' => $original->amount_bdt, 'goods_total_bdt' => $before['goods_subtotal_bdt']];
                foreach ($options as $option) {
                    $option->items = $items[$option->allocation_key];
                    $after = SupplierBillPayable::subtotalFromUnroundedAmounts([(string) $retained->plus($option->amount_bdt)]);
                    $option->goods_total_bdt = $after['goods_subtotal_bdt'];
                    $option->projected_payable_bdt = $charges?->projectedSettlement($option->goods_total_bdt);
                    $option->change_bdt = (string) BigDecimal::of($option->goods_total_bdt)->minus($before['goods_subtotal_bdt']);
                }

                return $result;
            }, 'Receipt replacements are unavailable.');
    }

    private function replacementCharges(object $link, string $goodsTotal): ?CommercialChargeBreakdown
    {
        $payable = $this->connection->table('supplier_bill_payables')->useWritePdo()
            ->where('bill_key', $link->bill_key)->first([
                'supplier_id', 'warehouse_id', 'approved_bill_hash', 'goods_subtotal_bdt', 'payable_bdt',
                'discount_bdt', 'vat_tax_bdt', 'ait_sign', 'ait_bdt', 'freight_bdt', 'freight_treatment',
                'other_charges_bdt', 'printed_total_bdt', 'printed_total_basis',
            ]);
        if ($payable === null) {
            return null;
        }
        if ((int) $payable->supplier_id !== (int) $link->supplier_id || (int) $payable->warehouse_id !== (int) $link->warehouse_id
            || ! hash_equals($link->submitted_hash, $payable->approved_bill_hash) || $payable->goods_subtotal_bdt !== $goodsTotal) {
            throw new DomainException('Stored payable does not match the approved bill.');
        }
        $charges = CommercialChargeBreakdown::evaluate('supplier_bill', $goodsTotal, $payable->discount_bdt,
            $payable->vat_tax_bdt, $payable->ait_sign, $payable->ait_bdt, $payable->freight_bdt,
            $payable->other_charges_bdt, $payable->printed_total_bdt, $payable->printed_total_basis, $payable->freight_treatment);
        if ($charges->netSettlementBdt !== $payable->payable_bdt) {
            throw new DomainException('Stored payable and verified charges disagree.');
        }

        return $charges;
    }

    /**
     * @param  list<object>  $allocations
     * @return array<string,list<array<string,string>>>
     */
    private function replacementItems(array $allocations): array
    {
        $rows = $this->connection->table('supplier_bill_allocation_lines as item')->useWritePdo()
            ->join('trade_fulfilment_draft_lines as source', function ($join): void {
                $join->on('source.draft_key', '=', 'item.receipt_key')->on('source.order_line_key', '=', 'item.order_line_key');
            })
            ->join('products as product', 'product.id', '=', 'source.product_id')
            ->whereIn('item.allocation_key', array_column($allocations, 'allocation_key'))
            ->orderBy('item.allocation_key')->orderBy('source.position')
            ->get(['item.allocation_key', 'item.receipt_key', 'product.code', 'product.name', 'product.unit', 'item.quantity', 'item.unit_price_bdt'])
            ->groupBy('allocation_key');
        $items = [];
        foreach ($allocations as $allocation) {
            $total = BigDecimal::zero();
            foreach ($rows->get($allocation->allocation_key, []) as $row) {
                if ($row->receipt_key !== $allocation->receipt_key || $row->unit_price_bdt === null) {
                    throw new DomainException('Receipt comparison changed.');
                }
                $amount = BigDecimal::of($row->quantity)->multipliedBy($row->unit_price_bdt);
                $total = $total->plus($amount);
                $items[$allocation->allocation_key][] = ['code' => $row->code, 'name' => $row->name, 'unit' => $row->unit,
                    'quantity' => $row->quantity, 'unit_price_bdt' => $row->unit_price_bdt, 'amount_bdt' => (string) $amount->strippedOfTrailingZeros()];
            }
            if (! $total->isEqualTo($allocation->amount_bdt)) {
                throw new DomainException('Receipt comparison totals changed.');
            }
        }

        return $items;
    }

    private function allocationAmountQuery(): Builder
    {
        return $this->connection->table('supplier_bill_allocation_lines as item')
            ->whereColumn('item.allocation_key', 'a.allocation_key')
            ->whereColumn('item.receipt_key', 'a.receipt_key')
            ->selectRaw('CASE WHEN COUNT(*) = COUNT(item.unit_price_bdt) THEN SUM(item.quantity * item.unit_price_bdt) END');
    }

    /** @return array{unrounded_subtotal_bdt: ?string, goods_subtotal_bdt: ?string} */
    private function formatBillAmounts(iterable $rows): array
    {
        $items = [];
        $rawAmounts = [];
        foreach ($rows as $row) {
            $items[] = $row;
            $rawAmounts[] = $row->unrounded_amount_bdt;
        }

        $totals = SupplierBillPayable::subtotalFromUnroundedAmounts($rawAmounts);
        foreach ($items as $index => $row) {
            if ($totals['normalized_amounts_bdt'][$index] !== null) {
                $row->unrounded_amount_bdt = $totals['normalized_amounts_bdt'][$index];
            }
        }

        return [
            'unrounded_subtotal_bdt' => $totals['unrounded_subtotal_bdt'],
            'goods_subtotal_bdt' => $totals['goods_subtotal_bdt'],
        ];
    }

    public function listOwnSupplierBillDrafts(Request $request, string $orderKey, int $page, ?string $invoiceNumber = null): array
    {
        if ($page < 1 || $page > 10000) {
            throw new DomainException('Invalid supplier bill page.');
        }

        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'allocate_bill',
            function (TradeOrderDocument $order, int $actor) use ($page, $invoiceNumber): array {
                $anchor = $this->compatibleBillAllocations($order, $actor, true)
                    ->join('supplier_bill_draft_receipts as link', 'link.allocation_key', '=', 'a.allocation_key')
                    ->whereColumn('link.receipt_key', 'a.receipt_key')->whereColumn('link.bill_key', 'bill.bill_key')
                    ->where('o.order_key', $order->orderKey)->selectRaw('1');
                $rows = $this->connection->table('supplier_bill_drafts as bill')->useWritePdo()
                    ->leftJoin('supplier_invoice_references as invoice', function ($join): void {
                        $join->on('invoice.bill_key', '=', 'bill.bill_key')
                            ->on('invoice.supplier_id', '=', 'bill.supplier_id');
                    })
                    ->where('bill.actor_id', $actor)->where('bill.supplier_id', $order->partyId)
                    ->where('bill.warehouse_id', $order->warehouseId)->whereExists($anchor)
                    ->when($invoiceNumber !== null && $invoiceNumber !== '', fn ($query) => $query->where('invoice.invoice_number', $invoiceNumber))
                    ->orderByDesc('bill.recorded_at')->orderByDesc('bill.bill_key')
                    ->offset(($page - 1) * 25)->limit(26)->get(['bill.bill_key', 'bill.recorded_at', 'bill.state',
                        'invoice.invoice_number', 'invoice.invoice_date']);

                return ['order' => $order, 'rows' => $rows->take(25), 'page' => $page, 'invoice_number' => $invoiceNumber,
                    'has_more' => $page < 10000 && $rows->count() > 25];
            }, 'Saved supplier bill drafts are unavailable.');
    }

    public function findOwnSupplierBillDraft(Request $request, string $orderKey, string $billKey): ?array
    {
        $result = $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'allocate_bill',
            fn (TradeOrderDocument $order, int $actor): array => $this->billSnapshot($order, $actor, $billKey),
            'Saved supplier bill draft is unavailable.');

        return $result === [] ? null : $result;
    }

    private function billSnapshot(TradeOrderDocument $order, int $actor, string $billKey): array
    {
        return $this->scopedBillSnapshot($order->partyId, $order->warehouseId, $actor, $billKey, $order);
    }

    /** Called inside the authorized posting transaction with the bill header locked. */
    public function verifiedCorrectedBill(string $billKey, int $supplierId, int $warehouseId, int $owner): array
    {
        $saved = $this->scopedBillSnapshot($supplierId, $warehouseId, $owner, $billKey, null);
        if (! isset($saved['correction'], $saved['payable']) || $saved['header']->state !== 'approved'
            || $saved['receiptCorrections'] !== [] || $this->identity($saved['header']->submitted_by) !== $owner
            || $this->identity($saved['header']->approved_by) === $owner
            || $this->identity($saved['payable']->determined_by) !== $this->identity($saved['header']->approved_by)) {
            throw new DomainException('An independently reapproved bill with active receipts is required.');
        }

        return [...$saved, 'supplier_id' => $supplierId, 'warehouse_id' => $warehouseId];
    }

    private function scopedBillSnapshot(int $supplierId, int $warehouseId, int $actor, string $billKey, ?TradeOrderDocument $order): array
    {
        $header = $this->connection->table('supplier_bill_drafts')->useWritePdo()
            ->where('bill_key', $billKey)->where('actor_id', $actor)->where('supplier_id', $supplierId)
            ->where('warehouse_id', $warehouseId)->first(['bill_key', 'recorded_at', 'state', 'actor_id',
                'submitted_by', 'submitted_at', 'submitted_hash', 'approved_by', 'approved_at', 'correction_charges']);
        if ($header === null) {
            return [];
        }
        $rows = $this->scopedBillAllocations($supplierId, $warehouseId, $actor, ($header->state ?? null) === 'approved')
            ->join('supplier_bill_draft_receipts as link', 'link.allocation_key', '=', 'a.allocation_key')
            ->leftJoin('goods_receipt_reversals as correction', 'correction.receipt_key', '=', 'a.receipt_key')
            ->where('link.bill_key', $billKey)->whereColumn('link.receipt_key', 'a.receipt_key')
            ->select('a.allocation_key', 'a.receipt_key', 'o.order_key')->selectSub($this->allocationAmountQuery(), 'unrounded_amount_bdt')
            ->addSelect('correction.posting_date as reversed_on')
            ->orderBy('a.allocation_key')->get();
        $receiptCorrections = [];
        foreach ($rows as $row) {
            if (isset($row->reversed_on)) {
                $receiptCorrections[$row->receipt_key] = $row->reversed_on;
            }
            unset($row->reversed_on);
        }
        if ($rows->isEmpty() || ($order && ! $rows->containsStrict('order_key', $order->orderKey))) {
            return [];
        }
        $expected = $this->connection->table('supplier_bill_draft_receipts')->useWritePdo()->where('bill_key', $billKey)->count();
        if ($rows->count() !== $expected) {
            throw new DomainException('Incomplete supplier bill receipt links.');
        }

        $items = $this->connection->table('supplier_bill_allocation_lines as item')->useWritePdo()
            ->join('trade_fulfilment_draft_lines as source', function ($join): void {
                $join->on('source.draft_key', '=', 'item.receipt_key')
                    ->on('source.order_line_key', '=', 'item.order_line_key');
            })
            ->whereIn('item.allocation_key', $rows->pluck('allocation_key')->all())
            ->orderBy('item.allocation_key')->orderBy('source.position')
            ->get(['item.allocation_key', 'item.receipt_key', 'item.order_line_key', 'source.product_id', 'item.quantity', 'item.unit_price_bdt']);
        if ($items->pluck('allocation_key')->unique()->count() !== $rows->count()) {
            throw new DomainException('Missing supplier bill allocation lines.');
        }

        $invoice = $this->connection->table('supplier_invoice_references')->useWritePdo()
            ->where('bill_key', $billKey)->where('supplier_id', $supplierId)->first(['invoice_number', 'invoice_date']);
        $amounts = $this->formatBillAmounts($rows);
        $correction = null;
        if (isset($header->correction_charges)) {
            $correction = CommercialChargeBreakdown::correctedSupplierBill(json_decode($header->correction_charges, true, 512, JSON_THROW_ON_ERROR));
            if ($correction->goodsSubtotalBdt !== $amounts['goods_subtotal_bdt']) {
                throw new DomainException('Corrected charges no longer match the bill.');
            }
        }
        $payable = null;
        if (($header->state ?? null) === 'approved') {
            $payable = $this->connection->table('supplier_bill_payables')->useWritePdo()
                ->where('bill_key', $billKey)->where('supplier_id', $supplierId)
                ->where('warehouse_id', $warehouseId)->first([
                    'goods_subtotal_bdt', 'printed_total_bdt', 'payable_bdt', 'determined_by', 'determined_at',
                    'approved_bill_hash', 'no_discount_confirmed', 'no_vat_tax_confirmed', 'no_ait_confirmed',
                    'no_freight_confirmed', 'no_other_charges_confirmed',
                    'discount_bdt', 'vat_tax_bdt', 'ait_sign', 'ait_bdt', 'freight_bdt', 'freight_treatment', 'other_charges_bdt', 'printed_total_basis',
                ]);
            if ($correction && ! $payable) {
                throw new DomainException('Approved correction has no payable.');
            }
            if ($payable !== null) {
                if ($invoice === null || $amounts['goods_subtotal_bdt'] === null || ! is_string($header->submitted_hash ?? null)) {
                    throw new DomainException('Approved supplier bill is incomplete for stored payable.');
                }
                $expectedHash = $this->approvedBillHash(
                    $billKey,
                    $warehouseId,
                    $supplierId,
                    $invoice,
                    $rows->all(),
                    $items->all(),
                    $amounts['goods_subtotal_bdt'], $correction,
                );
                if ($correction) {
                    if (! hash_equals($expectedHash, $header->submitted_hash) || ! hash_equals($expectedHash, $payable->approved_bill_hash)) {
                        throw new DomainException('Corrected bill approval mismatch.');
                    }
                    foreach ($correction->supplierPayableFields() as $field => $value) {
                        if ($payable->{$field} !== $value) {
                            throw new DomainException('Corrected payable mismatch.');
                        }
                    }
                } elseif (! $this->matchesPayableRecord($payable, $expectedHash, $amounts['goods_subtotal_bdt'])) {
                    throw new DomainException('Stored supplier bill payable does not match the approved bill.');
                }
            }
        }

        $postingReversal = null;
        if ($order && $correction && $payable) {
            $postingReversal = $this->connection->table('supplier_bill_postings as p')->useWritePdo()
                ->join('journal_entries as undo', 'undo.reverses_entry_id', '=', 'p.journal_entry_id')
                ->where('p.bill_key', $billKey)->first(['undo.id', 'undo.posting_date']);
        }

        return ['header' => $header, 'invoice' => $invoice, 'rows' => $rows, 'items' => $items, 'order' => $order,
            'postingReversal' => $postingReversal,
            'payable' => $payable, 'correction' => $correction, 'receiptCorrections' => $receiptCorrections, ...$amounts];
    }

    public function reviewSupplierBill(Request $request, string $orderKey, string $billKey, string $action, ?string $expectedHash = null): array
    {
        if (! in_array($action, ['submit', 'approve'], true)) {
            throw new DomainException('Invalid bill review action.');
        }

        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, $action.'_bill',
            function (TradeOrderDocument $order, int $actor) use ($request, $billKey, $action, $expectedHash): array {
                $headers = $this->connection->table('supplier_bill_drafts')->useWritePdo()->where('bill_key', $billKey)
                    ->where('supplier_id', $order->partyId)->where('warehouse_id', $order->warehouseId);
                if ($action === 'submit') {
                    $headers->where('actor_id', $actor);
                }
                $header = (clone $headers)->lockForUpdate()->first(['actor_id', 'state', 'submitted_by']);
                $requiredState = $action === 'submit' ? 'draft' : 'submitted';
                if ($header === null || $header->state !== $requiredState) {
                    return ['status' => 404];
                }
                $creator = $this->identity($header->actor_id);
                if ($action === 'approve' && in_array($actor, [$creator, $this->identity($header->submitted_by)], true)) {
                    return ['status' => 403];
                }
                $saved = $this->billSnapshot($order, $creator, $billKey);
                if ($saved === []) {
                    return ['status' => 404];
                }
                if ($saved['invoice'] === null || $saved['goods_subtotal_bdt'] === null) {
                    return ['status' => 409];
                }
                $hash = $this->approvedBillHash(
                    $billKey,
                    $order->warehouseId,
                    $order->partyId,
                    $saved['invoice'],
                    $saved['rows']->all(),
                    $saved['items']->all(),
                    $saved['goods_subtotal_bdt'], $saved['correction'],
                );
                if (($action === 'approve' && ! hash_equals($saved['header']->submitted_hash, $hash))
                    || ($expectedHash !== null && ! hash_equals($hash, $expectedHash))) {
                    return ['status' => 409];
                }
                if ($expectedHash === null) {
                    return ['status' => 200, 'saved' => $saved, 'hash' => $hash];
                }
                $state = $action === 'submit' ? 'submitted' : 'approved';
                $changes = ['state' => $state, $state.'_by' => $actor, $state.'_at' => now('UTC')];
                if ($action === 'submit') {
                    $changes['submitted_hash'] = $hash;
                }
                if ($action === 'approve' && $saved['correction']) {
                    $this->gate->forUser($request->user('web'))->authorize('purchase.fulfilments.determine_bill_payable');
                }
                if ($headers->where('state', $requiredState)->update($changes) !== 1) {
                    throw new RuntimeException('Supplier bill review changed.');
                }

                if ($action === 'approve' && $saved['correction']) {
                    if (! $this->connection->table('supplier_bill_payables')->insert([
                        'bill_key' => $billKey, 'supplier_id' => $order->partyId, 'warehouse_id' => $order->warehouseId,
                        'determined_by' => $actor, 'approved_bill_hash' => $hash,
                        ...$saved['correction']->supplierPayableFields(), 'determined_at' => now('UTC'),
                    ])) {
                        throw new RuntimeException('Could not activate the corrected payable.');
                    }
                }

                return ['status' => 200, 'state' => $state, 'corrected_payable' => $saved['correction']?->netSettlementBdt];
            }, 'Supplier bill review is unavailable.', $billKey);
    }

    /**
     * @param  list<object>  $rows
     * @param  list<object>  $items
     */
    private function approvedBillHash(string $billKey, int $warehouseId, int $supplierId, object $invoice,
        array $rows, array $items, string $goodsSubtotalBdt, ?CommercialChargeBreakdown $correction = null): string
    {
        return hash('sha256', json_encode([
            $billKey, $warehouseId, $supplierId, $invoice, $rows, $items, $goodsSubtotalBdt,
            ...($correction ? [$correction->snapshot()] : []),
        ], JSON_THROW_ON_ERROR));
    }

    private function matchesPayableRecord(object $payable, string $expectedHash, string $expectedPayableBdt): bool
    {
        return is_string($payable->approved_bill_hash ?? null)
            && hash_equals($expectedHash, $payable->approved_bill_hash)
            && ($payable->goods_subtotal_bdt ?? null) === $expectedPayableBdt
            && ($payable->printed_total_bdt ?? null) === $expectedPayableBdt
            && ($payable->payable_bdt ?? null) === $expectedPayableBdt
            && ($payable->no_discount_confirmed ?? null) === true
            && ($payable->no_vat_tax_confirmed ?? null) === true
            && ($payable->no_ait_confirmed ?? null) === true
            && ($payable->no_freight_confirmed ?? null) === true
            && ($payable->no_other_charges_confirmed ?? null) === true;
    }

    /**
     * Separate step after bill approval and before any future ledger posting.
     *
     * @param  array<array-key, mixed>  $chargeConfirmations
     * @return array<string, mixed>
     */
    public function determineSupplierBillPayable(Request $request, string $orderKey, string $billKey,
        ?string $printedTotalBdt, array $chargeConfirmations): array
    {
        SupplierBillPayable::validateInputs($printedTotalBdt, $chargeConfirmations);

        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'determine_bill_payable',
            function (TradeOrderDocument $order, int $actor) use ($billKey, $printedTotalBdt, $chargeConfirmations): array {
                $header = $this->connection->table('supplier_bill_drafts')->useWritePdo()
                    ->where('bill_key', $billKey)->where('supplier_id', $order->partyId)
                    ->where('warehouse_id', $order->warehouseId)->lockForUpdate()->first(['actor_id', 'state']);
                if ($header === null) {
                    return ['status' => 404];
                }
                if ($header->state !== 'approved') {
                    return ['status' => 409];
                }
                $creator = $this->identity($header->actor_id);
                $saved = $this->billSnapshot($order, $creator, $billKey);
                if ($saved === []) {
                    return ['status' => 404];
                }
                if ($saved['invoice'] === null || $saved['goods_subtotal_bdt'] === null || ! is_string($saved['header']->submitted_hash ?? null)) {
                    return ['status' => 409];
                }
                $hash = $this->approvedBillHash(
                    $billKey,
                    $order->warehouseId,
                    $order->partyId,
                    $saved['invoice'],
                    $saved['rows']->all(),
                    $saved['items']->all(),
                    $saved['goods_subtotal_bdt'],
                );
                if (! hash_equals($saved['header']->submitted_hash, $hash)) {
                    return ['status' => 409];
                }

                $evaluation = SupplierBillPayable::evaluate($saved['items']->all(), $printedTotalBdt, $chargeConfirmations);
                if ($evaluation->goodsSubtotalBdt !== $saved['goods_subtotal_bdt']) {
                    throw new DomainException('Supplier bill line amounts do not match receipt allocation totals.');
                }
                if (! $evaluation->isFinalized()) {
                    return ['status' => 409, 'payable_evaluation' => $evaluation, 'saved' => $saved];
                }
                if ($saved['payable'] !== null) {
                    return ['status' => 200, 'replayed' => true, 'payable_evaluation' => $evaluation, 'saved' => $saved];
                }

                $payables = $this->connection->table('supplier_bill_payables')->useWritePdo();
                $record = [
                    'bill_key' => $billKey,
                    'supplier_id' => $order->partyId,
                    'warehouse_id' => $order->warehouseId,
                    'determined_by' => $actor,
                    'approved_bill_hash' => $hash,
                    'goods_subtotal_bdt' => $evaluation->goodsSubtotalBdt,
                    'printed_total_bdt' => $evaluation->printedTotalBdt,
                    'payable_bdt' => $evaluation->payableBdt,
                    'no_discount_confirmed' => true,
                    'no_vat_tax_confirmed' => true,
                    'no_ait_confirmed' => true,
                    'no_freight_confirmed' => true,
                    'no_other_charges_confirmed' => true,
                    'determined_at' => now('UTC'),
                ];
                if ($payables->insertOrIgnore($record) === 1) {
                    $saved['payable'] = (object) $record;

                    return ['status' => 201, 'replayed' => false, 'payable_evaluation' => $evaluation, 'saved' => $saved];
                }

                $existing = $payables->where('bill_key', $billKey)->where('supplier_id', $order->partyId)
                    ->where('warehouse_id', $order->warehouseId)->first([
                        'goods_subtotal_bdt', 'printed_total_bdt', 'payable_bdt', 'determined_by', 'determined_at',
                        'approved_bill_hash', 'no_discount_confirmed', 'no_vat_tax_confirmed', 'no_ait_confirmed',
                        'no_freight_confirmed', 'no_other_charges_confirmed',
                    ]);
                if ($existing === null) {
                    throw new RuntimeException('Supplier bill payable was not confirmed.');
                }
                if (! $this->matchesPayableRecord($existing, $hash, $evaluation->payableBdt)) {
                    return ['status' => 409];
                }
                $saved['payable'] = $existing;

                return ['status' => 200, 'replayed' => true, 'payable_evaluation' => $evaluation, 'saved' => $saved];
            }, 'Supplier bill payable determination is unavailable.', $billKey);
    }

    public function recordSupplierInvoice(Request $request, string $orderKey, string $billKey, string $number, string $date): array
    {
        $number = trim($number);
        if ($number === '' || mb_strlen($number) > 255 || preg_match('/[[:cntrl:]]/u', $number) !== 0
            || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new DomainException('Invalid supplier invoice number or date.');
        }

        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'allocate_bill',
            function (TradeOrderDocument $order, int $actor) use ($billKey, $number, $date): array {
                $anchor = $this->compatibleBillAllocations($order, $actor)
                    ->join('supplier_bill_draft_receipts as link', 'link.allocation_key', '=', 'a.allocation_key')
                    ->whereColumn('link.receipt_key', 'a.receipt_key')->where('link.bill_key', $billKey)
                    ->where('o.order_key', $order->orderKey)->selectRaw('1');
                $header = $this->connection->table('supplier_bill_drafts')->useWritePdo()
                    ->where('bill_key', $billKey)->where('supplier_id', $order->partyId)->where('warehouse_id', $order->warehouseId)
                    ->where('actor_id', $actor)->whereExists($anchor)->lockForUpdate()->first(['bill_key', 'state']);
                if ($header === null) {
                    return ['status' => 404];
                }
                $references = $this->connection->table('supplier_invoice_references')->useWritePdo();
                if ($header->state === 'draft' && $references->insertOrIgnore(['bill_key' => $billKey, 'supplier_id' => $order->partyId,
                    'invoice_number' => $number, 'invoice_date' => $date]) === 1) {
                    return ['status' => 201];
                }
                $existing = $references->where('bill_key', $billKey)->where('supplier_id', $order->partyId)->first(['invoice_number', 'invoice_date']);

                return ['status' => $existing !== null && $existing->invoice_number === $number && $existing->invoice_date === $date ? 200 : 409];
            }, 'Supplier invoice reference could not be confirmed.');
    }

    /** @param list<string> $selected */
    public function billSelection(Request $request, string $orderKey, array $selected): array
    {
        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'allocate_bill',
            function (TradeOrderDocument $order, int $actor) use ($selected): array {
                $query = $this->compatibleBillAllocations($order, $actor)
                    ->select('a.allocation_key', 'a.receipt_key', 'a.recorded_at', 'o.order_key')
                    ->whereNotExists(function ($linked): void {
                        $linked->selectRaw('1')->from('supplier_bill_draft_receipts as used')
                            ->whereColumn('used.allocation_key', 'a.allocation_key');
                    });
                if ($selected !== []) {
                    $query->whereIn('a.allocation_key', $selected)->selectSub($this->allocationAmountQuery(), 'unrounded_amount_bdt');
                }
                $rows = $query->orderByDesc('a.recorded_at')->orderBy('a.allocation_key')->get();
                $valid = $selected !== [] && $rows->count() === count($selected)
                    && $rows->containsStrict('order_key', $order->orderKey)
                    && $rows->pluck('receipt_key')->unique()->count() === $rows->count();

                $amounts = $valid ? $this->formatBillAmounts($rows) : ['unrounded_subtotal_bdt' => null, 'goods_subtotal_bdt' => null];

                return ['order' => $order, 'rows' => $rows, 'review' => $selected !== [], 'valid' => $valid, ...$amounts];
            }, 'Supplier bill selection is unavailable.');
    }

    /** @param list<string> $allocationKeys Existing allocations owned by the caller. */
    public function assembleSupplierBillDraft(Request $request, string $orderKey, string $billKey, array $allocationKeys): array
    {
        if ($allocationKeys === [] || ! array_is_list($allocationKeys)) {
            throw new DomainException('Select saved receipt allocations.');
        }
        foreach ([$billKey, ...$allocationKeys] as $key) {
            if (! is_string($key) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
                throw new DomainException('Invalid supplier bill or allocation key.');
            }
        }
        if (count(array_unique($allocationKeys)) !== count($allocationKeys)) {
            throw new DomainException('Repeated supplier bill allocation.');
        }
        sort($allocationKeys, SORT_STRING);

        return $this->withLockedOrder($request, TradeOrderKind::Purchase, $orderKey, 'allocate_bill',
            function (TradeOrderDocument $order, int $actor) use ($allocationKeys, $billKey): array {
                $sources = $this->compatibleBillAllocations($order, $actor)
                    ->whereIn('a.allocation_key', $allocationKeys)->orderBy('a.allocation_key')
                    ->lock('for update of a')->get(['a.allocation_key', 'a.receipt_key', 'o.order_key']);
                if ($sources->count() !== count($allocationKeys) || ! $sources->containsStrict('order_key', $order->orderKey)
                    || $sources->pluck('receipt_key')->unique()->count() !== $sources->count()) {
                    throw new DomainException('Incompatible or unavailable receipt allocations.');
                }
                $headers = $this->connection->table('supplier_bill_drafts')->useWritePdo();
                $links = $this->connection->table('supplier_bill_draft_receipts')->useWritePdo();
                $existing = (clone $headers)->where('bill_key', $billKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ($this->identity($existing->actor_id) !== $actor || $this->identity($existing->supplier_id) !== $order->partyId
                        || $this->identity($existing->warehouse_id) !== $order->warehouseId
                        || (clone $links)->where('bill_key', $billKey)->orderBy('allocation_key')->pluck('allocation_key')->all() !== $allocationKeys) {
                        throw new DomainException('Supplier bill retry conflicts with its saved selection.');
                    }
                } else {
                    $rows = [];
                    foreach ($sources as $source) {
                        $rows[] = ['bill_key' => $billKey, 'receipt_key' => $source->receipt_key, 'allocation_key' => $source->allocation_key];
                    }
                    if (! $headers->insert(['bill_key' => $billKey, 'supplier_id' => $order->partyId,
                        'warehouse_id' => $order->warehouseId, 'actor_id' => $actor, 'recorded_at' => now('UTC')])
                        || ! $links->insert($rows)) {
                        throw new RuntimeException('Supplier bill draft was not stored.');
                    }
                }

                return ['bill_key' => $billKey, 'allocation_keys' => $allocationKeys, 'replayed' => $existing !== null];
            }, 'Supplier bill draft was not confirmed. Reconcile using its original key.');
    }

    public function supplierBillAvailability(Request $request, string $orderKey, string $receiptKey): array
    {
        return $this->withLockedDocument($request, TradeOrderKind::Purchase, $orderKey, $receiptKey, 'allocate_bill',
            function (TradeOrderDocument $order, TradeFulfilmentDraft $document): array {
                $reference = $this->postedReference($order, $document);
                if ($reference === null) {
                    throw new DomainException('A posted receipt is required.');
                }
                $totals = $this->billedTotals($reference);
                $available = $reference->availableQuantities($totals);
                $lines = [];
                foreach ($reference->lines as $line) {
                    $key = $line['order_line_key'];
                    $lines[] = ['order_line_key' => $key, 'product_id' => (string) $line['product_id'],
                        'received' => $line['quantity'], 'allocated' => StockQuantity::from($totals[$key], 18)->decimal(),
                        'available' => $available[$key]];
                }

                return ['receipt_key' => $reference->receiptKey, 'receipt_version' => $reference->receiptVersion,
                    'order_key' => $reference->orderKey, 'supplier_id' => (string) $reference->supplierId,
                    'warehouse_id' => (string) $reference->warehouseId, 'lines' => $lines];
            }, 'Supplier bill availability is unavailable.');
    }

    public function listOwnBillAllocations(Request $request, string $orderKey, string $receiptKey, int $page, bool $missingPriceOnly = false): array
    {
        if ($page < 1 || $page > 10000) {
            throw new DomainException('Invalid allocation list page.');
        }

        return $this->withLockedDocument($request, TradeOrderKind::Purchase, $orderKey, $receiptKey, 'allocate_bill',
            function (TradeOrderDocument $order, TradeFulfilmentDraft $document, int $actor) use ($page, $missingPriceOnly): array {
                $receipt = $this->postedReference($order, $document);
                if ($receipt === null) {
                    throw new DomainException('A posted receipt is required.');
                }
                $allocationLines = $this->connection->table('supplier_bill_allocation_lines as bill_lines')
                    ->whereColumn('bill_lines.allocation_key', 'supplier_bill_allocations.allocation_key')
                    ->whereColumn('bill_lines.receipt_key', 'supplier_bill_allocations.receipt_key');
                $unpricedLines = (clone $allocationLines)->whereNull('unit_price_bdt');
                $query = $this->connection->table('supplier_bill_allocations')->useWritePdo()
                    ->select('allocation_key', 'recorded_at')
                    ->selectSub($allocationLines->selectRaw('count(*)'), 'line_count')
                    ->selectSub((clone $unpricedLines)->selectRaw('count(*)'), 'unpriced_count')
                    ->where('receipt_key', $receipt->receiptKey)->where('receipt_version', $receipt->receiptVersion)
                    ->where('actor_id', $actor);
                if ($missingPriceOnly) {
                    $query->whereExists($unpricedLines->selectRaw('1'));
                }
                $rows = $query->orderByDesc('recorded_at')->orderByDesc('allocation_key')
                    ->offset(($page - 1) * 25)->limit(26)->get();

                return ['data' => $rows->take(25)->all(), 'page' => $page, 'has_more' => $rows->count() > 25 && $page < 10000];
            }, 'Saved allocation list is unavailable.');
    }

    public function findOwnBillAllocation(Request $request, string $orderKey, string $receiptKey, string $allocationKey): ?array
    {
        $result = $this->withLockedDocument($request, TradeOrderKind::Purchase, $orderKey, $receiptKey, 'allocate_bill',
            function (TradeOrderDocument $order, TradeFulfilmentDraft $document, int $actor) use ($allocationKey): array {
                $receipt = $this->postedReference($order, $document);
                if ($receipt === null) {
                    return [];
                }
                $recordedAt = $this->connection->table('supplier_bill_allocations')->useWritePdo()
                    ->where('allocation_key', $allocationKey)->where('receipt_key', $receipt->receiptKey)
                    ->where('receipt_version', $receipt->receiptVersion)->where('actor_id', $actor)->value('recorded_at');
                if ($recordedAt === null) {
                    return [];
                }

                $rows = $this->connection->table('supplier_bill_allocation_lines')->useWritePdo()
                    ->where('allocation_key', $allocationKey)->where('receipt_key', $receipt->receiptKey)
                    ->orderBy('order_line_key')->get(['order_line_key', 'quantity', 'unit_price_bdt']);
                $lines = [];
                foreach ($rows as $row) {
                    $lines[] = ['order_line_key' => $row->order_line_key, 'quantity' => $row->quantity];
                }
                $products = array_column($receipt->lines, 'product_id', 'order_line_key');
                $receipt->remainingAfterBill(array_fill_keys(array_keys($products), '0'), $lines);
                $subtotal = BigDecimal::zero();
                foreach ($lines as $index => $line) {
                    $lines[$index]['product_id'] = (string) $products[$line['order_line_key']];
                    $storedPrice = $rows[$index]->unit_price_bdt;
                    $price = $storedPrice === null ? null : SupplierBillUnitPrice::decimal($storedPrice);
                    $lines[$index]['unit_price_bdt'] = $price;
                    $amount = $price === null ? null : BigDecimal::of($line['quantity'])->multipliedBy($price);
                    $lines[$index]['unrounded_amount_bdt'] = $amount === null ? null : (string) $amount->strippedOfTrailingZeros();
                    $subtotal = $amount === null ? null : $subtotal?->plus($amount);
                }

                return ['allocation_key' => $allocationKey, 'receipt_key' => $receipt->receiptKey,
                    'order_key' => $receipt->orderKey, 'supplier_id' => $receipt->supplierId,
                    'warehouse_id' => $receipt->warehouseId, 'recorded_at' => $recordedAt, 'lines' => $lines,
                    'unrounded_subtotal_bdt' => $subtotal === null ? null : (string) $subtotal->strippedOfTrailingZeros()];
            }, 'Saved allocation lookup is unavailable.');

        return $result === [] ? null : $result;
    }

    private function billedTotals(SupplierBillReceiptReference $reference): array
    {
        $totals = array_fill_keys(array_column($reference->lines, 'order_line_key'), '0');
        foreach ($this->connection->table('supplier_bill_allocation_lines')->useWritePdo()
            ->where('receipt_key', $reference->receiptKey)->groupBy('order_line_key')
            ->selectRaw('order_line_key, SUM(quantity)::text AS total')->get() as $row) {
            $totals[$row->order_line_key] = $row->total;
        }

        return $totals;
    }

    /** Caller holds the receipt lock in the same READ COMMITTED transaction. */
    private function recordBillAllocation(SupplierBillReceiptReference $reference, int $actor, string $allocationKey, array $lines): array
    {
        $totals = array_fill_keys(array_column($reference->lines, 'order_line_key'), '0');
        $prices = [];
        foreach ($lines as $index => $line) {
            if (is_array($line) && isset($line['order_line_key']) && is_string($line['order_line_key']) && array_key_exists('unit_price_bdt', $line)) {
                $prices[$line['order_line_key']] = SupplierBillUnitPrice::decimal($line['unit_price_bdt']);
                unset($lines[$index]['unit_price_bdt']);
            }
        }
        $reference->remainingAfterBill($totals, $lines);
        $requested = [];
        foreach ($lines as $line) {
            $requested[$line['order_line_key']] = StockQuantity::from($line['quantity'], 18)->decimal();
        }
        ksort($requested, SORT_STRING);
        $headers = $this->connection->table('supplier_bill_allocations')->useWritePdo();
        $items = $this->connection->table('supplier_bill_allocation_lines')->useWritePdo();
        $existing = (clone $headers)->where('allocation_key', $allocationKey)->first();
        $replayed = $existing !== null;
        if ($replayed) {
            if ($existing->receipt_key !== $reference->receiptKey || $this->identity($existing->actor_id) !== $actor
                || $this->identity($existing->receipt_version) !== $reference->receiptVersion) {
                throw new DomainException('Bill allocation identity conflict.');
            }
            $stored = (clone $items)->where('allocation_key', $allocationKey)->where('receipt_key', $reference->receiptKey)
                ->orderBy('order_line_key')->get(['order_line_key', 'quantity', 'unit_price_bdt']);
            if ($stored->pluck('quantity', 'order_line_key')->all() !== $requested) {
                throw new DomainException('Bill allocation quantities changed.');
            }
            foreach ($stored as $row) {
                $price = $row->unit_price_bdt === null ? null : SupplierBillUnitPrice::decimal($row->unit_price_bdt);
                if ($price !== ($prices[$row->order_line_key] ?? null)) {
                    throw new DomainException('Bill allocation price changed.');
                }
            }
        } elseif (count($prices) !== count($requested)) {
            throw new DomainException('New supplier bill lines require unit prices.');
        }
        $totals = $this->billedTotals($reference);
        if ($replayed) {
            foreach ($requested as $key => $quantity) {
                $totals[$key] = StockQuantity::from($totals[$key], 18)->minus(StockQuantity::from($quantity, 18))->decimal();
            }
        }
        $remainingByReceipt = SupplierBillReceiptReference::remainingByReceipt($reference->supplierId, $reference->warehouseId, [
            ['receipt' => $reference, 'billed' => $totals, 'lines' => $lines],
        ]);
        $remaining = $remainingByReceipt[$reference->receiptKey];
        if (! $replayed) {
            $rows = [];
            foreach ($requested as $key => $quantity) {
                $rows[] = ['allocation_key' => $allocationKey, 'receipt_key' => $reference->receiptKey,
                    'order_line_key' => $key, 'quantity' => $quantity, 'unit_price_bdt' => $prices[$key]];
            }
            if (! $headers->insert(['allocation_key' => $allocationKey, 'receipt_key' => $reference->receiptKey,
                'receipt_version' => $reference->receiptVersion, 'actor_id' => $actor, 'recorded_at' => now('UTC')])
                || ! $items->insert($rows)) {
                throw new RuntimeException('Bill allocation was not stored.');
            }
        }

        return ['allocation_key' => $allocationKey, 'replayed' => $replayed, 'remaining_by_line' => $remaining];
    }

    /** @return array{journal_ids:array<string,int>,detached_bill_keys:list<string>,review_orders:array<string,string>,replayed:bool} */
    public function reverseGoodsReceipt(Request $request, string $orderKey, string $receiptKey, string $key, string $reason, ?string $replacement = null, ?array $charges = null): array
    {
        $this->gate->forUser($request->user('web'))->authorize('accounting.journals.reverse');
        if (! $this->postingAuthorization || ! $this->finance || ! preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key)) {
            throw new DomainException('Receipt reversal authorization and key required.');
        }

        return $this->withLockedDocument($request, TradeOrderKind::Purchase, $orderKey, $receiptKey, 'post',
            function (TradeOrderDocument $order, TradeFulfilmentDraft $draft, int $actor) use ($request, $key, $reason, $replacement, $charges): array {
                $gate = $this->gate->forUser($request->user('web'));
                $gate->authorize('accounting.journals.reverse');

                $candidates = fn (string $bill): Builder => $this->replacementAllocations($order, $actor, $draft->request->requestKey, $bill);

                $correction = null;
                if ($charges !== null) {
                    $gate->authorize('purchase.bills.determine_charges');
                    $correction = ['bill_key' => $charges['bill_key'], 'charges' => CommercialChargeBreakdown::correctedSupplierBill($charges)->snapshot()];
                }
                $result = (new GoodsReceiptReversal($this->connection, $this->postingAuthorization, $this->finance, $gate, $candidates, $correction))
                    ->post($order, $draft, $actor, $key, trim($reason), $replacement);
                if ($correction && ! $result['replayed']) {
                    $amounts = $this->connection->table('supplier_bill_draft_receipts as a')->useWritePdo()
                        ->where('a.bill_key', $correction['bill_key'])->selectSub($this->allocationAmountQuery(), 'amount_bdt')->get();
                    $total = SupplierBillPayable::subtotalFromUnroundedAmounts($amounts->pluck('amount_bdt'));
                    if ($total['goods_subtotal_bdt'] !== $correction['charges']['goods_subtotal_bdt']) {
                        throw new DomainException('Corrected bill subtotal changed. Refresh the preview.');
                    }
                }

                return $result;
            }, 'Goods Receipt reversal could not be confirmed.');
    }

    /** @return array{journal_entry_id:int,replayed:bool} */
    public function reverseSalesDelivery(Request $request, string $orderKey, string $deliveryKey, string $key, string $reason): array
    {
        $this->gate->forUser($request->user('web'))->authorize('accounting.journals.reverse');
        if (! $this->postingAuthorization || ! $this->finance || ! preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key)) {
            throw new DomainException('Delivery reversal authorization and key required.');
        }

        return $this->withLockedDocument($request, TradeOrderKind::Sales, $orderKey, $deliveryKey, 'post',
            function (TradeOrderDocument $order, TradeFulfilmentDraft $draft, int $actor) use ($request, $key, $reason): array {
                $this->gate->forUser($request->user('web'))->authorize('accounting.journals.reverse');

                return (new SalesDeliveryReversal($this->connection, $this->postingAuthorization, $this->finance))
                    ->post($order, $draft, $actor, $key, trim($reason));
            }, 'Delivery reversal could not be confirmed.');
    }

    public function salesDeliveryBalances(Request $request, string $orderKey, ?string $draftKey = null, ?int $expectedVersion = null): array
    {
        $this->gate->forUser($request->user('web'))->authorize('sales.orders.view');

        return $this->withLockedOrder($request, TradeOrderKind::Sales, $orderKey, 'view',
            function (TradeOrderDocument $order) use ($request, $draftKey, $expectedVersion): array {
                $userGate = $this->gate->forUser($request->user('web'));
                $userGate->authorize('sales.orders.view');
                $drafts = $this->connection->table('trade_fulfilment_drafts')->useWritePdo();
                $orderDrafts = (clone $drafts)->where('trade_fulfilment_drafts.order_key', $order->orderKey);
                $draft = null;
                if ($expectedVersion !== null && ($draftKey === null || $expectedVersion < 1 || $expectedVersion > 2147483647)) {
                    throw new DomainException('Invalid expected Delivery draft version.');
                }
                if ($draftKey !== null) {
                    $stored = (clone $orderDrafts)->where('draft_key', $draftKey)->where('order_kind', 'sales')->sharedLock()->first();
                    if ($stored === null) {
                        throw new DomainException('Selected Delivery draft is unavailable.');
                    }
                    if ($expectedVersion !== null && ($this->identity($stored->version) !== $expectedVersion
                        || $stored->state !== OrderApprovalState::Draft->value)) {
                        throw new TradeFulfilmentVersionConflict('Delivery draft changed. Return to the workspace and reload it before comparing quantities.');
                    }
                    if ($stored->state !== OrderApprovalState::Draft->value) {
                        throw new DomainException('Selected Delivery is no longer a draft.');
                    }
                    $draft = $this->restoreDraft($stored, $order);
                }
                $ledger = $this->connection->table('stock_ledger_entries')->useWritePdo()->where('source_type', 'delivery');
                if ((clone $ledger)->whereIn('source_line', array_column($order->lines, 'line_key'))
                    ->whereNotIn('source_id', (clone $drafts)->selectRaw('draft_key::text'))->exists()) {
                    throw new DomainException('Unmatched Delivery ledger source.');
                }
                $entries = (clone $ledger)->whereIn('source_id', (clone $orderDrafts)->selectRaw('draft_key::text'))
                    ->get(['source_id', 'source_line', 'kind', 'actor_id', 'warehouse_id', 'product_id', 'quantity',
                        'dispatch_id', 'destination_warehouse_id', 'request_hash']);
                $hashes = [];
                foreach ($entries as $row) {
                    if ($row->kind !== StockMovementKind::Issue->value || $row->dispatch_id !== null || $row->destination_warehouse_id !== null
                        || isset($hashes[$row->source_id][$row->source_line])) {
                        throw new DomainException('Invalid Delivery stock issue.');
                    }
                    $issue = new StockPostingRequest(StockMovementKind::Issue, $this->identity($row->actor_id),
                        $this->identity($row->product_id), $this->identity($row->warehouse_id), 'delivery',
                        $row->source_id, $row->source_line, $row->quantity);
                    if ($issue->fingerprint() !== $row->request_hash) {
                        throw new DomainException('Delivery ledger fingerprint mismatch.');
                    }
                    $hashes[$row->source_id][$row->source_line] = $row->request_hash;
                }
                $markers = (clone $orderDrafts)->join('sales_delivery_postings as posting', 'posting.delivery_key', '=', 'trade_fulfilment_drafts.draft_key')
                    ->leftJoin('journal_entries as correction', function ($join): void {
                        $join->whereRaw('posting.delivery_key::text = correction.source_id')
                            ->where('correction.source_type', SalesDeliveryCogs::SOURCE)->where('correction.kind', 'reversal');
                    });
                $deliveries = [];
                $postings = [];
                foreach ($markers->get(['trade_fulfilment_drafts.*', 'posting.actor_id', 'posting.delivery_version', 'posting.delivery_hash', 'correction.id as correction_id']) as $stored) {
                    $key = $stored->draft_key;
                    $deliveries[$key] = $stored->correction_id ?? null;
                    if (isset($stored->correction_id)) {
                        unset($hashes[$key]);

                        continue;
                    }
                    $postings[] = ['delivery' => $this->restoreDraft($stored, $order),
                        'posted_version' => $this->identity($stored->delivery_version), 'posted_request_hash' => $stored->delivery_hash,
                        'actor_id' => $this->identity($stored->actor_id), 'issue_hashes' => $hashes[$key] ?? []];
                    unset($hashes[$key]);
                }
                if ($hashes !== []) {
                    throw new DomainException('Delivery issues have no final posting record.');
                }

                $balances = SalesDeliveryBalance::fromFinalPostings($order, $postings);
                $comparison = $draft === null ? null : SalesDeliveryBalance::compareDraft($draft, $balances);

                $stock = null;
                if ($draft !== null && $userGate->allows('stock.balances.view')) {
                    $stock = $this->deliveryStockComparison($draft);
                }

                return ['order' => $order, 'balances' => $balances, 'comparison' => $comparison, 'stock' => $stock, 'deliveries' => $deliveries];
            }, 'Delivery balances could not be verified.', $draftKey);
    }

    /** Read-only snapshot within the assigned warehouse. Release must recheck stock under posting locks. */
    private function deliveryStockComparison(TradeFulfilmentDraft $draft): array
    {
        $requested = [];
        foreach ($draft->request->lines as $line) {
            $product = $line['product_id'];
            $requested[$product] = ($requested[$product] ?? BigDecimal::zero())->plus($line['quantity']);
        }
        $rows = $this->connection->table('stock_ledger_entries')->useWritePdo()
            ->where('warehouse_id', $draft->request->warehouseId)->whereIn('product_id', array_keys($requested))
            ->groupBy('product_id')->selectRaw("product_id, SUM(CASE WHEN kind IN ('opening','receipt','transfer_receipt') THEN quantity ELSE -quantity END)::text AS balance")->get();
        $onHand = array_fill_keys(array_keys($requested), '0.000000');
        foreach ($rows as $row) {
            $onHand[$this->identity($row->product_id)] = StockQuantity::from($row->balance, 18)->decimal();
        }
        $comparison = [];
        foreach ($requested as $product => $quantity) {
            $difference = BigDecimal::of($onHand[$product])->minus($quantity);
            $comparison[] = ['product_id' => (string) $product, 'requested' => (string) $quantity,
                'on_hand' => $onHand[$product], 'shortage' => $difference->isNegative() ? (string) $difference->abs() : '0.000000'];
        }

        return $comparison;
    }

    private function withLockedDocument(Request $request, TradeOrderKind $kind, string $orderKey, string $draftKey,
        string $action, \Closure $operation, ?string $failureMessage = null): array
    {
        return $this->withLockedOrder($request, $kind, $orderKey, $action,
            function (TradeOrderDocument $order, int $actor) use ($draftKey, $operation): array {
                $stored = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
                    ->where('draft_key', $draftKey)->where('order_key', $order->orderKey)->where('order_kind', $order->kind->value)
                    ->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Fulfilment draft unavailable.');
                }

                return $operation($order, $this->restoreDraft($stored, $order), $actor);
            }, $failureMessage, $draftKey);
    }

    private function withLockedOrder(Request $request, TradeOrderKind $kind, string $orderKey,
        string $action, \Closure $operation, ?string $failureMessage = null, ?string $draftKey = null): array
    {
        $actor = $this->authorize($request, $kind, $action);
        foreach ($draftKey === null ? [$orderKey] : [$orderKey, $draftKey] as $key) {
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
                throw new DomainException('Invalid fulfilment identity.');
            }
        }
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Fulfilment drafts require a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $kind, $orderKey, $actor, $action, $operation): array {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Fulfilment drafts require READ COMMITTED.');
                }
                $user = $this->connection->table('users')->useWritePdo()->where('id', $actor)
                    ->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $kind, $action) !== $actor) {
                    throw new DomainException('Current fulfilment access denied.');
                }
                $row = $this->connection->table('trade_order_documents')->useWritePdo()
                    ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
                if ($row === null) {
                    throw new DomainException('Order unavailable.');
                }
                $warehouseId = $this->identity($row->warehouse_id);
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()->where('id', $warehouseId)
                    ->sharedLock()->first(['id', 'is_active']);
                if ($assignment === null || $warehouse === null || (in_array($action, ['allocate_bill', 'submit_bill', 'approve_bill', 'determine_bill_payable'], true) && $warehouse->is_active !== true)) {
                    throw new DomainException('Fulfilment warehouse access denied.');
                }

                return $operation($this->restoreOrder($row, $kind), $actor);
            }, 1);
        } catch (TradeFulfilmentVersionConflict $conflict) {
            throw $conflict;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage ?? ($action === 'view' ? 'Fulfilment draft is unavailable.'
                : 'Bill allocation was not confirmed. Reconcile using the original allocation key.'));
        }
    }

    private function postedReference(TradeOrderDocument $order, TradeFulfilmentDraft $document, ?string &$reversal = null): ?SupplierBillReceiptReference
    {
        $posting = $this->connection->table('goods_receipt_postings')->useWritePdo()
            ->where('receipt_key', $document->request->requestKey)->sharedLock()
            ->select(['receipt_key', 'order_key', 'receipt_version', 'receipt_hash'])
            ->selectSub($this->connection->table('goods_receipt_reversals as undo')
                ->whereColumn('undo.receipt_key', 'goods_receipt_postings.receipt_key')->select('reversal_reason'), 'reversal_reason')->first();
        $reversal = $posting->reversal_reason ?? null;
        if ($reversal !== null) {
            return null;
        }

        return $posting === null ? null : SupplierBillReceiptReference::fromPosting($order, $document, $posting->receipt_key,
            $posting->order_key, $this->identity($posting->receipt_version), $posting->receipt_hash);
    }

    private function documentDetails(TradeOrderDocument $order, TradeFulfilmentDraft $document): array
    {
        $draftKey = $document->request->requestKey;
        $lastReturn = null;
        if ($document->state === OrderApprovalState::Draft && $document->version >= 3) {
            $event = $this->connection->table('trade_fulfilment_draft_events')->useWritePdo()
                ->where('draft_key', $draftKey)->where('action', 'return')
                ->whereBetween('after_version', [3, $document->version])->orderByDesc('after_version')
                ->first(['after_version', 'reason']);
            if ($event !== null) {
                if (! is_string($event->reason) || ! TradeFulfilmentDraft::validReturnReason($event->reason)) {
                    throw new DomainException('Invalid stored return reason.');
                }
                $lastReturn = ['version' => $this->identity($event->after_version), 'reason' => $event->reason];
            }
        }

        $postingRecorded = $reversal = null;
        if ($order->kind === TradeOrderKind::Purchase && $document->state === OrderApprovalState::Approved) {
            $postingRecorded = $this->postedReference($order, $document, $reversal) !== null;
        }

        return ['document' => $document, 'last_return' => $lastReturn, 'posting_recorded' => $postingRecorded, 'receipt_reversal' => $reversal];
    }

    /** @param array<mixed> $lines */
    public function revise(Request $request, TradeOrderKind $kind, string $orderKey, string $draftKey, int $expectedVersion, array $lines): TradeFulfilmentDraft
    {
        return $this->change($request, $kind, $orderKey, $draftKey, $expectedVersion, 'edit', $lines, null);
    }

    public function review(Request $request, TradeOrderKind $kind, string $orderKey, string $draftKey, int $expectedVersion, string $action, ?string $reason): TradeFulfilmentDraft
    {
        if (! in_array($action, ['submit', 'approve', 'return'], true)) {
            throw new DomainException('Unknown document review action.');
        }

        return $this->change($request, $kind, $orderKey, $draftKey, $expectedVersion, $action, [], $reason);
    }

    private function change(Request $request, TradeOrderKind $kind, string $orderKey, string $draftKey, int $expectedVersion, string $action, array $lines, ?string $reason): TradeFulfilmentDraft
    {
        $actor = $this->authorize($request, $kind, $action);
        foreach ([$orderKey, $draftKey] as $key) {
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1) {
                throw new DomainException('Invalid fulfilment identity.');
            }
        }
        if ($expectedVersion < 1 || $expectedVersion > 2147483647
            || $this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Invalid version or database transaction.');
        }
        try {
            return $this->connection->transaction(function () use ($request, $kind, $orderKey, $draftKey, $expectedVersion, $lines, $actor, $action, $reason): TradeFulfilmentDraft {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Fulfilment drafts require READ COMMITTED.');
                }
                $user = $this->connection->table('users')->useWritePdo()->where('id', $actor)
                    ->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $kind, $action) !== $actor) {
                    throw new DomainException('Current fulfilment access denied.');
                }
                $row = $this->connection->table('trade_order_documents')->useWritePdo()
                    ->where('order_key', $orderKey)->where('kind', $kind->value)->lockForUpdate()->first();
                if ($row === null) {
                    throw new DomainException('Order unavailable.');
                }
                $warehouseId = $this->identity($row->warehouse_id);
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()->where('id', $warehouseId)
                    ->sharedLock()->first(['is_active']);
                if ($assignment === null || $warehouse === null || $warehouse->is_active !== true) {
                    throw new DomainException('Fulfilment warehouse access denied.');
                }
                $order = $this->restoreOrder($row, $kind);
                $stored = $this->connection->table('trade_fulfilment_drafts')->useWritePdo()
                    ->where('draft_key', $draftKey)->where('order_key', $orderKey)->where('order_kind', $kind->value)
                    ->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Fulfilment draft unavailable.');
                }
                $before = $this->restoreDraft($stored, $order);
                if ($before->version !== $expectedVersion) {
                    throw new TradeFulfilmentVersionConflict('Document version changed. Reload before continuing.');
                }
                if ($action !== 'edit') {
                    $after = $before->review($action, $actor, $expectedVersion, $reason);
                    $changed = $this->connection->table('trade_fulfilment_drafts')->where('draft_key', $draftKey)
                        ->where('version', $expectedVersion)->where('state', $before->state->value)->update([
                            'state' => $after->state->value, 'version' => $after->version, 'submitted_by' => $after->submittedBy,
                            'approved_by' => $after->approvedBy, 'updated_at' => now('UTC'),
                        ]);
                    if ($changed !== 1 || ! $this->connection->table('trade_fulfilment_draft_events')->insert([
                        'draft_key' => $draftKey, 'actor_id' => $actor, 'action' => $action, 'reason' => $reason,
                        'after_version' => $after->version, 'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR), 'recorded_at' => now('UTC'),
                    ])) {
                        throw new RuntimeException('Document review or audit was not saved.');
                    }

                    return $after;
                }
                $after = $before->revise($order, $actor, $expectedVersion, $lines);
                if ($after === $before) {
                    return $before;
                }
                if ($this->connection->table('trade_fulfilment_drafts')->where('draft_key', $draftKey)
                    ->where('order_key', $orderKey)->where('order_kind', $kind->value)->where('version', $before->version)
                    ->update(['last_editor_id' => $actor, 'version' => $after->version, 'updated_at' => now('UTC')]) !== 1) {
                    throw new RuntimeException('Fulfilment draft version conflict.');
                }
                if ($this->connection->table('trade_fulfilment_draft_lines')->where('draft_key', $draftKey)
                    ->where('order_key', $orderKey)->delete() !== count($before->request->lines)) {
                    throw new RuntimeException('Fulfilment draft line replacement conflict.');
                }
                $newLines = [];
                foreach ($after->request->lines as $position => $line) {
                    $newLines[] = ['draft_key' => $draftKey, 'order_key' => $orderKey, ...$line, 'position' => $position + 1];
                }
                if (! $this->connection->table('trade_fulfilment_draft_lines')->insert($newLines)
                    || ! $this->connection->table('trade_fulfilment_draft_events')->insert([
                        'draft_key' => $draftKey, 'actor_id' => $actor, 'action' => 'revised', 'after_version' => $after->version,
                        'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                        'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR), 'recorded_at' => now('UTC'),
                    ])) {
                    throw new RuntimeException('Fulfilment draft lines or audit were not saved.');
                }

                return $after;
            }, 1);
        } catch (TradeFulfilmentVersionConflict $conflict) {
            throw $conflict;
        } catch (Throwable) {
            throw new RuntimeException('Fulfilment draft operation was not confirmed. Reconcile using the original draft key.');
        }
    }

    /** The caller has already authorized the warehouse and locked the order and draft. */
    private function restoreDraft(object $stored, TradeOrderDocument $order): TradeFulfilmentDraft
    {
        $rows = $this->connection->table('trade_fulfilment_draft_lines')->useWritePdo()
            ->where('draft_key', $stored->draft_key)->where('order_key', $order->orderKey)->orderBy('position')->limit(1001)
            ->get(['order_line_key', 'product_id', 'quantity', 'position']);
        $lines = [];
        foreach ($rows as $position => $line) {
            if ($this->identity($line->position) !== $position + 1) {
                throw new DomainException('Invalid fulfilment line sequence.');
            }
            $lines[] = ['order_line_key' => $line->order_line_key, 'product_id' => $this->identity($line->product_id), 'quantity' => $line->quantity];
        }

        return TradeFulfilmentDraft::restore([
            'draft_key' => $stored->draft_key, 'order_kind' => $stored->order_kind, 'order_key' => $stored->order_key,
            'warehouse_id' => $this->identity($stored->warehouse_id), 'order_version' => $this->identity($stored->order_version),
            'order_content_hash' => $stored->order_content_hash, 'creation_hash' => $stored->creation_hash,
            'creator_id' => $this->identity($stored->creator_id), 'last_editor_id' => $this->identity($stored->last_editor_id),
            'version' => $this->identity($stored->version), 'lines' => $lines, 'state' => $stored->state,
            'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
            'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
        ], $order);
    }

    /** Only version-one replay is supported until revised-draft reconciliation exists. */
    private function verifyReplay(object $stored, TradeFulfilmentDraft $original, array $rows): void
    {
        if ($stored->state !== 'draft' || $stored->approved_by !== null || $stored->submitted_by !== null
            || $this->identity($stored->version) !== 1 || $this->identity($stored->last_editor_id) !== $original->creatorId
            || $this->identity($stored->order_version) !== $original->request->orderVersion
            || ! is_string($stored->order_content_hash)
            || ! hash_equals($original->request->orderContentHash, $stored->order_content_hash)) {
            throw new DomainException('Fulfilment replay requires reconciliation.');
        }
        $storedLines = $this->connection->table('trade_fulfilment_draft_lines')->useWritePdo()
            ->where('draft_key', $original->request->requestKey)->orderBy('position')->limit(1001)
            ->get(['draft_key', 'order_key', 'order_line_key', 'product_id', 'quantity', 'position']);
        if ($storedLines->count() !== count($rows['lines'])) {
            throw new DomainException('Fulfilment replay lines do not match.');
        }
        foreach ($storedLines as $index => $line) {
            $expected = $rows['lines'][$index];
            if ($line->draft_key !== $expected['draft_key'] || $line->order_key !== $expected['order_key']
                || $line->order_line_key !== $expected['order_line_key']
                || $this->identity($line->product_id) !== $expected['product_id']
                || $this->identity($line->position) !== $expected['position'] || $line->quantity !== $expected['quantity']) {
                throw new DomainException('Fulfilment replay lines do not match.');
            }
        }
        $events = $this->connection->table('trade_fulfilment_draft_events')->useWritePdo()
            ->where('draft_key', $original->request->requestKey)->orderBy('after_version')->limit(2)
            ->get(['actor_id', 'action', 'after_version', 'before_values', 'after_values']);
        if ($events->count() !== 1) {
            throw new DomainException('Fulfilment replay audit does not match.');
        }
        $event = $events->first();
        $expected = $original->snapshot();
        $actual = is_string($event->after_values) ? json_decode($event->after_values, true, 512, JSON_THROW_ON_ERROR) : null;
        if (is_array($actual) && ! array_key_exists('state', $actual)) {
            unset($expected['state'], $expected['submitted_by'], $expected['approved_by']);
        }
        if ($this->identity($event->actor_id) !== $original->creatorId || $event->action !== 'created'
            || $this->identity($event->after_version) !== 1 || $event->before_values !== null
            || ! is_string($event->after_values)
            || ! $this->sameJsonValue($actual, $expected)) {
            throw new DomainException('Fulfilment replay audit does not match.');
        }
    }

    /** JSON object key order may change in PostgreSQL jsonb; scalar types and list order must not. */
    private function sameJsonValue(mixed $actual, mixed $expected): bool
    {
        if (! is_array($actual) || ! is_array($expected)) {
            return $actual === $expected;
        }
        if (array_is_list($actual) !== array_is_list($expected) || count($actual) !== count($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual) || ! $this->sameJsonValue($actual[$key], $value)) {
                return false;
            }
        }

        return true;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated fulfilment actor required.');
        }
        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Fulfilment access requires current MFA verification.');
        }

        return $actor;
    }

    private function authorizeGateOnly(Request $request, TradeOrderKind $kind, string $action = 'create'): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated fulfilment actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($kind->value.'.fulfilments.'.$action);

        return $actor;
    }

    private function authorize(Request $request, TradeOrderKind $kind, string $action = 'create'): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $kind, $action);
        if (! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Fulfilment access requires current MFA verification.');
        }

        return $actor;
    }

    /** Caller holds the order row lock; no client-supplied snapshot is accepted. */
    private function restoreOrder(object $row, TradeOrderKind $kind): TradeOrderDocument
    {
        if (($kind === TradeOrderKind::Purchase && $row->customer_id !== null)
            || ($kind === TradeOrderKind::Sales && $row->supplier_id !== null)) {
            throw new DomainException('Invalid stored order party.');
        }
        $storedLines = $this->connection->table('trade_order_lines')->useWritePdo()->where('order_key', $row->order_key)
            ->orderBy('position')->limit(1001)->get(['line_key', 'product_id', 'quantity', 'position']);
        $lines = [];
        foreach ($storedLines as $position => $line) {
            if ($this->identity($line->position) !== $position + 1) {
                throw new DomainException('Invalid stored order line sequence.');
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
            'kind' => $kind->value, 'order_key' => $row->order_key,
            'party_id' => $this->identity($kind === TradeOrderKind::Purchase ? $row->supplier_id : $row->customer_id),
            'warehouse_id' => $this->identity($row->warehouse_id), 'lines' => $lines, 'workflow' => $workflow,
        ]);
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid fulfilment record identity.');
        }

        return $id;
    }
}
