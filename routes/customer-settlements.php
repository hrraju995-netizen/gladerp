<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\CustomerSettlementController;
use App\Http\SupplierSettlementController;
use Illuminate\Support\Facades\Route;

/** Inactive: not loaded by bootstrap or providers; no posting permissions are granted. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::get('accounting/customers/{customer}/statement', [CustomerSettlementController::class, 'statement'])
            ->whereNumber('customer')
            ->name('accounting.customers.statement');

        Route::post('sales/invoices/{invoice}/credit-notes/{note}/applications', [CustomerSettlementController::class, 'applyCreditNote'])
            ->whereUuid('invoice')->whereUuid('note')->name('sales.credit-notes.apply');

        Route::post('sales/invoices/{invoice}/credit-notes/{note}/refunds', [CustomerSettlementController::class, 'refundCreditNote'])
            ->whereUuid('invoice')->whereUuid('note')->name('sales.credit-notes.refund');

        Route::post('accounting/credit-applications/{entry}/{application}/reverse', [SupplierSettlementController::class, 'reverseCreditApplication'])
            ->whereNumber('entry')->whereUuid('application')->name('sales.credit-notes.applications.reverse');

        Route::post('accounting/customer-refunds/{entry}/{refund}/reverse', [SupplierSettlementController::class, 'reverseJournalEntry'])
            ->whereNumber('entry')->whereUuid('refund')->name('sales.credit-notes.refunds.reverse');

        Route::get('accounting/receivable-aging', [CustomerSettlementController::class, 'receivableAging'])
            ->name('accounting.receivable-aging');
    });

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->group(function (): void {
        Route::post('sales/orders/{order}/deliveries/{delivery}/invoices', [CustomerSettlementController::class, 'storeInvoiceDraft'])
            ->whereUuid('order')
            ->whereUuid('delivery')
            ->name('sales.invoices.store');

        Route::patch('sales/invoices/{invoice}', [CustomerSettlementController::class, 'updateInvoiceDraft'])
            ->whereUuid('invoice')
            ->name('sales.invoices.update');

        Route::post('sales/invoices/{invoice}/review/{action}', [CustomerSettlementController::class, 'reviewInvoiceDraft'])
            ->whereUuid('invoice')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('sales.invoices.review');

        Route::post('sales/invoices/{invoice}/receivable', [CustomerSettlementController::class, 'determineReceivable'])
            ->whereUuid('invoice')
            ->name('sales.invoices.receivable');

        Route::post('sales/invoices/{invoice}/post', [CustomerSettlementController::class, 'postInvoice'])
            ->whereUuid('invoice')
            ->name('sales.invoices.post');

        Route::post('sales/invoices/{invoice}/receipts', [CustomerSettlementController::class, 'storeReceiptDraft'])
            ->whereUuid('invoice')
            ->name('sales.customer-receipts.store');

        Route::patch('sales/customer-receipts/{receipt}', [CustomerSettlementController::class, 'updateReceiptDraft'])
            ->whereUuid('receipt')
            ->name('sales.customer-receipts.update');

        Route::post('sales/customer-receipts/{receipt}/review/{action}', [CustomerSettlementController::class, 'reviewReceiptDraft'])
            ->whereUuid('receipt')
            ->whereIn('action', ['submit', 'approve', 'return'])
            ->name('sales.customer-receipts.review');

        Route::post('sales/customer-receipts/{receipt}/post', [CustomerSettlementController::class, 'postReceipt'])
            ->whereUuid('receipt')
            ->name('sales.customer-receipts.post');
    });
