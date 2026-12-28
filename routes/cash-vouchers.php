<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\CashVoucherController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no cash voucher permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/cash-vouchers', [CashVoucherController::class, 'register'])
            ->name('accounting.vouchers.register');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('accounting/cash-vouchers', [CashVoucherController::class, 'storeDraft'])
            ->name('accounting.vouchers.store');

        Route::patch('accounting/cash-vouchers/{voucher}', [CashVoucherController::class, 'updateDraft'])
            ->whereUuid('voucher')
            ->name('accounting.vouchers.update');

        Route::post('accounting/cash-vouchers/{voucher}/review/{action}', [CashVoucherController::class, 'reviewDraft'])
            ->whereUuid('voucher')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('accounting.vouchers.review');

        Route::post('accounting/cash-vouchers/{voucher}/post', [CashVoucherController::class, 'postVoucher'])
            ->whereUuid('voucher')
            ->name('accounting.vouchers.post');
    });
