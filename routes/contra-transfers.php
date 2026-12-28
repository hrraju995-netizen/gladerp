<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\ContraTransferController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no contra transfer permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/contra-transfers', [ContraTransferController::class, 'register'])
            ->name('accounting.contra.register');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('accounting/contra-transfers', [ContraTransferController::class, 'storeDraft'])
            ->name('accounting.contra.store');

        Route::patch('accounting/contra-transfers/{transfer}', [ContraTransferController::class, 'updateDraft'])
            ->whereUuid('transfer')
            ->name('accounting.contra.update');

        Route::post('accounting/contra-transfers/{transfer}/review/{action}', [ContraTransferController::class, 'reviewDraft'])
            ->whereUuid('transfer')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('accounting.contra.review');

        Route::post('accounting/contra-transfers/{transfer}/post', [ContraTransferController::class, 'postTransfer'])
            ->whereUuid('transfer')
            ->name('accounting.contra.post');
    });
