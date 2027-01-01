<?php

declare(strict_types=1);

use App\Http\AuthenticationJsonResponse;
use App\Http\CommercialSettlementController;
use Illuminate\Support\Facades\Route;

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('commercial/settlements')->name('commercial.settlements.')->group(function (): void {
        Route::get('workspace', [CommercialSettlementController::class, 'workspace'])->name('workspace');
        Route::get('bills/corrected', [CommercialSettlementController::class, 'reviewCorrectedBill'])->name('bills.corrected');
        Route::post('bills/{bill}/reverse-corrected', [CommercialSettlementController::class, 'reverseCorrectedBill'])->whereUuid('bill')->name('bills.reverse-corrected');
        Route::post('bills/{bill}/post-corrected', [CommercialSettlementController::class, 'postCorrectedBill'])->whereUuid('bill')->name('bills.post-corrected');
        Route::post('bills/{bill}/charges', [CommercialSettlementController::class, 'determineSupplierBillCharges'])->name('bills.charges');
        Route::post('bills/{bill}/post-itemized', [CommercialSettlementController::class, 'postItemizedSupplierBill'])->name('bills.post-itemized');
        Route::post('invoices/{invoice}/charges', [CommercialSettlementController::class, 'determineSalesInvoiceCharges'])->name('invoices.charges');
        Route::post('invoices/{invoice}/post-itemized', [CommercialSettlementController::class, 'postItemizedSalesInvoice'])->name('invoices.post-itemized');
        Route::post('orders/{order}/delivery-rule', [CommercialSettlementController::class, 'storeDeliveryPaymentRule'])->name('delivery-rules.store');
        Route::post('orders/{order}/advances', [CommercialSettlementController::class, 'recordAdvance'])->name('advances.store');
        Route::post('deliveries/{delivery}/eligibility-override', [CommercialSettlementController::class, 'storeDeliveryOverride'])->name('delivery-overrides.store');
        Route::get('orders/{order}/deliveries/{delivery}/eligibility', [CommercialSettlementController::class, 'evaluateDeliveryEligibility'])->name('delivery-eligibility.evaluate');
    });
