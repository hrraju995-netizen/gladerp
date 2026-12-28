<?php

use App\Http\ManagementDashboardController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no dashboard or reporting permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('dashboard/warehouses/{warehouse}', [ManagementDashboardController::class, 'show'])
            ->whereNumber('warehouse')
            ->name('dashboard.warehouse');
    });
