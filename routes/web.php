<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/locale/{locale}', function (Request $request, string $locale) {
    if ($request->hasSession()) {
        $request->session()->put('ui_locale', $locale);
    }
    $cookie = cookie('glad_erp_locale', $locale, 60 * 24 * 365, '/', null, false, false, false, 'lax');
    $referer = $request->headers->get('referer');
    $target = is_string($referer) && str_starts_with($referer, $request->getSchemeAndHttpHost())
        ? $referer
        : (Route::has('erp.login') ? route('erp.login') : '/');

    return redirect($target)->withCookie($cookie);
})->whereIn('locale', ['en', 'bn'])->name('erp.locale.switch');

Route::view('/', 'foundation')->name('preview.dashboard');
Route::view('/preview/products', 'preview.products')->name('preview.products');
Route::view('/preview/warehouses', 'preview.warehouses')->name('preview.warehouses');
Route::view('/preview/stock-history', 'preview.stock-history')->name('preview.stock-history');

foreach (['purchase' => 'Purchase Order', 'sales' => 'Sales Order'] as $kind => $title) {
    Route::view('/preview/orders/'.$kind, 'preview.trade-order', ['kind' => $kind, 'title' => $title])
        ->name('preview.orders.'.$kind);
}

foreach ([
    'products' => [
        'title' => 'Product draft', 'description' => 'পণ্যের পরিচয় ও একটি stockkeeping unit প্রস্তুত করুন।',
        'fields' => [
            ['key' => 'code', 'label' => 'Product code', 'required' => true, 'hint' => 'Company-wide case-insensitive uniqueness database integration-এর সময় যাচাই হবে।'],
            ['key' => 'name', 'label' => 'Product name', 'required' => true, 'hint' => 'একাধিক product-এর একই নাম থাকতে পারে।'],
            ['key' => 'unit', 'label' => 'Stockkeeping unit', 'required' => true, 'hint' => 'একটি unit লিখুন; carton/pack conversion অনুমান করা হবে না।'],
        ],
        'notes' => ['Code deactivate করলেও অন্য product-এর জন্য পুনর্ব্যবহার করা যাবে না।', 'Category ও brand optional; প্রতিটির সর্বোচ্চ একটি। এই preview-তে selection নেই।', 'এই draft stock, opening quantity বা cost তৈরি করে না।'],
    ],
    'warehouses' => [
        'title' => 'Warehouse draft', 'description' => 'গুদামের পরিচয় প্রস্তুত করার প্রস্তাবিত entry screen।',
        'fields' => [
            ['key' => 'code', 'label' => 'Warehouse code', 'required' => true, 'hint' => 'Code তৈরি করার সময় দিতে হবে; পরে বদলানো বা পুনর্ব্যবহার করা যাবে না।'],
            ['key' => 'name', 'label' => 'Warehouse name', 'required' => true, 'hint' => 'গুদামের নাম প্রয়োজন।'],
            ['key' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'hint' => 'ঐচ্ছিক; বাস্তব তথ্য নয়।'],
            ['key' => 'address', 'label' => 'Address', 'hint' => 'ঐচ্ছিক; বাস্তব তথ্য নয়।'],
        ],
        'notes' => ['এই screen কোনো user-কে warehouse assignment বা permission দেয় না।', 'Assignment পরিবর্তন কেবল অনুমোদিত administrator করবে।', 'Opening stock ও transfers আলাদা workflow।'],
    ],
    'customers' => [
        'title' => 'Customer draft', 'description' => 'Customer directory-এর প্রস্তাবিত পরিচয় ও যোগাযোগের screen।',
        'fields' => [
            ['key' => 'code', 'label' => 'Customer code', 'required' => true, 'hint' => 'Code তৈরি করার সময় দিন; পরে বদলানো বা পুনর্ব্যবহার করা যাবে না।'],
            ['key' => 'name', 'label' => 'Customer name', 'required' => true, 'hint' => 'Synthetic নাম দিন।'],
            ['key' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'hint' => 'প্রস্তাবিত optional field; বাস্তব ব্যক্তিগত তথ্য নয়।'],
            ['key' => 'address', 'label' => 'Address', 'hint' => 'ঐচ্ছিক; বাস্তব ব্যক্তিগত তথ্য নয়।'],
        ],
        'notes' => ['Previous due বা opening balance এই screen থেকে তৈরি হবে না।', 'Customer ও supplier আলাদা record; credit limit ও payment terms সিদ্ধান্ত বাকি।', 'Sales ও receipts account ledger-এর মাধ্যমে সংযুক্ত হবে।'],
    ],
    'suppliers' => [
        'title' => 'Supplier draft', 'description' => 'Supplier directory-এর প্রস্তাবিত পরিচয় ও যোগাযোগের screen।',
        'fields' => [
            ['key' => 'code', 'label' => 'Supplier code', 'required' => true, 'hint' => 'Code তৈরি করার সময় দিন; পরে বদলানো বা পুনর্ব্যবহার করা যাবে না।'],
            ['key' => 'name', 'label' => 'Supplier name', 'required' => true, 'hint' => 'Synthetic নাম দিন।'],
            ['key' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'hint' => 'প্রস্তাবিত optional field; বাস্তব ব্যক্তিগত তথ্য নয়।'],
            ['key' => 'address', 'label' => 'Address', 'hint' => 'ঐচ্ছিক; বাস্তব ব্যক্তিগত তথ্য নয়।'],
        ],
        'notes' => ['Supplier opening due ও purchase invoice আলাদা workflow।', 'Tax identifiers, payment terms এবং duplicate matching সিদ্ধান্ত বাকি।', 'এই screen কোনো purchase, payment বা ledger entry তৈরি করে না।'],
    ],
] as $kind => $presentation) {
    Route::view('/preview/master-data/'.$kind, 'preview.master-data', ['kind' => $kind, ...$presentation])
        ->name('preview.master.'.$kind);
}

