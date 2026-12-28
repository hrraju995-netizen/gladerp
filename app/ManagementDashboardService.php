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
 * Unrouted warehouse-scoped Management Executive Dashboard service.
 * Enforces dashboard.view + warehouse assignment for inventory/approval queues and
 * gates General Ledger financial KPIs behind an explicit accounting.reports.view check.
 */
final class ManagementDashboardService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * @param  list<int>  $cashBankAccountIds
     * @return array<string, mixed>
     */
    public function warehouseDashboard(
        Request $request,
        int $warehouseId,
        string $asOfDate,
        array $cashBankAccountIds = [],
    ): array {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for management dashboard.');
        }
        $period = FiscalPeriod::forDate($asOfDate);
        $cashBankIds = $this->normalizeAccountIdList($cashBankAccountIds);

        return $this->inTransaction(
            $request,
            'Management dashboard could not be verified.',
            function (int $actor, User $user) use ($warehouseId, $period, $cashBankIds): array {
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)->first(['id', 'code', 'name']);
                if ($assignment === null || $warehouse === null) {
                    throw new DomainException('Dashboard warehouse access denied.');
                }

                $warehouseSummary = $this->loadWarehouseStockSummary($warehouseId);
                $inTransitReport = $this->loadWarehouseInTransit($warehouseId);
                $pendingApprovals = $this->loadPendingApprovalCounts($warehouseId);

                $financialSnapshot = $this->gate->forUser($user)->allows('accounting.reports.view')
                    ? $this->loadFinancialSnapshot($period->calendarDate, $cashBankIds)
                    : null;

                return [
                    'warehouse' => $warehouse,
                    ...ManagementDashboardReport::compose(
                        $warehouseId,
                        $period->calendarDate,
                        $warehouseSummary,
                        $inTransitReport,
                        $pendingApprovals,
                        $financialSnapshot,
                    ),
                ];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadWarehouseStockSummary(int $warehouseId): array
    {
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

        return StockLedgerReport::warehouseStockSummary(
            $warehouseId,
            $this->loadProductMetadata(array_keys($productIds)),
            $entries,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadWarehouseInTransit(int $warehouseId): array
    {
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

        return StockLedgerReport::inTransitReport(
            $warehousesById,
            $this->loadProductMetadata(array_keys($productIds)),
            [...$dispatches->all(), ...$receipts->all()],
            $warehouseId,
        );
    }

    /**
     * @return array<string, int>
     */
    private function loadPendingApprovalCounts(int $warehouseId): array
    {
        $queueDefinitions = [
            'purchase_orders' => ['trade_order_documents', 'warehouse_id', 'kind', 'purchase'],
            'sales_orders' => ['trade_order_documents', 'warehouse_id', 'kind', 'sales'],
            'goods_receipts' => ['trade_fulfilment_drafts', 'warehouse_id', 'order_kind', 'purchase'],
            'sales_deliveries' => ['trade_fulfilment_drafts', 'warehouse_id', 'order_kind', 'sales'],
            'supplier_bills' => ['supplier_bill_drafts', 'warehouse_id', null, null],
            'supplier_payments' => ['supplier_payment_drafts', 'warehouse_id', null, null],
            'sales_invoices' => ['sales_invoice_drafts', 'warehouse_id', null, null],
            'customer_receipts' => ['customer_receipt_drafts', 'warehouse_id', null, null],
            'stock_transfers' => ['stock_transfer_drafts', 'source_warehouse_id', null, null],
            'stock_transfer_receipts' => ['stock_transfer_receipt_drafts', 'destination_warehouse_id', null, null],
            'purchase_returns' => ['trade_return_drafts', 'warehouse_id', 'order_kind', 'purchase'],
            'sales_returns' => ['trade_return_drafts', 'warehouse_id', 'order_kind', 'sales'],
            'stock_adjustments' => ['stock_adjustment_drafts', 'warehouse_id', null, null],
        ];

        $counts = [];
        foreach ($queueDefinitions as $queueKey => [$table, $whColumn, $kindColumn, $kindValue]) {
            $query = $this->connection->table($table)->useWritePdo()
                ->where($whColumn, $warehouseId)
                ->where('state', OrderApprovalState::Submitted->value);
            if ($kindColumn !== null && $kindValue !== null) {
                $query->where($kindColumn, $kindValue);
            }
            $counts[$queueKey] = $query->count();
        }

        return $counts;
    }

    /**
     * @param  list<int>  $cashBankIds
     * @return array<string, mixed>
     */
    private function loadFinancialSnapshot(string $asOfDate, array $cashBankIds): array
    {
        $requestedAccounts = [];
        if ($cashBankIds !== []) {
            foreach ($this->connection->table('ledger_accounts')->useWritePdo()
                ->whereIn('id', $cashBankIds)
                ->get(['id', 'code', 'name', 'classification']) as $row) {
                $id = $this->identity($row->id);
                $class = LedgerAccountClass::from($row->classification);
                if ($class !== LedgerAccountClass::Assets) {
                    throw new DomainException('Cash and bank accounts must belong to assets.');
                }
                $requestedAccounts[$id] = [
                    'code' => $row->code,
                    'name' => $row->name,
                    'classification' => $class,
                ];
            }
            if (count($requestedAccounts) !== count($cashBankIds)) {
                throw new DomainException('Unknown cash or bank ledger account.');
            }
        }

        $entryIds = $this->connection->table('journal_entries')->useWritePdo()
            ->where('posting_date', '<=', $asOfDate)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => $this->identity($id))
            ->all();

        $hydrated = $this->hydratePostedEntries($entryIds);

        return ManagementDashboardReport::financialSnapshot(
            $asOfDate,
            $hydrated['accounts'] + $requestedAccounts,
            $hydrated['entries'],
            $cashBankIds,
        );
    }

    /**
     * @param  list<int>  $entryIds
     * @return array{
     *     accounts: array<int, array{code: string, name: string, classification: LedgerAccountClass}>,
     *     entries: list<PostedJournalEntry>
     * }
     */
    private function hydratePostedEntries(array $entryIds): array
    {
        if ($entryIds === []) {
            return ['accounts' => [], 'entries' => []];
        }

        $entryRows = $this->connection->table('journal_entries')->useWritePdo()
            ->whereIn('id', $entryIds)->orderBy('id')->get();
        $lineRows = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->whereIn('journal_entry_id', $entryIds)->orderBy('journal_entry_id')->orderBy('line_number')->get();

        $linesByEntry = [];
        $accountIds = [];
        foreach ($lineRows as $row) {
            $entryId = $this->identity($row->journal_entry_id);
            $accountId = $this->identity($row->account_id);
            $accountIds[$accountId] = true;
            $linesByEntry[$entryId][] = [
                'account_id' => $accountId,
                'side' => $row->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($row->amount_bdt),
                'supplier_id' => ($row->supplier_id ?? null) === null ? null : $this->identity($row->supplier_id),
                'bill_key' => $row->bill_key ?? null,
                'customer_id' => ($row->customer_id ?? null) === null ? null : $this->identity($row->customer_id),
                'invoice_key' => $row->invoice_key ?? null,
            ];
        }

        $accountsById = [];
        foreach ($this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', array_keys($accountIds))->get(['id', 'code', 'name', 'classification']) as $account) {
            $accountsById[$this->identity($account->id)] = [
                'code' => $account->code,
                'name' => $account->name,
                'classification' => LedgerAccountClass::from($account->classification),
            ];
        }

        $entries = [];
        foreach ($entryRows as $row) {
            $entryId = $this->identity($row->id);
            $entries[] = PostedJournalEntry::restore(
                $entryId,
                $row->entry_key,
                $row->kind,
                $row->reverses_entry_id === null ? null : $this->identity($row->reverses_entry_id),
                $row->reversal_reason,
                $row->source_type,
                $row->source_id,
                $row->posting_date,
                $this->identity($row->posted_by),
                $linesByEntry[$entryId] ?? [],
            );
        }

        return ['accounts' => $accountsById, 'entries' => $entries];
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
     * @param  list<int>  $accountIds
     * @return list<int>
     */
    private function normalizeAccountIdList(array $accountIds): array
    {
        if (! array_is_list($accountIds)) {
            throw new DomainException('Cash and bank accounts must be an ordered list.');
        }

        $unique = [];
        foreach ($accountIds as $id) {
            if (! is_int($id) || $id < 1 || isset($unique[$id])) {
                throw new DomainException('Duplicate or invalid cash/bank account ID.');
            }
            $unique[$id] = true;
        }

        return array_keys($unique);
    }

    /**
     * @template T
     *
     * @param  Closure(int, User): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $failureMessage, Closure $operation): mixed
    {
        [$actor, $user] = $this->authorize($request);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Management dashboard requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Management dashboard requires READ COMMITTED isolation.');
                }
                $row = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                [$recheckedActor, $recheckedUser] = $this->authorize($request);
                if ($row === null || $recheckedActor !== $actor) {
                    throw new DomainException('Management dashboard access changed.');
                }

                return $operation($actor, $recheckedUser);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    /**
     * @return array{0: int, 1: User}
     */
    private function authorize(Request $request): array
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated dashboard actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize('dashboard.view');
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Management dashboard requires current MFA verification.');
        }

        return [$actor, $user];
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid dashboard record identity.');
        }

        return $id;
    }
}
