@extends('layouts.preview')
@section('title', __('erp.hub_title'))
@section('description', __('erp.hub_desc'))
@section('workspace-mode', __('erp.hub_mode'))
@section('workspace-footer', __('erp.hub_footer'))
@section('workspace-notice')
<div class="preview-notice"><span class="notice-icon" aria-hidden="true">✓</span><p><strong>{{ __('erp.hub_welcome', ['name' => $user['name'], 'email' => $user['email']]) }}</strong> · {{ __('erp.hub_fiscal_year', ['code' => $fiscalPeriod['code'], 'start' => $fiscalPeriod['start'], 'end' => $fiscalPeriod['end']]) }} · {{ __('erp.hub_only_authorized') }}</p></div>
@endsection
@section('content')
<div class="hub-hero">
    <div>
        <h2>{{ __('erp.hub_hero_title') }}</h2>
        <p>{{ __('erp.hub_hero_desc') }}</p>
    </div>
    <div class="hub-hero-actions">
        @if(\Illuminate\Support\Facades\Route::has('catalog.customers.import.workspace'))
            <a class="btn-hero-cta" href="{{ route('catalog.customers.import.workspace') }}">{{ __('erp.hub_cta_import') }}</a>
        @endif
        @if(\Illuminate\Support\Facades\Route::has('catalog.customers.workspace'))
            <a class="btn-secondary-link" href="{{ route('catalog.customers.workspace') }}">{{ __('erp.hub_cta_customers') }}</a>
        @endif
    </div>
</div>

<section class="panel" data-erp-hub data-sign-out-url="{{ $signOutUrl }}" data-login-url="{{ $loginUrl }}" data-csrf="{{ csrf_token() }}" aria-label="{{ __('erp.brand_name') }} Module Directory">
    <div class="hub-toolbar">
        <label class="hub-search-label">
            {{ __('erp.hub_search_label') }}
            <input type="search" data-hub-search placeholder="{{ __('erp.hub_search_placeholder') }}" autocomplete="off">
        </label>
        <button type="button" class="btn-secondary-inline" data-erp-signout>{{ __('erp.hub_sign_out') }}</button>
    </div>
    <p data-signout-status role="status" aria-live="polite" style="padding:0 22px;margin:0;"></p>
    @foreach($sections as $section)
        <div class="hub-section" data-hub-section>
            <div class="hub-section-header">
                <h3>{{ $section['heading'] }}</h3>
                <span class="subtle-tag">{{ __('erp.hub_modules_badge', ['count' => count($section['modules'])]) }}</span>
            </div>
            <div class="hub-grid">
                @foreach($section['modules'] as $module)
                    <article class="hub-card {{ $section['tone'] ?? 'tone-emerald' }} {{ $module['allowed'] ? '' : 'is-restricted' }}" data-hub-card data-search-text="{{ strtolower($module['title'].' '.$module['description'].' '.$module['ability']) }}">
                        <div>
                            <div class="hub-card-top">
                                <span class="hub-card-icon" aria-hidden="true">{{ $module['symbol'] ?? '◇' }}</span>
                                <span class="hub-card-arrow" aria-hidden="true">↗</span>
                            </div>
                            <h4>{{ $module['title'] }}</h4>
                            <p>{{ $module['description'] }}</p>
                        </div>
                        @if($module['allowed'])
                            <a class="hub-card-link" href="{{ $module['href'] }}" data-hub-link>{{ __('erp.hub_open_workspace') }}</a>
                        @else
                            <span class="subtle-tag" aria-disabled="true">{{ __('erp.hub_access_restricted', ['ability' => $module['ability']]) }}</span>
                        @endif
                    </article>
                @endforeach
            </div>
        </div>
    @endforeach
</section>
@endsection
