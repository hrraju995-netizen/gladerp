@extends('layouts.preview')
@section('title', 'Chart of Accounts')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger')
@section('workspace-notice')
    <p>গ্রুপ খুলে তার অধীন খাতগুলো দেখুন।</p>
    @if(session()->has('ledger_account_created'))
        <p role="status">খাত তৈরি হয়েছে। কোড <strong>{{ session('ledger_account_created') }}</strong></p>
    @endif
    @if($errors->any())
        <ul role="alert">
            @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
        </ul>
    @endif
@endsection
@section('content')
    @php($labels = ['assets' => 'সম্পদ', 'liabilities' => 'দায়', 'equity' => 'মালিকানাস্বত্ব', 'income' => 'আয়', 'expenses' => 'ব্যয়'])
    <nav class="master-draft-tabs" aria-label="খাতের শ্রেণি">
        @can('accounting.journals.review')
            <a href="{{ route('accounting.journals.workspace') }}">Journal Entry</a>
        @endcan
        @foreach($classes as $class)
            <a href="{{ route('accounting.accounts.workspace', ['classification' => $class->value]) }}"
                @if($classification === $class->value) aria-current="true" @endif>{{ $labels[$class->value] }}</a>
        @endforeach
    </nav>
    @if($classification === null)
        <p>খাত দেখতে বা তৈরি করতে একটি শ্রেণি বেছে নিন।</p>
    @else
        <section class="panel product-catalog">
            <h2>{{ $labels[$classification] }}@if($parent) / {{ $parent->code }} · {{ $parent->name }}@endif</h2>
            @if($parent)
                <a href="{{ route('accounting.accounts.workspace', ['classification' => $classification, 'parent_id' => $parent->parent_id]) }}">এক ধাপ উপরে</a>
            @endif
            @if($rows->isEmpty())
                <p>এই পৃষ্ঠায় কোনো খাত নেই।</p>
            @else
                <div class="catalog-table-scroll">
                    <table>
                        <thead><tr><th scope="col">কোড</th><th scope="col">খাতের নাম</th><th scope="col">ধরন</th></tr></thead>
                        <tbody>
                            @foreach($rows as $row)
                                <tr><th scope="row">{{ $row->code }}</th>
                                    <td>@if($row->kind === 'group')
                                        <a href="{{ route('accounting.accounts.workspace', ['classification' => $classification, 'parent_id' => $row->id]) }}">{{ $row->name }}</a>
                                    @else{{ $row->name }}@endif</td>
                                    <td>{{ $row->kind === 'group' ? 'গ্রুপ' : 'লেনদেনের খাত' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <nav aria-label="খাতের পৃষ্ঠা">
                @if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">আগের পৃষ্ঠা</a>@endif
                @if($rows->hasMorePages())<a href="{{ $rows->nextPageUrl() }}">পরের পৃষ্ঠা</a>@endif
            </nav>
            @can('accounting.accounts.create')
                <form method="post" action="{{ route('accounting.accounts.workspace.create') }}">
                    @csrf
                    <fieldset class="master-draft-fields">
                        <legend>{{ $parent?->name ?? $labels[$classification] }}-এর অধীনে খাত তৈরি করুন</legend>
                        <input type="hidden" name="classification" value="{{ $classification }}">
                        @if($parentId !== null)<input type="hidden" name="parent_id" value="{{ $parentId }}">@endif
                        <label>খাতের কোড <input name="code" required maxlength="32" value="{{ is_string(old('code')) ? old('code') : '' }}"></label>
                        <label>খাতের নাম <input name="name" required maxlength="120" value="{{ is_string(old('name')) ? old('name') : '' }}"></label>
                        <label>ধরন <select name="kind" required>
                            <option value="ledger">লেনদেনের খাত</option>
                            <option value="group" @selected(old('kind') === 'group')>গ্রুপ</option>
                        </select></label>
                    </fieldset>
                    <button type="submit">খাত সংরক্ষণ করুন</button>
                </form>
            @endcan
        </section>
    @endif
@endsection
