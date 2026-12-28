@extends('layouts.auth')
@section('title', __($reset ? 'erp.reset_password_title' : 'erp.forgot_password_title'))
@section('content')
<div class="auth-standalone-center">
    <section class="panel auth-card auth-standalone-card" aria-labelledby="password-recovery-heading">
        <div class="panel-heading">
            <h1 id="password-recovery-heading">{{ __($reset ? 'erp.reset_password_title' : 'erp.forgot_password_title') }}</h1>
        </div>
        <div class="auth-body">
            @if(session('recovery_status'))
                <p class="auth-message" role="status">{{ session('recovery_status') }}</p>
            @endif

            @if($reset)
                @if($resetError)
                    <p class="auth-message auth-message-error" role="alert">{{ $resetError }}</p>
                @endif
                <p id="reset-link-help" @if($token) hidden @endif>{{ __('erp.reset_link_help') }}</p>
                <form id="reset-password-form" method="post" action="{{ route('password.update', [], false) }}" @if(!$token) hidden @endif>
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <p class="auth-copy">{{ __('erp.reset_password_hint') }}</p>
                    <div class="auth-field">
                        <label for="reset-password">{{ __('erp.new_password_label') }}</label>
                        <input id="reset-password" type="password" name="password" minlength="15" maxlength="128" autocomplete="new-password" required>
                    </div>
                    <div class="auth-field">
                        <label for="reset-password-confirmation">{{ __('erp.confirm_password_label') }}</label>
                        <input id="reset-password-confirmation" type="password" name="password_confirmation" minlength="15" maxlength="128" autocomplete="new-password" required>
                    </div>
                    <button class="auth-primary" type="submit">{{ __('erp.reset_password_title') }}</button>
                </form>
                <p><a href="{{ route('password.request', [], false) }}">{{ __('erp.forgot_password_title') }}</a></p>
                <script>
                    const resetForm = document.getElementById('reset-password-form');
                    const resetToken = new URLSearchParams(location.hash.slice(1)).get('token');
                    if (resetToken) {
                        history.replaceState(null, '', location.pathname + location.search);
                        if (/^[A-Za-z0-9+/=]{1,2048}$/.test(resetToken)) {
                            resetForm.elements.namedItem('token').value = resetToken;
                            resetForm.hidden = false;
                            document.getElementById('reset-link-help').hidden = true;
                        }
                    }
                </script>
            @else
                <p class="auth-copy">{{ __('erp.forgot_password_hint') }}</p>
                @error('email')
                    <p class="auth-message auth-message-error" role="alert">{{ $message }}</p>
                @enderror
                <form method="post" action="{{ route('password.email', [], false) }}">
                    @csrf
                    <div class="auth-field">
                        <label for="recovery-email">{{ __('erp.email_label') }}</label>
                        <input id="recovery-email" name="email" type="email" value="{{ old('email') }}" maxlength="255" autocomplete="username" required>
                    </div>
                    <button class="auth-primary" type="submit">{{ __('erp.send_reset_link') }}</button>
                </form>
            @endif

            <p><a href="{{ route('erp.login', [], false) }}">{{ __('erp.sign_in_button') }}</a></p>
        </div>
    </section>
</div>
@endsection
