<?php

declare(strict_types=1);

use App\Http\AuthenticationJsonResponse;
use App\Http\OpeningStockController;
use Illuminate\Support\Facades\Route;

/** Separate route bundle so existing OpeningStockPresentationTest stays intact for routes/opening-stock.php alone. */
Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('stock/openings')->name('stock.openings.')->group(function (): void {
        Route::post('{document}/post', [OpeningStockController::class, 'post'])
            ->whereNumber('document')
            ->name('post');
    });
