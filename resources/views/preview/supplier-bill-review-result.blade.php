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
