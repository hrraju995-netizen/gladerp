<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\LowStockAlertController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no low-stock alert permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('inventory/warehouses/{warehouse}/low-stock-alerts', [LowStockAlertController::class, 'register'])
            ->whereNumber('warehouse')
            ->name('inventory.alerts.register');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::put('inventory/warehouses/{warehouse}/low-stock-thresholds', [LowStockAlertController::class, 'saveThreshold'])
            ->whereNumber('warehouse')
            ->name('inventory.alerts.thresholds.save');

        Route::post('inventory/warehouses/{warehouse}/low-stock-alerts/acknowledge', [LowStockAlertController::class, 'acknowledgeAlert'])
            ->whereNumber('warehouse')
            ->name('inventory.alerts.acknowledge');

        Route::post('inventory/warehouses/{warehouse}/low-stock-alerts/dispatch', [LowStockAlertController::class, 'dispatchAlerts'])
            ->whereNumber('warehouse')
            ->name('inventory.alerts.dispatch');
    });
