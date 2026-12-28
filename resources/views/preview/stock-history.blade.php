@extends('layouts.preview')
@section('title', 'Stock History')
@section('description', 'স্টক পরিবর্তন ও সংশ্লিষ্ট তথ্য পর্যালোচনার প্রস্তাবিত layout।')
@section('content')
    <section class="panel">
        <div class="panel-heading"><div><p class="eyebrow">STOCK MOVEMENTS</p><h2>পরিবর্তনের ইতিহাস</h2></div><span class="subtle-tag">Layout preview</span></div>
        <div class="toolbar"><div class="field"><label for="history-date">তারিখ</label><input id="history-date" type="date" disabled></div><div class="field"><label for="history-warehouse">গুদাম</label><select id="history-warehouse" disabled><option>ডেটা সংযুক্ত নয়</option></select></div><div class="field"><label for="history-product">পণ্য</label><input id="history-product" type="search" placeholder="Search products" disabled></div><p class="control-note">সব filter নিষ্ক্রিয়।</p></div>
        <div class="table-scroll" role="region" aria-label="Stock history column layout" tabindex="0"><table class="history-table"><caption class="sr-only">প্রস্তাবিত history columns; বাস্তব transactions সংযুক্ত নয়</caption><thead><tr><th scope="col">Date</th><th scope="col">Warehouse</th><th scope="col">Product</th><th scope="col">Quantity change</th><th scope="col">Reason</th><th scope="col">Employee</th><th scope="col">Action time</th></tr></thead><tbody><tr><td colspan="7"><x-preview.empty-state title="স্টক পরিবর্তনের ইতিহাস এখনো সংযুক্ত নয়" description="কোনো transaction বা employee record দেখানো হচ্ছে না। এটি history screen-এর কাঠামো মাত্র।" /></td></tr></tbody></table></div>
    </section>
    <p class="section-note">Audit trail, posted transaction-এর correction ও approval workflow এখনো এই UI-তে কার্যকর নয়।</p>
@endsection
