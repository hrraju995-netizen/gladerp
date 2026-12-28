// Q16/Q27/Q28 Commercial Charges & Q35 Delivery Eligibility workspace adapter.
document.querySelectorAll('[data-commercial-settlements]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const status = find('[data-commercial-status]');
    const q35Box = find('[data-delivery-eligibility-controls]');

    if (q35Box) {
        q35Box.disabled = false;
        q35Box.querySelectorAll('input, button').forEach((el) => { el.disabled = false; });
    }

    find('[data-q35-evaluate]')?.addEventListener('click', async () => {
        const orderKey = find('[data-q35-order-key]')?.value.trim() || '';
        const deliveryKey = find('[data-q35-delivery-key]')?.value.trim() || '';
        const candidateValue = find('[data-q35-candidate-value]')?.value.trim() || '';
        if (!orderKey || !deliveryKey || !candidateValue) {
            status.textContent = 'Sales Order UUID, Delivery Draft UUID, and Candidate Delivery Value (BDT) are required.';
            return;
        }
        const query = new URLSearchParams({ candidate_delivery_value_bdt: candidateValue });
        try {
            status.textContent = 'Evaluating Q35 collection & credit eligibility...';
            const res = await fetch(`/commercial/settlements/orders/${encodeURIComponent(orderKey)}/deliveries/${encodeURIComponent(deliveryKey)}/eligibility?${query.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            const body = await res.json();
            if (!res.ok) throw new Error(body.message || 'Eligibility check failed.');
            const d = body.data;
            status.textContent = `Status: ${d.status} · Verified Collection: ${d.verified_collection_bdt} BDT · Required: ${d.required_collection_bdt} BDT · Shortfall: ${d.effective_shortfall_bdt} BDT`;
        } catch (err) {
            status.textContent = err.message;
        }
    });
});
