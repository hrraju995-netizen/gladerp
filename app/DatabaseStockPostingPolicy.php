<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use DomainException;
use Illuminate\Database\Connection;

/**
 * Concrete transactional StockPostingAuthorization policy verifying active actor,
 * warehouse assignment, active item/warehouse state, and approved source document.
 */
final class DatabaseStockPostingPolicy implements StockPostingAuthorization
{
    public function authorize(Connection $connection, StockPostingRequest $request): void
    {
        if ($request->actorId < 1 || $request->productId < 1 || $request->warehouseId < 1) {
            throw new DomainException('Stock posting requires valid actor, product, and warehouse identities.');
        }

        $actorActive = $connection->table('users')->useWritePdo()
            ->where('id', $request->actorId)
            ->where('account_state', AccountState::Active->value)
            ->exists();
        $assigned = $connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $request->actorId)
            ->where('warehouse_id', $request->warehouseId)
            ->exists();
        $productActive = $connection->table('products')->useWritePdo()
            ->where('id', $request->productId)
            ->where('is_active', true)
            ->exists();
        $warehouseActive = $connection->table('warehouses')->useWritePdo()
            ->where('id', $request->warehouseId)
            ->where('is_active', true)
            ->exists();

        if (! $actorActive || ! $assigned || ! $productActive || ! $warehouseActive) {
            throw new DomainException('Stock posting requires active actor, warehouse assignment, product, and warehouse.');
        }

        if ($request->destinationWarehouseId !== null) {
            $destActive = $connection->table('warehouses')->useWritePdo()
                ->where('id', $request->destinationWarehouseId)
                ->where('is_active', true)
                ->exists();
            if (! $destActive) {
                throw new DomainException('Transfer destination warehouse is not active.');
            }
        }

        $approved = match ($request->sourceType) {
            'opening_stock' => preg_match('/\A[1-9][0-9]*\z/', $request->sourceId) === 1
                && $connection->table('opening_stock_documents')->useWritePdo()
                    ->where('id', (int) $request->sourceId)
                    ->where('warehouse_id', $request->warehouseId)
                    ->where('state', OrderApprovalState::Approved->value)
                    ->exists(),
            GoodsReceiptReversal::STOCK => $request->kind === StockMovementKind::Issue && $connection->table('goods_receipt_postings')->useWritePdo()
                ->join('trade_fulfilment_drafts as d', 'd.draft_key', '=', 'goods_receipt_postings.receipt_key')
                ->where('goods_receipt_postings.receipt_key', $request->sourceId)->where('d.warehouse_id', $request->warehouseId)
                ->where('d.order_kind', 'purchase')->where('d.state', 'approved')->exists(),
            SalesDeliveryReversal::STOCK => $request->kind === StockMovementKind::Receipt && $connection->table('trade_fulfilment_drafts')->useWritePdo()
                ->where('draft_key', $request->sourceId)->where('order_kind', 'sales')->where('warehouse_id', $request->warehouseId)
                ->where('state', OrderApprovalState::Approved->value)->exists(),
            'goods_receipt', 'delivery' => $connection->table('trade_fulfilment_drafts')->useWritePdo()
                ->where('draft_key', $request->sourceId)
                ->where('warehouse_id', $request->warehouseId)
                ->where('state', OrderApprovalState::Approved->value)
                ->exists(),
            'stock_transfer_dispatch' => $connection->table('stock_transfer_drafts')->useWritePdo()
                ->where('transfer_key', $request->sourceId)
                ->where('source_warehouse_id', $request->warehouseId)
                ->where('state', OrderApprovalState::Approved->value)
                ->exists(),
            'stock_transfer_receipt' => $connection->table('stock_transfer_receipt_drafts')->useWritePdo()
                ->where('receipt_key', $request->sourceId)
                ->where('destination_warehouse_id', $request->warehouseId)
                ->where('state', OrderApprovalState::Approved->value)
                ->exists(),
            PurchaseReturnReversal::STOCK => $request->kind === StockMovementKind::Receipt && $connection->table('trade_return_postings')->useWritePdo()
                ->where('return_key', $request->sourceId)->where('order_kind', 'purchase')
                ->where('warehouse_id', $request->warehouseId)->exists(),
            SalesReturnReversal::STOCK => $request->kind === StockMovementKind::Issue && $connection->table('trade_return_postings')->useWritePdo()
                ->where('return_key', $request->sourceId)->where('order_kind', 'sales')
                ->where('warehouse_id', $request->warehouseId)->exists(),
            'purchase_return', 'sales_return' => $connection->table('trade_return_drafts')->useWritePdo()
                ->where('return_key', $request->sourceId)
                ->where('warehouse_id', $request->warehouseId)
                ->where('state', OrderApprovalState::Approved->value)
                ->exists(),
            'stock_damage', 'stock_adjustment_out', 'stock_adjustment_in' => $connection->table('stock_adjustment_drafts')->useWritePdo()
                ->where('adjustment_key', $request->sourceId)
                ->where('warehouse_id', $request->warehouseId)
                ->where('state', OrderApprovalState::Approved->value)
                ->exists(),
            default => false,
        };

        if (! $approved) {
            throw new DomainException('Stock posting requires an approved source document in the authorized warehouse.');
        }
    }
}
