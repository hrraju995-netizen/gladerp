<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\TradeOrderController;
use Illuminate\Support\Facades\Route;

/** Not loaded by bootstrap/providers. No posting, approved-order reopening or permission grants. */
Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('trade/{kind}/orders')->where(['kind' => 'purchase|sales'])->name('trade.orders.')->group(function (): void {
        Route::get('/', [TradeOrderController::class, 'index'])->name('index');
        Route::get('workspace', [TradeOrderController::class, 'workspace'])->name('workspace');
        Route::post('/', [TradeOrderController::class, 'store'])->name('store');
        Route::get('{document}', [TradeOrderController::class, 'show'])->whereUuid('document')->name('show');
        Route::patch('{document}', [TradeOrderController::class, 'update'])->whereUuid('document')->name('update');
        Route::post('{document}/submit', [TradeOrderController::class, 'submit'])->whereUuid('document')->name('submit');
        Route::post('{document}/approve', [TradeOrderController::class, 'approve'])->whereUuid('document')->name('approve');
        Route::post('{document}/return', [TradeOrderController::class, 'returnToDraft'])->whereUuid('document')->name('return');
    });
