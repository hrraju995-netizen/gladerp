<?php

use App\Http\AccountingBookReportController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no reporting permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/day-book', [AccountingBookReportController::class, 'dayBook'])
            ->name('accounting.day-book');

        Route::get('accounting/cash-book', [AccountingBookReportController::class, 'cashBook'])
            ->name('accounting.cash-book');

        Route::get('accounting/comparative-statements', [AccountingBookReportController::class, 'comparativeStatements'])
            ->name('accounting.comparative-statements');
    });