foreach ([
    'login' => ['screen' => 'login', 'state' => 'default', 'title' => 'Login'],
    'login-invalid' => ['screen' => 'login', 'state' => 'invalid', 'title' => 'Invalid credentials'],
    'login-success' => ['screen' => 'result', 'state' => 'success', 'title' => 'Successful login — demonstration'],
    'forgot-password' => ['screen' => 'recovery', 'state' => 'default', 'title' => 'Forgot password'],
    'recovery-requested' => ['screen' => 'result', 'state' => 'recovery', 'title' => 'Recovery request — demonstration'],
    'reset-password' => ['screen' => 'reset', 'state' => 'default', 'title' => 'Reset password'],
    'inactive-account' => ['screen' => 'result', 'state' => 'inactive', 'title' => 'Inactive account'],
    'disabled-account' => ['screen' => 'result', 'state' => 'disabled', 'title' => 'Disabled account'],
    'forbidden' => ['screen' => 'result', 'state' => 'forbidden', 'title' => 'Access denied'],
    'module-denied' => ['screen' => 'result', 'state' => 'module', 'title' => 'Module access denied'],
    'warehouse-denied' => ['screen' => 'result', 'state' => 'warehouse', 'title' => 'Warehouse access denied'],
    'mfa-setup' => ['screen' => 'mfa-setup', 'state' => 'default', 'title' => 'Set up two-step verification'],
    'mfa-confirm' => ['screen' => 'mfa-confirm', 'state' => 'default', 'title' => 'Confirm authenticator setup'],
    'mfa-challenge' => ['screen' => 'mfa-challenge', 'state' => 'default', 'title' => 'Verify your sign-in'],
    'mfa-recovery' => ['screen' => 'mfa-recovery', 'state' => 'default', 'title' => 'Use a recovery code'],
    'mfa-codes' => ['screen' => 'mfa-codes', 'state' => 'default', 'title' => 'Keep recovery codes safe'],
    'mfa-expired' => ['screen' => 'mfa-expired', 'state' => 'default', 'title' => 'Sign-in challenge expired'],
] as $previewPath => $presentation) {
    Route::view('/preview/auth/'.$previewPath, 'preview.authentication', $presentation)
        ->name('preview.auth.'.$previewPath);
}
