<?php

declare(strict_types=1);

use App\Http\AuthenticationJsonResponse;
use App\Http\UserPermissionController;
use Illuminate\Support\Facades\Route;

/** Inactive: not included by bootstrap/providers. Activation requires Q03 policy verification. */
Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('security/permissions')->name('security.permissions.')->group(function (): void {
        Route::get('workspace', [UserPermissionController::class, 'workspace'])->name('workspace');
        Route::get('/', [UserPermissionController::class, 'index'])->name('index');
        Route::get('{user}', [UserPermissionController::class, 'show'])->whereNumber('user')->name('show');
        Route::post('{user}', [UserPermissionController::class, 'update'])->whereNumber('user')->name('update');
    });
