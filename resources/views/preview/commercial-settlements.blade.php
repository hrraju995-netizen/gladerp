@extends('layouts.preview')
@section('title', 'Commercial charges & delivery eligibility')
@section('description', 'Bill discounts, VAT, AIT (+/-), freight, and Sales Delivery payment release rules (Q35)')
@section('workspace-mode', 'Protected commercial settlement matrix')
@section('workspace-footer', 'Commercial charges & Q35 source · route activation pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected commercial settlement route is not activated. Itemized discounts, VAT, signed AIT, freight allocations, and Q35 delivery eligibility checks remain disabled until final policy and route activation.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-commercial-settlements data-actor-id="{{ $actorId }}" data-csrf="{{ csrf_token() }}"
    data-can-determine-bill="{{ ($permissions['determineBillCharges'] ?? false) ? 'true' : 'false' }}"
    data-can-post-bill="{{ ($permissions['postBillItemized'] ?? false) ? 'true' : 'false' }}"
    data-can-determine-invoice="{{ ($permissions['determineInvoiceCharges'] ?? false) ? 'true' : 'false' }}"
    data-can-post-invoice="{{ ($permissions['postInvoiceItemized'] ?? false) ? 'true' : 'false' }}"
    data-can-manage-rule="{{ ($permissions['manageDeliveryRule'] ?? false) ? 'true' : 'false' }}"
    data-can-override-delivery="{{ ($permissions['overrideDeliveryEligibility'] ?? false) ? 'true' : 'false' }}"
    aria-label="Commercial settlements and Q35 delivery eligibility">
    <h2>Bill Charges & Q35 Delivery Eligibility</h2>
    <p data-commercial-status role="status" aria-live="polite">JavaScript required. No commercial settlement loaded.</p>
    <fieldset data-delivery-eligibility-controls disabled>
        <legend>Sales Delivery Eligibility Evaluation (Q35)</legend>
        <label>Sales Order UUID<input type="text" data-q35-order-key disabled></label>
        <label>Delivery Draft UUID<input type="text" data-q35-delivery-key disabled></label>
        <label>Candidate Delivery Value (BDT)<input type="text" data-q35-candidate-value disabled></label>
        <button type="button" data-q35-evaluate disabled>Evaluate delivery eligibility</button>
    </fieldset>
    @if($permissions['determineBillCharges'] ?? false)
        <button type="button" data-bill-charges-submit disabled>Finalize itemized bill payable</button>
    @endif
    @if($permissions['postBillItemized'] ?? false)
        <button type="button" data-bill-itemized-post disabled>Post itemized supplier bill</button>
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
