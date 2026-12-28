<?php

use App\Http\BeginSignInController;
use App\Http\ClearFailedMfaChallenge;
use App\Http\CompleteMfaChallengeController;
use App\Http\EndSignInController;
use App\Http\MfaEnrollmentController;
use Illuminate\Support\Facades\Route;

/** Loaded only by the currently unregistered AuthenticationServiceProvider. */
Route::middleware(['guest:web', 'throttle:shade-login'])->group(function (): void {
    Route::post('sign-in', BeginSignInController::class)->name('sign-in');
    Route::post('mfa/enrollment', [MfaEnrollmentController::class, 'begin'])->name('mfa.enrollment');
    Route::post('mfa/enrollment/details', [MfaEnrollmentController::class, 'details'])->name('mfa.enrollment.details');
    Route::post('mfa/enrollment/confirm', [MfaEnrollmentController::class, 'confirm'])->name('mfa.enrollment.confirm');
});

Route::post('mfa/challenge', CompleteMfaChallengeController::class)
    ->middleware(['guest:web', ClearFailedMfaChallenge::class, 'throttle:shade-two-factor'])
    ->name('mfa.challenge');

Route::post('sign-out', EndSignInController::class)->name('sign-out');
