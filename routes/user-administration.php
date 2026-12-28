<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\UserAdministrationController;
use Illuminate\Support\Facades\Route;

/** Inactive: not included by bootstrap/providers. No public registration or delivery activation. */
Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('security/users')->name('security.users.')->group(function (): void {
        Route::get('workspace', [UserAdministrationController::class, 'workspace'])->name('workspace');
        Route::get('/', [UserAdministrationController::class, 'index'])->name('index');
        Route::post('search', [UserAdministrationController::class, 'search'])->name('search');
        Route::post('/', [UserAdministrationController::class, 'store'])->name('store');
        Route::post('{user}/disable', [UserAdministrationController::class, 'disable'])->whereNumber('user')->name('disable');
        Route::post('{user}/reactivate', [UserAdministrationController::class, 'reactivate'])->whereNumber('user')->name('reactivate');
        Route::post('{user}/invitation', [UserAdministrationController::class, 'invite'])->whereNumber('user')->name('invite');
    });
