@extends('layouts.preview')
@section('title', 'সংরক্ষিত জার্নাল খসড়া')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger')
@section('workspace-notice')
    <p>খসড়া নম্বর <code>{{ $key }}</code> · সংরক্ষণের সময় {{ $createdAt }}</p>
@endsection
@section('content')
    <section class="panel product-catalog">
        <div class="catalog-table-scroll">
            <table>
                <caption>সংরক্ষণের সময় যাচাইকৃত জার্নাল লাইন</caption>
                <thead><tr><th scope="col">খাতের কোড</th><th scope="col">খাতের নাম</th><th scope="col">ডেবিট (BDT)</th><th scope="col">ক্রেডিট (BDT)</th></tr></thead>
                <tbody>
                    @foreach($snapshot['lines'] as $line)
                        <tr><th scope="row">{{ $line['code'] }}</th><td>{{ $line['name'] }}</td>
                            <td>{{ $line['side'] === 'debit' ? $line['amount'] : '—' }}</td>
                            <td>{{ $line['side'] === 'credit' ? $line['amount'] : '—' }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><th scope="row" colspan="2">মোট</th><td>{{ $snapshot['balanced_total'] }}</td><td>{{ $snapshot['balanced_total'] }}</td></tr></tfoot>
            </table>
        </div>
        <a href="{{ route('accounting.journals.drafts.index') }}">আমার জার্নাল খসড়া</a>
        @if(\Illuminate\Support\Facades\Route::has('accounting.journal-drafts.workbench'))
            <a href="{{ route('accounting.journal-drafts.workbench') }}">জার্নাল অনুমোদন ও লেজার পোস্টিং ওয়ার্কবেঞ্চ</a>
        @endif
        <a href="{{ route('accounting.journals.workspace') }}">Journal Entry-তে ফিরুন</a>
    </section>
@endsection
