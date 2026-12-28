@extends('layouts.preview')
@section('title', __('erp.import_title'))
@section('description', __('erp.import_desc'))
@section('workspace-mode', __('erp.import_mode'))
@section('workspace-footer', __('erp.import_footer'))
@section('workspace-notice')
<div class="preview-notice">
    <span class="notice-icon" aria-hidden="true">✓</span>
    <p>{{ __('erp.import_notice') }}</p>
</div>
@endsection
@section('content')
<nav class="master-draft-tabs" aria-label="Customer workspaces">
    <a href="{{ route('catalog.customers.workspace') }}">{{ __('erp.import_tab_directory') }}</a>
    <a href="{{ route('catalog.customers.import.workspace') }}" aria-current="page">{{ __('erp.import_tab_import') }}</a>
    @if(\Illuminate\Support\Facades\Route::has('accounting.receivable-aging'))
        <a href="{{ route('accounting.receivable-aging', ['as_of_date' => $defaultOpeningDate]) }}">{{ __('erp.import_tab_aging') }}</a>
    @endif
    @if(\Illuminate\Support\Facades\Route::has('accounting.statements'))
        <a href="{{ route('accounting.statements') }}">{{ __('erp.import_tab_statements') }}</a>
    @endif
</nav>

<section class="panel product-catalog customer-import-panel"
    data-customer-import
    data-preview-url="{{ route('catalog.customers.import.preview', [], false) }}"
    data-execute-url="{{ route('catalog.customers.import.execute', [], false) }}"
    data-directory-url="{{ route('catalog.customers.workspace', [], false) }}"
    data-csrf="{{ csrf_token() }}"
    aria-label="{{ __('erp.import_title') }}">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">{{ __('erp.import_step1_eyebrow') }}</p>
            <h2>{{ __('erp.import_step1_title') }}</h2>
        </div>
        <div class="catalog-action-group">
            @if(\Illuminate\Support\Facades\Route::has('catalog.customers.import.template-xlsx'))
                <a class="btn-secondary-link" href="{{ route('catalog.customers.import.template-xlsx') }}">{{ __('erp.import_download_template_xlsx') }}</a>
            @endif
            <a class="btn-secondary-link" href="{{ route('catalog.customers.import.template') }}">{{ __('erp.import_download_template') }}</a>
            @if(\Illuminate\Support\Facades\Route::has('catalog.customers.export'))
                <a class="btn-secondary-link" href="{{ route('catalog.customers.export', ['format' => 'xlsx']) }}">{{ __('erp.import_export_current_xlsx') }}</a>
            @endif
        </div>
    </div>

    <div class="import-body">
        <p class="import-status-banner" data-import-status role="status" aria-live="polite">
            {{ __('erp.import_status_ready') }}
        </p>
        <p class="auth-message auth-message-error" data-import-error role="alert" hidden></p>

        <div class="import-dropzone" data-import-dropzone>
            <input id="customer-import-file" type="file" accept=".xlsx,.xls,.csv,.tsv,.txt" data-import-file>
            <p class="import-file-hint" data-import-filename>{{ __('erp.import_file_hint') }}</p>
        </div>

        <div class="master-draft-fields import-options-grid">
            <div class="field-group">
                <label for="import-opening-date">{{ __('erp.import_default_date') }}</label>
                <input id="import-opening-date" type="date" value="{{ $defaultOpeningDate }}" data-import-date>
            </div>
            <div class="field-group">
                <label for="import-offset-account">{{ __('erp.import_offset_account') }}</label>
                <select id="import-offset-account" data-import-offset>
                    @foreach($offsetAccounts as $account)
                        <option value="{{ $account['code'] }}">{{ $account['label'] }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="import-toggles">
            <label class="remember-row">
                <input type="checkbox" data-import-auto-code checked>
                <span>{{ __('erp.import_auto_code') }}</span>
            </label>
            <label class="remember-row">
                <input type="checkbox" data-import-update-existing>
                <span>{{ __('erp.import_update_existing') }}</span>
            </label>
            <label class="remember-row">
                <input type="checkbox" data-import-skip-invalid>
                <span>{{ __('erp.import_skip_invalid') }}</span>
            </label>
        </div>

        <div class="import-actions">
            <button type="button" class="btn-primary-solid" data-import-preview-btn>{{ __('erp.import_preview_btn') }}</button>
        </div>

        <div class="import-step-card" data-import-preview-section hidden>
            <div class="import-step-header">
                <div>
                    <p class="eyebrow">{{ __('erp.import_step2_eyebrow') }}</p>
                    <h3>{{ __('erp.import_step2_title') }} <span class="subtle-tag" data-import-matched-badge>0 matched</span></h3>
                </div>
                <button type="button" class="btn-secondary-inline" data-import-remap-btn>{{ __('erp.import_remap_btn') }}</button>
            </div>

            <div class="import-mapping-groups" data-import-mapping-grid>
                <div class="import-map-group">
                    <h4>{{ __('erp.import_grp_identity') }}</h4>
                    <div class="master-draft-fields import-mapping-grid">
                        <div class="field-group"><label for="map-code">{{ __('erp.import_col_code') }}</label><select id="map-code" data-map-field="code"></select></div>
                        <div class="field-group"><label for="map-name">{{ __('erp.import_col_name') }}</label><select id="map-name" data-map-field="name"></select></div>
                        <div class="field-group"><label for="map-company">{{ __('erp.import_col_company') }}</label><select id="map-company" data-map-field="company_name"></select></div>
                        <div class="field-group"><label for="map-contact">{{ __('erp.import_col_contact') }}</label><select id="map-contact" data-map-field="contact_person"></select></div>
                        <div class="field-group"><label for="map-phone">{{ __('erp.import_col_phone') }}</label><select id="map-phone" data-map-field="phone"></select></div>
                        <div class="field-group"><label for="map-alt-phone">{{ __('erp.import_col_alt_phone') }}</label><select id="map-alt-phone" data-map-field="alt_phone"></select></div>
                        <div class="field-group"><label for="map-email">{{ __('erp.import_col_email') }}</label><select id="map-email" data-map-field="email"></select></div>
                    </div>
                </div>

                <div class="import-map-group">
                    <h4>{{ __('erp.import_grp_location') }}</h4>
                    <div class="master-draft-fields import-mapping-grid">
                        <div class="field-group"><label for="map-district">{{ __('erp.import_col_district') }}</label><select id="map-district" data-map-field="district"></select></div>
                        <div class="field-group"><label for="map-area">{{ __('erp.import_col_area') }}</label><select id="map-area" data-map-field="area"></select></div>
                        <div class="field-group"><label for="map-address">{{ __('erp.import_col_address') }}</label><select id="map-address" data-map-field="address"></select></div>
                        <div class="field-group"><label for="map-shipping">{{ __('erp.import_col_shipping') }}</label><select id="map-shipping" data-map-field="shipping_address"></select></div>
                        <div class="field-group"><label for="map-tax">{{ __('erp.import_col_tax') }}</label><select id="map-tax" data-map-field="tax_id"></select></div>
                    </div>
                </div>

                <div class="import-map-group">
                    <h4>{{ __('erp.import_grp_commercial') }}</h4>
                    <div class="master-draft-fields import-mapping-grid">
                        <div class="field-group"><label for="map-group">{{ __('erp.import_col_group') }}</label><select id="map-group" data-map-field="customer_group"></select></div>
                        <div class="field-group"><label for="map-credit-limit">{{ __('erp.import_col_credit_limit') }}</label><select id="map-credit-limit" data-map-field="credit_limit_bdt"></select></div>
                        <div class="field-group"><label for="map-credit-days">{{ __('erp.import_col_credit_days') }}</label><select id="map-credit-days" data-map-field="credit_days"></select></div>
                        <div class="field-group"><label for="map-salesperson">{{ __('erp.import_col_salesperson') }}</label><select id="map-salesperson" data-map-field="salesperson"></select></div>
                    </div>
                </div>

                <div class="import-map-group">
                    <h4>{{ __('erp.import_grp_financial') }}</h4>
                    <div class="master-draft-fields import-mapping-grid">
                        <div class="field-group"><label for="map-due">{{ __('erp.import_col_due') }}</label><select id="map-due" data-map-field="opening_due_bdt"></select></div>
                        <div class="field-group"><label for="map-advance">{{ __('erp.import_col_advance') }}</label><select id="map-advance" data-map-field="opening_advance_bdt"></select></div>
                        <div class="field-group"><label for="map-date">{{ __('erp.import_col_date') }}</label><select id="map-date" data-map-field="opening_date"></select></div>
                        <div class="field-group"><label for="map-status">{{ __('erp.import_col_status') }}</label><select id="map-status" data-map-field="is_active"></select></div>
                        <div class="field-group"><label for="map-notes">{{ __('erp.import_col_notes') }}</label><select id="map-notes" data-map-field="notes"></select></div>
                    </div>
                </div>
            </div>

            <div class="kpi-grid" data-import-kpis>
                <article class="kpi-card"><span class="kpi-label">{{ __('erp.import_kpi_total') }}</span><strong class="kpi-value" data-kpi-total>0</strong></article>
                <article class="kpi-card"><span class="kpi-label">{{ __('erp.import_kpi_valid') }}</span><strong class="kpi-value" data-kpi-valid>0</strong></article>
                <article class="kpi-card"><span class="kpi-label">{{ __('erp.import_kpi_new') }}</span><strong class="kpi-value" data-kpi-new>0</strong></article>
                <article class="kpi-card"><span class="kpi-label">{{ __('erp.import_kpi_due') }}</span><strong class="kpi-value" data-kpi-due>0.00</strong></article>
                <article class="kpi-card"><span class="kpi-label">{{ __('erp.import_kpi_advance') }}</span><strong class="kpi-value" data-kpi-advance>0.00</strong></article>
                <article class="kpi-card"><span class="kpi-label">{{ __('erp.import_kpi_errors') }}</span><strong class="kpi-value" data-kpi-errors>0</strong></article>
            </div>

            <div class="catalog-table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('erp.import_th_row') }}</th>
                            <th scope="col">{{ __('erp.import_th_code') }}</th>
                            <th scope="col">{{ __('erp.import_th_customer_company') }}</th>
                            <th scope="col">{{ __('erp.import_th_contact_phone') }}</th>
                            <th scope="col">{{ __('erp.import_th_location_tax') }}</th>
                            <th scope="col">{{ __('erp.import_th_group_credit') }}</th>
                            <th scope="col">{{ __('erp.import_th_due_advance') }}</th>
                            <th scope="col">{{ __('erp.import_th_date') }}</th>
                            <th scope="col">{{ __('erp.import_th_status') }}</th>
                        </tr>
                    </thead>
                    <tbody data-import-preview-rows></tbody>
                </table>
            </div>

            <div class="import-actions">
                <button type="button" class="btn-primary-solid" data-import-execute-btn disabled>{{ __('erp.import_execute_btn') }}</button>
            </div>
        </div>

        <div class="import-step-card import-result-card" data-import-result-section hidden>
            <div class="import-step-header">
                <div>
                    <p class="eyebrow">{{ __('erp.import_step3_eyebrow') }}</p>
                    <h3>{{ __('erp.import_step3_title') }}</h3>
                </div>
                <a class="btn-primary-solid" href="{{ route('catalog.customers.workspace') }}">{{ __('erp.import_open_directory_btn') }}</a>
            </div>
            <p data-import-result-summary></p>
            <div class="catalog-table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('erp.import_th_code') }}</th>
                            <th scope="col">{{ __('erp.import_th_customer_company') }}</th>
                            <th scope="col">{{ __('erp.import_th_contact_phone') }}</th>
                            <th scope="col">{{ __('erp.import_th_location_tax') }}</th>
                            <th scope="col">{{ __('erp.import_th_group_credit') }}</th>
                            <th scope="col">{{ __('erp.import_th_posted_due') }}</th>
                            <th scope="col">{{ __('erp.import_th_statement') }}</th>
                        </tr>
                    </thead>
                    <tbody data-import-result-rows></tbody>
                </table>
            </div>
        </div>
    </div>
</section>
@endsection
