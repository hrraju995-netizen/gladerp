// Local presentation only: no network, storage or authentication/workflow actions.
document.querySelectorAll('[data-trade-order-preview]').forEach((root) => {
    const controls = root.querySelector('[data-order-controls]');
    const lines = root.querySelector('[data-order-lines]');
    const party = root.querySelector('[data-order-party]');
    const warehouse = root.querySelector('[data-order-warehouse]');
    const status = root.querySelector('[data-order-status]');
    const error = root.querySelector('[data-order-error]');
    const review = root.querySelector('[data-order-review]');
    const add = root.querySelector('[data-order-add]');
    let dirty = false;
    const validIdentity = (value) => /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const validQuantity = (value) => /^(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/.test(value)
        && !/^0(\.0+)?$/.test(value);
    const invalidate = () => {
        dirty = true;
        review.hidden = true;
        error.hidden = true;
        root.querySelectorAll('[aria-invalid]').forEach((input) => input.removeAttribute('aria-invalid'));
        status.textContent = 'Unsaved local changes. Review again; nothing has been sent or saved.';
    };
    const relabel = () => {
        [...lines.children].forEach((row, index) => {
            row.querySelector('th').textContent = String(index + 1);
            row.querySelector('[data-product]').setAttribute('aria-label', `Line ${index + 1} product ID`);
            row.querySelector('[data-quantity]').setAttribute('aria-label', `Line ${index + 1} quantity`);
            row.querySelector('button').setAttribute('aria-label', `Remove line ${index + 1}`);
        });
        add.disabled = lines.children.length >= 1000;
    };
    const appendLine = (focus = true) => {
        if (lines.children.length >= 1000) return;
        const row = document.createElement('tr');
        const number = document.createElement('th');
        number.scope = 'row';
        row.append(number);
        for (const [field, mode, max] of [['product', 'numeric', 19], ['quantity', 'decimal', 25]]) {
            const cell = document.createElement('td');
            const input = document.createElement('input');
            input.type = 'text';
            input.inputMode = mode;
            input.maxLength = max;
            input.autocomplete = 'off';
            input.required = true;
            input.dataset[field] = '';
            input.setAttribute('aria-describedby', field === 'quantity' ? 'order-quantity-help' : 'order-identity-help');
            cell.append(input);
            row.append(cell);
        }
        const action = document.createElement('td');
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = 'Remove';
        remove.addEventListener('click', () => {
            if ([...row.querySelectorAll('input')].some((input) => input.value !== '')
                && !window.confirm('Remove this unsaved line?')) return;
            row.remove();
            relabel();
            invalidate();
            add.focus();
        });
        action.append(remove);
        row.append(action);
        lines.append(row);
        relabel();
        if (focus) row.querySelector('input').focus();
    };
    controls.addEventListener('input', invalidate);
    add.addEventListener('click', () => { appendLine(); invalidate(); });
    root.querySelector('[data-order-clear]').addEventListener('click', () => {
        if (dirty && !window.confirm('Discard this unsaved local draft?')) return;
        party.value = '';
        warehouse.value = '';
        lines.replaceChildren();
        appendLine(false);
        invalidate();
        dirty = false;
        status.textContent = 'Empty local draft. Nothing was saved or sent.';
        party.focus();
    });
    root.querySelector('[data-order-review-button]').addEventListener('click', () => {
        review.hidden = true;
        error.hidden = true;
        const invalid = [];
        const check = (input, valid) => {
            input.removeAttribute('aria-invalid');
            if (!valid) { input.setAttribute('aria-invalid', 'true'); invalid.push(input); }
        };
        check(party, validIdentity(party.value));
        check(warehouse, validIdentity(warehouse.value));
        const rows = [...lines.children];
        for (const row of rows) {
            const product = row.querySelector('[data-product]');
            const quantity = row.querySelector('[data-quantity]');
            check(product, validIdentity(product.value));
            check(quantity, validQuantity(quantity.value));
        }
        if (!rows.length || invalid.length) {
            error.textContent = 'Enter valid party/warehouse IDs and at least one product line with a positive quantity (maximum six decimal places). Check the indicated fields.';
            error.hidden = false;
            (invalid[0] || add).focus();
            status.textContent = 'Local review could not be prepared. No request was sent.';
            return;
        }
        root.querySelector('[data-review-party]').textContent = party.value;
        root.querySelector('[data-review-warehouse]').textContent = warehouse.value;
        const summary = root.querySelector('[data-review-lines]');
        summary.replaceChildren();
        for (const row of rows) {
            const item = document.createElement('li');
            item.textContent = `Product ${row.querySelector('[data-product]').value} — quantity ${row.querySelector('[data-quantity]').value}`;
            summary.append(item);
        }
        review.hidden = false;
        review.focus();
        status.textContent = 'Local review ready. Not saved, submitted or approved.';
    });
    window.addEventListener('beforeunload', (event) => {
        if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });
    appendLine(false);
    controls.disabled = false;
    status.textContent = 'Local entry ready. No server request or directory lookup will occur.';
});
