<?php

declare(strict_types=1);

namespace App;

use DomainException;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/** Unbound single-line ledger core. No HTTP, command, permission grant or document adapter. */
final class StockPostingService
{
    public function __construct(private Connection $connection, private StockPostingAuthorization $authorization) {}

    /** @return array{id: string, replayed: bool} */
    public function post(StockPostingRequest $request): array
    {
        if (in_array($request->sourceType, ['purchase_return', PurchaseReturnReversal::STOCK, 'sales_return', SalesReturnReversal::STOCK, SalesDeliveryReversal::STOCK], true)) {
            throw new DomainException('Returns require atomic document posting.');
        }
        if (in_array($request->sourceType, ['goods_receipt', GoodsReceiptReversal::STOCK], true)) {
            throw new DomainException('Goods Receipts require atomic document posting.');
        }
        if ($this->connection->transactionLevel() !== 0) {
            throw new DomainException('Stock posting requires its own transaction.');
        }
        try {
            return $this->connection->transaction(function () use ($request): array {
                $this->authorization->authorize($this->connection, $request);
                if ($this->connection->getDriverName() !== 'pgsql'
                    || ($this->connection->selectOne('SHOW transaction_isolation')->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Stock posting requires PostgreSQL READ COMMITTED isolation.');
                }
                // The product lock serializes all ledger writers for this product, including empty balances.
                $product = $this->connection->table('products')->useWritePdo()->where('id', $request->productId)->lockForUpdate()->first(['id', 'is_active']);
                $existing = $this->connection->table('stock_ledger_entries')->useWritePdo()->where($request->identity())->first(['id', 'request_hash']);
                if ($existing !== null) {
                    if (! hash_equals($existing->request_hash, $request->fingerprint())) {
                        throw new DomainException('Stock source was already posted with different details.');
                    }

                    return ['id' => (string) $existing->id, 'replayed' => true];
                }
                if ($product === null || $product->is_active !== true) {
                    throw new DomainException('Stock product is unavailable.');
                }
                $warehouses = [$request->warehouseId];
                if ($request->destinationWarehouseId !== null) {
                    $warehouses[] = $request->destinationWarehouseId;
                }
                sort($warehouses, SORT_NUMERIC);
                foreach ($warehouses as $id) {
                    $warehouse = $this->connection->table('warehouses')->useWritePdo()->where('id', $id)->lockForUpdate()->first(['id', 'is_active']);
                    if ($warehouse === null || $warehouse->is_active !== true) {
                        throw new DomainException('Stock warehouse is unavailable.');
                    }
                }
                if ($request->kind === StockMovementKind::TransferReceipt) {
                    $this->validateTransferReceipt($request);
                }
                $totals = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->where('product_id', $request->productId)->where('warehouse_id', $request->warehouseId)
                    ->selectRaw("COALESCE(SUM(CASE WHEN kind IN ('opening', 'receipt', 'transfer_receipt') THEN quantity ELSE -quantity END), 0)::text AS quantity")
                    ->first();
                $before = StockQuantity::from($totals->quantity ?? null, 18);
                $after = $request->kind->increasesOnHand() ? $before->plus($request->quantity) : $before->minus($request->quantity);
                $id = $this->connection->table('stock_ledger_entries')->insertGetId([
                    ...$request->identity(), 'request_hash' => $request->fingerprint(), 'actor_id' => $request->actorId,
                    'product_id' => $request->productId, 'warehouse_id' => $request->warehouseId,
                    'destination_warehouse_id' => $request->destinationWarehouseId, 'dispatch_id' => $request->dispatchId,
                    'quantity' => $request->quantity->decimal(), 'on_hand_before' => $before->decimal(), 'on_hand_after' => $after->decimal(),
                    'recorded_at' => now('UTC'),
                ]);
                if (! is_int($id) || $id < 1) {
                    throw new RuntimeException('Invalid stock ledger identity.');
                }

                return ['id' => (string) $id, 'replayed' => false];
            }, 1);
        } catch (Throwable) {
            // Authorization/database internals must not leak. A commit failure can have an uncertain outcome.
            throw new RuntimeException('Stock posting was not confirmed. Reconcile the source before retrying.');
        }
    }

    private function validateTransferReceipt(StockPostingRequest $request): void
    {
        $dispatch = $this->connection->table('stock_ledger_entries')->useWritePdo()->where('id', $request->dispatchId)
            ->where('kind', StockMovementKind::TransferDispatch->value)->where('product_id', $request->productId)
            ->where('destination_warehouse_id', $request->warehouseId)->lockForUpdate()->first(['quantity']);
        if ($dispatch === null) {
            throw new DomainException('Transfer dispatch does not match this receipt.');
        }
        $received = $this->connection->table('stock_ledger_entries')->useWritePdo()->where('dispatch_id', $request->dispatchId)
            ->where('kind', StockMovementKind::TransferReceipt->value)->selectRaw('COALESCE(SUM(quantity), 0)::text AS quantity')->first();
        StockQuantity::from($dispatch->quantity, 18)->minus(StockQuantity::from($received->quantity ?? null, 18))->minus($request->quantity);
    }
}
