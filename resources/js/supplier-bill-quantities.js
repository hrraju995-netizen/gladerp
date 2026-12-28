import { confirmedBillBalances, readSupplierBillDraft } from './supplier-bill-draft.js';

document.querySelectorAll('[data-bill-allocation]').forEach((root) => {
    const endpoint = new URL(root.dataset.endpoint, location.origin);
    if (endpoint.origin !== location.origin || endpoint.pathname !== location.pathname || endpoint.search || endpoint.hash
        || !root.dataset.csrf || !crypto.randomUUID) return;
    const fields = root.querySelector('[data-bill-inputs]');
    const inputs = [...fields.querySelectorAll('[data-bill-line]')];
    const amountCells = inputs.map((input) => input.closest('tr').querySelector('[data-bill-line-amount]'));
    const save = root.querySelector('[data-bill-save]');
    const status = root.querySelector('[data-bill-status]');
    const subtotal = root.querySelector('[data-bill-subtotal]');
    if (!inputs.length) {
        subtotal.textContent = 'No remaining quantities on this receipt.';
        return;
    }
    const key = crypto.randomUUID();
    const lookupKey = root.querySelector('[data-bill-lookup-key]');
    const resultLink = root.querySelector('[data-bill-result-link]');
    const lookupUrl = new URL(lookupKey.form.action);
    lookupUrl.searchParams.set(lookupKey.name, key);
    let payload = null;
    const priceInput = (input) => input.closest('tr').querySelector('[data-bill-price]');
    const readDraft = () => readSupplierBillDraft(inputs.map((input) => ({
        order_line_key: input.dataset.billLine, quantity: input.value,
        available: input.dataset.available, unit_price_bdt: priceInput(input).value,
    })));
    const showSubtotal = () => {
        const draft = readDraft();
        amountCells.forEach((cell, index) => { cell.textContent = draft.lineAmounts?.[index] ?? '—'; });
        if (draft.issue) subtotal.textContent = 'Incomplete. ' + draft.issue;
        else subtotal.textContent = draft.lines.length ? draft.decimal + ' BDT' : 'Enter a quantity and unit price to see the subtotal.';
    };
    fields.addEventListener('input', showSubtotal);
    showSubtotal();
    fields.disabled = false;
    save.disabled = false;
    const warnBeforeLeaving = (event) => {
        if (payload !== null || inputs.some((input) => input.value !== '' || priceInput(input).value !== '')) {
            event.preventDefault();
            event.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', warnBeforeLeaving);
    save.addEventListener('click', async () => {
        if (save.disabled) return;
        const retrying = payload !== null;
        if (!retrying) {
            const { lines, issue, field, index } = readDraft();
            if (issue) {
                status.textContent = issue;
                const input = inputs[index];
                (field === 'price' ? priceInput(input) : input).focus();
                return;
            }
            if (!lines.length) { status.textContent = 'Enter a quantity on at least one line.'; return; }
            payload = JSON.stringify({ allocation_key: key, expected_version: Number(root.dataset.version), lines });
        }
        fields.disabled = true;
        save.disabled = true;
        lookupKey.value = key;
        status.textContent = `Saving allocation ${key}…`;
        let balances;
        try {
            const response = await fetch(endpoint, { method: 'POST', credentials: 'same-origin', redirect: 'error',
                cache: 'no-store', signal: AbortSignal.timeout(15000), body: payload,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf } });
            if (!retrying && response.status === 422 && response.headers.get('content-type')?.includes('application/json')) {
                const { errors } = await response.json();
                const submittedInputs = inputs.filter((input) => input.value !== '');
                for (const name of Object.keys(errors ?? {})) {
                    const match = /^payload\.lines\.(0|[1-9]\d*)\.(quantity|unit_price_bdt)$/.exec(name);
                    const input = match && submittedInputs[Number(match[1])];
                    if (!input) continue;
                    payload = null;
                    fields.disabled = false;
                    save.disabled = false;
                    const isPrice = match[2] === 'unit_price_bdt';
                    status.textContent = isPrice ? 'The server rejected this unit price. Correct it and save again.'
                        : 'The server rejected this quantity. Correct it and save again.';
                    (isPrice ? priceInput(input) : input).focus();
                    return;
                }
            }
            if (!response.ok) throw new Error();
            const { data } = await response.json();
            if (data?.allocation_key !== key || typeof data.replayed !== 'boolean'
                || response.status !== (data.replayed ? 200 : 201)) throw new Error();
            payload = null;
            window.removeEventListener('beforeunload', warnBeforeLeaving);
            save.hidden = true;
            resultLink.textContent = 'View saved quantities and prices (opens in a new tab)';
            const acknowledgement = data.replayed ? 'Previously saved allocation confirmed.' : 'Quantities and unit prices saved.';
            status.textContent = `${acknowledgement} Allocation ${key}. Reload to see current availability.`;
            balances = data.remaining_by_line;
        } catch {
            status.textContent = `Allocation ${key} is unconfirmed. Keep this key and retry the same request before starting another bill.`;
            save.textContent = 'Retry identical allocation';
            save.disabled = false;
        }
        resultLink.href = lookupUrl.href;
        resultLink.hidden = false;
        const cells = [...fields.querySelectorAll('[data-bill-remaining]')];
        const amounts = confirmedBillBalances(cells.map(({ dataset }) => ({
            key: dataset.billRemaining, received: dataset.received,
        })), balances);
        if (amounts) {
            cells.forEach((cell, index) => {
                cell.textContent = amounts[index];
                cell.hidden = false;
            });
            fields.querySelector('[data-bill-remaining-heading]').hidden = false;
        }
    });
});
