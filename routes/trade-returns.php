<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\TradeReturnController;
use Illuminate\Support\Facades\Route;

/** Browser reports and corrections share the authenticated ERP session. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('purchase/orders/{order}/receipts/{receipt}/returns', [TradeReturnController::class, 'purchaseReport'])
            ->whereUuid('order')
            ->whereUuid('receipt')
            ->name('purchase.returns.report');

        Route::get('sales/orders/{order}/deliveries/{delivery}/returns', [TradeReturnController::class, 'salesReport'])
            ->whereUuid('order')
            ->whereUuid('delivery')
            ->name('sales.returns.report');

        Route::post('purchase/returns/{return}/reverse', [TradeReturnController::class, 'reversePurchaseReturn'])
            ->whereUuid('return')->name('purchase.returns.reverse');

        Route::post('sales/returns/{return}/reverse', [TradeReturnController::class, 'reverseSalesReturn'])
            ->whereUuid('return')->name('sales.returns.reverse');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('purchase/orders/{order}/receipts/{receipt}/returns', [TradeReturnController::class, 'storePurchaseReturnDraft'])
            ->whereUuid('order')
            ->whereUuid('receipt')
            ->name('purchase.returns.store');

        Route::patch('purchase/returns/{return}', [TradeReturnController::class, 'updatePurchaseReturnDraft'])
            ->whereUuid('return')
            ->name('purchase.returns.update');

        Route::post('purchase/returns/{return}/review/{action}', [TradeReturnController::class, 'reviewPurchaseReturnDraft'])
            ->whereUuid('return')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('purchase.returns.review');

        Route::post('purchase/returns/{return}/post', [TradeReturnController::class, 'postPurchaseReturn'])
            ->whereUuid('return')
            ->name('purchase.returns.post');

        Route::post('sales/orders/{order}/deliveries/{delivery}/returns', [TradeReturnController::class, 'storeSalesReturnDraft'])
            ->whereUuid('order')
            ->whereUuid('delivery')
            ->name('sales.returns.store');

        Route::patch('sales/returns/{return}', [TradeReturnController::class, 'updateSalesReturnDraft'])
            ->whereUuid('return')
            ->name('sales.returns.update');

        Route::post('sales/returns/{return}/review/{action}', [TradeReturnController::class, 'reviewSalesReturnDraft'])
            ->whereUuid('return')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('sales.returns.review');

        Route::post('sales/returns/{return}/post', [TradeReturnController::class, 'postSalesReturn'])
            ->whereUuid('return')
            ->name('sales.returns.post');
    });
