// Interactive Cash/Bank Voucher & Contra Transfer Workbench controls.
const makeUuid = () => {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = Math.floor(Math.random() * 16);
        const v = c === 'x' ? r : (r & 0x3) | 0x8;
        return v.toString(16);
    });
};

const requestJson = async (url, method, csrf, payload) => {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
        },
        body: JSON.stringify(payload),
    });

    const contentType = response.headers.get('content-type') || '';
    const data = contentType.includes('application/json') ? await response.json() : null;
    if (!response.ok) {
        const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null;
        throw new Error(firstErr || data?.message || `Request rejected with status ${response.status}.`);
    }

    return data || {};
};

document.querySelectorAll('[data-cash-voucher-workbench]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const csrf = root.dataset.csrf || '';
    const storeUrl = root.dataset.endpointStore || '';
    const status = find('[data-voucher-status]');
    const errorBox = find('[data-voucher-error]');
    const keyInput = find('[data-voucher-key]');
    const versionInput = find('[data-voucher-version]');
    const linesHost = find('[data-voucher-lines]');
    const advanceOrder = new URLSearchParams(location.search).get('advance_order');
    if (/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/.test(advanceOrder)) {
        find('[data-voucher-kind]').value = 'credit_voucher';
        find('[data-voucher-reference]').value = 'SO-ADV:' + advanceOrder;
    }

    if (keyInput && !keyInput.value) {
        keyInput.value = makeUuid();
    }
    root.querySelectorAll('[data-line-key]').forEach((el) => {
        if (!el.value) el.value = makeUuid();
    });

    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    const readPayload = () => {
        const lines = [...root.querySelectorAll('[data-voucher-line-row]')].map((row) => ({
            line_key: row.querySelector('[data-line-key]')?.value.trim() || makeUuid(),
            account_id: Number(row.querySelector('[data-line-account]')?.value || 0),
            amount_bdt: row.querySelector('[data-line-amount]')?.value.trim() || '',
            memo: row.querySelector('[data-line-memo]')?.value.trim() || null,
        }));

        return {
            voucher_key: keyInput?.value.trim() || '',
            kind: find('[data-voucher-kind]')?.value || 'debit_voucher',
            voucher_date: find('[data-voucher-date]')?.value || '',
            cash_bank_account_id: Number(find('[data-voucher-cash-account]')?.value || 0),
            payee_or_payer: find('[data-voucher-party]')?.value.trim() || '',
            reference: find('[data-voucher-reference]')?.value.trim() || null,
            narration: find('[data-voucher-narration]')?.value.trim() || '',
            lines,
        };
    };

    const updateVersionFromResponse = (res) => {
        const ver = res?.data?.workflow?.version ?? res?.data?.version;
        if (ver && versionInput) {
            versionInput.value = String(ver);
        }
    };

    find('[data-voucher-add-line]')?.addEventListener('click', () => {
        const firstRow = find('[data-voucher-line-row]');
        if (!firstRow || !linesHost) return;
        const clone = firstRow.cloneNode(true);
        const index = root.querySelectorAll('[data-voucher-line-row]').length + 1;
        const legend = clone.querySelector('legend');
        if (legend) legend.textContent = `Line ${index}`;
        const lineKey = clone.querySelector('[data-line-key]');
        if (lineKey) lineKey.value = makeUuid();
        ['[data-line-account]', '[data-line-amount]', '[data-line-memo]'].forEach((s) => {
            const el = clone.querySelector(s);
            if (el) el.value = '';
        });
        linesHost.appendChild(clone);
    });

    find('[data-voucher-create]')?.addEventListener('click', async () => {
        setError('');
        try {
            status.textContent = 'Creating cash voucher draft...';
            const res = await requestJson(storeUrl, 'POST', csrf, readPayload());
            updateVersionFromResponse(res);
            status.textContent = `Voucher draft created (key: ${res?.data?.voucher_key || keyInput.value}).`;
        } catch (err) {
            setError(err.message);
        }
    });

    find('[data-voucher-update]')?.addEventListener('click', async () => {
        setError('');
        try {
            const voucherKey = keyInput?.value.trim() || '';
            const payload = readPayload();
            delete payload.voucher_key;
            payload.expected_version = Number(versionInput?.value || 1);
            status.textContent = 'Saving voucher draft revision...';
            const res = await requestJson(`${storeUrl}/${encodeURIComponent(voucherKey)}`, 'PATCH', csrf, payload);
            updateVersionFromResponse(res);
            status.textContent = `Voucher draft revised (version ${versionInput.value}).`;
        } catch (err) {
            setError(err.message);
        }
    });

    root.querySelectorAll('[data-voucher-action]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            setError('');
            const action = btn.dataset.voucherAction;
            const voucherKey = keyInput?.value.trim() || '';
            const payload = { expected_version: Number(versionInput?.value || 1) };
            if (action === 'return') {
                payload.reason = find('[data-voucher-return-reason]')?.value.trim() || '';
            }
            try {
                status.textContent = `Executing ${action}...`;
                const res = await requestJson(
                    `${storeUrl}/${encodeURIComponent(voucherKey)}/review/${action}`,
                    'POST',
                    csrf,
                    payload,
                );
                updateVersionFromResponse(res);
                status.textContent = `Voucher ${action} completed (version ${versionInput.value}).`;
            } catch (err) {
                setError(err.message);
            }
        });
    });

    find('[data-voucher-post]')?.addEventListener('click', async () => {
        setError('');
        try {
            const voucherKey = keyInput?.value.trim() || '';
            status.textContent = 'Posting voucher to General Ledger...';
            const res = await requestJson(`${storeUrl}/${encodeURIComponent(voucherKey)}/post`, 'POST', csrf, {
                expected_version: Number(versionInput?.value || 3),
                entry_key: makeUuid(),
                posting_date: find('[data-voucher-posting-date]')?.value || '',
            });
            status.textContent = `Voucher posted to Journal #${res?.data?.journal_entry_id || ''}. Reloading register...`;
            window.location.reload();
        } catch (err) {
            setError(err.message);
        }
    });
});

