<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\FinancialReportExportController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no financial export permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('accounting/reports/{kind}/export', [FinancialReportExportController::class, 'export'])
            ->whereIn('kind', ['trial_balance', 'profit_and_loss', 'balance_sheet', 'day_book'])
            ->name('accounting.reports.export');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/reports/export-audit', [FinancialReportExportController::class, 'auditLog'])
            ->name('accounting.reports.export-audit');
    });
