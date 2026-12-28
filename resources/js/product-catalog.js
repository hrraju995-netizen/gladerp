// Preview drafts do not have this marker or an API endpoint.
document.querySelectorAll('[data-product-catalog]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const controls = find('[data-catalog-controls]');
    const status = find('[data-catalog-status]');
    const rows = find('[data-catalog-rows]');
    const editor = find('[data-edit-panel]');
    const deactivation = find('[data-deactivate-panel]');
    const endpoint = new URL(root.dataset.endpoint, location.origin);
    if (endpoint.origin !== location.origin || !root.dataset.csrf) return;
    let busy = false, blocked = false, page = 1, selected = null;
    let filters = { search: '', unit: '', state: 'active' };
    const classificationFields = ['category_id', 'brand_id'];
    const validIdentity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const classification = (prefix, field) => find(`[data-classification][data-prefix="${prefix}"][data-field="${field}"]`);
    const resetClassification = (prefix, field, value = null) => {
        const section = classification(prefix, field);
        if (!section) return;
        const select = section.querySelector('[data-classification-select]');
        select.replaceChildren(new Option('None', ''));
        if (value !== null) select.add(new Option(`Current ID ${value} (retained)`, value));
        select.value = value ?? '';
        const search = section.querySelector('[data-classification-search]');
        if (search) search.value = '';
    };
    const classificationInput = (prefix) => Object.fromEntries(classificationFields.flatMap((field) => {
        const value = classification(prefix, field).querySelector('[data-classification-select]').value || null;
        if (value !== null && !validIdentity(value)) throw new Error('Invalid classification selection.');
        return prefix === 'edit' && value === selected[field] ? [] : [[field, value]];
    }));
    const close = () => {
        selected = null;
        if (editor) { editor.hidden = true; find('[data-edit-name]').value = ''; }
        classificationFields.forEach((field) => resetClassification('edit', field));
        if (deactivation) {
            deactivation.hidden = true;
            find('[data-deactivate-confirm]').checked = false;
            find('[data-deactivate-save]').disabled = true;
        }
    };
    const valid = (item) => item && (typeof item.id === 'string' || Number.isSafeInteger(item.id))
        && /^[1-9][0-9]*$/.test(String(item.id)) && typeof item.is_active === 'boolean'
        && Number.isInteger(item.version) && item.version > 0 && item.version <= 2147483647
        && ['code', 'name', 'unit'].every((key) => typeof item[key] === 'string')
        && classificationFields.every((field) => item[field] === null || validIdentity(item[field]));
    const clearList = () => {
        rows.replaceChildren();
        find('[data-previous]').disabled = true;
        find('[data-next]').disabled = true;
        find('[data-catalog-page]').textContent = 'List needs refresh.';
    };
    const request = async (url, method = 'GET', payload = null) => {
        let response;
        try {
            response = await fetch(url, {
                method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(payload ? {
                    'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf,
                } : {}) }, ...(payload ? { body: JSON.stringify(payload) } : {}),
            });
        } catch {
            if (method !== 'GET') blocked = true;
            throw new Error(method === 'GET' ? 'Request failed. Reload the list to try again.'
                : 'Save outcome unknown. Reload and reconcile before retrying; do not repeat blindly.');
        }
        if (!response.ok) {
            if ([401, 403, 419].includes(response.status)) { blocked = true; close(); clearList(); }
            if (response.status === 409) { close(); clearList(); }
            if (method !== 'GET' && ![401, 403, 404, 409, 419, 422, 429].includes(response.status)) blocked = true;
            throw new Error(({
                401: 'Sign in again.', 403: 'Access denied. No additional permission is implied.',
                404: 'Product unavailable. Reload the list.', 409: 'Product changed. Reload and select it again.',
                419: 'Session expired. Reload and sign in again.',
                422: 'Check required fields and lengths. A new product code may already be reserved.',
                429: 'Too many requests. Wait before retrying.',
            })[response.status] || (method === 'GET' ? 'Catalog unavailable.' : 'Save not confirmed. Reload and reconcile before retrying.'));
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
    const load = async (requestedPage) => {
        close(); clearList();
        const url = new URL(endpoint);
        url.search = new URLSearchParams({ ...filters, page: String(requestedPage) });
        const result = await request(url);
        if (!Array.isArray(result.data) || result.data.length > 25 || !result.data.every(valid)
            || result.current_page !== requestedPage) throw new Error('Invalid catalog response. Reload to retry.');
        page = requestedPage;
        result.data.forEach((item) => {
            const row = document.createElement('tr');
            ['code', 'name', 'unit'].forEach((key) => {
                const cell = document.createElement('td'); cell.textContent = item[key]; row.append(cell);
            });
            const state = document.createElement('td'); state.textContent = item.is_active ? 'Active' : 'Inactive'; row.append(state);
            const action = document.createElement('td');
            if (editor && item.is_active) {
                const button = document.createElement('button');
                button.type = 'button'; button.textContent = 'Edit details';
                button.setAttribute('aria-label', `Edit details for ${item.code}`);
                button.addEventListener('click', () => {
                    close();
                    selected = { ...item }; editor.hidden = false;
                    find('[data-edit-identity]').textContent = `${item.code} · ${item.unit} · Version ${item.version}`;
                    find('[data-edit-name]').value = item.name; find('[data-edit-name]').focus();
                    classificationFields.forEach((field) => resetClassification('edit', field, item[field]));
                });
                action.append(button);
            }
            if (deactivation && item.is_active) {
                const button = document.createElement('button');
                button.type = 'button'; button.textContent = 'Inactivate';
                button.setAttribute('aria-label', `Inactivate ${item.code}`);
                button.addEventListener('click', () => {
                    close(); selected = { ...item }; deactivation.hidden = false;
                    find('[data-deactivate-identity]').textContent = `${item.code} · ${item.name} · Version ${item.version}`;
                    deactivation.focus();
                });
                action.append(button);
            }
            if (!action.childNodes.length) action.textContent = 'View only';
            row.append(action); rows.append(row);
        });
        find('[data-catalog-page]').textContent = `Page ${page} · ${result.data.length} products`;
        find('[data-previous]').disabled = page <= 1;
        find('[data-next]').disabled = !result.next_page_url || page >= 1000000;
        status.textContent = result.data.length ? 'Products loaded.' : 'No matching products.';
    };
    find('[data-search-button]').addEventListener('click', () => perform(async () => {
        filters = { search: find('[data-search]').value, unit: find('[data-unit-filter]').value, state: find('[data-state]').value }; await load(1);
    }));
    root.querySelectorAll('[data-classification-load]').forEach((button) => {
        button.addEventListener('click', () => perform(async () => {
            const section = button.closest('[data-classification]');
            const url = new URL(button.dataset.endpoint, location.origin);
            if (url.origin !== location.origin) throw new Error('Invalid classification endpoint.');
            url.search = new URLSearchParams({ state: 'active', page: '1', search: section.querySelector('[data-classification-search]').value });
            const result = await request(url);
            if (!Array.isArray(result.data) || result.data.length > 25 || !result.data.every((item) =>
                (typeof item.id === 'string' || Number.isSafeInteger(item.id)) && validIdentity(String(item.id))
                && typeof item.code === 'string' && typeof item.name === 'string' && item.is_active === true)) {
                throw new Error('Invalid classification results.');
            }
            const select = section.querySelector('[data-classification-select]');
            const current = select.value;
            const currentLabel = select.selectedOptions[0]?.textContent;
            select.replaceChildren(new Option('None', ''));
            if (current) select.add(new Option(currentLabel || `Selected ID ${current}`, current));
            result.data.forEach((item) => {
                if (String(item.id) !== current) select.add(new Option(`${item.code} — ${item.name}`, String(item.id)));
            });
            select.value = current;
            status.textContent = result.next_page_url ? 'First 25 choices loaded. Narrow your search for other matches.' : 'Choices loaded; selection unchanged.';
        }));
    });
    find('[data-previous]').addEventListener('click', () => perform(() => load(Math.max(1, page - 1))));
    find('[data-next]').addEventListener('click', () => perform(() => load(Math.min(1000000, page + 1))));
    find('[data-edit-cancel]')?.addEventListener('click', close);
    find('[data-deactivate-cancel]')?.addEventListener('click', close);
    find('[data-deactivate-confirm]')?.addEventListener('change', () => {
        find('[data-deactivate-save]').disabled = !find('[data-deactivate-confirm]').checked;
    });
    find('[data-deactivate-save]')?.addEventListener('click', () => perform(async () => {
        if (!selected?.is_active || !find('[data-deactivate-confirm]').checked) throw new Error('Select and confirm an active product first.');
        const result = await request(`${endpoint.pathname}/${encodeURIComponent(selected.id)}/deactivate`, 'POST', {
            expected_version: selected.version,
        });
        if (!valid(result.data) || result.data.is_active) { blocked = true; throw new Error('Inactivation not confirmed. Reconcile before retrying.'); }
        close(); clearList(); status.textContent = 'Product inactivated. Its code remains reserved. Reload to refresh.';
    }));
    find('[data-create-button]')?.addEventListener('click', () => perform(async () => {
        const payload = Object.fromEntries(['code', 'name', 'unit'].map((key) => [key, find(`[data-create-${key}]`).value]));
        if (Object.values(payload).some((value) => !value.trim())) throw new Error('Code, name and unit are required.');
        Object.assign(payload, classificationInput('create'));
        const result = await request(endpoint, 'POST', payload);
        if (!valid(result.data)) { blocked = true; throw new Error('Creation response invalid. Reconcile before retrying.'); }
        ['code', 'name', 'unit'].forEach((key) => { find(`[data-create-${key}]`).value = ''; });
        classificationFields.forEach((field) => resetClassification('create', field));
        close(); clearList(); status.textContent = `Created ${result.data.code}. Search / reload to refresh.`;
    }));
    find('[data-edit-save]')?.addEventListener('click', () => perform(async () => {
        if (!selected?.is_active) throw new Error('Select an active product first.');
        const name = find('[data-edit-name]').value;
        if (!name.trim()) throw new Error('Product name is required.');
        const result = await request(`${endpoint.pathname}/${encodeURIComponent(selected.id)}`, 'PATCH', {
            name, expected_version: selected.version, ...classificationInput('edit'),
        });
        if (!valid(result.data)) { blocked = true; throw new Error('Update response invalid. Reconcile before retrying.'); }
        close(); clearList(); status.textContent = 'Details update confirmed. Search / reload for current products.';
    }));
    controls.disabled = false;
    status.textContent = 'Ready. Search / reload to retrieve products. No data loaded automatically.';
});
