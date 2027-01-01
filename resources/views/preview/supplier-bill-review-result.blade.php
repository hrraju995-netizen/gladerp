@extends('layouts.preview')
@section('title', 'Supplier Bill review')
@section('workspace-mode', 'Purchase')
@section('content')
<section class="panel product-catalog">
    <h2>Bill {{ $state }}</h2>
    <p>Internal bill key <code>{{ $billKey }}</code></p>
    @if($state === 'posting review')
        @php($charges = $bill['correction'])
        <p>Supplier #{{ $bill['supplier_id'] }} · Warehouse #{{ $bill['warehouse_id'] }} · Invoice {{ $bill['invoice']->invoice_number }} · {{ $bill['invoice']->invoice_date }}</p>
        <div class="catalog-table-scroll">
            <table>
                <caption>Reapproved Supplier Bill (BDT)</caption>
                <tbody>
                    <tr><th scope="row">Goods subtotal</th><td>{{ $charges->goodsSubtotalBdt }}</td></tr>
                    <tr><th scope="row">Discount</th><td>−{{ $charges->discountBdt }}</td></tr>
                    <tr><th scope="row">VAT / Tax</th><td>{{ $charges->vatTaxBdt }}</td></tr>
                    <tr><th scope="row">Freight · {{ $charges->freightTreatment }}</th><td>{{ $charges->freightBdt }}</td></tr>
                    <tr><th scope="row">Other charges</th><td>{{ $charges->otherChargesBdt }}</td></tr>
                    <tr><th scope="row">AIT · {{ $charges->aitSign }}</th><td>{{ $charges->aitBdt }}</td></tr>
                    <tr><th scope="row">Accounts Payable credit</th><td><strong>{{ $charges->netSettlementBdt }}</strong></td></tr>
                </tbody>
            </table>
        </div>
        @if(isset($errors) && $errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        @if($posting)
            <p role="status">Journal #{{ $posting->journal_entry_id }} · {{ $posting->posting_date }} · {{ $posting->reversal_id ? 'Reversed' : 'Posted to Accounts Payable and General Ledger' }}</p>
            @if($posting->reversal_id)
                <p>Reversal journal #{{ $posting->reversal_id }} · {{ $posting->reversal_date }} · {{ $posting->reversal_reason }}</p>
                <p>The original amounts above are retained for audit. The reversal offsets the posting on the reversal date.</p>
            @else
                @can('accounting.journals.reverse')
                    <details @if(old('reversal_key')) open @endif>
                        <summary>Reverse corrected Supplier Bill posting</summary>
                        <p>This debits Accounts Payable by {{ $charges->netSettlementBdt }} BDT and reverses every original ledger line, including charges. Goods Receipt quantities stay unchanged.</p>
                        <form method="post" action="{{ route('commercial.settlements.bills.reverse-corrected', ['bill' => $billKey], false) }}">
                            @csrf
                            <input type="hidden" name="journal_id" value="{{ $posting->journal_entry_id }}">
                            <input type="hidden" name="review_hash" value="{{ $bill['header']->submitted_hash }}">
                            <input type="hidden" name="reversal_key" value="{{ old('reversal_key', (string) \Illuminate\Support\Str::uuid()) }}">
                            <label>Reversal date <input type="date" name="reversal_date" required min="{{ $posting->posting_date }}" value="{{ old('reversal_date', now('Asia/Dhaka')->toDateString()) }}"></label>
                            <label>Reason <input name="reason" required maxlength="1000" value="{{ old('reason') }}"></label>
                            <button type="submit">Confirm AP and General Ledger reversal</button>
                        </form>
                    </details>
                @endcan
            @endif
        @else
            <form method="post" action="{{ route('commercial.settlements.bills.post-corrected', ['bill' => $billKey], false) }}">
                @csrf
                <input type="hidden" name="entry_key" value="{{ old('entry_key', (string) \Illuminate\Support\Str::uuid()) }}">
                <input type="hidden" name="review_hash" value="{{ $bill['header']->submitted_hash }}">
                <label>Posting date <input type="date" name="posting_date" required value="{{ old('posting_date', now('Asia/Dhaka')->toDateString()) }}"></label>
                @if($charges->discountBdt !== '0.00')
                    <label><input type="checkbox" name="separate_discount_ledger" value="1" @checked(old('separate_discount_ledger'))> Credit purchase discount separately instead of reducing inventory cost</label>
                @endif
                <button type="submit">Post to Accounts Payable and General Ledger</button>
            </form>
        @endif
    @elseif($state === 'submitted')
        <p>Share this link with the assigned independent approver.</p>
        <a href="{{ route('trade.fulfilment-drafts.bill-review', ['kind' => 'purchase', 'order' => $orderKey, 'bill' => $billKey, 'action' => 'approve'], false) }}">Approval review</a>
    @elseif($state === 'approved')
        @isset($correctedPayable)
            <p>Corrected payable activated · {{ $correctedPayable }} BDT. Ledger posting is pending.</p>
            @if(Route::has('commercial.settlements.bills.corrected'))
                <a href="{{ route('commercial.settlements.bills.corrected', ['bill' => $billKey], false) }}">Posting review for the authorized accountant</a>
            @endif
        @else
            <p>Document review is complete. Supplier payable and ledger posting are pending.</p>
        @endisset
    @endif
</section>
@endsection
