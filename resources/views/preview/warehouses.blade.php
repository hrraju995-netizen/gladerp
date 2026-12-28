@extends('layouts.preview')
@section('title', 'Warehouses')
@section('description', 'গুদামের পরিচয়, দায়িত্ব ও stock overview-এর প্রস্তাবিত workspace।')
@section('content')
    <a class="auth-back-link" href="{{ route('preview.master.warehouses') }}">Warehouse draft তৈরি ও review করুন →</a>
    <section class="panel">
        <div class="panel-heading"><div><p class="eyebrow">WAREHOUSE DIRECTORY</p><h2>গুদামের তালিকা</h2></div><span class="subtle-tag">Layout preview</span></div>
        <div class="toolbar"><div class="field"><label for="warehouse-search">গুদাম খুঁজুন</label><input id="warehouse-search" type="search" placeholder="Search warehouses" disabled></div><p class="control-note">Search এই preview-তে নিষ্ক্রিয়।</p></div>
        <div class="table-scroll" role="region" aria-label="Warehouse column layout" tabindex="0"><table><caption class="sr-only">প্রস্তাবিত warehouse columns; বাস্তব records সংযুক্ত নয়</caption><thead><tr><th scope="col">Warehouse</th><th scope="col">Identifier</th><th scope="col">Responsibility</th><th scope="col">Stock overview</th></tr></thead><tbody><tr><td colspan="4"><x-preview.empty-state title="গুদামের তথ্য এখনো সংযুক্ত নয়" description="বাস্তব গুদাম, দায়িত্বপ্রাপ্ত কর্মী বা stock quantity এই preview-তে দেখানো হচ্ছে না।" /></td></tr></tbody></table></div>
    </section>
    <div class="workspace-guide"><div><span class="eyebrow">WAREHOUSE VISIBILITY</span><h2>দায়িত্ব ও দেখার অনুমতি আলাদা বিষয়।</h2><p>বাস্তব তথ্য যুক্ত করার আগে warehouse-based access control প্রয়োজন। এই screen কোনো অনুমতি প্রদান করে না।</p></div></div>
@endsection
