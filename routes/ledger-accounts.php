<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\JournalDraftReviewController;
use App\Http\LedgerAccountController;
use Illuminate\Support\Facades\Route;

/** Inactive until accounting permissions and runtime integration are approved. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('accounting/journals/workspace', [JournalDraftReviewController::class, 'workspace'])
    ->name('accounting.journals.workspace');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('accounting/journals/drafts/saved', [JournalDraftReviewController::class, 'savedDraft'])
    ->name('accounting.journals.drafts.saved');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('accounting/journals/drafts', [JournalDraftReviewController::class, 'savedDrafts'])
    ->name('accounting.journals.drafts.index');

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->post('accounting/journals/review', JournalDraftReviewController::class)->name('accounting.journals.review');

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->post('accounting/journals/drafts', [JournalDraftReviewController::class, 'store'])->name('accounting.journals.drafts.store');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('accounting/accounts/workspace')->name('accounting.accounts.')->group(function (): void {
        Route::get('/', [LedgerAccountController::class, 'workspace'])->name('workspace');
        Route::post('/', [LedgerAccountController::class, 'createFromWorkspace'])->name('workspace.create');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('accounting/accounts')->name('accounting.accounts.')->group(function (): void {
        Route::get('/', [LedgerAccountController::class, 'index'])->name('index');
        Route::post('/', [LedgerAccountController::class, 'store'])->name('store');
    });
