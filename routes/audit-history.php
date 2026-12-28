<?php

use App\Http\AuditHistoryController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; read-only Q30 audit viewing only. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('audit/history/{stream}', [AuditHistoryController::class, 'stream'])
            ->name('audit.history.stream');
    });
