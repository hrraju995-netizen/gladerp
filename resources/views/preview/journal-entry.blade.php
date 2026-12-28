@extends('layouts.preview')
@section('title', 'Journal Entry')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger')
@section('workspace-notice')
    <p>এখানে BDT জার্নালের খসড়া যাচাই করুন। সংরক্ষণের আগে পৃষ্ঠা ছাড়লে লেখা লাইনগুলো মুছে যাবে।</p>
@endsection
@section('content')
    <a href="{{ route('accounting.accounts.workspace') }}">Chart of Accounts</a>
    @if(\Illuminate\Support\Facades\Route::has('accounting.journal-drafts.workbench'))
        <a href="{{ route('accounting.journal-drafts.workbench') }}">জার্নাল অনুমোদন ও লেজার পোস্টিং ওয়ার্কবেঞ্চ</a>
    @endif
    @can('accounting.journals.create_draft')
        <a href="{{ route('accounting.journals.drafts.index') }}">আমার জার্নাল খসড়া</a>
        <form method="get" action="{{ route('accounting.journals.drafts.saved', [], false) }}" data-open-saved class="panel">
            <label>নিজের সংরক্ষিত খসড়ার নম্বর <input name="draft_key" required maxlength="36" autocomplete="off"></label>
            <button type="submit">খসড়া খুলুন</button>
        </form>
    @endcan
    @if($accounts->isEmpty())
        <p>লেনদেনের জন্য কোনো খাত পাওয়া যায়নি।</p>
    @else
        <form data-journal-entry method="post" action="{{ route('accounting.journals.review', [], false) }}" class="panel product-catalog">
            @csrf
            <template data-line>
                <fieldset class="master-draft-fields">
                    <legend></legend>
                    <label>খাত <select data-account required>
                        <option value="">খাত বাছুন</option>
                        @foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>@endforeach
                    </select></label>
                    <label>ধরন <select data-side><option value="debit">ডেবিট</option><option value="credit">ক্রেডিট</option></select></label>
                    <label>অঙ্ক (BDT) <input data-amount inputmode="decimal" maxlength="128" required></label>
                    <button type="button" data-remove>লাইন সরান</button>
                </fieldset>
            </template>
            <fieldset data-controls disabled>
                <legend>জার্নালের লাইন</legend>
                <div data-lines></div>
                <button type="button" data-add>লাইন যোগ করুন</button>
                <button type="submit">খসড়া যাচাই করুন</button>
            </fieldset>
            @can('accounting.journals.create_draft')
                <button type="button" data-save-draft="{{ route('accounting.journals.drafts.store', [], false) }}" disabled>যাচাইকৃত খসড়া সংরক্ষণ করুন</button>
            @endcan
            <noscript>লাইন যোগ ও যাচাই করতে JavaScript চালু করুন।</noscript>
            <p data-status role="status"></p>
            <ol data-result aria-label="যাচাইকৃত লাইন"></ol>
        </form>
    @endif
@endsection
