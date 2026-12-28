@extends('layouts.auth')
@section('title', 'Activate Your Account')
@section('description', 'Set your initial password (15–128 characters) to activate your Glad ERP account.')
@section('workspace-footer', 'Single-use 24-hour invitation activation')
@section('content')
<div class="auth-standalone-center">
    <section class="panel auth-card auth-standalone-card" aria-label="Account activation">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Account Onboarding</p>
                <h1>Set Your Password</h1>
            </div>
            <span class="subtle-tag">24h Link</span>
        </div>
        <div class="auth-body">
            @if($errors->any())
                <div class="auth-message auth-message-error" role="alert">
                    <ul style="margin:0;padding-left:18px;">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <p class="auth-copy">Choose a strong password between <strong>15 and 128 characters</strong>. Once activated, sign in with your email and new password.</p>

            <form method="post" action="{{ route('erp.invitation.activate', ['user' => $userId], false) }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="auth-field">
                    <label for="invite-password">New Password <span class="auth-required">Required</span></label>
                    <input id="invite-password" type="password" name="password" minlength="15" maxlength="128" autocomplete="new-password" required placeholder="At least 15 characters">
                </div>
                <div class="auth-field">
                    <label for="invite-password-confirm">Confirm Password <span class="auth-required">Required</span></label>
                    <input id="invite-password-confirm" type="password" name="password_confirmation" minlength="15" maxlength="128" autocomplete="new-password" required placeholder="Re-enter your password">
                </div>
                <button class="auth-primary" type="submit">Activate Account</button>
            </form>

            <p style="margin-top:14px;text-align:center;">
                <a href="{{ $loginUrl }}">Return to Sign In</a>
            </p>
        </div>
    </section>
</div>
@endsection
