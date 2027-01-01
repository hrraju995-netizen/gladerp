@extends('layouts.preview')
@section('title', $title)
@section('description', 'Prepare partial quantities against one approved Order and its assigned warehouse.')
@section('workspace-mode', 'Protected draft workspace')
@section('workspace-footer', 'Receipt / Delivery draft source · activation and verification pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected route is not activated. After approved activation, Save will write a draft. Drafts do not reserve or move stock, create invoices or change account balances. Submit, approval, delivery eligibility and posting are separate workflows.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-fulfilment-workspace data-kind="{{ $kind }}"
    data-order-key="{{ $orderKey }}" data-endpoint="{{ $endpoint }}" data-csrf="{{ csrf_token() }}"
    data-reviewer-id="{{ $reviewerId ?? '' }}"
    data-can-create="{{ ($permissions['create'] ?? false) ? 'true' : 'false' }}"
    data-can-submit="{{ ($permissions['submit'] ?? false) ? 'true' : 'false' }}"
    data-can-approve="{{ ($permissions['approve'] ?? false) ? 'true' : 'false' }}"
    data-can-return="{{ ($permissions['return'] ?? false) ? 'true' : 'false' }}"
    data-can-edit="{{ ($permissions['edit'] ?? false) ? 'true' : 'false' }}"
    @if($permissions['post'] ?? false) data-can-post="true" @endif aria-label="{{ $title }}">
    <h2>{{ $title }}</h2>
    <p>Order: <code>{{ $orderKey }}</code>. Warehouse and product identities come from the server. Several partial drafts may reference this Order; saving one does not guarantee remaining stock or fulfilment capacity.</p>
    <p data-fulfil-status role="status" aria-live="polite">JavaScript required. No saved draft loaded.</p>
    <p data-fulfil-error role="alert" hidden></p>
    @can($kind.'.orders.view')
        @if($kind === 'sales' && \Illuminate\Support\Facades\Route::has('trade.fulfilment-drafts.delivery-balances'))
            <p><a href="{{ route('trade.fulfilment-drafts.delivery-balances', ['kind' => $kind, 'order' => $orderKey], false) }}">View delivered and remaining Order quantities</a></p>
        @endif
        @if(\Illuminate\Support\Facades\Route::has('trade.orders.show'))
            <section data-fulfil-order-source data-order-source-endpoint="{{ route('trade.orders.show', ['kind' => $kind, 'document' => $orderKey], false) }}" aria-label="Approved Order line reference">
                <h3>Choose lines from the approved Order</h3>
                @if(\Illuminate\Support\Facades\Route::has('trade.orders.workspace'))
                    <p><a href="{{ route('trade.orders.workspace', ['kind' => $kind, 'order' => $orderKey], false) }}">Return to Order workspace</a></p>
                @endif
                <button type="button" data-fulfil-order-load disabled>Load approved Order lines</button>
                <p data-fulfil-order-status role="status" aria-live="polite">No Order reference loaded. Loading is a separate read request.</p>
                <div class="catalog-table-scroll" role="region" aria-label="Approved Order lines" tabindex="0">
                    <table><caption>Ordered quantity is not remaining capacity or available stock. Add a line, then enter the intended partial quantity.</caption>
                        <thead><tr><th scope="col">Product ID</th><th scope="col">Order line key</th><th scope="col">Ordered quantity</th><th scope="col">Action</th></tr></thead>
                        <tbody data-fulfil-order-rows></tbody>
                    </table>
                </div>
            </section>
        @endif
    @endcan
    <fieldset data-fulfil-list-controls disabled>
        <legend>Documents for this Order</legend>
        <label>Review status
            <select data-fulfil-list-state>
                <option value="">All statuses</option>
                <option value="draft">Draft</option>
                <option value="submitted">Submitted</option>
                <option value="approved">Approved</option>
                @if($kind === 'purchase')<option value="posted">Approved with a stock posting record</option>@endif
            </select>
        </label>
        <button type="button" data-fulfil-list-search>Show documents</button>
        <button type="button" data-fulfil-list-previous disabled>Previous page</button>
        <button type="button" data-fulfil-list-next disabled>Next page</button>
    </fieldset>
    <p data-fulfil-list-status role="status" aria-live="polite">No draft search performed.</p>
    <div class="catalog-table-scroll" role="region" aria-label="Saved draft list" tabindex="0">
        <table><caption>At most 25 drafts per page · reload a draft before editing</caption>
            <thead><tr><th scope="col">Document key</th><th scope="col">Review status</th><th scope="col">Document version</th><th scope="col">Order version</th><th scope="col">Revision check</th><th scope="col">Action</th></tr></thead>
            <tbody data-fulfil-list-rows></tbody>
        </table>
    </div>
    <fieldset data-fulfil-controls disabled>
        <legend>Find or prepare a draft</legend>
        <label>Exact internal draft key<input data-fulfil-key maxlength="36" autocomplete="off" spellcheck="false"></label>
        <button type="button" data-fulfil-load>Load / reload draft</button>
        @if($permissions['create'] ?? false)<button type="button" data-fulfil-new>New partial draft</button>@endif
        <p data-fulfil-current>No confirmed draft loaded.</p>
        @if($kind === 'sales' && \Illuminate\Support\Facades\Route::has('trade.fulfilment-drafts.draft-delivery-balances'))
            @can('sales.orders.view')
                <a data-draft-balance-link hidden>Check saved draft against remaining Order quantities</a>
            @endcan
        @endif
        <p data-fulfil-last-return hidden></p>
        @if($kind === 'purchase')<p data-fulfil-posting-status hidden></p>@endif
        @if($kind === 'purchase')
            @if(session('receipt_status'))
                <p role="status">{{ session('receipt_status') }}</p>
                @foreach(session('receipt_review_orders', []) as $billKey => $reviewOrder)
                    <p><a href="{{ route('trade.fulfilment-drafts.bill-review', ['kind' => 'purchase', 'order' => $reviewOrder, 'bill' => $billKey, 'action' => 'submit'], false) }}">Review corrected bill {{ $billKey }} for resubmission</a></p>
                @endforeach
            @endif
            @if(isset($errors) && $errors->any())
                <p role="alert">{{ $errors->first() }}</p>
            @endif
            @if(\Illuminate\Support\Facades\Route::has('purchase.receipts.reverse'))
                @can('purchase.fulfilments.post')
                    @can('accounting.journals.reverse')
                        <details data-reverse-receipt hidden>
                            <summary>Reverse Goods Receipt</summary>
                            <p>This removes all stock from this receipt. For a shared posted bill, only this receipt’s share of goods and charges is deducted. Other posted bills belonging solely to this receipt are reversed in full. For your own shared draft, the selected receipt is removed and any pending submission returns to draft for review. For your approved unposted bill, reversal cancels approval and any payable calculation. Resubmit the corrected draft for independent approval, then calculate the payable again. Resolve payments and purchase returns first.</p>
                            <form method="post" data-action="{{ route('purchase.receipts.reverse', [$orderKey, '__receipt__'], false) }}"
                                  data-retry-receipt="{{ session('receipt_retry.receipt') }}" data-retry-key="{{ session('receipt_retry.key') }}">
                                @csrf
                                <input type="hidden" name="reversal_key">
                                @if(\Illuminate\Support\Facades\Gate::check(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.submit_bill', 'purchase.fulfilments.return_bill']))
                                    <div data-replacement-picker hidden>
                                        <label>Replacement Goods Receipt
                                            <select name="replacement_allocation_key" disabled></select>
                                        </label>
                                        <p role="status" data-replacement-status></p>
                                        <button type="button" data-refresh-replacements>Refresh receipts</button>
                                        <section data-replacement-preview hidden aria-live="polite">
                                            <h3>Supplier Bill preview</h3>
                                            <p data-preview-bill></p>
                                            <div class="catalog-table-scroll" role="region" aria-label="Receipt comparison" tabindex="0">
                                                <table>
                                                    <caption>Current and replacement allocations (BDT)</caption>
                                                    <thead><tr><th scope="col">Receipt</th><th scope="col">Product</th><th scope="col">Billed quantity</th><th scope="col">Unit price</th><th scope="col">Line amount</th></tr></thead>
                                                    <tbody data-preview-items></tbody>
                                                </table>
                                            </div>
                                            <p data-preview-receipts></p>
                                            <p><strong data-preview-totals></strong></p>
                                            <fieldset data-charge-editor>
                                                <legend>Adjust replacement charges (BDT)</legend>
                                                <p>Enter amounts, including 0 for any charge that does not apply. Only charges marked for saving will be included in the corrected draft.</p>
                                                <div class="toolbar">
                                                    @foreach(['discount_bdt' => 'Discount', 'vat_tax_bdt' => 'VAT / Tax', 'freight_bdt' => 'Freight', 'other_charges_bdt' => 'Other charges'] as $field => $label)
                                                        <label>{{ $label }}
                                                            <input data-charge="{{ $field }}" inputmode="decimal" autocomplete="off" placeholder="0.00">
                                                        </label>
                                                    @endforeach
                                                    <label>Advance income tax (AIT)
                                                        <select data-charge="ait_sign" autocomplete="off">
                                                            <option value="none">None</option>
                                                            <option value="add">Add</option>
                                                            <option value="deduct">Deduct</option>
                                                        </select>
                                                    </label>
                                                    <label>AIT amount <input data-charge="ait_bdt" inputmode="decimal" autocomplete="off" placeholder="0.00" disabled></label>
                                                </div>
                                                <button type="button" data-reset-charges>Reset charges</button>
                                            </fieldset>
                                            <div data-preview-settlement hidden class="catalog-table-scroll" role="region" aria-label="Supplier Bill payable comparison" tabindex="0">
                                                <table>
                                                    <caption>Supplier Bill payable including charges (BDT)</caption>
                                                    <thead><tr><th scope="col">Component</th><th scope="col">Current</th><th scope="col">After replacement (estimate)</th></tr></thead>
                                                    <tbody data-preview-amounts></tbody>
                                                </table>
                                            </div>
                                            <p data-preview-note></p>
                                            @can('purchase.bills.determine_charges')
                                                <label><input type="checkbox" data-save-correction autocomplete="off"> Save these charges to the Supplier Bill draft</label>
                                                <fieldset data-correction-confirm hidden disabled>
                                                    <legend>Check the corrected supplier invoice</legend>
                                                    <label>Printed total (BDT) <input data-printed-total inputmode="decimal" autocomplete="off" required></label>
                                                    <label>Printed total basis
                                                        <select data-total-basis><option value="net_settlement">Net payable</option><option value="gross_document">Gross before AIT deduction</option></select>
                                                    </label>
                                                    <label>Freight treatment
                                                        <select data-freight-treatment><option value="">Select if freight applies</option><option value="expense_or_income">Expense</option><option value="capitalize_inventory">Capitalize inventory</option></select>
                                                    </label>
                                                    <p>Independent approval activates the new payable. No ledger entry is posted here.</p>
                                                    <p role="alert" data-correction-error></p>
                                                </fieldset>
                                                <div data-correction-inputs hidden></div>
                                            @else
                                                <p>Preview only. Saving charges requires permission to determine supplier bill charges.</p>
                                            @endcan
                                            <p>Totals include the other receipts on this bill. This preview does not change stock or post a bill.</p>
                                        </section>
                                    </div>
                                @endif
                                <label>Reason for reversal <input name="reason" required maxlength="1000"></label>
                                <button type="submit">Confirm full receipt reversal</button>
                            </form>
                        </details>
                    @endcan
                @endcan
            @endif
            @can('purchase.fulfilments.allocate_bill')
                <a data-fulfil-bill-link hidden>Prepare supplier bill quantities</a>
            @endcan
        @endif
        @if($permissions['approve'] ?? false)
            <p data-fulfil-independence role="status" hidden></p>
        @endif
        <fieldset data-fulfil-details disabled>
            <legend>Draft quantities</legend>
            <label>Approved Order version<input data-fulfil-order-version inputmode="numeric" maxlength="10" autocomplete="off" aria-describedby="fulfil-version-help"></label>
            <p id="fulfil-version-help">Use the current approved Order version. The server checks it again. Leave an Order line out when it is not part of this draft.</p>
            <div class="catalog-table-scroll" role="region" aria-label="Fulfilment lines" tabindex="0">
                <table><caption>Up to 1,000 Order lines · quantities have at most six decimal places</caption>
                    <thead><tr><th scope="col">Order line key</th><th scope="col">Quantity</th><th scope="col">Action</th></tr></thead>
                    <tbody data-fulfil-lines></tbody>
                </table>
            </div>
            <button type="button" data-fulfil-add>Add Order line</button>
        </fieldset>
        @if($permissions['return'] ?? false)
            <label>Reason for returning this document<input data-return-reason maxlength="1000" disabled></label>
        @endif
        <button type="button" data-fulfil-review>Review draft</button>
        <section data-fulfil-review-panel hidden tabindex="-1" aria-label="Draft review">
            <h3>Review draft quantities</h3>
            <p>Review reflects the editor contents. Order line keys are internal references; remaining capacity, stock availability and delivery eligibility are not verified here. Reviewing does not reserve or move stock.</p>
            <div class="quantity-document-review" data-fulfil-review-text></div>
        </section>
        <label class="master-confirm"><input type="checkbox" data-fulfil-confirm disabled> I reviewed these quantities and the selected action.</label>
        @if($permissions['create'] ?? false)<button type="button" data-fulfil-action="create" disabled>Save new draft</button>@endif
        @if($permissions['edit'] ?? false)<button type="button" data-fulfil-action="edit" disabled>Save draft changes</button>@endif
        @foreach(['submit' => 'Submit for review', 'approve' => 'Approve document', 'return' => 'Return to draft'] as $action => $label)
            @if($permissions[$action] ?? false)<button type="button" data-fulfil-action="{{ $action }}" disabled>{{ $label }}</button>@endif
        @endforeach
        @if($permissions['post'] ?? false)
            <button type="button" data-fulfil-action="post" disabled>{{ $kind === 'purchase' ? 'Post Goods Receipt to Stock Ledger' : 'Post Delivery to Stock Ledger & COGS to General Ledger' }}</button>
        @endif
    </fieldset>
    <section data-fulfil-pending hidden aria-label="Unconfirmed draft request">
        <h3>Reload required</h3><p data-fulfil-pending-text></p>
        <button type="button" data-fulfil-retry hidden>Retry identical create request</button>
        <button type="button" data-fulfil-reconcile>Reload affected draft</button>
        <p>Keep the draft key. Do not create a replacement while the result is unknown. Refreshing this tab loses unsaved contents and the in-memory retry request.</p>
    </section>
</section>
@endsection
