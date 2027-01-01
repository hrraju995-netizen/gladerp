@extends('layouts.preview')
@section('title', 'Commercial charges & delivery eligibility')
@section('description', 'Bill discounts, VAT, AIT (+/-), freight, and Sales Delivery payment release rules (Q35)')
@section('workspace-mode', 'Protected commercial settlement matrix')
@section('workspace-footer', 'Sales Order advances and delivery eligibility')
@section('content')
<section class="panel product-catalog master-catalog" data-commercial-settlements data-actor-id="{{ $actorId }}" data-csrf="{{ csrf_token() }}"
    data-can-determine-bill="{{ ($permissions['determineBillCharges'] ?? false) ? 'true' : 'false' }}"
    data-can-post-bill="{{ ($permissions['postBillItemized'] ?? false) ? 'true' : 'false' }}"
    data-can-determine-invoice="{{ ($permissions['determineInvoiceCharges'] ?? false) ? 'true' : 'false' }}"
    data-can-post-invoice="{{ ($permissions['postInvoiceItemized'] ?? false) ? 'true' : 'false' }}"
    data-can-manage-rule="{{ ($permissions['manageDeliveryRule'] ?? false) ? 'true' : 'false' }}"
    data-can-override-delivery="{{ ($permissions['overrideDeliveryEligibility'] ?? false) ? 'true' : 'false' }}"
    aria-label="Commercial settlements and Q35 delivery eligibility">
    <h2>Sales Order &amp; Delivery Eligibility</h2>
    <label>Sales Order UUID<input type="text" data-q35-order-key disabled></label>
    @if($permissions['recordAdvance'] ?? false)
        <fieldset class="master-draft-fields" data-advance-controls data-endpoint="{{ $endpoints['advance'] }}" disabled>
            <legend>Record Sales Order advance</legend>
            <p>Use a posted Credit Voucher for this order. Credit customer advances ({{ config('business.coa.customer_advances') }}) and debit cash or bank. The full voucher amount and posting date will be used.</p>
            <p>Voucher reference <code data-advance-reference>Enter the Sales Order UUID above</code></p>
            @if(Route::has('accounting.vouchers.register') && Gate::allows('accounting.vouchers.view'))
                <a data-advance-create target="_blank" rel="noopener" hidden
                   data-url="{{ route('accounting.vouchers.register', ['from_date' => today()->toDateString(), 'to_date' => today()->toDateString(), 'kind' => 'credit_voucher'], false) }}">Open Credit Voucher</a>
            @endif
            <label>Posted Credit Voucher UUID<input data-advance-voucher type="text" maxlength="36"></label>
            <button type="button" data-advance-save>Record advance</button>
            <p data-advance-status role="status"></p>
        </fieldset>
    @endif
    <p data-commercial-status role="status" aria-live="polite">JavaScript required. No commercial settlement loaded.</p>
    <fieldset data-delivery-eligibility-controls disabled>
        <legend>Sales Delivery Eligibility Evaluation (Q35)</legend>
        <label>Already delivered value (BDT)<input type="text" data-q35-prior-value value="0.00" disabled></label>
        <label>Delivery Draft UUID<input type="text" data-q35-delivery-key disabled></label>
        <label>Candidate Delivery Value (BDT)<input type="text" data-q35-candidate-value disabled></label>
        <button type="button" data-q35-evaluate disabled>Evaluate delivery eligibility</button>
    </fieldset>
    @if($permissions['determineBillCharges'] ?? false)
        <button type="button" data-bill-charges-submit disabled>Finalize itemized bill payable</button>
    @endif
    @if($permissions['postBillItemized'] ?? false)
        <form method="get" action="{{ route('commercial.settlements.bills.corrected', [], false) }}">
            <fieldset>
                <legend>Reapproved Supplier Bill</legend>
                <label>Corrected bill key <input name="bill" required maxlength="36"></label>
                <button type="submit" data-bill-itemized-post>Review for AP and General Ledger posting</button>
            </fieldset>
        </form>
    @endif
    @if($permissions['determineInvoiceCharges'] ?? false)
        <button type="button" data-invoice-charges-submit disabled>Finalize itemized invoice receivable</button>
    @endif
    @if($permissions['postInvoiceItemized'] ?? false)
        <button type="button" data-invoice-itemized-post disabled>Post itemized sales invoice</button>
    @endif
    @if($permissions['manageDeliveryRule'] ?? false)
        <button type="button" data-delivery-rule-save disabled>Save delivery payment rule</button>
    @endif
    @if($permissions['overrideDeliveryEligibility'] ?? false)
        <button type="button" data-delivery-override-approve disabled>Approve delivery eligibility override</button>
    @endif
</section>
@endsection
