<?php

use App\Http\AuthenticationJsonResponse;
use App\Http\CustomerExcelImportController;
use App\Http\MasterDataController;
use App\Http\ProductCatalogController;
use App\Http\WarehouseAssignmentController;
use App\MasterDataKind;
use Illuminate\Support\Facades\Route;

/** Not included by bootstrap or providers. Integration/permission review required. */
Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('catalog/customers/import', [CustomerExcelImportController::class, 'workspace'])
    ->name('catalog.customers.import.workspace');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('catalog/customers/import/template', [CustomerExcelImportController::class, 'template'])
    ->name('catalog.customers.import.template');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('catalog/customers/import/template.xlsx', [CustomerExcelImportController::class, 'templateXlsx'])
    ->name('catalog.customers.import.template-xlsx');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('catalog/customers/export', [CustomerExcelImportController::class, 'export'])
    ->name('catalog.customers.export');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('catalog/products/workspace', [ProductCatalogController::class, 'workspace'])
    ->name('catalog.products.workspace');

Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
    ->get('catalog/warehouse-assignments/workspace', [WarehouseAssignmentController::class, 'workspace'])
    ->name('catalog.warehouse-assignments.workspace');

foreach (MasterDataKind::cases() as $kind) {
    Route::middleware(['web', 'auth:web', 'account.active', 'auth.mfa'])
        ->get('catalog/'.$kind->value.'/workspace', [MasterDataController::class, 'workspace'])
        ->defaults('masterKind', $kind->value)->name('catalog.'.$kind->value.'.workspace');
}

Route::middleware([AuthenticationJsonResponse::class, 'web', 'auth:web', 'account.active', 'auth.mfa'])
    ->prefix('catalog')->name('catalog.')->group(function (): void {
        Route::get('warehouse-assignments/users', [WarehouseAssignmentController::class, 'users'])
            ->name('warehouse-assignments.users');
        Route::get('warehouse-assignments/warehouses', [WarehouseAssignmentController::class, 'warehouses'])
            ->name('warehouse-assignments.warehouses');
        Route::get('warehouse-assignments/users/{user}', [WarehouseAssignmentController::class, 'show'])
            ->whereNumber('user')->name('warehouse-assignments.show');
        Route::put('warehouse-assignments/users/{user}', [WarehouseAssignmentController::class, 'replace'])
            ->whereNumber('user')->name('warehouse-assignments.replace');
        Route::post('customers/import/preview', [CustomerExcelImportController::class, 'preview'])
            ->name('customers.import.preview');
        Route::post('customers/import/execute', [CustomerExcelImportController::class, 'execute'])
            ->name('customers.import.execute');
        foreach (MasterDataKind::cases() as $kind) {
            Route::get($kind->value, [MasterDataController::class, 'index'])->defaults('masterKind', $kind->value)->name($kind->value.'.index');
            Route::post($kind->value, [MasterDataController::class, 'store'])->defaults('masterKind', $kind->value)->name($kind->value.'.store');
            Route::patch($kind->value.'/{record}', [MasterDataController::class, 'update'])->whereNumber('record')->defaults('masterKind', $kind->value)->name($kind->value.'.update');
            Route::post($kind->value.'/{record}/deactivate', [MasterDataController::class, 'deactivate'])->whereNumber('record')->defaults('masterKind', $kind->value)->name($kind->value.'.deactivate');
        }
        Route::get('products', [ProductCatalogController::class, 'index'])->name('products.index');
        Route::post('products', [ProductCatalogController::class, 'store'])->name('products.store');
        Route::post('products/{product}/deactivate', [ProductCatalogController::class, 'deactivate'])
            ->whereNumber('product')->name('products.deactivate');
        Route::get('products/{product}', [ProductCatalogController::class, 'show'])
            ->whereNumber('product')->name('products.show');
        Route::patch('products/{product}', [ProductCatalogController::class, 'updateName'])
            ->whereNumber('product')->name('products.update-name');
    });
