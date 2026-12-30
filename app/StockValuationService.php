<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Transactional warehouse stock valuation & baseline unit-cost capture service (Q19).
 */
final class StockValuationService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * Record a verifiable unit-cost baseline for an Opening Stock or Stock Adjustment In
     * ledger entry within an assigned warehouse.
     *
     * @return array{
     *     baseline_kind: string,
     *     stock_ledger_entry_id: string,
     *     warehouse_id: int,
     *     product_id: int,
     *     quantity: string,
     *     unit_cost_bdt: string,
     *     total_cost_bdt: string,
     *     evidence_reference: string,
     *     replayed: bool
     * }
     */
    public function recordUnitCostBaseline(
        Request $request,
        string $baselineKind,
        int $ledgerEntryId,
        string $unitCostBdt,
        string $evidenceReference,
    ): array {
        $this->authorizeGateOnly($request, 'inventory.valuation.manage');
        if (! in_array($baselineKind, ['opening', 'adjustment_in'], true) || $ledgerEntryId < 1) {
            throw new DomainException('Invalid stock cost baseline request.');
        }

        $normalizedUnitCost = SupplierBillUnitPrice::decimal($unitCostBdt);
        $trimmedReference = trim($evidenceReference);
        if ($trimmedReference === ''
            || preg_match('//u', $trimmedReference) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $trimmedReference) === 1
            || mb_strlen($trimmedReference) > 120) {
            throw new DomainException('Provide a valid single-line cost evidence reference (1 to 120 characters).');
        }

        return $this->inTransaction(
            $request,
            'inventory.valuation.manage',
            'Stock cost baseline was not confirmed.',
            true,
            function (int $actor) use ($baselineKind, $ledgerEntryId, $normalizedUnitCost, $trimmedReference): array {
                $entry = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->where('id', $ledgerEntryId)
                    ->lockForUpdate()
                    ->first(['id', 'kind', 'source_type', 'warehouse_id', 'product_id', 'quantity']);
                if ($entry === null) {
                    throw new DomainException('Stock ledger entry was not found.');
                }

                $warehouseId = $this->identity($entry->warehouse_id);
                $productId = $this->identity($entry->product_id);
                if (! $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)
                    ->where('warehouse_id', $warehouseId)
                    ->sharedLock()
                    ->exists()) {
                    throw new DomainException('Assigned warehouse access required for cost baseline.');
                }

                if ($baselineKind === 'opening' && $entry->kind !== StockMovementKind::Opening->value) {
                    throw new DomainException('Opening unit cost requires an opening stock ledger entry.');
                }
                if ($baselineKind === 'adjustment_in'
                    && ($entry->kind !== StockMovementKind::Receipt->value || $entry->source_type !== 'stock_adjustment_in')) {
                    throw new DomainException('Adjustment cost requires a positive stock_adjustment_in ledger entry.');
                }

                $quantity = StockQuantity::from($entry->quantity, 18);
                $totalCost = BigDecimal::of($quantity->decimal())
                    ->multipliedBy($normalizedUnitCost)
                    ->toScale(2, RoundingMode::HalfUp);
                if ($totalCost->compareTo('0.00') <= 0) {
                    throw new DomainException('Total baseline stock cost must be greater than zero BDT.');
                }
                $totalCostStr = (string) $totalCost;

                $hash = hash('sha256', json_encode([
                    'baseline_kind' => $baselineKind,
                    'stock_ledger_entry_id' => $ledgerEntryId,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'unit_cost_bdt' => $normalizedUnitCost,
                    'total_cost_bdt' => $totalCostStr,
                    'evidence_reference' => $trimmedReference,
                ], JSON_THROW_ON_ERROR));

                $table = $baselineKind === 'opening' ? 'opening_stock_unit_costs' : 'stock_adjustment_unit_costs';
                $existing = $this->connection->table($table)->useWritePdo()
                    ->where('stock_ledger_entry_id', $ledgerEntryId)
                    ->lockForUpdate()
                    ->first(['content_hash', 'total_cost_bdt']);

                if ($existing !== null) {
                    if (! is_string($existing->content_hash ?? null) || ! hash_equals($existing->content_hash, $hash)) {
                        throw new DomainException('Stock ledger entry already has a different cost baseline.');
                    }

                    return [
                        'baseline_kind' => $baselineKind,
                        'stock_ledger_entry_id' => (string) $ledgerEntryId,
                        'warehouse_id' => $warehouseId,
                        'product_id' => $productId,
                        'quantity' => $quantity->decimal(),
                        'unit_cost_bdt' => $normalizedUnitCost,
                        'total_cost_bdt' => $totalCostStr,
                        'evidence_reference' => $trimmedReference,
                        'replayed' => true,
                    ];
                }

                if (! $this->connection->table($table)->insert([
                    'stock_ledger_entry_id' => $ledgerEntryId,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'unit_cost_bdt' => $normalizedUnitCost,
                    'total_cost_bdt' => $totalCostStr,
                    'evidence_reference' => $trimmedReference,
                    'content_hash' => $hash,
                    'recorded_by' => $actor,
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Stock cost baseline insert failed.');
                }

                return [
                    'baseline_kind' => $baselineKind,
                    'stock_ledger_entry_id' => (string) $ledgerEntryId,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'quantity' => $quantity->decimal(),
                    'unit_cost_bdt' => $normalizedUnitCost,
                    'total_cost_bdt' => $totalCostStr,
                    'evidence_reference' => $trimmedReference,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * Compute warehouse-scoped stock valuation, COGS, and in-transit valuation report.
     *
     * @return array<string, mixed>
     */
    public function warehouseValuationReport(
        Request $request,
        int $warehouseId,
        InventoryCostingMethod $method,
        ?string $asOfDate = null,
        bool $strictCosting = false,
    ): array {
        $this->authorizeGateOnly($request, 'inventory.valuation.view');
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for stock valuation.');
        }

        $normalizedDate = $asOfDate === null ? null : SupplierPaymentDocument::validateCalendarDate($asOfDate);

        return $this->inTransaction(
            $request,
            'inventory.valuation.view',
            'Warehouse stock valuation report could not be verified.',
            true,
            function (int $actor) use ($warehouseId, $method, $normalizedDate, $strictCosting): array {
                $assigned = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)
                    ->where('warehouse_id', $warehouseId)
                    ->sharedLock()
                    ->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)
                    ->first(['id', 'code', 'name']);
                if ($assigned === null || $warehouse === null) {
                    throw new DomainException('Assigned warehouse access denied for stock valuation.');
                }

                $valuation = $this->valueStock($warehouseId, $method, $normalizedDate, $strictCosting);

                return [
                    'warehouse' => [
                        'id' => $this->identity($warehouse->id),
                        'code' => $warehouse->code,
                        'name' => $warehouse->name,
                    ],
                    'as_of_date' => $normalizedDate,
                    ...$valuation,
                ];
            },
        );
    }

    /** @param list<StockPostingRequest> $issues */
    public function deliveryCost(string $deliveryKey, int $warehouseId, array $issues, InventoryCostingMethod $method): string
    {
        $expected = [];
        $products = [];
        foreach ($issues as $issue) {
            $expected[$issue->sourceLine] = $issue;
            $products[$issue->productId] = true;
        }
        if ($expected === [] || $this->connection->transactionLevel() < 1) {
            throw new DomainException('Delivery costs require stock issues in the posting transaction.');
        }

        $valuation = $this->valueStock($warehouseId, $method, null, false, array_keys($products));
        $total = BigDecimal::of('0.00');
        foreach ($valuation['valued_movements'] as $movement) {
            if ($movement['source_type'] !== 'delivery' || $movement['source_id'] !== $deliveryKey) {
                continue;
            }
            $issue = $expected[$movement['source_line']] ?? null;
            if ($issue === null || $movement['kind'] !== StockMovementKind::Issue->value
                || $movement['product_id'] !== $issue->productId || $movement['quantity'] !== $issue->quantity->decimal()
                || $movement['movement_value_bdt'] === null) {
                throw new DomainException('Delivery cost is missing or inconsistent.');
            }
            $total = $total->plus($movement['movement_value_bdt']);
            unset($expected[$movement['source_line']]);
        }
        if ($expected !== [] || $total->isZero()) {
            throw new DomainException('Delivery cost is incomplete or zero.');
        }

        return (string) $total->toScale(2);
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @return array<string, string> Amount per return linked to the delivery.
     */
    public function returnCosts(TradeReturnDocument $return, array $fulfilledLines, InventoryCostingMethod $method, string $original): array
    {
        if ($this->connection->transactionLevel() < 1 || $return->orderKind !== TradeOrderKind::Sales) {
            throw new DomainException('Sales return costs require the posting transaction.');
        }
        $keys = $this->connection->table('trade_return_postings')->useWritePdo()
            ->where('fulfilment_key', $return->fulfilmentKey)->where('order_kind', 'sales')
            ->get(['return_key'])->pluck('return_key')->all();
        $costs = array_fill_keys($keys, BigDecimal::of('0.00'));
        $issues = array_column($fulfilledLines, null, 'order_line_key');
        $receipts = array_column($return->lines, null, 'order_line_key');
        $products = array_unique(array_column($fulfilledLines, 'product_id'));
        $valuation = $this->valueStock($return->warehouseId, $method, null, false, array_values($products));
        $delivered = BigDecimal::of('0.00');
        $reversed = BigDecimal::of('0.00');
        foreach ($valuation['valued_movements'] as $movement) {
            $key = $movement['source_id'];
            $line = $movement['source_line'];
            $value = $movement['movement_value_bdt'];
            if ($movement['source_type'] === SalesReturnReversal::STOCK && isset($costs[$key])) {
                $reversed = $reversed->minus($costs[$key]);
                unset($costs[$key]);
            } elseif ($movement['source_type'] === 'delivery' && $key === $return->fulfilmentKey) {
                if ($value === null || $movement['kind'] !== 'issue' || ! isset($issues[$line])
                    || $issues[$line]['product_id'] !== $movement['product_id'] || $issues[$line]['quantity'] !== $movement['quantity']) {
                    throw new DomainException('Original delivery issue mismatch.');
                }
                unset($issues[$line]);
                $delivered = $delivered->plus($value);
            } elseif ($movement['source_type'] === 'sales_return' && isset($costs[$key])) {
                if ($value === null || $movement['kind'] !== 'receipt') {
                    throw new DomainException('Missing return cost.');
                }
                if ($key === $return->returnKey) {
                    if (! isset($receipts[$line]) || $receipts[$line]['product_id'] !== $movement['product_id']
                        || $receipts[$line]['quantity'] !== $movement['quantity']) {
                        throw new DomainException('Return receipt mismatch.');
                    }
                    unset($receipts[$line]);
                }
                $costs[$key] = $costs[$key]->plus($value);
                $reversed = $reversed->plus($value);
            }
        }
        if ($issues !== [] || $receipts !== [] || $delivered->compareTo($original) !== 0 || $reversed->compareTo($delivered) > 0) {
            throw new DomainException('Return valuation does not reconcile with the posted delivery.');
        }

        return array_map(static fn (BigDecimal $amount): string => SupplierPaymentDocument::normalizeAmount((string) $amount), $costs);
    }

    /**
     * @param  list<int>  $productFilter
     * @return array<string, mixed>
     */
    private function valueStock(int $warehouseId, InventoryCostingMethod $method, ?string $normalizedDate, bool $strictCosting, array $productFilter = []): array
    {
        $ledgerQuery = $this->connection->table('stock_ledger_entries')->useWritePdo()->orderBy('id');
        if ($productFilter !== []) {
            $ledgerQuery->whereIn('product_id', $productFilter);
        }
        if ($normalizedDate !== null) {
            $cutoffUtc = (new DateTimeImmutable($normalizedDate.' 23:59:59.999999', new DateTimeZone('Asia/Dhaka')))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s.uP');
            $ledgerQuery->where('recorded_at', '<=', $cutoffUtc);
        }

        $entries = $ledgerQuery->get([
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
        $openingEntryIds = [];
        $adjustmentInEntryIds = [];
        $goodsReceiptKeys = [];
        $returns = [];
        $issues = [];
        foreach ($entries as $entry) {
            $entryId = $this->identity($entry->id);
            $productIds[$this->identity($entry->product_id)] = true;
            if ($entry->source_type === 'sales_return') {
                $returns[$entry->source_id][] = $entry;
            } elseif ($entry->source_type === 'delivery') {
                $issues[$entry->source_id][$entry->source_line] = $entryId;
            }
            if ($entry->kind === StockMovementKind::Opening->value) {
                $openingEntryIds[] = $entryId;
            } elseif ($entry->kind === StockMovementKind::Receipt->value && $entry->source_type === 'stock_adjustment_in') {
                $adjustmentInEntryIds[] = $entryId;
            } elseif ($entry->kind === StockMovementKind::Receipt->value && $entry->source_type === 'goods_receipt') {
                $goodsReceiptKeys[$entry->source_id] = true;
            }
        }

        $inboundCosts = [];
        $returnLinks = [];
        if ($returns !== []) {
            foreach ($this->connection->table('trade_return_postings')->useWritePdo()
                ->whereIn('return_key', array_keys($returns))->get(['return_key', 'fulfilment_key']) as $posting) {
                foreach ($returns[$posting->return_key] as $entry) {
                    $returnLinks[$entry->id] = $issues[$posting->fulfilment_key][$entry->source_line] ?? null;
                }
            }
        }
        if ($openingEntryIds !== []) {
            foreach ($this->connection->table('opening_stock_unit_costs')->useWritePdo()
                ->whereIn('stock_ledger_entry_id', $openingEntryIds)
                ->get(['stock_ledger_entry_id', 'unit_cost_bdt']) as $row) {
                $inboundCosts[$this->identity($row->stock_ledger_entry_id)] = SupplierBillUnitPrice::decimal($row->unit_cost_bdt);
            }
        }
        if ($adjustmentInEntryIds !== []) {
            foreach ($this->connection->table('stock_adjustment_unit_costs')->useWritePdo()
                ->whereIn('stock_ledger_entry_id', $adjustmentInEntryIds)
                ->get(['stock_ledger_entry_id', 'unit_cost_bdt']) as $row) {
                $inboundCosts[$this->identity($row->stock_ledger_entry_id)] = SupplierBillUnitPrice::decimal($row->unit_cost_bdt);
            }
        }
        if ($goodsReceiptKeys !== []) {
            $receiptPrices = [];
            foreach ($this->connection->table('supplier_bill_allocation_lines')->useWritePdo()
                ->join('supplier_bill_draft_receipts as r', 'r.allocation_key', '=', 'supplier_bill_allocation_lines.allocation_key')
                ->join('supplier_bill_drafts as b', 'b.bill_key', '=', 'r.bill_key')
                ->where('b.state', 'approved')
                ->whereIn('r.receipt_key', array_keys($goodsReceiptKeys))
                ->whereNotNull('unit_price_bdt')
                ->get(['r.receipt_key', 'order_line_key', 'unit_price_bdt', 'quantity']) as $row) {
                $price = SupplierBillUnitPrice::decimal($row->unit_price_bdt);
                $prior = $receiptPrices[$row->receipt_key][$row->order_line_key] ?? null;
                $receiptPrices[$row->receipt_key][$row->order_line_key] = [
                    'price' => $prior === null || $prior['price'] === $price ? $price : null,
                    'quantity' => BigDecimal::of($prior['quantity'] ?? '0')->plus($row->quantity),
                ];
            }
            foreach ($entries as $entry) {
                if ($entry->kind === StockMovementKind::Receipt->value
                    && $entry->source_type === 'goods_receipt'
                    && isset($receiptPrices[$entry->source_id][$entry->source_line])) {
                    $cost = $receiptPrices[$entry->source_id][$entry->source_line];
                    if ($cost['price'] !== null && $cost['quantity']->compareTo($entry->quantity) === 0) {
                        $inboundCosts[$this->identity($entry->id)] = $cost['price'];
                    }
                }
            }
        }

        $productsById = [];
        if ($productIds !== []) {
            foreach ($this->connection->table('products')->useWritePdo()
                ->whereIn('id', array_keys($productIds))
                ->get(['id', 'code', 'name', 'unit']) as $product) {
                $productsById[$this->identity($product->id)] = [
                    'code' => $product->code,
                    'name' => $product->name,
                    'unit' => $product->unit,
                ];
            }
        }

        return StockValuationEngine::evaluate(
            $productsById,
            $entries->all(),
            $inboundCosts,
            $method,
            $warehouseId,
            $returnLinks,
            $strictCosting,
        );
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
        bool $preAuthorizedGate,
        Closure $operation,
    ): mixed {
        $actor = $preAuthorizedGate
            ? $this->authorizeMfaOnly($request)
            : $this->authorize($request, $ability);

        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Stock valuation service requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Stock valuation requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)
                    ->where('account_state', AccountState::Active->value)
                    ->sharedLock()
                    ->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Stock valuation authorization changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (DomainException|AuthorizationException $error) {
            throw $error;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated stock valuation actor required.');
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
            throw new DomainException('Authenticated stock valuation actor required.');
        }

        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Stock valuation requires current MFA verification.');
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
            throw new DomainException('Stock valuation requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid stock valuation identity.');
        }

        return $id;
    }
}
