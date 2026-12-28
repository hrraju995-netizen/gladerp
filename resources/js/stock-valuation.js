// Q19 Inventory Costing & Stock Valuation workspace adapter.
document.querySelectorAll('[data-stock-valuation]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const reportTemplate = root.dataset.reportEndpoint || '';
    const baselineEndpoint = root.dataset.baselineEndpoint || '';
    const csrf = root.dataset.csrf || '';
    const canManage = root.dataset.canManage === 'true';

    const status = find('[data-valuation-status]');
    const controls = find('[data-valuation-controls]');
    const baselineControls = find('[data-valuation-baseline-controls]');

    if (controls) {
        controls.disabled = false;
        controls.querySelectorAll('input, select, button').forEach((el) => { el.disabled = false; });
    }
    if (baselineControls && canManage) {
        baselineControls.disabled = false;
        baselineControls.querySelectorAll('input, select, button').forEach((el) => { el.disabled = false; });
    }

    find('[data-valuation-load]')?.addEventListener('click', async () => {
        const warehouseId = find('[data-valuation-warehouse]')?.value.trim() || '';
        const method = find('[data-valuation-method]')?.value || 'weighted_average';
        const asOfDate = find('[data-valuation-date]')?.value.trim() || '';
        if (!/^[1-9][0-9]*$/.test(warehouseId)) {
            status.textContent = 'Enter a valid numeric Warehouse ID.';
            return;
        }
        const url = reportTemplate.replace('__WAREHOUSE__', warehouseId);
        const query = new URLSearchParams({ method });
        if (asOfDate) query.set('as_of_date', asOfDate);

        try {
            status.textContent = 'Computing stock valuation snapshot...';
            const res = await fetch(`${url}?${query.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            const body = await res.json();
            if (!res.ok) throw new Error(body.message || 'Valuation report unavailable.');
            const d = body.data;
            status.textContent = `${d.warehouse.code} (${d.method}) · On-Hand Value: ${d.closing_on_hand_value_bdt} BDT · In-Transit: ${d.open_in_transit_value_bdt} BDT · Net COGS: ${d.net_cogs_bdt} BDT`;
        } catch (err) {
            status.textContent = err.message;
        }
    });

    find('[data-valuation-baseline-save]')?.addEventListener('click', async () => {
        if (!canManage) return;
        const kind = find('[data-valuation-baseline-kind]')?.value || 'opening';
        const entryId = Number(find('[data-valuation-entry-id]')?.value || 0);
        const unitCost = find('[data-valuation-unit-cost]')?.value.trim() || '';
        const evidence = find('[data-valuation-evidence]')?.value.trim() || '';
        if (!Number.isInteger(entryId) || entryId < 1 || !unitCost || !evidence) {
            status.textContent = 'Entry ID, unit cost, and evidence reference are required.';
            return;
        }
        try {
            status.textContent = 'Recording stock cost baseline...';
            const res = await fetch(baselineEndpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    baseline_kind: kind,
                    stock_ledger_entry_id: entryId,
                    unit_cost_bdt: unitCost,
                    evidence_reference: evidence,
                }),
            });
            const body = await res.json();
            if (!res.ok) throw new Error(body.message || 'Baseline capture failed.');
            status.textContent = `Baseline recorded for ledger #${body.data.stock_ledger_entry_id}: Total ${body.data.total_cost_bdt} BDT (${body.data.replayed ? 'replayed' : 'saved'}).`;
        } catch (err) {
            status.textContent = err.message;
        }
    });
});
