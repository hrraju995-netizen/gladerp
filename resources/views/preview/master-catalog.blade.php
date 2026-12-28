@extends('layouts.preview')
@section('title', ucfirst($kind->value))
@section('description', 'Search, create and maintain master records')
@section('workspace-mode', 'Protected catalog')
@section('workspace-footer', 'Master catalog source · runtime verification pending')
@section('workspace-notice')
    <div class="preview-notice"><p>Protected integration screen; activation and verification are pending. Once enabled, Save and Inactivate send real requests. This is not the browser-only draft preview. Codes stay reserved; there is no delete or reactivation control.</p></div>
@endsection
@section('content')
    @php($isCustomers = $kind === \App\MasterDataKind::Customers)
    <nav class="master-draft-tabs" aria-label="Protected master catalogs">
        @if(\Illuminate\Support\Facades\Route::has('accounting.accounts.workspace'))
            @can('accounting.accounts.view')
                <a href="{{ route('accounting.accounts.workspace') }}">Chart of Accounts</a>
            @endcan
        @endif
        @foreach (\App\MasterDataKind::cases() as $destination)
            @can($destination->permission('view'))
                <a href="{{ route('catalog.'.$destination->value.'.workspace') }}" @if($kind === $destination) aria-current="page" @endif>{{ ucfirst($destination->value) }}</a>
            @endcan
        @endforeach
        @can('security.warehouse-assignments.view')
            <a href="{{ route('catalog.warehouse-assignments.workspace') }}">Warehouse assignments</a>
        @endcan
    </nav>
    <section class="panel product-catalog master-catalog"
        data-master-catalog
        data-contacts="{{ $kind->hasContacts() ? 'true' : 'false' }}"
        data-customer-erp="{{ $isCustomers ? 'true' : 'false' }}"
        data-endpoint="{{ route('catalog.'.$kind->value.'.index', [], false) }}"
        @if($isCustomers) data-statement-base="/accounting/customers" @endif
        data-csrf="{{ csrf_token() }}"
        aria-label="{{ ucfirst($kind->value) }}">
        @if($isCustomers && (\Illuminate\Support\Facades\Route::has('catalog.customers.import.workspace') || \Illuminate\Support\Facades\Route::has('catalog.customers.export')))
            <div class="catalog-header-actions">
                <p style="margin:0;">{{ __('erp.catalog_import_banner') }}</p>
                <div class="catalog-action-group">
                    @if(\Illuminate\Support\Facades\Route::has('catalog.customers.export'))
                        <a class="btn-secondary-link" href="{{ route('catalog.customers.export', ['format' => 'xlsx']) }}">{{ __('erp.catalog_export_xlsx') }}</a>
                        <a class="btn-secondary-link" href="{{ route('catalog.customers.export', ['format' => 'csv']) }}">{{ __('erp.catalog_export_csv') }}</a>
                    @endif
                    @if(\Illuminate\Support\Facades\Route::has('catalog.customers.import.workspace'))
                        @can('catalog.customers.create')
                            <a class="btn-primary-solid" href="{{ route('catalog.customers.import.workspace') }}">{{ __('erp.catalog_import_btn') }}</a>
                        @endcan
                    @endif
                </div>
            </div>
        @endif
        @if($kind === \App\MasterDataKind::Warehouses)
            <p>Only assigned warehouses are listed. Creating a warehouse does not assign it or grant access. Assignment administration is pending.</p>
        @endif
        <p data-status role="status" aria-live="polite">JavaScript asset required. No records loaded.</p>
        <fieldset data-controls disabled>
            <legend>Search records</legend>
            <div class="master-draft-fields">
                <label>{{ $isCustomers ? __('erp.catalog_search_customer_label') : 'Code or name' }} <input data-search type="search" maxlength="255" autocomplete="off" @if($isCustomers) placeholder="{{ __('erp.catalog_search_customer_placeholder') }}" @endif></label>
                <label>State <select data-state><option value="active">Active</option><option value="inactive">Inactive</option><option value="all">All permitted records</option></select></label>
            </div>
            <button type="button" data-search-button>Search / reload</button>
            <div class="catalog-table-scroll">
                <table class="{{ $isCustomers ? 'customer-erp-table' : '' }}">
                    <caption>{{ ucfirst($kind->value) }} — authorized records</caption>
                    <thead>
                        <tr>
                            @if($isCustomers)
                                <th scope="col">Code</th>
                                <th scope="col">{{ __('erp.cust_th_identity') }}</th>
                                <th scope="col">{{ __('erp.cust_th_contact') }}</th>
                                <th scope="col">{{ __('erp.cust_th_location') }}</th>
                                <th scope="col">{{ __('erp.cust_th_terms') }}</th>
                                <th scope="col">{{ __('erp.cust_th_balance') }}</th>
                                <th scope="col">State</th>
                                <th scope="col">Action</th>
                            @else
                                <th scope="col">Code</th>
                                <th scope="col">Name</th>
                                <th scope="col">State</th>
                                <th scope="col">Action</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody data-rows></tbody>
                </table>
            </div>
            <p data-page>No results loaded.</p>
            <button type="button" data-previous disabled>Previous</button><button type="button" data-next disabled>Next</button>
            @can($kind->permission('create'))
                <section aria-labelledby="master-create-title" class="master-subpanel">
                    <h2 id="master-create-title">New record</h2>
                    <div class="master-draft-fields {{ $isCustomers ? 'customer-erp-grid' : '' }}">
                        <label>Code (required, cannot change later) <input data-create-code maxlength="255" autocomplete="off"></label>
                        <label>Name (required) <input data-create-name maxlength="255" autocomplete="off"></label>
                        @if($isCustomers)
                            <label>{{ __('erp.cust_company_name') }} <input data-create-company_name maxlength="255" autocomplete="off"></label>
                            <label>{{ __('erp.cust_contact_person') }} <input data-create-contact_person maxlength="255" autocomplete="off"></label>
                        @endif
                        @if($kind->hasContacts())
                            <label>Phone (optional) <input data-create-phone type="tel" maxlength="64" autocomplete="off"></label>
                        @endif
                        @if($isCustomers)
                            <label>{{ __('erp.cust_alt_phone') }} <input data-create-alt_phone type="tel" maxlength="64" autocomplete="off"></label>
                            <label>{{ __('erp.cust_email') }} <input data-create-email type="email" maxlength="255" autocomplete="off"></label>
                            <label>{{ __('erp.cust_group') }} <input data-create-customer_group maxlength="100" autocomplete="off" placeholder="Dealer / Retailer / Corporate"></label>
                            <label>{{ __('erp.cust_tax_id') }} <input data-create-tax_id maxlength="100" autocomplete="off" placeholder="BIN / TIN / Trade License"></label>
                            <label>{{ __('erp.cust_district') }} <input data-create-district maxlength="120" autocomplete="off"></label>
                            <label>{{ __('erp.cust_area') }} <input data-create-area maxlength="160" autocomplete="off"></label>
                            <label>{{ __('erp.cust_credit_limit') }} <input data-create-credit_limit_bdt type="number" step="0.01" min="0" autocomplete="off"></label>
                            <label>{{ __('erp.cust_credit_days') }} <input data-create-credit_days type="number" step="1" min="0" max="3650" autocomplete="off"></label>
                            <label>{{ __('erp.cust_salesperson') }} <input data-create-salesperson maxlength="160" autocomplete="off"></label>
                            <label>{{ __('erp.cust_opening_advance') }} <input data-create-opening_advance_bdt type="number" step="0.01" min="0" autocomplete="off"></label>
                        @endif
                        @if($kind->hasContacts())
                            <label>Address (optional) <textarea data-create-address maxlength="2000" rows="2" autocomplete="off"></textarea></label>
                        @endif
                        @if($isCustomers)
                            <label>{{ __('erp.cust_shipping_address') }} <textarea data-create-shipping_address maxlength="2000" rows="2" autocomplete="off"></textarea></label>
                            <label>{{ __('erp.cust_notes') }} <textarea data-create-notes maxlength="2000" rows="2" autocomplete="off"></textarea></label>
                        @endif
                    </div>
                    <button type="button" data-create>Create record</button>
                </section>
            @endcan
            <section data-details hidden aria-labelledby="master-details-title" tabindex="-1" class="master-subpanel">
                <h2 id="master-details-title">Record details</h2>
                <dl data-summary class="{{ $isCustomers ? 'customer-detail-grid' : '' }}"></dl>
                @can($kind->permission('edit'))
                    <div data-editor hidden>
                        <h3>Edit details</h3>
                        <div class="master-draft-fields {{ $isCustomers ? 'customer-erp-grid' : '' }}">
                            <label>Name (required) <input data-edit-name maxlength="255" autocomplete="off"></label>
                            @if($isCustomers)
                                <label>{{ __('erp.cust_company_name') }} <input data-edit-company_name maxlength="255" autocomplete="off"></label>
                                <label>{{ __('erp.cust_contact_person') }} <input data-edit-contact_person maxlength="255" autocomplete="off"></label>
                            @endif
                            @if($kind->hasContacts())
                                <label>Phone (optional) <input data-edit-phone type="tel" maxlength="64" autocomplete="off"></label>
                            @endif
                            @if($isCustomers)
                                <label>{{ __('erp.cust_alt_phone') }} <input data-edit-alt_phone type="tel" maxlength="64" autocomplete="off"></label>
                                <label>{{ __('erp.cust_email') }} <input data-edit-email type="email" maxlength="255" autocomplete="off"></label>
                                <label>{{ __('erp.cust_group') }} <input data-edit-customer_group maxlength="100" autocomplete="off"></label>
                                <label>{{ __('erp.cust_tax_id') }} <input data-edit-tax_id maxlength="100" autocomplete="off"></label>
                                <label>{{ __('erp.cust_district') }} <input data-edit-district maxlength="120" autocomplete="off"></label>
                                <label>{{ __('erp.cust_area') }} <input data-edit-area maxlength="160" autocomplete="off"></label>
                                <label>{{ __('erp.cust_credit_limit') }} <input data-edit-credit_limit_bdt type="number" step="0.01" min="0" autocomplete="off"></label>
                                <label>{{ __('erp.cust_credit_days') }} <input data-edit-credit_days type="number" step="1" min="0" max="3650" autocomplete="off"></label>
                                <label>{{ __('erp.cust_salesperson') }} <input data-edit-salesperson maxlength="160" autocomplete="off"></label>
                                <label>{{ __('erp.cust_opening_advance') }} <input data-edit-opening_advance_bdt type="number" step="0.01" min="0" autocomplete="off"></label>
                            @endif
                            @if($kind->hasContacts())
                                <label>Address (optional) <textarea data-edit-address maxlength="2000" rows="2" autocomplete="off"></textarea></label>
                            @endif
                            @if($isCustomers)
                                <label>{{ __('erp.cust_shipping_address') }} <textarea data-edit-shipping_address maxlength="2000" rows="2" autocomplete="off"></textarea></label>
                                <label>{{ __('erp.cust_notes') }} <textarea data-edit-notes maxlength="2000" rows="2" autocomplete="off"></textarea></label>
                            @endif
                        </div>
                        <p>@if($kind->hasContacts()) Empty optional fields clear those values. @endif Code cannot be changed.</p>
                        <button type="button" data-save>Save details</button>
                    </div>
                @endcan
                @can($kind->permission('deactivate'))
                    <div data-inactivation hidden>
                        <label class="master-confirm"><input data-confirm type="checkbox"> I confirm this record should become inactive. Its code will remain reserved.</label>
                        <button type="button" data-deactivate disabled>Inactivate record</button>
                    </div>
                @endcan
                <button type="button" data-close>Close details</button>
            </section>
        </fieldset>
    </section>
@endsection
