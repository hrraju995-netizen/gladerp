@extends('layouts.preview')
@section('title', 'Product catalog')
@section('description', 'Product identity, classification and controlled editing')
@section('workspace-mode', 'Protected catalog')
@section('workspace-footer', 'Catalog integration source · runtime verification pending')
@section('workspace-notice')
    <div class="preview-notice"><p>Protected catalog integration screen. Activation is pending approval and verification. Once enabled, Save sends a real request; this is not the browser-only draft screen. Stock, cost, code changes and unit changes are not supported here.</p></div>
@endsection
@section('content')
<section class="panel product-catalog" data-product-catalog data-endpoint="{{ route('catalog.products.index', [], false) }}" data-csrf="{{ csrf_token() }}" aria-label="Product catalog">
    <p data-catalog-status role="status" aria-live="polite">JavaScript asset required. No request has been sent.</p>
    <fieldset disabled data-catalog-controls>
        <legend>Search products</legend>
        <div class="master-draft-fields">
            <label>Code or name <input data-search type="search" maxlength="255" autocomplete="off"></label>
            <label>Exact unit <input data-unit-filter maxlength="100" autocomplete="off"></label>
            <label>State <select data-state><option value="active">Active</option><option value="inactive">Inactive</option><option value="all">All permitted products</option></select></label>
        </div>
        <button type="button" data-search-button>Search / reload</button>
        <div class="catalog-table-scroll"><table><caption>Product identities — no stock or valuation</caption><thead><tr><th scope="col">Code</th><th scope="col">Name</th><th scope="col">Unit</th><th scope="col">State</th><th scope="col">Action</th></tr></thead><tbody data-catalog-rows></tbody></table></div>
        <p data-catalog-page>No results loaded.</p>
        <button type="button" data-previous disabled>Previous</button>
        <button type="button" data-next disabled>Next</button>
        @can('catalog.products.create')
            <section data-create-panel aria-labelledby="catalog-create-title">
                <h2 id="catalog-create-title">New product</h2>
                <div class="master-draft-fields">
                    <label>Code (required) <input data-create-code maxlength="255" autocomplete="off"></label>
                    <label>Name (required) <input data-create-name maxlength="255" autocomplete="off"></label>
                    <label>Stockkeeping unit (required) <input data-create-unit maxlength="100" autocomplete="off"></label>
                    <x-catalog-classification prefix="create" field="category_id" module="categories" label="Category" />
                    <x-catalog-classification prefix="create" field="brand_id" module="brands" label="Brand" />
                </div>
                <button type="button" data-create-button>Create product</button>
            </section>
        @endcan
        @can('catalog.products.edit')
            <section data-edit-panel hidden aria-labelledby="catalog-edit-title">
                <h2 id="catalog-edit-title">Edit product details</h2>
                <p data-edit-identity></p>
                <label>New name (required) <input data-edit-name maxlength="255" autocomplete="off"></label>
                <x-catalog-classification prefix="edit" field="category_id" module="categories" label="Category" />
                <x-catalog-classification prefix="edit" field="brand_id" module="brands" label="Brand" />
                <button type="button" data-edit-save>Save details</button>
                <button type="button" data-edit-cancel>Cancel</button>
            </section>
        @endcan
        @can('catalog.products.deactivate')
            <section data-deactivate-panel hidden aria-labelledby="product-deactivate-title" tabindex="-1">
                <h2 id="product-deactivate-title">Inactivate product</h2>
                <p data-deactivate-identity></p>
                <p>This preserves the product code and history. No stock movement, deletion or reactivation occurs.</p>
                <label><input type="checkbox" data-deactivate-confirm> I confirm this product should become inactive.</label>
                <button type="button" data-deactivate-save disabled>Inactivate product</button>
                <button type="button" data-deactivate-cancel>Cancel</button>
            </section>
        @endcan
    </fieldset>
</section>
@endsection
