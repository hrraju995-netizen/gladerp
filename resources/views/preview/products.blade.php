@extends('layouts.preview')
@section('title', 'Products')
@section('description', 'পণ্যের পরিচয়, ইউনিট, ব্র্যান্ড ও মডেলের প্রস্তাবিত catalog layout।')
@section('content')
    <a class="auth-back-link" href="{{ route('preview.master.products') }}">Product draft তৈরি ও review করুন →</a>
    <section class="panel">
        <div class="panel-heading"><div><p class="eyebrow">PRODUCT CATALOG</p><h2>পণ্যের তালিকা</h2></div><span class="subtle-tag">Layout preview</span></div>
        <div class="toolbar"><div class="field"><label for="product-search">নাম বা code দিয়ে খুঁজুন</label><input id="product-search" type="search" placeholder="Search products" disabled></div><div class="field"><label for="product-brand">Brand</label><select id="product-brand" disabled><option>ডেটা সংযুক্ত নয়</option></select></div><p class="control-note">Search ও filter এই preview-তে নিষ্ক্রিয়।</p></div>
        <div class="table-scroll" role="region" aria-label="Product column layout" tabindex="0"><table><caption class="sr-only">প্রস্তাবিত product columns; বাস্তব records সংযুক্ত নয়</caption><thead><tr><th scope="col">Product name</th><th scope="col">Unique code</th><th scope="col">Unit</th><th scope="col">Brand</th><th scope="col">Model</th></tr></thead><tbody><tr><td colspan="5"><x-preview.empty-state title="পণ্যের ডেটা এখনো সংযুক্ত নয়" description="পণ্যের নাম, কোম্পানি-জুড়ে ইউনিক code, unit, brand ও model-এর জন্য এই layout। কোনো নমুনা পণ্য যোগ করা হয়নি।" /></td></tr></tbody></table></div>
    </section>
    <p class="section-note">Unit conversion ও পণ্যের variant-এর নিয়ম এই preview দিয়ে নির্ধারিত হচ্ছে না।</p>
@endsection
