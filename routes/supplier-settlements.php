<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\JournalVoucherController;
use App\Http\SupplierSettlementController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no posting permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('accounting/supplier-credit-applications/{entry}/{application}/reverse', [SupplierSettlementController::class, 'reverseSupplierApplication'])
            ->whereNumber('entry')->whereUuid('application')->name('purchase.debit-notes.applications.reverse');

        Route::post('accounting/supplier-refunds/{entry}/{refund}/reverse', [SupplierSettlementController::class, 'reverseSupplierRefund'])
            ->whereNumber('entry')->whereUuid('refund')->name('purchase.debit-notes.refunds.reverse');

        Route::post('purchase/supplier-bills/{bill}/debit-notes/{note}/applications', [SupplierSettlementController::class, 'applyDebitNote'])
            ->whereUuid('bill')->whereUuid('note')->name('purchase.debit-notes.apply');

        Route::post('purchase/supplier-bills/{bill}/debit-notes/{note}/refunds', [SupplierSettlementController::class, 'refundDebitNote'])
            ->whereUuid('bill')->whereUuid('note')->name('purchase.debit-notes.refund');

        Route::get('accounting/suppliers/{supplier}/statement', [SupplierSettlementController::class, 'statement'])
            ->whereNumber('supplier')
            ->name('accounting.suppliers.statement');

        Route::get('accounting/accounts/{account}/statement', [SupplierSettlementController::class, 'accountStatement'])
            ->whereNumber('account')
            ->name('accounting.accounts.statement');

        Route::get('accounting/statements', [SupplierSettlementController::class, 'financialStatements'])
            ->name('accounting.statements');

        Route::get('accounting/cash-flow-aging', [JournalVoucherController::class, 'cashFlowAndAging'])
            ->name('accounting.cash-flow-aging');

        Route::get('accounting/journal-drafts', [JournalVoucherController::class, 'workbench'])
            ->name('accounting.journal-drafts.workbench');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('purchase/supplier-bills/{bill}/post', [SupplierSettlementController::class, 'postBill'])
            ->whereUuid('bill')
            ->name('purchase.supplier-bills.post');

        Route::post('purchase/supplier-bills/{bill}/payments', [SupplierSettlementController::class, 'storePaymentDraft'])
            ->whereUuid('bill')
            ->name('purchase.supplier-payments.store');

        Route::patch('purchase/supplier-payments/{payment}', [SupplierSettlementController::class, 'updatePaymentDraft'])
            ->whereUuid('payment')
            ->name('purchase.supplier-payments.update');

        Route::post('purchase/supplier-payments/{payment}/review/{action}', [SupplierSettlementController::class, 'reviewPaymentDraft'])
            ->whereUuid('payment')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('purchase.supplier-payments.review');

        Route::post('purchase/supplier-payments/{payment}/post', [SupplierSettlementController::class, 'postPayment'])
            ->whereUuid('payment')
            ->name('purchase.supplier-payments.post');

        Route::post('accounting/journals/{entry}/reverse', [SupplierSettlementController::class, 'reverseJournalEntry'])
            ->whereNumber('entry')
            ->name('accounting.journals.reverse');

        Route::post('accounting/journal-drafts/{draft}/review/{action}', [JournalVoucherController::class, 'reviewDraft'])
            ->whereNumber('draft')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('accounting.journal-drafts.review');

        Route::post('accounting/journal-drafts/{draft}/post', [JournalVoucherController::class, 'postDraft'])
            ->whereNumber('draft')
            ->name('accounting.journal-drafts.post');

        Route::put('accounting/journals/{entry}/cash-flow', [JournalVoucherController::class, 'allocateCashFlow'])
            ->whereNumber('entry')
            ->name('accounting.journals.cash-flow');
    });
