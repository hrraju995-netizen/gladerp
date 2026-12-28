<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\FinancialOpeningBalanceController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no opening-balance permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/opening-balances', [FinancialOpeningBalanceController::class, 'reconciliation'])
            ->name('accounting.opening-balances.reconciliation');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('accounting/opening-balances', [FinancialOpeningBalanceController::class, 'storeDraft'])
            ->name('accounting.opening-balances.store');

        Route::patch('accounting/opening-balances/{opening}', [FinancialOpeningBalanceController::class, 'updateDraft'])
            ->whereUuid('opening')
            ->name('accounting.opening-balances.update');

        Route::post('accounting/opening-balances/{opening}/review/{action}', [FinancialOpeningBalanceController::class, 'reviewDraft'])
            ->whereUuid('opening')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('accounting.opening-balances.review');

        Route::post('accounting/opening-balances/{opening}/post', [FinancialOpeningBalanceController::class, 'postOpeningBalance'])
            ->whereUuid('opening')
            ->name('accounting.opening-balances.post');
    });
