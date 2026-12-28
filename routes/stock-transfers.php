<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\StockTransferController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no posting permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('inventory/warehouses/{warehouse}/stock-ledger', [StockTransferController::class, 'warehouseStockLedger'])
            ->whereNumber('warehouse')
            ->name('inventory.stock-ledger.show');

        Route::get('inventory/warehouses/{warehouse}/transfers/in-transit', [StockTransferController::class, 'inTransitReport'])
            ->whereNumber('warehouse')
            ->name('inventory.transfers.in-transit');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('inventory/transfers', [StockTransferController::class, 'storeTransferDraft'])
            ->name('inventory.transfers.store');

        Route::patch('inventory/transfers/{transfer}', [StockTransferController::class, 'updateTransferDraft'])
            ->whereUuid('transfer')
            ->name('inventory.transfers.update');

        Route::post('inventory/transfers/{transfer}/review/{action}', [StockTransferController::class, 'reviewTransferDraft'])
            ->whereUuid('transfer')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('inventory.transfers.review');

        Route::post('inventory/transfers/{transfer}/dispatch', [StockTransferController::class, 'postTransferDispatch'])
            ->whereUuid('transfer')
            ->name('inventory.transfers.dispatch-post');

        Route::post('inventory/transfers/{transfer}/receipts', [StockTransferController::class, 'storeReceiptDraft'])
            ->whereUuid('transfer')
            ->name('inventory.transfers.receipts.store');

        Route::patch('inventory/transfer-receipts/{receipt}', [StockTransferController::class, 'updateReceiptDraft'])
            ->whereUuid('receipt')
            ->name('inventory.transfers.receipts.update');

        Route::post('inventory/transfer-receipts/{receipt}/review/{action}', [StockTransferController::class, 'reviewReceiptDraft'])
            ->whereUuid('receipt')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('inventory.transfers.receipts.review');

        Route::post('inventory/transfer-receipts/{receipt}/post', [StockTransferController::class, 'postTransferReceipt'])
            ->whereUuid('receipt')
            ->name('inventory.transfers.receipts.post');
    });
