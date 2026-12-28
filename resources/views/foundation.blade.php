@extends('layouts.preview')
@section('title', 'Dashboard')
@section('description', 'আপনার পণ্য, গুদাম ও স্টক ইতিহাসের একত্রিত workspace।')
@section('content')
    @if(\Illuminate\Support\Facades\Route::has('erp.hub'))
        @php
            $homeToday = now('Asia/Dhaka')->format('Y-m-d');
            $homeFy = \App\FiscalPeriod::forDate($homeToday);
            $launchpad = [
                ['ERP Hub (সব ৩০টি মডিউল)', 'এক জায়গায় সব একাউন্টিং, ভাউচার, স্টক ও সেলস মডিউল', '⌂', route('erp.hub')],
                ['Cash & Bank Vouchers (ভাউচার)', 'Debit ও Credit ভাউচার তৈরি, অনুমোদন ও লেজার পোস্টিং', '৳', route('accounting.vouchers.register', ['from_date' => $homeFy->startDate, 'to_date' => $homeFy->endDate])],
                ['Chart of Accounts (হিসাবের খাত)', '৫টি মূল শ্রেণির গ্রুপ ও লেনদেনের লেজার খাত', '≡', route('accounting.accounts.workspace')],
                ['Journal Entry (জার্নাল এন্ট্রি)', 'BDT ডাবল-এন্ট্রি জার্নাল খসড়া, রিভিউ ও পোস্টিং', '✎', route('accounting.journals.workspace')],
                ['Financial Statements (TB / P&L / BS)', 'Trial Balance, Profit & Loss ও Balance Sheet রিপোর্ট', '◫', route('accounting.statements')],
                ['Products Catalog (পণ্য ও SKU)', 'আসল পণ্য, ইউনিট ও ব্র্যান্ড সংরক্ষণ', '▧', route('catalog.products.workspace')],
                ['Sales Orders (বিক্রয় অর্ডার)', 'বিক্রয় অর্ডার তৈরি, সাবমিট ও অনুমোদন', '↑', route('trade.orders.workspace', ['kind' => 'sales'])],
                ['Stock Valuation (WAC / FIFO)', 'স্টক কস্টিং, COGS ও ভ্যালুয়েশন হিসাব', '∑', route('inventory.valuation.workspace')],
                ['Commercial Charges & Q35', 'বিল ডিসকাউন্ট, VAT, AIT (+/-), ফ্রেইট ও ডেলিভারি চেক', '%', route('commercial.settlements.workspace')],
            ];
        @endphp
        <section class="live-erp-launchpad" aria-label="Live ERP & Accounting Launchpad">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">LIVE ERP MODULES</p>
                    <h2>লাইভ ERP, একাউন্টিং ও ভাউচার মডিউলসমূহ</h2>
                </div>
                <a class="preview-badge" href="{{ route('erp.login') }}">Sign In →</a>
            </div>
            <div class="launchpad-grid">
                @foreach($launchpad as [$title, $desc, $symbol, $href])
                    <a class="overview-card" href="{{ $href }}">
                        <div class="card-top"><span class="card-icon" aria-hidden="true">{{ $symbol }}</span><span class="card-arrow" aria-hidden="true">↗</span></div>
                        <h3>{{ $title }}</h3>
                        <p>{{ $desc }}</p>
                        <div class="card-status"><span aria-hidden="true"></span>লাইভ মডিউল (লগইন প্রয়োজন)</div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif
    <section class="overview-grid" aria-label="Overview preview">
        @foreach ([['Products', 'পণ্যের পরিচয় ও catalog', '▧', 'preview.products'], ['Warehouses', 'গুদামভিত্তিক তথ্য', '⌂', 'preview.warehouses'], ['Stock History', 'স্টক পরিবর্তনের ইতিহাস', '↺', 'preview.stock-history']] as [$label, $description, $symbol, $destination])
            <a class="overview-card" href="{{ route($destination) }}"><div class="card-top"><span class="card-icon" aria-hidden="true">{{ $symbol }}</span><span class="card-arrow" aria-hidden="true">↗</span></div><h2>{{ $label }}</h2><p>{{ $description }}</p><div class="card-status"><span aria-hidden="true"></span>ডেটা এখনো সংযুক্ত নয়</div></a>
        @endforeach
    </section>
    <div class="dashboard-grid">
        <section class="panel"><div class="panel-heading"><div><p class="eyebrow">INVENTORY OVERVIEW</p><h2>Warehouse stock</h2></div><span class="subtle-tag">Preview</span></div><div class="scope-bar"><label for="dashboard-warehouse">গুদাম</label><select id="dashboard-warehouse" disabled><option>ডেটা সংযুক্ত নয়</option></select><span>অনুমোদিত গুদামের তথ্যের জন্য নির্ধারিত স্থান</span></div><x-preview.empty-state title="স্টক ডেটা এখনো সংযুক্ত নয়" description="গুদামভিত্তিক ও পণ্যভিত্তিক মোট স্টকের জন্য এই অংশটি নির্ধারিত। কোনো পরিমাণ দেখানো হচ্ছে না।" /></section>
        <section class="panel"><div class="panel-heading"><div><p class="eyebrow">MOVEMENT TIMELINE</p><h2>Recent history</h2></div></div><x-preview.empty-state compact title="ইতিহাস এখনো সংযুক্ত নয়" description="তারিখ, পরিবর্তনের কারণ ও সংশ্লিষ্ট তথ্যের জন্য নির্ধারিত স্থান।" /><a class="panel-link" href="{{ route('preview.stock-history') }}">Stock History layout দেখুন <span aria-hidden="true">→</span></a></section>
    </div>
    <section class="workspace-guide"><div><span class="eyebrow">EXPLORE THE WORKSPACE</span><h2>আগে কাঠামো দেখুন, তারপর বাস্তব তথ্য।</h2><p>বাম পাশের navigation থেকে প্রতিটি screen-এর layout দেখা যাবে।</p></div><a class="text-link" href="{{ route('preview.products') }}">Products দেখুন <span aria-hidden="true">→</span></a></section>
@endsection
