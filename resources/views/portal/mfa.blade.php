@extends('layouts.auth')
@section('title', __('erp.mfa_gate_title'))
@section('description', __('erp.mfa_gate_desc'))
@section('workspace-footer', __('erp.sign_in_footer'))
@section('workspace-notice')
<div class="preview-notice auth-standalone-notice"><span class="notice-icon" aria-hidden="true">!</span><p>{{ __('erp.mfa_gate_notice') }}</p></div>
@endsection
@section('content')
<div class="auth-standalone-center">
    <section class="panel auth-card auth-standalone-card" data-erp-mfa-gate data-sign-out-url="{{ $signOutUrl }}" data-login-url="{{ $loginUrl }}" data-csrf="{{ csrf_token() }}" aria-label="{{ __('erp.mfa_gate_title') }}">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">{{ __('erp.sign_in_eyebrow') }}</p>
                <h1>{{ __('erp.mfa_gate_heading') }}</h1>
            </div>
        </div>
        <div class="auth-body">
            <p>{{ __('erp.mfa_gate_signed_in') }} <strong>{{ $userEmail }}</strong></p>
            <p data-signout-status role="status" aria-live="polite"></p>
            <button type="button" class="auth-primary" data-erp-signout>{{ __('erp.mfa_gate_signout') }}</button>
        </div>
    </section>
</div>
@endsection
