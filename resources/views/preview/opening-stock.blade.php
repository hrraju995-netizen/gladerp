@extends('layouts.preview')
@section('title', 'Opening Stock')
@section('description', 'Draft quantities, evidence and independent approval')
@section('workspace-mode', 'Protected opening workflow')
@section('workspace-footer', 'Opening Stock source · activation and runtime verification pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected workflow is not active. Once enabled, Save changes real documents. Approval does not post stock. Costing, cutover and posting remain unavailable.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-opening-stock data-endpoint="{{ route('stock.openings.store', [], false) }}" data-csrf="{{ csrf_token() }}" data-can-create="{{ Gate::allows('stock.openings.create') ? 'true' : 'false' }}" data-can-edit="{{ Gate::allows('stock.openings.edit') ? 'true' : 'false' }}">
    <p data-status role="status" aria-live="polite">JavaScript required. No document loaded.</p>
    <fieldset data-controls disabled>
        <legend>Opening Stock workspace</legend>
        <section aria-label="Find opening documents">
            <h2>Find documents</h2>
            <label>Warehouse ID (optional) <input data-document-warehouse inputmode="numeric" maxlength="19" autocomplete="off"></label>
            <label>Effective date from <input data-document-from type="date"></label>
            <label>Effective date through <input data-document-to type="date"></label>
            <p>Leave both dates blank for any date, or enter both dates for an inclusive range. A warehouse filter never expands your assignments.</p>
            <label>Document state <select data-document-state><option value="all">All states</option><option value="draft">Draft</option><option value="submitted">Submitted</option><option value="approved">Approved</option></select></label>
            <button type="button" data-document-search>Find latest documents</button>
            <ul data-document-results></ul>
            <p data-document-page>No document search performed.</p>
            <button type="button" data-document-older disabled>Older documents</button>
            <p>Only documents in your assigned warehouses are listed, including inactive warehouses for historical review. Results do not grant approval or posting rights. Select a document to reload its current contents and access checks.</p>
        </section>
        <label>Document ID <input data-document-id inputmode="numeric" maxlength="19" autocomplete="off"></label>
        <button type="button" data-load>Load document</button>
        @can('stock.openings.create')<button type="button" data-new>New draft</button>@endcan
        <p data-current>No saved document selected.</p>
        <fieldset data-details disabled>
            <legend>Draft contents</legend>
            <div class="master-draft-fields">
                <label>Warehouse ID <input data-warehouse inputmode="numeric" maxlength="19" autocomplete="off"></label>
                <p data-warehouse-label>No warehouse selected by search.</p>
                <label>Effective date <input data-date type="date"></label>
                <label>Evidence reference <input data-evidence maxlength="255" autocomplete="off"></label>
            </div>
            @foreach (['warehouses' => 'Warehouse', 'products' => 'Product'] as $directory => $label)
                @can('catalog.'.$directory.'.view')
                    @if(\Illuminate\Support\Facades\Route::has('catalog.'.$directory.'.index'))
                    <section data-opening-directory="{{ $directory }}" data-endpoint="{{ route('catalog.'.$directory.'.index', [], false) }}" aria-label="Find {{ strtolower($label) }}">
                        <h3>Find {{ strtolower($label) }}</h3>
                        <label>{{ $label }} code or name <input data-directory-search type="search" maxlength="255" autocomplete="off"></label>
                        <button type="button" data-directory-load>Search {{ strtolower($label) }}s</button>
                        <ul data-directory-results></ul>
                        <p data-directory-page role="status" aria-live="polite">No search performed.</p>
                        <button type="button" data-directory-previous disabled>Previous</button>
                        <button type="button" data-directory-next disabled>Next</button>
                    </section>
                    @endif
                @endcan
            @endforeach
            <p>Search lists active records only; warehouses are limited to your assignments. Changing search text clears previous results. Product selection adds a line with no assumed quantity. You may also enter known IDs. Evidence must be independently checked; entering a reference does not verify it.</p>
            <div class="catalog-table-scroll"><table><caption>Opening quantities — no cost or posting</caption><thead><tr><th scope="col">Product ID</th><th scope="col">Quantity</th><th scope="col">Action</th></tr></thead><tbody data-lines></tbody></table></div>
            <button type="button" data-add>Add product line</button>
        </fieldset>
        <button type="button" data-review>Review current contents</button>
        <section data-review-panel hidden tabindex="-1" aria-label="Opening document review"><h2>Review</h2><pre data-review-text></pre></section>
        <label><input type="checkbox" data-confirm disabled> I reviewed the contents and confirm the selected action.</label>
        @can('stock.openings.create')<button type="button" data-create disabled>Save new draft</button>@endcan
        @can('stock.openings.edit')<button type="button" data-save disabled>Save draft changes</button>@endcan
        @can('stock.openings.submit')<button type="button" data-submit disabled>Submit for review</button>@endcan
        @can('stock.openings.approve')<button type="button" data-approve disabled>Approve document — no stock posting</button>@endcan
        @if(\Illuminate\Support\Facades\Route::has('stock.openings.post'))
            @can('stock.openings.post')<button type="button" data-post disabled>Post approved Opening Stock to Stock Ledger</button>@endcan
        @endif
        @can('stock.openings.return')
            <label>Reason for returning to Draft <textarea data-reason maxlength="500" rows="3"></textarea></label>
            <button type="button" data-return disabled>Return to Draft</button>
        @endcan
    </fieldset>
    <button type="button" data-retry hidden>Retry exact pending create request</button>
    <p data-pending-note hidden>Creation outcome is uncertain. Keep this page open. Retry preserves the original payload and key; refreshing loses the in-memory retry information and requires authorized reconciliation. Do not create another draft blindly.</p>
</section>
@endsection
