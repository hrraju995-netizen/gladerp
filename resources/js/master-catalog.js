document.querySelectorAll('[data-master-catalog]').forEach((root) => {
    const readXsrfCookie = () => {
        const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
        if (!match) return '';
        try { return decodeURIComponent(match[1]); } catch { return ''; }
    };
    const find = (selector) => root.querySelector(selector);
    const hasContacts = root.dataset.contacts === 'true';
    const isCustomerErp = root.dataset.customerErp === 'true';
    const statementBase = root.dataset.statementBase || '';
    const customerExtraFields = [
        'company_name',
        'contact_person',
        'alt_phone',
        'email',
        'customer_group',
        'tax_id',
        'district',
        'area',
        'shipping_address',
        'credit_limit_bdt',
        'credit_days',
        'salesperson',
        'opening_advance_bdt',
        'notes',
    ];
    const detailFields = isCustomerErp
        ? ['name', 'phone', 'address', ...customerExtraFields]
        : (hasContacts ? ['name', 'phone', 'address'] : ['name']);
    const nullableStringFields = isCustomerErp
        ? ['phone', 'address', 'company_name', 'contact_person', 'alt_phone', 'email', 'customer_group', 'tax_id', 'district', 'area', 'shipping_address', 'credit_limit_bdt', 'salesperson', 'opening_advance_bdt', 'notes']
        : (hasContacts ? ['phone', 'address'] : []);
    const controls = find('[data-controls]');
    const status = find('[data-status]');
    const rows = find('[data-rows]');
    const endpoint = new URL(root.dataset.endpoint, location.origin);
    if (endpoint.origin !== location.origin || !root.dataset.csrf) return;
    let busy = false, blocked = false, page = 1, selected = null;
    let filters = { search: '', state: 'active' };
    const clearSelection = () => {
        selected = null;
        find('[data-details]').hidden = true;
        find('[data-summary]').replaceChildren();
        detailFields.forEach((key) => {
            const input = find(`[data-edit-${key}]`);
            if (input) input.value = '';
        });
        if (find('[data-confirm]')) {
            find('[data-confirm]').checked = false;
            find('[data-deactivate]').disabled = true;
        }
    };
    const clearList = () => {
        clearSelection(); rows.replaceChildren();
        find('[data-previous]').disabled = true; find('[data-next]').disabled = true;
        find('[data-page]').textContent = 'Search / reload for current records.';
    };
    const valid = (item) => item && (typeof item.id === 'string' || Number.isSafeInteger(item.id))
        && /^[1-9][0-9]*$/.test(String(item.id))
        && Number.isInteger(item.version) && item.version > 0 && item.version <= 2147483647
        && typeof item.is_active === 'boolean'
        && ['code', 'name'].every((key) => typeof item[key] === 'string')
        && nullableStringFields.every((key) => item[key] === undefined || item[key] === null || typeof item[key] === 'string')
        && (!isCustomerErp || item.credit_days === undefined || item.credit_days === null || Number.isInteger(item.credit_days));
    const request = async (url, method = 'GET', payload = null) => {
        let response;
        try {
            response = await fetch(url, {
                method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(payload ? (() => {
                    const xsrf = readXsrfCookie();
                    return { 'Content-Type': 'application/json', ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : { 'X-CSRF-TOKEN': root.dataset.csrf }) };
                })() : {}) }, ...(payload ? { body: JSON.stringify(payload) } : {}),
            });
        } catch {
            if (method !== 'GET') blocked = true;
            throw new Error(method === 'GET' ? 'Request failed. Reload the list to retry.'
                : 'Save outcome unknown. Reload and reconcile before retrying.');
        }
        if (!response.ok) {
            if ([401, 403, 419].includes(response.status)) { blocked = true; clearList(); }
            if ([404, 409].includes(response.status)) clearList();
            if (method !== 'GET' && ![401, 403, 404, 409, 419, 422, 429].includes(response.status)) blocked = true;
            throw new Error(({
                401: 'Sign in again.', 403: 'Access denied. Refresh your session before continuing.',
                404: 'Record unavailable. Reload the list.', 409: 'Record changed or is inactive. Reload before editing.',
                419: 'Session expired. Reload and sign in again.',
                422: 'Check required fields, email, credit numbers, and lengths. For creation, the code may already be reserved.',
                429: 'Too many requests. Wait before retrying.',
            })[response.status] || (method === 'GET' ? 'Records unavailable.' : 'Save not confirmed. Reload and reconcile before retrying.'));
        }
        try {
            if (!response.headers.get('content-type')?.includes('application/json')) throw new Error();
            return await response.json();
        } catch {
            if (method !== 'GET') blocked = true;
            throw new Error('Unexpected response. Reload and reconcile before continuing.');
        }
    };
    const perform = async (operation) => {
        if (busy || blocked) return;
        busy = true; controls.disabled = true; root.setAttribute('aria-busy', 'true');
        status.textContent = 'Working…';
        try { await operation(); } catch (error) { status.textContent = error.message; }
        finally { busy = false; controls.disabled = blocked; root.removeAttribute('aria-busy'); }
    };
    const makeStackedCell = (primary, secondary = [], badge = null) => {
        const td = document.createElement('td');
        const strong = document.createElement('strong');
        strong.className = 'cell-primary';
        strong.textContent = primary || '—';
        td.append(strong);
        if (badge) {
            const pill = document.createElement('span');
            pill.className = 'subtle-tag';
            pill.textContent = badge;
            td.append(document.createTextNode(' '), pill);
        }
        secondary.filter(Boolean).forEach((line) => {
            const sub = document.createElement('div');
            sub.className = 'cell-secondary';
            sub.textContent = line;
            td.append(sub);
        });
        return td;
    };
    const show = (item) => {
        clearSelection(); selected = { ...item };
        const summary = find('[data-summary]');
        const entries = isCustomerErp
            ? {
                Code: item.code,
                'Customer Name': item.name,
                'Company / Shop': item.company_name ?? 'Not provided',
                'Contact Person': item.contact_person ?? 'Not provided',
                Phone: item.phone ?? 'Not provided',
                'Alt Phone / WhatsApp': item.alt_phone ?? 'Not provided',
                Email: item.email ?? 'Not provided',
                'Customer Group': item.customer_group ?? 'Not provided',
                'BIN / TIN / Tax ID': item.tax_id ?? 'Not provided',
                'District / City': item.district ?? 'Not provided',
                'Area / Zone': item.area ?? 'Not provided',
                'Billing Address': item.address ?? 'Not provided',
                'Shipping Address': item.shipping_address ?? 'Not provided',
                'Credit Limit (BDT)': item.credit_limit_bdt ?? 'Not set',
                'Credit Days': item.credit_days !== null && item.credit_days !== undefined ? `${item.credit_days} days` : 'Not set',
                Salesperson: item.salesperson ?? 'Not assigned',
                'Live Receivable Due (BDT)': item.closing_receivable_bdt ?? '0.00',
                'Opening Advance (BDT)': item.opening_advance_bdt ?? '0.00',
                Notes: item.notes ?? 'Not provided',
                State: item.is_active ? 'Active' : 'Inactive',
                Version: String(item.version),
            }
            : {
                Code: item.code,
                Name: item.name,
                ...(hasContacts ? { Phone: item.phone ?? 'Not provided', Address: item.address ?? 'Not provided' } : {}),
                State: item.is_active ? 'Active' : 'Inactive',
                Version: String(item.version),
            };
        Object.entries(entries).forEach(([label, value]) => {
            const term = document.createElement('dt'); const detail = document.createElement('dd');
            term.textContent = label; detail.textContent = value;
            if (isCustomerErp) {
                const wrapper = document.createElement('div');
                wrapper.append(term, detail);
                summary.append(wrapper);
            } else {
                summary.append(term, detail);
            }
        });
        if (find('[data-editor]')) {
            find('[data-editor]').hidden = !item.is_active;
            detailFields.forEach((key) => {
                const input = find(`[data-edit-${key}]`);
                if (input) input.value = item[key] ?? '';
            });
        }
        if (find('[data-inactivation]')) find('[data-inactivation]').hidden = !item.is_active;
        find('[data-details]').hidden = false; find('[data-details]').focus();
    };
    const renderRow = (item) => {
        const row = document.createElement('tr');
        if (isCustomerErp) {
            const codeCell = document.createElement('td');
            const codeEl = document.createElement('code');
            codeEl.textContent = item.code;
            codeCell.append(codeEl);
            row.append(codeCell);

            row.append(makeStackedCell(item.name, [item.company_name], item.customer_group || null));
            row.append(makeStackedCell(
                item.phone || 'No phone',
                [item.contact_person ? `Contact: ${item.contact_person}` : '', item.alt_phone ? `Alt: ${item.alt_phone}` : '', item.email || ''],
            ));
            const locMain = [item.area, item.district].filter(Boolean).join(', ') || item.address || '—';
            const locSubs = [
                (item.area || item.district) && item.address ? item.address : '',
                item.tax_id ? `BIN/TIN: ${item.tax_id}` : '',
            ];
            row.append(makeStackedCell(locMain, locSubs));

            const limitText = item.credit_limit_bdt ? `Limit: ${item.credit_limit_bdt} BDT` : 'No credit limit';
            const termsSubs = [
                item.credit_days !== null && item.credit_days !== undefined ? `Terms: ${item.credit_days} days` : '',
                item.salesperson ? `SR: ${item.salesperson}` : '',
            ];
            row.append(makeStackedCell(limitText, termsSubs));

            const balCell = document.createElement('td');
            const dueVal = item.closing_receivable_bdt ?? '0.00';
            const dueEl = document.createElement('strong');
            dueEl.textContent = `Due: ${dueVal}`;
            balCell.append(dueEl);
            if (item.opening_advance_bdt && item.opening_advance_bdt !== '0.00') {
                const advEl = document.createElement('div');
                advEl.className = 'cell-secondary text-positive';
                advEl.textContent = `Adv: ${item.opening_advance_bdt}`;
                balCell.append(advEl);
            }
            row.append(balCell);

            const stateCell = document.createElement('td');
            const pill = document.createElement('span');
            pill.className = item.is_active ? 'status-pill status-pill-ok' : 'status-pill status-pill-warn';
            pill.textContent = item.is_active ? 'Active' : 'Inactive';
            stateCell.append(pill);
            row.append(stateCell);
        } else {
            [item.code, item.name, item.is_active ? 'Active' : 'Inactive'].forEach((value) => {
                const cell = document.createElement('td'); cell.textContent = value; row.append(cell);
            });
        }
        const action = document.createElement('td');
        action.className = 'action-cell';
        const button = document.createElement('button');
        button.type = 'button'; button.textContent = 'Details'; button.setAttribute('aria-label', `Details for ${item.code}`);
        button.addEventListener('click', () => show(item)); action.append(button);
        if (statementBase) {
            const link = document.createElement('a');
            link.href = `${statementBase}/${encodeURIComponent(item.id)}/statement`;
            link.textContent = 'Statement';
            link.className = 'btn-secondary-inline';
            link.style.marginLeft = '6px';
            action.append(link);
        }
        row.append(action);
        rows.append(row);
    };
    const load = async (requestedPage) => {
        clearList();
        const url = new URL(endpoint);
        url.search = new URLSearchParams({ ...filters, page: String(requestedPage) });
        const result = await request(url);
        if (!Array.isArray(result.data) || result.data.length > 25 || !result.data.every(valid)
            || result.current_page !== requestedPage) throw new Error('Invalid list response. Reload before continuing.');
        page = requestedPage;
        result.data.forEach(renderRow);
        find('[data-page]').textContent = `Page ${page} · ${result.data.length} records`;
        find('[data-previous]').disabled = page <= 1;
        find('[data-next]').disabled = !result.next_page_url || page >= 1000000;
        status.textContent = result.data.length ? `Loaded ${result.data.length} records.` : 'No matching permitted records.';
    };
    const details = (prefix) => Object.fromEntries(detailFields.map((key) => {
        const input = find(`[data-${prefix}-${key}]`);
        const value = input ? input.value.trim() : '';
        if (key === 'name') return [key, input ? input.value : ''];
        if (value === '') return [key, null];
        if (key === 'credit_days') return [key, Number(value)];
        return [key, value];
    }));
    const confirmed = async (result, message) => {
        if (!valid(result.data)) { blocked = true; throw new Error('Change response invalid. Reconcile before retrying.'); }
        await load(page);
        status.textContent = message;
    };
    find('[data-search-button]').addEventListener('click', () => perform(async () => {
        filters = { search: find('[data-search]').value, state: find('[data-state]').value }; await load(1);
    }));
    find('[data-previous]').addEventListener('click', () => perform(() => load(Math.max(1, page - 1))));
    find('[data-next]').addEventListener('click', () => perform(() => load(Math.min(1000000, page + 1))));
    find('[data-close]').addEventListener('click', () => { clearSelection(); find('[data-search-button]').focus(); });
    find('[data-confirm]')?.addEventListener('change', () => { find('[data-deactivate]').disabled = !find('[data-confirm]').checked; });
    find('[data-create]')?.addEventListener('click', () => perform(async () => {
        const payload = { code: find('[data-create-code]').value, ...details('create') };
        if (!payload.code.trim() || !payload.name.trim()) throw new Error('Code and name are required.');
        await confirmed(await request(endpoint, 'POST', payload), 'Record created.');
        ['code', ...detailFields].forEach((key) => {
            const input = find(`[data-create-${key}]`);
            if (input) input.value = '';
        });
    }));
    find('[data-save]')?.addEventListener('click', () => perform(async () => {
        if (!selected?.is_active) throw new Error('Select an active record first.');
        const payload = { ...details('edit'), expected_version: selected.version };
        if (!payload.name.trim()) throw new Error('Name is required.');
        await confirmed(await request(`${endpoint.pathname}/${encodeURIComponent(selected.id)}`, 'PATCH', payload), 'Details saved.');
    }));
    find('[data-deactivate]')?.addEventListener('click', () => perform(async () => {
        if (!selected?.is_active || !find('[data-confirm]').checked) throw new Error('Select and confirm the active record first.');
        await confirmed(await request(`${endpoint.pathname}/${encodeURIComponent(selected.id)}/deactivate`, 'POST', {
            expected_version: selected.version,
        }), 'Record inactivated. Its code remains reserved.');
    }));
    controls.disabled = false;
    status.textContent = 'Loading permitted records…';
    perform(() => load(1));
});
