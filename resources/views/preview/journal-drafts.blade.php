@extends('layouts.preview')
@section('title', 'আমার জার্নাল খসড়া')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger')
@section('workspace-notice')
    <a href="{{ route('accounting.journals.workspace') }}">Journal Entry খুলুন</a>
@endsection
@section('content')
    <section class="panel product-catalog">
        @if($drafts->isEmpty())
            <p>{{ $drafts->currentPage() === 1 ? 'আপনার কোনো সংরক্ষিত জার্নাল খসড়া নেই।' : 'এই পৃষ্ঠায় কোনো খসড়া নেই।' }}</p>
        @else
            <div class="catalog-table-scroll">
                <table>
                    <caption>সংরক্ষিত খসড়া · সর্বশেষটি আগে</caption>
                    <thead><tr><th scope="col">খসড়া নম্বর</th><th scope="col">সংরক্ষণের সময় (ঢাকা)</th><th scope="col">প্রতি পাশের মোট (BDT)</th></tr></thead>
                    <tbody>
                        @foreach($drafts as $draft)
                            <tr>
                                <th scope="row"><a href="{{ route('accounting.journals.drafts.saved', ['draft_key' => $draft->draft_key]) }}">{{ $draft->draft_key }}</a></th>
                                <td>{{ \Illuminate\Support\Carbon::parse($draft->created_at)->timezone('Asia/Dhaka')->format('d-m-Y H:i') }}</td>
                                <td>{{ $draft->balanced_total }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <nav aria-label="খসড়ার পৃষ্ঠা">
            @if($drafts->previousPageUrl())<a href="{{ $drafts->previousPageUrl() }}">আগের পৃষ্ঠা</a>@endif
            @if($drafts->hasMorePages())<a href="{{ $drafts->nextPageUrl() }}">পরের পৃষ্ঠা</a>@endif
        </nav>
    </section>
@endsection
