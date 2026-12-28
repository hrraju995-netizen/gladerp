@extends('layouts.auth')
@section('title', __('erp.sign_in_page_title'))
@section('description', __('erp.sign_in_page_desc'))
@section('workspace-footer', __('erp.sign_in_footer'))
@section('workspace-notice')
@if(($databaseReady ?? true) === false)
<div class="auth-message auth-message-error auth-standalone-notice" role="alert">
    <strong>{{ __('erp.db_error_title') }}</strong>
    <p>{{ __('erp.db_error_body') }}</p>
</div>
@endif
@endsection
@section('content')
<div class="auth-standalone-center">
    <section class="panel auth-card auth-standalone-card" data-erp-login
        data-endpoint-sign-in="{{ $endpoints['signIn'] }}"
        data-endpoint-enroll-begin="{{ $endpoints['enrollBegin'] }}"
        data-endpoint-enroll-details="{{ $endpoints['enrollDetails'] }}"
        data-endpoint-enroll-confirm="{{ $endpoints['enrollConfirm'] }}"
        data-endpoint-challenge="{{ $endpoints['challenge'] }}"
        data-endpoint-hub="{{ $endpoints['hub'] }}"
        data-csrf="{{ csrf_token() }}"
        data-label-show="{{ __('erp.show') }}"
        data-label-hide="{{ __('erp.hide') }}"
        data-msg-verifying="{{ __('erp.msg_verifying') }}"
        data-msg-success="{{ __('erp.msg_success') }}"
        data-msg-required="{{ __('erp.msg_required') }}"
        data-msg-sign-in-failed="{{ __('erp.msg_sign_in_failed') }}"
        data-msg-enroll-prompt="{{ __('erp.msg_enroll_prompt') }}"
        data-msg-challenge-prompt="{{ __('erp.msg_challenge_prompt') }}"
        data-msg-generating-qr="{{ __('erp.msg_generating_qr') }}"
        data-msg-scan-qr="{{ __('erp.msg_scan_qr') }}"
        data-msg-invalid-totp="{{ __('erp.msg_invalid_totp') }}"
        data-msg-mfa-done="{{ __('erp.msg_mfa_done') }}"
        data-msg-code-or-recovery="{{ __('erp.msg_code_or_recovery') }}"
        data-msg-verifying-mfa="{{ __('erp.msg_verifying_mfa') }}"
        data-msg-mfa-failed="{{ __('erp.msg_mfa_failed') }}"
        aria-label="{{ __('erp.sign_in_title') }}">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">{{ __('erp.sign_in_eyebrow') }}</p>
                <h1>{{ __('erp.sign_in_title') }}</h1>
            </div>
            <span class="subtle-tag">{{ ($mfaRequired ?? true) ? __('erp.mfa_badge') : __('erp.one_step_badge') }}</span>
        </div>
        <div class="auth-body">
            <p class="auth-demo-note" data-login-status role="status" aria-live="polite">{{ __('erp.status_prompt') }}</p>
            @if(session('recovery_status'))
                <p class="auth-message" role="status">{{ session('recovery_status') }}</p>
            @endif
            @if(request()->query('activated') === '1')
                <div class="auth-message" role="status" style="background:#ecfdf5;border:1px solid #10b981;color:#065f46;padding:10px 12px;border-radius:8px;margin-bottom:12px;">
                    <strong>Account activated!</strong> Sign in below using your email and newly created password.
                </div>
            @endif
            <p class="auth-message auth-message-error" data-login-error role="alert" hidden></p>

            <div data-login-step="credentials">
                <div class="auth-field">
                    <label for="erp-login-email">{{ __('erp.email_label') }} <span class="auth-required">{{ __('erp.required') }}</span></label>
                    <input id="erp-login-email" type="email" data-login-email autocomplete="username" maxlength="255" spellcheck="false" placeholder="{{ __('erp.email_placeholder') }}">
                </div>
                <div class="auth-field">
                    <label for="erp-login-password">{{ __('erp.password_label') }} <span class="auth-required">{{ __('erp.required') }}</span></label>
                    <div class="password-input-wrap">
                        <input id="erp-login-password" type="password" data-login-password autocomplete="current-password" maxlength="255" placeholder="{{ __('erp.password_placeholder') }}">
                        <button type="button" class="password-toggle-btn" data-password-toggle aria-label="{{ __('erp.show') }}">{{ __('erp.show') }}</button>
                    </div>
                </div>
                <label class="remember-row">
                    <input type="checkbox" data-login-remember checked>
                    <span>{{ __('erp.remember_me') }}</span>
                </label>
                <button class="auth-primary" type="button" data-login-submit>{{ __('erp.sign_in_button') }}</button>
                <p><a href="{{ route('password.request', [], false) }}">{{ __('erp.forgot_password_title') }}</a></p>
            </div>

            <div data-login-step="mfa-enrollment" hidden>
                <h2 class="auth-intro">{{ __('erp.mfa_setup_title') }}</h2>
                <p class="auth-copy">{{ __('erp.mfa_setup_desc') }}</p>
                <button class="auth-secondary" type="button" data-enroll-begin>{{ __('erp.mfa_enroll_begin') }}</button>
                <div class="auth-mfa-placeholder" data-enroll-qr aria-label="Authenticator QR code"></div>
                <pre class="auth-mfa-placeholder" data-enroll-recovery hidden aria-label="MFA recovery codes"></pre>
                <div class="auth-field">
                    <label for="erp-enroll-code">{{ __('erp.mfa_enroll_code') }}</label>
                    <input id="erp-enroll-code" type="text" inputmode="numeric" maxlength="6" data-enroll-code autocomplete="one-time-code">
                </div>
                <button class="auth-primary" type="button" data-enroll-confirm>{{ __('erp.mfa_enroll_confirm') }}</button>
            </div>

            <div data-login-step="mfa-challenge" hidden>
                <h2 class="auth-intro">{{ __('erp.mfa_challenge_title') }}</h2>
                <p class="auth-copy">{{ __('erp.mfa_challenge_desc') }}</p>
                <div class="auth-field">
                    <label for="erp-challenge-code">{{ __('erp.totp_label') }}</label>
                    <input id="erp-challenge-code" type="text" inputmode="numeric" maxlength="6" data-challenge-code autocomplete="one-time-code">
                </div>
                <div class="auth-field">
                    <label for="erp-challenge-recovery">{{ __('erp.recovery_label') }}</label>
                    <input id="erp-challenge-recovery" type="text" maxlength="64" data-challenge-recovery autocomplete="off">
                </div>
                <button class="auth-primary" type="button" data-challenge-submit>{{ __('erp.verify_button') }}</button>
            </div>
        </div>
    </section>
</div>
@endsection
