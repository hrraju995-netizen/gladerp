import { renderQuantityDocumentReview } from './quantity-document-review.js';
import { classifyTradeOrderCreation, matchesTradeOrderAcknowledgement } from './trade-order-acknowledgement.js';

// Protected-route adapter only. No route activation, permission grant or automatic write.
document.querySelectorAll('[data-trade-order-workspace]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const kind = root.dataset.kind;
    const csrf = root.dataset.csrf;
    let endpoint;
    try {
        endpoint = new URL(root.dataset.endpoint, location.origin);
        if (!['purchase', 'sales'].includes(kind) || !csrf || !crypto.randomUUID
            || endpoint.origin !== location.origin || endpoint.username || endpoint.password || endpoint.search || endpoint.hash
            || endpoint.pathname.replace(/\/$/, '') !== `/trade/${kind}/orders`) return;
    } catch { return; }
    const base = endpoint.pathname.replace(/\/$/, '');
    const controls = find('[data-work-controls]');
    const details = find('[data-work-details]');
    const status = find('[data-work-status]');
    const error = find('[data-work-error]');
    const party = find('[data-work-party]');
    const warehouse = find('[data-work-warehouse]');
    const lines = find('[data-work-lines]');
    const keyInput = find('[data-work-key]');
    const confirm = find('[data-work-confirm]');
    const reviewPanel = find('[data-work-review-panel]');
    const fulfilmentLink = find('[data-work-fulfilment-link]');
    let fulfilmentTemplate = null;
    if (fulfilmentLink) {
        try {
            const target = new URL(fulfilmentLink.dataset.workFulfilmentTemplate, location.origin);
            if (target.origin === location.origin && !target.username && !target.password && !target.search && !target.hash
                && target.pathname === `${base}/00000000-0000-4000-8000-000000000000/fulfilment-drafts/workspace`) {
                fulfilmentTemplate = target.pathname;
            }
        } catch { /* An invalid optional navigation target remains unavailable. */ }
    }
    const can = (action) => root.getAttribute(`data-can-${action}`) === 'true';
    const validKey = (value) => typeof value === 'string'
        && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(value);
    const identity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const quantity = (value) => typeof value === 'string' && /^(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/.test(value)
        && !/^0(\.0+)?$/.test(value);
    const directories = [];
    const clearDirectories = () => directories.forEach((directory) => {
        directory.page = null; directory.hasMore = false; directory.rows.replaceChildren();
        directory.status.textContent = 'Results cleared. Search again for current accessible records.';
    });
    let current = null, creating = false, newKey = null, baseline = null, reviewed = null, busy = false, pending = null;
    const contents = () => ({ party_id: party.value, warehouse_id: warehouse.value,
        lines: [...lines.children].map((row) => ({ line_key: row.dataset.lineKey,
            product_id: row.querySelector('[data-product]').value, quantity: row.querySelector('[data-quantity]').value })) });
    const snapshot = () => JSON.stringify(contents());
    const dirty = () => creating || (baseline !== null && baseline !== snapshot());
    const eligible = (action) => can(action) && !busy && !pending && reviewed === snapshot() && confirm.checked
        && ({ create: creating, edit: !creating && current?.workflow.state === 'draft',
            submit: !creating && current?.workflow.state === 'draft' && !dirty(),
            approve: !creating && current?.workflow.state === 'submitted' && !dirty(),
            return: !creating && current?.workflow.state === 'submitted' && !dirty() })[action];
    const refresh = () => {
        if (fulfilmentLink) {
            const available = fulfilmentTemplate !== null && !busy && !pending && !creating && !dirty()
                && current?.workflow.state === 'approved' && validKey(current.order_key);
            fulfilmentLink.hidden = !available;
            if (available) fulfilmentLink.setAttribute('href', fulfilmentTemplate.replace('00000000-0000-4000-8000-000000000000', current.order_key));
            else fulfilmentLink.removeAttribute('href');
        }
        controls.disabled = busy || pending !== null;
        details.disabled = busy || pending !== null || !(creating || (current?.workflow.state === 'draft' && can('edit')));
        directories.forEach((directory) => {
            const disabled = details.disabled || !directory.endpoint;
            directory.search.disabled = disabled;
            directory.find.disabled = disabled;
            directory.previous.disabled = disabled || directory.page === null || directory.page <= 1;
            directory.next.disabled = disabled || directory.page === null || !directory.hasMore;
            directory.rows.querySelectorAll('button').forEach((button) => {
                button.disabled = disabled || (directory.target === 'product' && lines.children.length >= 1000
                    && ![...lines.querySelectorAll('[data-product]')].some((input) => input.value === ''));
            });
        });
        find('[data-work-add]').disabled = lines.children.length >= 1000;
        find('[data-work-review]').disabled = !creating && !current;
        confirm.disabled = busy || pending !== null || reviewed === null || reviewed !== snapshot();
        root.querySelectorAll('[data-work-action]').forEach((button) => { button.disabled = !eligible(button.dataset.workAction); });
        find('[data-work-pending]').hidden = pending === null;
        find('[data-work-retry]').hidden = pending?.action !== 'create';
        find('[data-work-retry]').disabled = busy;
        find('[data-work-reconcile]').disabled = busy;
        find('[data-work-pending-text]').textContent = pending
            ? `Unconfirmed ${pending.action} for ${pending.key}. Editing is locked until the outcome is reconciled.` : '';
    };
    const invalidate = () => {
        reviewed = null; confirm.checked = false; reviewPanel.hidden = true; error.hidden = true; refresh();
    };
    const clearList = () => find('[data-trade-order-list]').dispatchEvent(new Event('trade-order-refresh'));
    const discardAllowed = () => !dirty() || window.confirm('Discard unsaved Order changes? They have not been saved.');
    const message = (text) => { error.textContent = text; error.hidden = false; };
    const addLine = (line = { line_key: crypto.randomUUID(), product_id: '', quantity: '' }, focus = false) => {
        if (lines.children.length >= 1000) return;
        const row = document.createElement('tr'); row.dataset.lineKey = line.line_key;
        for (const [name, mode, max] of [['product', 'numeric', 19], ['quantity', 'decimal', 25]]) {
            const cell = document.createElement('td'); const input = document.createElement('input');
            input.type = 'text'; input.inputMode = mode; input.maxLength = max; input.autocomplete = 'off';
            input.dataset[name] = ''; input.value = name === 'product' ? line.product_id : line.quantity;
            input.setAttribute('aria-label', `${name === 'product' ? 'Product ID' : 'Quantity'} for line ${line.line_key}`);
            cell.append(input); row.append(cell);
        }
        const cell = document.createElement('td'); const remove = document.createElement('button');
        remove.type = 'button'; remove.textContent = 'Remove line';
        remove.addEventListener('click', () => {
            if (busy || pending || details.disabled) return;
            if ([...row.querySelectorAll('input')].some((input) => input.value !== '')
                && !window.confirm('Remove this line from the unsaved draft?')) return;
            row.remove(); invalidate(); find('[data-work-add]').focus();
        });
        cell.append(remove); row.append(cell); lines.append(row);
        if (focus) row.querySelector('input').focus();
    };
    const validContents = (data) => identity(data.party_id) && identity(data.warehouse_id) && Array.isArray(data.lines)
        && data.lines.length >= 1 && data.lines.length <= 1000
        && data.lines.every((line) => line && validKey(line.line_key) && identity(line.product_id) && quantity(line.quantity))
        && new Set(data.lines.map((line) => line.line_key)).size === data.lines.length;
    const validDocument = (data, expectedKey) => data && data.kind === kind && data.order_key === expectedKey
        && validKey(data.order_key) && validContents(data) && data.workflow
        && ['draft', 'submitted', 'approved'].includes(data.workflow.state)
        && Number.isInteger(data.workflow.version) && data.workflow.version >= 1 && data.workflow.version <= 2147483647
        && identity(data.workflow.creator_id) && identity(data.workflow.last_editor_id)
        && (data.workflow.submitted_by === null || identity(data.workflow.submitted_by))
        && (data.workflow.approved_by === null || identity(data.workflow.approved_by));
    const display = (data) => {
        current = data; creating = false; newKey = null;
        keyInput.value = data.order_key; party.value = data.party_id; warehouse.value = data.warehouse_id;
        lines.replaceChildren(); data.lines.forEach((line) => addLine(line));
        baseline = snapshot();
        find('[data-work-current]').textContent = `${data.order_key} · ${data.workflow.state} · version ${data.workflow.version}`;
        invalidate();
    };
    const clearDocument = () => {
        current = null; creating = false; baseline = null; newKey = null;
        party.value = ''; warehouse.value = ''; lines.replaceChildren();
        find('[data-work-current]').textContent = 'No confirmed document loaded.';
        invalidate();
    };
    class RequestFailure extends Error {
        constructor(text, definitive = false, denied = false) { super(text); this.definitive = definitive; this.denied = denied; }
    }
    const request = async (path, method, body, expectedKey) => {
        const controller = new AbortController;
        const timeout = window.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(path, { method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } : {}) },
                ...(body ? { body } : {}), signal: controller.signal });
            if (!response.ok) {
                const messages = { 401: 'Sign-in is required.', 403: 'Access denied.', 419: 'Session expired. Sign in again.',
                    422: 'The server rejected the input. Check the IDs, quantities and required fields.',
                    429: 'Too many requests. Try again later.', 409: 'Order state, version or identity conflicts. Reload before continuing.' };
                throw new RequestFailure(messages[response.status] || 'The server did not confirm the operation.',
                    [401, 403, 409, 419, 422, 429].includes(response.status), [401, 403, 419].includes(response.status));
            }
            if (!response.headers.get('content-type')?.includes('application/json')) throw new RequestFailure('Unexpected server response.');
            const result = await response.json();
            if (!validDocument(result?.data, expectedKey)) throw new RequestFailure('Unexpected server document.');
            return { data: result.data, replayed: result.replayed, status: response.status };
        } finally { window.clearTimeout(timeout); }
    };
    const load = async (orderKey, reconcile = false) => {
        if (busy || (pending && !reconcile)) return;
        if (!validKey(orderKey)) { message('Enter an exact lowercase Order UUID.'); return; }
        if (!reconcile && !discardAllowed()) return;
        busy = true; clearDocument(); status.textContent = 'Loading current Order and access checks…';
        try {
            const { data } = await request(`${base}/${orderKey}`, 'GET', null, orderKey);
            pending = null; display(data);
            status.textContent = 'Current Order loaded. This confirms its current state, not which earlier request succeeded.';
        } catch (failure) {
            if (failure instanceof RequestFailure && failure.denied) clearDirectories();
            message(failure instanceof RequestFailure ? failure.message : 'Order could not be loaded. No automatic retry occurred.');
            status.textContent = 'No current Order is confirmed. Reconciliation may still be required.';
        } finally { busy = false; refresh(); }
    };
    const send = async (operation) => {
        if (busy) return;
        const previouslyUnconfirmed = pending !== null;
        busy = true; pending = operation; invalidate(); clearList();
        status.textContent = 'Waiting for the server. Do not submit a replacement request.';
        try {
            const response = await request(operation.path, operation.method, operation.body, operation.key);
            const data = response.data;
            if (operation.action === 'create') {
                const outcome = classifyTradeOrderCreation(response, { kind, order_key: operation.key, ...operation.contents });
                if (outcome === null) throw new RequestFailure('Creation response did not match this draft. Reconcile using the original Order key.');
                if (outcome === 'reconcile') {
                    status.textContent = 'Server reported an existing create request. Reload the affected Order to review its current state before another action.';
                    return;
                }
            } else if (response.status !== 200 || response.replayed !== false
                || !matchesTradeOrderAcknowledgement(data, operation.before, operation.action, operation.contents)) {
                throw new RequestFailure('Order response did not match the requested action. Reconcile using the original Order key.');
            }
            pending = null; display(data);
            status.textContent = 'Server confirmed the current Order. No stock or financial posting occurred.';
        } catch (failure) {
            if (failure instanceof RequestFailure && failure.definitive) {
                // A rejected retry does not disprove a previous request's possible commit.
                if (!previouslyUnconfirmed) pending = null;
                if (failure.denied) { clearDocument(); clearDirectories(); }
            }
            message(failure instanceof RequestFailure ? failure.message : 'The response was not received. The operation may have completed.');
            status.textContent = pending ? 'Outcome unconfirmed. Reconcile using the same Order key; do not create a replacement.'
                : 'Request rejected. No success is claimed. Review before trying again.';
        } finally { busy = false; refresh(); }
    };
    const act = (action) => {
        if (!eligible(action)) return;
        const data = contents();
        if (!validContents(data)) { message('Enter valid party/warehouse IDs and 1–1000 positive quantity lines.'); return; }
        const orderKey = creating ? newKey : current.order_key;
        const payload = action === 'create' ? { order_key: orderKey, ...data }
            : action === 'edit' ? { ...data, expected_version: current.workflow.version }
                : { expected_version: current.workflow.version };
        send({ action, key: orderKey, body: JSON.stringify(payload), before: current, contents: data,
            method: action === 'edit' ? 'PATCH' : 'POST',
            path: action === 'create' ? base : `${base}/${orderKey}${['submit', 'approve', 'return'].includes(action) ? `/${action}` : ''}` });
    };
    const editable = () => !busy && !pending && ((creating && can('create'))
        || (!creating && current?.workflow.state === 'draft' && can('edit')));
    const recordIdentity = (value) => {
        const text = typeof value === 'string' ? value : Number.isSafeInteger(value) ? String(value) : '';
        return identity(text) ? text : null;
    };
    root.querySelectorAll('[data-order-directory]').forEach((element) => {
        const directory = {
            target: element.dataset.directoryTarget, module: element.dataset.directoryModule, endpoint: null,
            search: element.querySelector('[data-directory-search]'), find: element.querySelector('[data-directory-find]'),
            rows: element.querySelector('[data-directory-rows]'), status: element.querySelector('[data-directory-status]'),
            previous: element.querySelector('[data-directory-previous]'), next: element.querySelector('[data-directory-next]'),
            page: null, hasMore: false, filter: '',
        };
        const modules = { party: kind === 'purchase' ? 'suppliers' : 'customers', warehouse: 'warehouses', product: 'products' };
        try {
            const target = new URL(element.dataset.directoryEndpoint, location.origin);
            if (modules[directory.target] === directory.module && target.origin === location.origin
                && !target.username && !target.password && !target.search && !target.hash
                && target.pathname === `/catalog/${directory.module}`) directory.endpoint = target.pathname;
        } catch { /* An invalid optional directory stays disabled. */ }
        directories.push(directory);
        const clearResults = () => {
            directory.rows.replaceChildren(); directory.page = null; directory.hasMore = false;
        };
        const search = async (page, filter) => {
            if (!editable() || !directory.endpoint || !Number.isInteger(page) || page < 1 || page > 1000000) return;
            if (filter.length > 255) { directory.status.textContent = 'Search text is too long.'; return; }
            busy = true; clearResults(); refresh();
            directory.status.textContent = 'Searching current accessible active records…';
            const abort = new AbortController;
            const timeout = window.setTimeout(() => abort.abort(), 15000);
            try {
                const query = new URLSearchParams({ state: 'active', page: String(page), search: filter });
                const response = await fetch(`${directory.endpoint}?${query}`, {
                    method: 'GET', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                    headers: { Accept: 'application/json' }, signal: abort.signal,
                });
                if (!response.ok) {
                    if ([401, 403, 419].includes(response.status)) { clearDirectories(); clearDocument(); }
                    throw new RequestFailure([401, 403, 419].includes(response.status)
                        ? 'Directory access denied or session expired. No selection was made.' : 'Directory search was not confirmed.');
                }
                if (!response.headers.get('content-type')?.includes('application/json')) throw new RequestFailure('Unexpected directory response.');
                const result = await response.json();
                if (!result || result.current_page !== page || result.per_page !== 25 || !Array.isArray(result.data)
                    || result.data.length > 25 || !(result.next_page_url === null || typeof result.next_page_url === 'string')
                    || !result.data.every((record) => record && recordIdentity(record.id) && record.is_active === true
                        && typeof record.code === 'string' && typeof record.name === 'string'
                        && (directory.target !== 'product' || typeof record.unit === 'string'))
                    || new Set(result.data.map((record) => recordIdentity(record.id))).size !== result.data.length) {
                    throw new RequestFailure('Unexpected directory records. No selection was made.');
                }
                for (const record of result.data) {
                    const id = recordIdentity(record.id);
                    const row = document.createElement('tr');
                    for (const value of [id, record.code, record.name, ...(directory.target === 'product' ? [record.unit] : [])]) {
                        const cell = document.createElement('td'); cell.textContent = value; row.append(cell);
                    }
                    const cell = document.createElement('td'); const select = document.createElement('button');
                    select.type = 'button'; select.textContent = directory.target === 'product' ? 'Add product' : 'Use this record';
                    select.disabled = true;
                    select.addEventListener('click', () => {
                        if (!editable() || details.disabled) return;
                        if (directory.target === 'product') {
                            const empty = [...lines.querySelectorAll('[data-product]')].find((input) => input.value === '');
                            if (!empty && lines.children.length >= 1000) return;
                            if (empty) empty.value = id;
                            else addLine({ line_key: crypto.randomUUID(), product_id: id, quantity: '' });
                            invalidate();
                            (empty ? empty.closest('tr') : lines.lastElementChild).querySelector('[data-quantity]').focus();
                        } else {
                            const input = directory.target === 'party' ? party : warehouse;
                            if (input.value !== '' && input.value !== id && !window.confirm('Replace this draft reference? The change is not saved.')) return;
                            input.value = id; invalidate(); input.focus();
                        }
                        directory.status.textContent = `Selected ${record.code} · ${record.name}. Draft only; the server checks current eligibility again on Save.`;
                    });
                    cell.append(select); row.append(cell); directory.rows.append(row);
                }
                directory.page = page; directory.filter = filter; directory.hasMore = result.next_page_url !== null;
                directory.status.textContent = `Page ${page} · ${result.data.length} active accessible records. Selection does not grant access or save an Order.`;
            } catch (failure) {
                clearResults();
                directory.status.textContent = failure instanceof RequestFailure ? failure.message : 'Directory unavailable. No automatic retry occurred.';
            } finally { window.clearTimeout(timeout); busy = false; refresh(); }
        };
        directory.find.addEventListener('click', () => search(1, directory.search.value));
        directory.previous.addEventListener('click', () => { if (directory.page > 1) search(directory.page - 1, directory.filter); });
        directory.next.addEventListener('click', () => { if (directory.page !== null && directory.hasMore) search(directory.page + 1, directory.filter); });
        directory.search.addEventListener('input', () => { clearResults(); directory.status.textContent = 'Search changed. Choose Search to load matching records.'; refresh(); });
    });
    details.addEventListener('input', invalidate);
    confirm.addEventListener('change', refresh);
    find('[data-work-add]').addEventListener('click', () => { if (!details.disabled) { addLine(undefined, true); invalidate(); } });
    find('[data-work-new]')?.addEventListener('click', () => {
        if (busy || pending || !can('create') || !discardAllowed()) return;
        clearDocument(); creating = true; newKey = crypto.randomUUID(); keyInput.value = newKey;
        addLine(); find('[data-work-current]').textContent = `Unsaved draft · ${newKey}`;
        invalidate(); status.textContent = 'New unsaved draft. Save is a separate explicit action.'; party.focus();
    });
    find('[data-work-load]').addEventListener('click', () => load(keyInput.value));
    root.addEventListener('trade-order-open', (event) => { if (event.detail) load(event.detail.orderKey); });
    find('[data-work-review]').addEventListener('click', () => {
        if (busy || pending || (!current && !creating)) return;
        const data = contents();
        if (!validContents(data)) { invalidate(); message('Check party, warehouse and all positive quantities (maximum six decimal places).'); return; }
        reviewed = snapshot(); confirm.checked = false; error.hidden = true;
        renderQuantityDocumentReview(find('[data-work-review-text]'), [
            ['Document', kind === 'purchase' ? 'Purchase Order' : 'Sales Order'],
            ['Order key', creating ? newKey : current.order_key],
            ['Review source', creating ? 'New unsaved draft' : dirty() ? 'Unsaved changes to the loaded Order' : 'Loaded Order; not a fresh server read'],
            ['Loaded state', creating ? 'Not saved' : current.workflow.state],
            ['Loaded version', current?.workflow.version ?? 'Not saved'],
            [kind === 'purchase' ? 'Supplier ID' : 'Customer ID', data.party_id], ['Warehouse ID', data.warehouse_id],
        ], ['Product ID', 'Quantity', 'Internal line key'], data.lines.map((line) => [line.product_id, line.quantity, line.line_key]));
        reviewPanel.hidden = false; refresh(); reviewPanel.focus();
        status.textContent = dirty() && !creating ? 'Unsaved edits: save before submit or approve.' : 'Review complete. Confirm, then choose one action.';
    });
    root.querySelectorAll('[data-work-action]').forEach((button) => button.addEventListener('click', () => act(button.dataset.workAction)));
    find('[data-work-retry]').addEventListener('click', () => { if (pending?.action === 'create' && !busy) send(pending); });
    find('[data-work-reconcile]').addEventListener('click', () => { if (pending) load(pending.key, true); });
    window.addEventListener('beforeunload', (event) => { if (dirty() || pending || busy) { event.preventDefault(); event.returnValue = ''; } });
    const suppliedOrderKeys = new URL(location.href).searchParams.getAll('order');
    if (suppliedOrderKeys.length === 1 && validKey(suppliedOrderKeys[0])) keyInput.value = suppliedOrderKeys[0];
    refresh(); status.textContent = suppliedOrderKeys.length === 1 && validKey(suppliedOrderKeys[0])
        ? 'Order key supplied by navigation. Choose Load / reload Order for fresh server access checks. No request has been sent.'
        : 'Ready. Search, load an Order, or prepare a new draft. No request has been sent.';
});
