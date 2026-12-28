@extends('layouts.preview')
@section('title', $title)
@section('description', 'Authentication & access · ইন্টারফেসের নমুনা, বাস্তব sign-in নয়।')
@section('content')
    <div class="auth-workspace" lang="en">
        <section class="panel auth-card" aria-labelledby="auth-heading">
            <div class="panel-heading">
                <div><p class="eyebrow">GLAD ERP / ACCOUNT ACCESS</p><h2 id="auth-heading">{{ $title }}</h2></div>
                <span class="subtle-tag">Demo only</span>
            </div>
            <div class="auth-body">
                <p class="auth-demo-note" id="auth-demo-note">Presentation only. No sign-in, email, password change or permission check occurs here. Fields and action buttons are disabled. Do not enter real credentials.</p>

                @if($screen === 'login')
                    <p class="auth-intro">Welcome to Glad ERP</p>
                    <p class="auth-copy">Your workspace starts with your company account.</p>
                    @if($state === 'invalid')
                        <div class="auth-message auth-message-error" role="alert" aria-labelledby="auth-error-title">
                            <strong id="auth-error-title">Example error: unable to sign in</strong>
                            <p>Email or password could not be verified. Check your details and try again.</p>
                            <p class="auth-hint">Synthetic message; no credentials were checked.</p>
                        </div>
                    @endif
                    <div role="group" aria-label="Login fields — disabled preview" aria-describedby="auth-demo-note">
                        <x-preview.auth-field id="preview-login-email" type="email" label="Email address" hint="Company account email. Entry is disabled in this preview." />
                        <x-preview.auth-field id="preview-login-password" type="password" label="Password" hint="Password entry is disabled in this preview." :error="$state === 'invalid' ? 'Example validation message: check your email and password.' : null" />
                        <div class="auth-link-row"><a href="{{ route('preview.auth.forgot-password') }}">Forgot password? View screen</a></div>
                        <button class="auth-primary" type="button" disabled aria-describedby="auth-demo-note">Sign in — unavailable in preview</button>
                    </div>
                @elseif($screen === 'recovery')
                    <p class="auth-intro">Recover account access</p>
                    <p class="auth-copy">The future recovery flow will guide eligible account holders through resetting their password.</p>
                    <div role="group" aria-label="Recovery fields — disabled preview" aria-describedby="auth-demo-note">
                        <x-preview.auth-field id="preview-recovery-email" type="email" label="Email address" hint="No email address is collected or checked in this preview." />
                        <button class="auth-primary" type="button" disabled aria-describedby="auth-demo-note">Request reset link — unavailable in preview</button>
                    </div>
                @elseif($screen === 'reset')
                    <p class="auth-intro">Choose a new password</p>
                    <p class="auth-copy">Presentation only: no reset link or token has been validated.</p>
                    <div role="group" aria-label="Password reset fields — disabled preview" aria-describedby="auth-demo-note">
                        <x-preview.auth-field id="preview-reset-password" type="password" label="New password" hint="15–128 characters; spaces and Unicode are allowed. Entry is disabled." />
                        <x-preview.auth-field id="preview-reset-confirmation" type="password" label="Confirm new password" hint="The future flow will require matching passwords. Entry is disabled." />
                        <button class="auth-primary" type="button" disabled aria-describedby="auth-demo-note">Reset password — unavailable in preview</button>
                    </div>
                @elseif($screen === 'mfa-setup')
                    <p class="auth-intro">Protect your company account</p>
                    <p class="auth-copy">An authenticator app adds a second check to your password. This screen demonstrates the setup flow; no account is enrolled.</p>
                    <ol class="auth-mfa-steps" aria-label="Authenticator setup steps">
                        <li><strong>Confirm your password</strong><span>Only your own eligible account can begin setup.</span></li>
                        <li><strong>Add the account to your authenticator</strong><span>A protected setup screen will display a QR code after verification.</span></li>
                        <li><strong>Confirm a code and safeguard recovery codes</strong><span>Setup confirmation alone does not grant ERP access.</span></li>
                    </ol>
                    <div role="group" aria-label="MFA setup fields — disabled preview" aria-describedby="auth-demo-note">
                        <x-preview.auth-field id="preview-mfa-password" type="password" label="Current password" hint="Never share your password or authenticator setup information. Entry is disabled." />
                        <button class="auth-primary" type="button" disabled aria-describedby="auth-demo-note">Begin setup — unavailable in preview</button>
                    </div>
                    <a class="auth-back-link" href="{{ route('preview.auth.mfa-confirm') }}">View setup confirmation example →</a>
                @elseif($screen === 'mfa-confirm')
                    <p class="auth-intro">Connect your authenticator</p>
                    <div class="auth-mfa-placeholder" role="note">
                        <strong>QR code intentionally not shown</strong>
                        <p>No enrollment secret, setup key or scannable code exists in this preview.</p>
                    </div>
                    <p class="auth-copy">In the future protected flow, add the account to your authenticator and enter its current six-digit code. Never send a setup screenshot to another person.</p>
                    <div role="group" aria-label="MFA confirmation fields — disabled preview" aria-describedby="auth-demo-note">
                        <x-preview.auth-field id="preview-mfa-confirm-password" type="password" label="Current password" hint="Password is checked again when confirming setup. Entry is disabled." />
                        <x-preview.auth-field id="preview-mfa-confirm-code" label="Authenticator code" hint="Six digits from your authenticator app. No code is collected or verified here." inputmode="numeric" :maxlength="6" />
                        <button class="auth-primary" type="button" disabled aria-describedby="auth-demo-note">Confirm setup — unavailable in preview</button>
                    </div>
                @elseif($screen === 'mfa-challenge' || $screen === 'mfa-recovery')
                    <p class="auth-intro">One more check before access</p>
                    <p class="auth-copy">The planned challenge window is five minutes. This is a static example, not an active challenge or countdown.</p>
                    <div role="group" aria-label="MFA challenge fields — disabled preview" aria-describedby="auth-demo-note">
                        @if($screen === 'mfa-challenge')
                            <x-preview.auth-field id="preview-mfa-challenge-code" label="Authenticator code" hint="Enter the current six-digit code in the future protected sign-in flow. Entry is disabled here." inputmode="numeric" :maxlength="6" />
                        @else
                            <x-preview.auth-field id="preview-mfa-recovery-code" label="Recovery code" hint="Use a securely stored recovery code in the future protected flow. No recovery code is accepted here." />
                        @endif
                        <button class="auth-primary" type="button" disabled aria-describedby="auth-demo-note">Verify sign-in — unavailable in preview</button>
                    </div>
                    <div class="auth-link-row">
                        @if($screen === 'mfa-challenge')
                            <a href="{{ route('preview.auth.mfa-recovery') }}">View recovery-code alternative</a>
                        @else
                            <a href="{{ route('preview.auth.mfa-challenge') }}">View authenticator-code alternative</a>
                        @endif
                    </div>
                    <p class="auth-hint">Successful MFA does not grant module, role or warehouse permissions.</p>
                @elseif($screen === 'mfa-codes')
                    <p class="auth-intro">Prepare for a lost authenticator</p>
                    <div class="auth-mfa-placeholder" role="note">
                        <strong>No recovery codes are displayed</strong>
                        <p>This preview never generates, retrieves, copies or downloads recovery codes.</p>
                    </div>
                    <ul class="auth-mfa-guidance">
                        <li>Store real recovery codes in a secure place you control.</li>
                        <li>Do not share them through chat, email or screenshots.</li>
                        <li>Using a recovery code must not bypass account-state or access checks.</li>
                    </ul>
                    <p class="auth-hint">Protected display and concurrent single-use verification still require backend integration and testing.</p>
                @elseif($screen === 'mfa-expired')
                    <div class="auth-message auth-message-error" role="status">
                        <strong>Example: start sign-in again</strong>
                        <p>The sign-in challenge has expired or is no longer valid. Return to sign-in to begin a new challenge.</p>
                        <p class="auth-hint">Demonstration only. No real challenge was expired or session cleared.</p>
                    </div>
                @else
                    @if($state === 'success')
                        <div class="auth-message auth-message-success" role="status">
                            <span class="auth-state-symbol" aria-hidden="true">✓</span>
                            <strong>Example success state: ready to continue</strong>
                            <p>This illustrates the confirmation after a future successful sign-in. You are not signed in; no session or access grant was created by this scenario.</p>
                        </div>
                        <a class="auth-secondary" href="{{ route('preview.dashboard') }}">View public dashboard preview</a>
                    @elseif($state === 'recovery')
                        <div class="auth-message auth-message-success" role="status">
                            <strong>Example recovery response</strong>
                            <p>If the account is eligible, password reset instructions will be sent.</p>
                            <p class="auth-hint">Demonstration only. No request was processed and no email was sent.</p>
                        </div>
                    @elseif($state === 'inactive' || $state === 'disabled')
                        <div class="auth-message auth-message-error" role="status">
                            <span class="auth-state-symbol" aria-hidden="true">⊘</span>
                            <strong>Example: account access unavailable</strong>
                            <p>Contact your designated administrator for help with account access.</p>
                            <p class="auth-hint">The {{ $state }} state is synthetic. No real account was looked up or changed. Account-state definitions and disclosure rules remain pending.</p>
                        </div>
                    @else
                        <div class="auth-message auth-message-error" role="status">
                            <span class="auth-state-code" aria-hidden="true">403</span>
                            <strong>Example: access denied</strong>
                            @if($state === 'warehouse')
                                <p>You do not have permission to access this warehouse.</p>
                            @elseif($state === 'module')
                                <p>You do not have permission to access this module.</p>
                            @else
                                <p>You do not have permission to access this page.</p>
                            @endif
                            <p class="auth-hint">This is a denial-screen demonstration, not an enforced HTTP 403 response. No module, warehouse or user was checked.</p>
                        </div>
                        <p class="auth-copy">In the future application, contact your designated administrator if you believe access is needed.</p>
                    @endif
                @endif

                @if($screen !== 'login')
                    <a class="auth-back-link" href="{{ route('preview.auth.login') }}">← Back to login preview</a>
                @endif
                <p class="auth-footnote">PHASE 1A · UI DEMONSTRATION</p>
            </div>
        </section>

        <aside class="auth-scenarios" aria-labelledby="auth-scenarios-heading">
            <p class="eyebrow">DESIGN REVIEW</p>
            <h2 id="auth-scenarios-heading">Explore screen states</h2>
            <p>Choose a fixed example. These links only switch presentation screens.</p>
            <nav aria-label="Authentication demonstration scenarios">
                @foreach([
                    'login' => 'Login',
                    'login-invalid' => 'Invalid credentials',
                    'login-success' => 'Successful login example',
                    'forgot-password' => 'Forgot password',
                    'recovery-requested' => 'Recovery request example',
                    'reset-password' => 'Reset password',
                    'inactive-account' => 'Inactive account',
                    'disabled-account' => 'Disabled account',
                    'forbidden' => 'General 403 screen',
                    'module-denied' => 'Unauthorized module',
                    'warehouse-denied' => 'Unauthorized warehouse',
                    'mfa-setup' => 'MFA setup',
                    'mfa-confirm' => 'Confirm authenticator setup',
                    'mfa-challenge' => 'Authenticator challenge',
                    'mfa-recovery' => 'Recovery-code alternative',
                    'mfa-codes' => 'Recovery-code storage',
                    'mfa-expired' => 'Expired challenge',
                ] as $scenario => $label)
                    <a href="{{ route('preview.auth.'.$scenario) }}" @if(request()->routeIs('preview.auth.'.$scenario)) aria-current="page" @endif>{{ $label }}<span aria-hidden="true">→</span></a>
                @endforeach
            </nav>
            <p class="auth-scenario-note">No account records, permission grants or password-reset messages are created. Business access remains unimplemented.</p>
        </aside>
    </div>
@endsection
