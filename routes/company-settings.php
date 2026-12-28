<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\CompanySettingsController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no settings permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('settings/company', [CompanySettingsController::class, 'show'])
            ->name('settings.company.show');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('settings/company', [CompanySettingsController::class, 'initialize'])
            ->name('settings.company.initialize');

        Route::patch('settings/company', [CompanySettingsController::class, 'update'])
            ->name('settings.company.update');
    });
