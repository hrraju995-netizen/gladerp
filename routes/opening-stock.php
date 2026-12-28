<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\OpeningStockController;
use Illuminate\Support\Facades\Route;

/** Deliberately not loaded by bootstrap/providers. No posting endpoint. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('stock/openings/workspace', [OpeningStockController::class, 'workspace'])->name('stock.openings.workspace');

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('stock/openings')->name('stock.openings.')->group(function (): void {
        Route::get('/', [OpeningStockController::class, 'index'])->name('index');
        Route::post('/', [OpeningStockController::class, 'store'])->name('store');
        Route::get('{document}', [OpeningStockController::class, 'show'])->whereNumber('document')->name('show');
        Route::patch('{document}', [OpeningStockController::class, 'update'])->whereNumber('document')->name('update');
        Route::post('{document}/submit', [OpeningStockController::class, 'submit'])->whereNumber('document')->name('submit');
        Route::post('{document}/approve', [OpeningStockController::class, 'approve'])->whereNumber('document')->name('approve');
        Route::post('{document}/return', [OpeningStockController::class, 'returnToDraft'])->whereNumber('document')->name('return');
    });
