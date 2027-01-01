<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\TradeFulfilmentDraftController;
use Illuminate\Support\Facades\Route;

Route::post('purchase/orders/{order}/receipts/{receipt}/reverse', [TradeFulfilmentDraftController::class, 'reverseReceipt'])
    ->middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->whereUuid('order')->whereUuid('receipt')->name('purchase.receipts.reverse');

Route::post('sales/orders/{order}/deliveries/{delivery}/reverse', [TradeFulfilmentDraftController::class, 'reverseDelivery'])
    ->middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->whereUuid('order')->whereUuid('delivery')->name('sales.deliveries.reverse');

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('trade/{kind}/orders/{order}/fulfilment-drafts')
    ->where(['kind' => 'purchase|sales'])->whereUuid('order')->name('trade.fulfilment-drafts.')
    ->group(function (): void {
        Route::get('/', [TradeFulfilmentDraftController::class, 'index'])->name('index');
        Route::get('workspace', [TradeFulfilmentDraftController::class, 'workspace'])->name('workspace');
        Route::get('{receipt}/replacements', [TradeFulfilmentDraftController::class, 'receiptReplacements'])
            ->where('kind', 'purchase')->whereUuid('receipt')->name('receipt-replacements');
        Route::get('supplier-bill-selection', [TradeFulfilmentDraftController::class, 'billSelection'])
            ->where('kind', 'purchase')->name('bill-selection');
        Route::post('supplier-bill-drafts', [TradeFulfilmentDraftController::class, 'saveReviewedBill'])
            ->where('kind', 'purchase')->name('bill-draft-store');
        Route::get('supplier-bill-drafts', [TradeFulfilmentDraftController::class, 'savedBillDrafts'])
            ->where('kind', 'purchase')->name('bill-draft-list');
        Route::get('supplier-bill-drafts/saved', [TradeFulfilmentDraftController::class, 'savedBillDraft'])
            ->where('kind', 'purchase')->name('bill-draft-saved');
        Route::post('supplier-bill-drafts/{bill}/invoice-reference', [TradeFulfilmentDraftController::class, 'recordSupplierInvoice'])
            ->where('kind', 'purchase')->whereUuid('bill')->name('bill-invoice-reference');
        Route::match(['get', 'post'], 'supplier-bill-drafts/{bill}/review/{action}', [TradeFulfilmentDraftController::class, 'reviewSupplierBill'])
            ->where('kind', 'purchase')->whereUuid('bill')->whereIn('action', ['submit', 'approve'])->name('bill-review');
        Route::post('supplier-bill-drafts/{bill}/payable', [TradeFulfilmentDraftController::class, 'determineSupplierBillPayable'])
            ->where('kind', 'purchase')->whereUuid('bill')->name('bill-payable');
        Route::get('delivery-balances', [TradeFulfilmentDraftController::class, 'deliveryBalances'])
            ->where('kind', 'sales')->name('delivery-balances');
        Route::get('{draft}/delivery-balances', [TradeFulfilmentDraftController::class, 'deliveryBalances'])
            ->where('kind', 'sales')->whereUuid('draft')->name('draft-delivery-balances');
        Route::post('/', [TradeFulfilmentDraftController::class, 'store'])->name('store');
        Route::get('{draft}', [TradeFulfilmentDraftController::class, 'show'])->whereUuid('draft')->name('show');
        Route::get('{draft}/bill-availability', [TradeFulfilmentDraftController::class, 'billAvailability'])
            ->where('kind', 'purchase')->whereUuid('draft')->name('bill-availability');
        Route::get('{draft}/supplier-bill', [TradeFulfilmentDraftController::class, 'billWorkspace'])
            ->where('kind', 'purchase')->whereUuid('draft')->name('bill-workspace');
        Route::post('{draft}/supplier-bill', [TradeFulfilmentDraftController::class, 'storeBillAllocation'])
            ->where('kind', 'purchase')->whereUuid('draft')->name('bill-store');
        Route::get('{draft}/supplier-bill/saved', [TradeFulfilmentDraftController::class, 'savedBillAllocation'])
            ->where('kind', 'purchase')->whereUuid('draft')->name('bill-saved');
        Route::get('{draft}/supplier-bill/allocations', [TradeFulfilmentDraftController::class, 'billAllocations'])
            ->where('kind', 'purchase')->whereUuid('draft')->name('bill-list');
        Route::post('{draft}/post', [TradeFulfilmentDraftController::class, 'post'])
            ->whereUuid('draft')->name('post');
        Route::post('{draft}/{action}', [TradeFulfilmentDraftController::class, 'review'])
            ->whereUuid('draft')->whereIn('action', ['submit', 'approve', 'return'])->name('review');
        Route::patch('{draft}', [TradeFulfilmentDraftController::class, 'update'])->whereUuid('draft')->name('update');
    });
