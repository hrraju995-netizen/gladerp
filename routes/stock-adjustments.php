<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\StockAdjustmentController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no posting permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('inventory/warehouses/{warehouse}/adjustments', [StockAdjustmentController::class, 'register'])
            ->whereNumber('warehouse')
            ->name('inventory.adjustments.register');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('inventory/adjustments', [StockAdjustmentController::class, 'storeDraft'])
            ->name('inventory.adjustments.store');

        Route::patch('inventory/adjustments/{adjustment}', [StockAdjustmentController::class, 'updateDraft'])
            ->whereUuid('adjustment')
            ->name('inventory.adjustments.update');

        Route::post('inventory/adjustments/{adjustment}/review/{action}', [StockAdjustmentController::class, 'reviewDraft'])
            ->whereUuid('adjustment')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('inventory.adjustments.review');

        Route::post('inventory/adjustments/{adjustment}/post', [StockAdjustmentController::class, 'postAdjustment'])
            ->whereUuid('adjustment')
            ->name('inventory.adjustments.post');
    });
