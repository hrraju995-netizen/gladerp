// Read-only adapter. Preview omits the endpoint, leaving every request control disabled.
document.querySelectorAll('[data-trade-order-list]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const controls = find('[data-list-controls]');
    const status = find('[data-list-status]');
    const error = find('[data-list-error]');
    const previous = find('[data-list-previous]');
    const next = find('[data-list-next]');
    const results = find('[data-list-results]');
    const rows = find('[data-list-rows]');
    const empty = find('[data-list-empty]');
    const pageLabel = find('[data-list-page]');
    const kind = root.dataset.kind;
    if (!root.dataset.orderListUrl || !['purchase', 'sales'].includes(kind)) return;
    let endpoint;
    try {
        endpoint = new URL(root.dataset.orderListUrl, location.origin);
        if (endpoint.origin !== location.origin || endpoint.username || endpoint.password || endpoint.search || endpoint.hash
            || endpoint.pathname.replace(/\/$/, '') !== `/trade/${kind}/orders`) return;
    } catch { return; }

    const fields = { state: find('[data-list-state]'), warehouse_id: find('[data-list-warehouse]'),
        party_id: find('[data-list-party]'), order_key: find('[data-list-key]') };
    const states = ['draft', 'submitted', 'approved'];
    const identity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const key = (value) => typeof value === 'string'
        && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(value);
    let busy = false, page = 0, more = false, generation = 0;
    const buttons = () => {
        controls.disabled = busy;
        previous.disabled = busy || page <= 1;
        next.disabled = busy || !more || page >= 10000;
        results.setAttribute('aria-busy', String(busy));
    };
    const clearResults = () => {
        page = 0; more = false;
        rows.replaceChildren(); empty.hidden = true;
        pageLabel.textContent = 'No current results';
        buttons();
    };
    const invalidate = () => {
        generation++;
        clearResults(); error.hidden = true;
        Object.values(fields).forEach((field) => field.removeAttribute('aria-invalid'));
        status.textContent = 'Filters changed. Search again; no request has been sent.';
    };
    const search = async (requestedPage) => {
        if (busy || requestedPage < 1 || requestedPage > 10000) return;
        error.hidden = true;
        const filters = Object.fromEntries(Object.entries(fields).map(([name, field]) => [name, field.value]));
        const invalid = Object.entries(fields).filter(([name, field]) => {
            field.removeAttribute('aria-invalid');
            return name === 'state' ? !['all', ...states].includes(filters[name])
                : filters[name] !== '' && !(name === 'order_key' ? key(filters[name]) : identity(filters[name]));
        });
        if (invalid.length) {
            clearResults();
            invalid.forEach(([, field]) => field.setAttribute('aria-invalid', 'true'));
            error.textContent = 'Use positive numeric IDs and an exact lowercase Order UUID. Check the indicated filters.';
            error.hidden = false; invalid[0][1].focus();
            status.textContent = 'Invalid filters. No request sent.';
            return;
        }
        busy = true; clearResults();
        const requestedGeneration = generation;
        status.textContent = 'Loading accessible orders…';
        const url = new URL(endpoint);
        Object.entries(filters).forEach(([name, value]) => { if (value !== '') url.searchParams.set(name, value); });
        url.searchParams.set('page', String(requestedPage));
        const controller = new AbortController;
        const timeout = window.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(url, { method: 'GET', credentials: 'same-origin', cache: 'no-store',
                redirect: 'error', headers: { Accept: 'application/json' }, signal: controller.signal });
            if (requestedGeneration !== generation) return;
            if (!response.ok) {
                const messages = { 401: 'Sign-in is required. No results retained.', 403: 'Access denied. No results retained.',
                    409: 'Search input or access is invalid.', 422: 'Search filters were rejected.', 429: 'Too many requests. Try again later.' };
                throw new Error(messages[response.status] || 'Orders are unavailable. Retry the search later.');
            }
            if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('Unexpected server response.');
            const data = await response.json();
            if (requestedGeneration !== generation) return;
            if (!data || data.page !== requestedPage || typeof data.has_more !== 'boolean'
                || !Array.isArray(data.data) || data.data.length > 25
                || (data.has_more && (data.data.length !== 25 || requestedPage === 10000))
                || data.data.some((row) => !row || !key(row.order_key) || !identity(row.warehouse_id) || !identity(row.party_id)
                    || !states.includes(row.state) || !Number.isInteger(row.version) || row.version < 1 || row.version > 2147483647)
                || new Set(data.data.map((row) => row.order_key)).size !== data.data.length) {
                throw new Error('Unexpected server response.');
            }
            const fragment = document.createDocumentFragment();
            data.data.forEach((record) => {
                const row = document.createElement('tr');
                [record.order_key, record.warehouse_id, record.party_id, record.state, record.version].forEach((value) => {
                    const cell = document.createElement('td'); cell.textContent = String(value); row.append(cell);
                });
                if (root.hasAttribute('data-list-openable')) {
                    const cell = document.createElement('td');
                    const open = document.createElement('button');
                    open.type = 'button'; open.textContent = 'Open order';
                    open.setAttribute('aria-label', `Open order ${record.order_key}`);
                    open.addEventListener('click', () => root.dispatchEvent(new CustomEvent('trade-order-open', {
                        bubbles: true, detail: { orderKey: record.order_key },
                    })));
                    cell.append(open); row.append(cell);
                }
                fragment.append(row);
            });
            rows.replaceChildren(fragment);
            page = requestedPage; more = data.has_more;
            empty.hidden = data.data.length !== 0;
            pageLabel.textContent = `Page ${page}`;
            status.textContent = `${data.data.length} accessible orders shown. Reload an order before taking action.`;
        } catch (failure) {
            if (requestedGeneration !== generation) return;
            clearResults();
            // Do not display server bodies, credentials, URLs or raw network exception details.
            const safeMessages = ['Sign-in is required. No results retained.', 'Access denied. No results retained.',
                'Search input or access is invalid.', 'Search filters were rejected.', 'Too many requests. Try again later.',
                'Orders are unavailable. Retry the search later.', 'Unexpected server response.'];
            error.textContent = safeMessages.includes(failure.message) ? failure.message : 'The search could not finish. Try again.';
            error.hidden = false; status.textContent = 'Search unsuccessful. Previous results cleared.';
        } finally {
            window.clearTimeout(timeout); busy = false; buttons();
        }
    };
    controls.addEventListener('input', invalidate);
    root.addEventListener('trade-order-refresh', invalidate);
    find('[data-list-search]').addEventListener('click', () => search(1));
    find('[data-list-reset]').addEventListener('click', () => {
        Object.entries(fields).forEach(([name, field]) => { field.value = name === 'state' ? 'all' : ''; });
        invalidate(); fields.state.focus();
    });
    previous.addEventListener('click', () => search(page - 1));
    next.addEventListener('click', () => search(page + 1));
    buttons();
    status.textContent = 'Ready to search. No orders have been loaded.';
});
