// Live ERP Login, TOTP MFA Enrollment/Challenge, and Hub Search/Sign-out controller.
const readXsrfCookie = () => {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (!match) return '';
    try {
        return decodeURIComponent(match[1]);
    } catch {
        return '';
    }
};

const postJson = async (url, csrf, payload = {}) => {
    const headers = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
    };
    const xsrf = readXsrfCookie();
    if (xsrf) {
        headers['X-XSRF-TOKEN'] = xsrf;
    } else if (csrf) {
        headers['X-CSRF-TOKEN'] = csrf;
    }

    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers,
        body: JSON.stringify(payload),
    });

    const contentType = response.headers.get('content-type') || '';
    const data = contentType.includes('application/json') ? await response.json() : null;
    if (!response.ok) {
        throw new Error(data?.message || `Request rejected with status ${response.status}.`);
    }

    return data || {};
};

document.querySelectorAll('[data-erp-login]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const csrf = root.dataset.csrf || '';
    const status = find('[data-login-status]');
    const errorBox = find('[data-login-error]');
    const credStep = find('[data-login-step="credentials"]');
    const enrollStep = find('[data-login-step="mfa-enrollment"]');
    const challengeStep = find('[data-login-step="mfa-challenge"]');

    let cachedEmail = '';
    let cachedPassword = '';

    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    const showStep = (stepName) => {
        if (credStep) credStep.hidden = stepName !== 'credentials';
        if (enrollStep) enrollStep.hidden = stepName !== 'mfa-enrollment';
        if (challengeStep) challengeStep.hidden = stepName !== 'mfa-challenge';
    };

    const msg = (key, fallback) => root.dataset[key] || fallback;
    const showLabel = root.dataset.labelShow || 'Show';
    const hideLabel = root.dataset.labelHide || 'Hide';

    find('[data-password-toggle]')?.addEventListener('click', (event) => {
        const input = find('[data-login-password]');
        const btn = event.currentTarget;
        if (!input || !btn) return;
        const showing = input.type === 'text';
        input.type = showing ? 'password' : 'text';
        btn.textContent = showing ? showLabel : hideLabel;
        btn.setAttribute('aria-label', showing ? showLabel : hideLabel);
    });

    const submitLogin = async () => {
        setError('');
        cachedEmail = find('[data-login-email]')?.value.trim() || '';
        cachedPassword = find('[data-login-password]')?.value || '';
        const remember = Boolean(find('[data-login-remember]')?.checked);
        if (!cachedEmail || !cachedPassword) {
            setError(msg('msgRequired', 'Please enter both Email and Password.'));
            return;
        }
        try {
            status.textContent = msg('msgVerifying', 'Verifying credentials...');
            const res = await postJson(root.dataset.endpointSignIn, csrf, {
                email: cachedEmail,
                password: cachedPassword,
                remember,
            });
            if (res.next === 'hub') {
                status.textContent = msg('msgSuccess', 'Signed in! Opening Glad ERP Hub...');
                window.location.assign(root.dataset.endpointHub || '/app');
            } else if (res.next === 'mfa-enrollment') {
                status.textContent = msg('msgEnrollPrompt', 'First-time sign in: complete two-step MFA setup.');
                showStep('mfa-enrollment');
            } else if (res.next === 'mfa-challenge') {
                status.textContent = msg('msgChallengePrompt', 'Verify using your Authenticator app or a Recovery code.');
                showStep('mfa-challenge');
            }
        } catch (err) {
            setError(err.message);
            status.textContent = msg('msgSignInFailed', 'Sign-in could not be verified.');
        }
    };

    find('[data-login-submit]')?.addEventListener('click', submitLogin);
    [find('[data-login-email]'), find('[data-login-password]')].forEach((input) => {
        input?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                submitLogin();
            }
        });
    });

    find('[data-enroll-begin]')?.addEventListener('click', async () => {
        setError('');
        try {
            status.textContent = msg('msgGeneratingQr', 'Generating authenticator secret...');
            await postJson(root.dataset.endpointEnrollBegin, csrf, {
                email: cachedEmail,
                password: cachedPassword,
            });
            const details = await postJson(root.dataset.endpointEnrollDetails, csrf, {
                email: cachedEmail,
                password: cachedPassword,
            });
            const qrHost = find('[data-enroll-qr]');
            if (qrHost && typeof details.qr_svg === 'string') {
                const parsed = new DOMParser().parseFromString(details.qr_svg, 'image/svg+xml');
                const svg = parsed.documentElement;
                if (svg && svg.nodeName.toLowerCase() === 'svg') {
                    qrHost.replaceChildren(document.importNode(svg, true));
                }
            }
            const recoveryPre = find('[data-enroll-recovery]');
            if (recoveryPre && Array.isArray(details.recovery_codes)) {
                recoveryPre.textContent = details.recovery_codes.join('\n');
                recoveryPre.hidden = false;
            }
            status.textContent = msg('msgScanQr', 'Scan the QR code and confirm with the 6-digit code.');
        } catch (err) {
            setError(err.message);
        }
    });

    find('[data-enroll-confirm]')?.addEventListener('click', async () => {
        setError('');
        const code = find('[data-enroll-code]')?.value.trim() || '';
        if (!/^[0-9]{6}$/.test(code)) {
            setError(msg('msgInvalidTotp', 'Enter a valid 6-digit Authenticator code.'));
            return;
        }
        try {
            await postJson(root.dataset.endpointEnrollConfirm, csrf, {
                email: cachedEmail,
                password: cachedPassword,
                code,
            });
            status.textContent = msg('msgMfaDone', 'MFA setup complete! Sign in again using your new TOTP code.');
            showStep('credentials');
        } catch (err) {
            setError(err.message);
        }
    });

    const submitChallenge = async () => {
        setError('');
        const code = find('[data-challenge-code]')?.value.trim() || '';
        const recoveryCode = find('[data-challenge-recovery]')?.value.trim() || '';
        if (!code && !recoveryCode) {
            setError(msg('msgCodeOrRecovery', 'Enter a 6-digit TOTP code or a Recovery code.'));
            return;
        }
        try {
            status.textContent = msg('msgVerifyingMfa', 'Verifying MFA challenge...');
            await postJson(root.dataset.endpointChallenge, csrf, code ? { code } : { recovery_code: recoveryCode });
            window.location.assign(root.dataset.endpointHub || '/app');
        } catch (err) {
            setError(err.message);
            status.textContent = msg('msgMfaFailed', 'MFA challenge failed.');
        }
    };

    find('[data-challenge-submit]')?.addEventListener('click', submitChallenge);
    [find('[data-challenge-code]'), find('[data-challenge-recovery]')].forEach((input) => {
        input?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                submitChallenge();
            }
        });
    });
});

document.querySelectorAll('[data-erp-signout]').forEach((button) => {
    const container = button.closest('[data-sign-out-url]');
    if (!container) return;
    button.addEventListener('click', async () => {
        const status = container.querySelector('[data-signout-status]');
        try {
            await postJson(container.dataset.signOutUrl, container.dataset.csrf || '', {});
            window.location.assign(container.dataset.loginUrl || '/login');
        } catch (err) {
            if (status) status.textContent = err.message;
        }
    });
});

document.querySelectorAll('[data-erp-hub]').forEach((hub) => {
    const search = hub.querySelector('[data-hub-search]');
    if (!search) return;
    search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        hub.querySelectorAll('[data-hub-section]').forEach((section) => {
            let visibleCards = 0;
            section.querySelectorAll('[data-hub-card]').forEach((card) => {
                const haystack = card.dataset.searchText || '';
                const matched = !q || haystack.includes(q);
                card.hidden = !matched;
                if (matched) visibleCards++;
            });
            section.hidden = visibleCards === 0;
        });
    });
});
