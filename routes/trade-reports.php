<?php

use App\Http\TradeRegisterReportController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no reporting or export permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('purchase/warehouses/{warehouse}/register', [TradeRegisterReportController::class, 'purchaseRegister'])
            ->whereNumber('warehouse')
            ->name('purchase.reports.register');

        Route::get('purchase/warehouses/{warehouse}/register/export', [TradeRegisterReportController::class, 'exportPurchaseRegister'])
            ->whereNumber('warehouse')
            ->name('purchase.reports.register.export');

        Route::get('sales/warehouses/{warehouse}/register', [TradeRegisterReportController::class, 'salesRegister'])
            ->whereNumber('warehouse')
            ->name('sales.reports.register');

        Route::get('sales/warehouses/{warehouse}/register/export', [TradeRegisterReportController::class, 'exportSalesRegister'])
            ->whereNumber('warehouse')
            ->name('sales.reports.register.export');
    });
