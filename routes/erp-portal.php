<?php

declare(strict_types=1);

use App\Http\ErpPortalController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web'])->group(function (): void {
    Route::get('login', [ErpPortalController::class, 'login'])->name('erp.login');
    Route::get('invitation/{user}', [ErpPortalController::class, 'showInvitation'])->whereNumber('user')->name('erp.invitation.show');
    Route::post('invitation/{user}', [ErpPortalController::class, 'activateInvitation'])->whereNumber('user')->name('erp.invitation.activate');
});

Route::middleware(['web', 'auth:web', 'account.active'])->group(function (): void {
    Route::get('mfa', [ErpPortalController::class, 'mfa'])->name('erp.mfa');
});

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])->group(function (): void {
    Route::get('app', [ErpPortalController::class, 'hub'])->name('erp.hub');
});
