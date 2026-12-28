// Q16/Q27/Q28 Commercial Charges & Q35 Delivery Eligibility workspace adapter.
document.querySelectorAll('[data-commercial-settlements]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const status = find('[data-commercial-status]');
    const q35Box = find('[data-delivery-eligibility-controls]');
    const order = find('[data-q35-order-key]');
    const advance = find('[data-advance-controls]');
    const evaluate = find('[data-q35-evaluate]');
    const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
    order.disabled = false;
    status.textContent = '';
    let revision = 0;
    root.addEventListener('input', () => {
        revision++;
        status.textContent = '';
    });

    if (advance) {
        advance.disabled = false;
        const voucher = find('[data-advance-voucher]');
        const result = find('[data-advance-status]');
        const create = find('[data-advance-create]');
        const updateReference = () => {
            const key = order.value.trim().toLowerCase();
            result.textContent = '';
            find('[data-advance-reference]').textContent = uuid.test(key) ? 'SO-ADV:' + key : 'Enter a valid Sales Order UUID above';
            if (create) {
                create.hidden = !uuid.test(key);
                const url = new URL(create.dataset.url, location.origin);
                url.searchParams.set('advance_order', key);
                create.href = url.href;
            }
        };
        order.addEventListener('input', updateReference);
        updateReference();
        find('[data-advance-save]').addEventListener('click', async () => {
            const key = order.value.trim().toLowerCase();
            const voucherKey = voucher.value.trim().toLowerCase();
            if (!uuid.test(key) || !uuid.test(voucherKey)) {
                result.textContent = 'Enter valid order and posted voucher UUIDs.';
                return;
            }
            revision++;
            status.textContent = '';
            advance.disabled = order.disabled = evaluate.disabled = true;
            result.textContent = 'Checking the posted voucher…';
            try {
                const response = await fetch(advance.dataset.endpoint.replace('__ORDER__', key), {
                    method: 'POST',
                    credentials: 'same-origin',
                    redirect: 'error',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                    body: JSON.stringify({ voucher_key: voucherKey }),
                });
                const body = await response.json();
                if (!response.ok) {
                    result.textContent = body.message || 'Could not record the advance.';
                    return;
                }
                const record = body.data;
                result.textContent = (record.replayed ? 'Already recorded' : 'Advance recorded') +
                    ' · ' + record.amount_bdt + ' BDT · ' + record.collection_date + ' · Journal #' + record.journal_entry_id;
            } catch {
                result.textContent = 'Advance unconfirmed. Retry with the same voucher UUID.';
                return;
            } finally {
                advance.disabled = order.disabled = evaluate.disabled = false;
            }
            if (find('[data-q35-delivery-key]').value.trim() && find('[data-q35-candidate-value]').value.trim()) {
                evaluate.click();
            }
        });
    }

    if (q35Box) {
        q35Box.disabled = false;
        q35Box.querySelectorAll('input, button').forEach((el) => { el.disabled = false; });
    }

    find('[data-q35-evaluate]')?.addEventListener('click', async () => {
        const orderKey = find('[data-q35-order-key]')?.value.trim() || '';
        const deliveryKey = find('[data-q35-delivery-key]')?.value.trim() || '';
        const candidateValue = find('[data-q35-candidate-value]')?.value.trim() || '';
        if (!uuid.test(orderKey) || !uuid.test(deliveryKey) || !candidateValue) {
            status.textContent = 'Sales Order UUID, Delivery Draft UUID, and Candidate Delivery Value (BDT) are required.';
            return;
        }
        const version = ++revision;
        const query = new URLSearchParams({
            candidate_delivery_value_bdt: candidateValue,
            already_delivered_value_bdt: find('[data-q35-prior-value]').value.trim(),
        });
        try {
            status.textContent = 'Evaluating Q35 collection & credit eligibility...';
            const res = await fetch(`/commercial/settlements/orders/${encodeURIComponent(orderKey)}/deliveries/${encodeURIComponent(deliveryKey)}/eligibility?${query.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            const body = await res.json();
            if (revision !== version) return;
            if (!res.ok) throw new Error(body.message || 'Eligibility check failed.');
            const d = body.data;
            status.textContent = `Status: ${d.status} · Verified Collection: ${d.verified_collection_bdt} BDT · Required: ${d.required_collection_bdt} BDT · Shortfall: ${d.effective_shortfall_bdt} BDT`;
        } catch (err) {
            if (revision === version) status.textContent = err.message;
        }
    });
});