document.querySelectorAll('[data-contra-workbench]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const csrf = root.dataset.csrf || '';
    const storeUrl = root.dataset.endpointStore || '';
    const status = find('[data-contra-status]');
    const errorBox = find('[data-contra-error]');
    const keyInput = find('[data-contra-key]');
    const versionInput = find('[data-contra-version]');

    if (keyInput && !keyInput.value) {
        keyInput.value = makeUuid();
    }

    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    const readPayload = () => ({
        transfer_key: keyInput?.value.trim() || '',
        source_account_id: Number(find('[data-contra-source]')?.value || 0),
        destination_account_id: Number(find('[data-contra-destination]')?.value || 0),
        transfer_date: find('[data-contra-date]')?.value || '',
        amount_bdt: find('[data-contra-amount]')?.value.trim() || '',
        reference_note: find('[data-contra-note]')?.value.trim() || '',
    });

    const updateVersionFromResponse = (res) => {
        const ver = res?.data?.version ?? res?.data?.workflow?.version;
        if (ver && versionInput) {
            versionInput.value = String(ver);
        }
    };

    find('[data-contra-create]')?.addEventListener('click', async () => {
        setError('');
        try {
            status.textContent = 'Creating contra transfer draft...';
            const res = await requestJson(storeUrl, 'POST', csrf, readPayload());
            updateVersionFromResponse(res);
            status.textContent = `Contra draft created (key: ${res?.data?.transfer_key || keyInput.value}).`;
        } catch (err) {
            setError(err.message);
        }
    });

    find('[data-contra-update]')?.addEventListener('click', async () => {
        setError('');
        try {
            const transferKey = keyInput?.value.trim() || '';
            const payload = readPayload();
            delete payload.transfer_key;
            payload.expected_version = Number(versionInput?.value || 1);
            status.textContent = 'Saving contra transfer revision...';
            const res = await requestJson(`${storeUrl}/${encodeURIComponent(transferKey)}`, 'PATCH', csrf, payload);
            updateVersionFromResponse(res);
            status.textContent = `Contra draft revised (version ${versionInput.value}).`;
        } catch (err) {
            setError(err.message);
        }
    });

    root.querySelectorAll('[data-contra-action]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            setError('');
            const action = btn.dataset.contraAction;
            const transferKey = keyInput?.value.trim() || '';
            const payload = { expected_version: Number(versionInput?.value || 1) };
            if (action === 'return') {
                payload.reason = find('[data-contra-return-reason]')?.value.trim() || '';
            }
            try {
                status.textContent = `Executing ${action}...`;
                const res = await requestJson(
                    `${storeUrl}/${encodeURIComponent(transferKey)}/review/${action}`,
                    'POST',
                    csrf,
                    payload,
                );
                updateVersionFromResponse(res);
                status.textContent = `Contra transfer ${action} completed (version ${versionInput.value}).`;
            } catch (err) {
                setError(err.message);
            }
        });
    });

    find('[data-contra-post]')?.addEventListener('click', async () => {
        setError('');
        try {
            const transferKey = keyInput?.value.trim() || '';
            status.textContent = 'Posting contra transfer to General Ledger...';
            const res = await requestJson(`${storeUrl}/${encodeURIComponent(transferKey)}/post`, 'POST', csrf, {
                expected_version: Number(versionInput?.value || 3),
                entry_key: makeUuid(),
                posting_date: find('[data-contra-posting-date]')?.value || '',
            });
            status.textContent = `Contra transfer posted to Journal #${res?.data?.journal_entry_id || ''}. Reloading register...`;
            window.location.reload();
        } catch (err) {
            setError(err.message);
        }
    });
});
