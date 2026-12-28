<?php

declare(strict_types=1);

use App\Http\AuthenticationJsonResponse;
use App\Http\StockValuationController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded until Step 4 route/provider activation. */
Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('inventory/valuation')->name('inventory.valuation.')->group(function (): void {
        Route::get('workspace', [StockValuationController::class, 'workspace'])->name('workspace');
        Route::get('warehouses/{warehouse}', [StockValuationController::class, 'report'])->whereNumber('warehouse')->name('report');
        Route::post('baselines', [StockValuationController::class, 'storeBaseline'])->name('baseline.store');
    });
