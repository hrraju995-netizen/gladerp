@extends('layouts.preview')
@section('title', $title)
@section('description', 'একটি warehouse-এর order contents প্রস্তুত ও review করুন।')
@section('workspace-mode', 'Order presentation only')
@section('workspace-footer', 'Unsaved local draft · কোনো stock বা account পরিবর্তন হয় না')
@section('workspace-notice')
<div class="preview-notice"><p><strong>এটি database-free presentation।</strong> শুধু synthetic তথ্য ব্যবহার করুন। Save, submit ও approve নিষ্ক্রিয়। Review শুধু এই tab-এ থাকবে; refresh করলে লেখা হারাবে।</p></div>
@endsection
@section('content')
<x-trade-order-list :kind="$kind" />
<section class="panel product-catalog master-catalog" data-trade-order-preview aria-labelledby="order-entry-title">
    <div class="panel-heading"><h2 id="order-entry-title">{{ $title }} draft</h2><span class="outline-label">NOT SAVED</span></div>
    <p>{{ $kind === 'purchase' ? 'Purchase Order → Goods Receipt → Supplier Bill → Payment' : 'Sales Order → Delivery → Sales Invoice → Customer Receipt' }}</p>
    <p>প্রতিটি document আলাদা। Approval stock বা accounts পরিবর্তন করে না। Partial receipt/delivery অনুমোদিত; ordered quantity অতিক্রম করা যাবে না।</p>
    <p data-order-status role="status" aria-live="polite">JavaScript load হওয়ার পর local entry ব্যবহার করা যাবে।</p>
    <p data-order-error role="alert" hidden></p>
    <fieldset data-order-controls disabled>
        <legend>Order contents — synthetic data only</legend>
        <div class="master-draft-fields">
            <label>{{ $kind === 'purchase' ? 'Supplier' : 'Customer' }} ID <input data-order-party inputmode="numeric" maxlength="19" autocomplete="off" required aria-describedby="order-identity-help"></label>
            <label>Warehouse ID <input data-order-warehouse inputmode="numeric" maxlength="19" autocomplete="off" required aria-describedby="order-identity-help"></label>
        </div>
        <p id="order-identity-help">এখানে directory lookup বা assignment যাচাই হচ্ছে না। বাস্তব ব্যবহারে server active party/product ও warehouse assignment যাচাই করবে।</p>
        <div class="catalog-table-scroll" role="region" aria-label="Order lines" tabindex="0">
            <table><caption>Product quantities — price, tax ও costing নেই</caption><thead><tr><th scope="col">Line</th><th scope="col">Product ID</th><th scope="col">Quantity</th><th scope="col">Action</th></tr></thead><tbody data-order-lines></tbody></table>
        </div>
        <p id="order-quantity-help">Positive quantity: সর্বোচ্চ ১৮ integer ও ৬ decimal digits। প্রতিটি product-এর নিজস্ব stockkeeping unit; বিভিন্ন product-এর quantity একসঙ্গে total করা হয় না।</p>
        <button type="button" data-order-add>Add line</button>
        <button type="button" data-order-review-button>Review local draft</button>
        <button type="button" data-order-clear>Clear local draft</button>
    </fieldset>
    <section data-order-review hidden tabindex="-1" aria-labelledby="order-review-title">
        <h2 id="order-review-title">Unsaved draft review</h2>
        <p>তথ্য server-এ পাঠানো হয়নি। এটি approval বা document number-এর প্রমাণ নয়।</p>
        <dl><dt>{{ $kind === 'purchase' ? 'Supplier' : 'Customer' }} ID</dt><dd data-review-party></dd><dt>Warehouse ID</dt><dd data-review-warehouse></dd></dl>
        <ol data-review-lines></ol>
    </section>
    <section aria-label="Server workflow unavailable">
        <h2>Server workflow — not active</h2>
        <p>Draft → Submitted → Approved। Creator, latest editor ও submitter নিজে approve করতে পারবে না। Backend verification ও permission approval বাকি।</p>
        <button type="button" disabled>Save draft — unavailable</button>
        <button type="button" disabled>Submit — unavailable</button>
        <button type="button" disabled>Approve — unavailable</button>
        <p>Pricing, tax, costing ও {{ $kind === 'purchase' ? 'receipt posting' : 'payment-based delivery eligibility' }} আলাদাভাবে নির্ধারণ করতে হবে।</p>
    </section>
</section>
@endsection
