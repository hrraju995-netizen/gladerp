<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\FiscalPeriodLockController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no period-lock permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/fiscal-period-locks', [FiscalPeriodLockController::class, 'register'])
            ->name('accounting.period-locks.register');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('accounting/fiscal-period-locks', [FiscalPeriodLockController::class, 'storeRequest'])
            ->name('accounting.period-locks.store');

        Route::patch('accounting/fiscal-period-locks/{lockRequest}', [FiscalPeriodLockController::class, 'updateRequest'])
            ->whereUuid('lockRequest')
            ->name('accounting.period-locks.update');

        Route::post('accounting/fiscal-period-locks/{lockRequest}/review/{action}', [FiscalPeriodLockController::class, 'reviewRequest'])
            ->whereUuid('lockRequest')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('accounting.period-locks.review');

        Route::post('accounting/fiscal-period-locks/{lockRequest}/execute', [FiscalPeriodLockController::class, 'executeRequest'])
            ->whereUuid('lockRequest')
            ->name('accounting.period-locks.execute');
    });
