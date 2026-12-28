// Inactive protected-workspace adapter. No automatic requests, persistent browser storage or invitation delivery.
document.querySelectorAll('[data-user-administration]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const identity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const version = (value) => Number.isInteger(value) && value >= 1 && value <= 2147483647;
    const actor = root.dataset.actorId;
    const csrf = root.dataset.csrf;
    let base;
    try {
        const endpoint = new URL(root.dataset.endpoint, location.origin);
        if (!identity(actor) || !csrf || endpoint.origin !== location.origin || endpoint.username || endpoint.password
            || endpoint.search || endpoint.hash || endpoint.pathname.replace(/\/$/, '') !== '/security/users') return;
        base = endpoint.pathname.replace(/\/$/, '');
    } catch { return; }
    const can = (action) => root.getAttribute(`data-can-${action}`) === 'true';
    let busy = false, blocked = false, selected = null, pending = null, page = null, hasMore = false;
    let reviewed = null, creationReviewed = null;
    let activeFilters = null;
    const filters = () => ({ search: find('[data-user-search]').value.trim(), state: find('[data-user-state]').value });
    const creation = () => ({ name: find('[data-user-name]')?.value.trim() || '', email: find('[data-user-email]')?.value.trim() || '' });
    const stateAction = () => {
        if (!selected || selected.access_version === 2147483647) return null;
        if (selected.account_state === 'pending' && selected.id !== actor && can('invite') && root.dataset.invitationEnabled === 'true') return 'invite';
        if (selected.account_state === 'active' && selected.id !== actor && can('disable')) return 'disable';
        return selected.account_state === 'disabled' && can('reactivate') ? 'reactivate' : null;
    };
    const actionSnapshot = () => selected ? JSON.stringify({ ...selected, action: stateAction() }) : null;
    const validRecord = (row) => row && identity(row.id) && typeof row.name === 'string' && typeof row.email === 'string'
        && ['pending', 'active', 'disabled'].includes(row.account_state) && version(row.access_version)
        && Object.keys(row).sort().join(',') === 'access_version,account_state,email,id,name';
    const message = (text) => { find('[data-user-error]').textContent = text; find('[data-user-error]').hidden = false; };
    const clearSelection = () => {
        selected = null; reviewed = null;
        find('[data-user-confirm]').checked = false;
        find('[data-user-review-text]').hidden = true;
        find('[data-user-selected]').textContent = 'No current account selected.';
    };
    const clearList = () => {
        clearSelection(); page = null; hasMore = false; find('[data-user-rows]').replaceChildren();
        find('[data-user-list-status]').textContent = 'Reload the list for current account state.';
    };
    const refresh = () => {
        find('[data-user-list-controls]').disabled = busy || blocked;
        find('[data-user-list-previous]').disabled = busy || blocked || page === null || page <= 1;
        find('[data-user-list-next]').disabled = busy || blocked || page === null || !hasMore || page >= 10000;
        root.querySelectorAll('[data-user-select]').forEach((button) => { button.disabled = busy || blocked; });
        find('[data-user-selected-controls]').disabled = busy || blocked || pending !== null || !selected;
        find('[data-user-review]').disabled = !stateAction();
        find('[data-user-confirm]').disabled = busy || blocked || pending !== null || reviewed === null || reviewed !== actionSnapshot();
        for (const action of ['disable', 'reactivate', 'invite']) {
            const button = find(`[data-user-${action}]`);
            if (button) button.disabled = busy || blocked || pending !== null || stateAction() !== action
                || reviewed !== actionSnapshot() || !find('[data-user-confirm]').checked;
        }
        if (find('[data-user-create-controls]')) {
            find('[data-user-create-controls]').disabled = busy || blocked || pending !== null;
            const reviewedCreation = creationReviewed !== null && creationReviewed === JSON.stringify(creation());
            find('[data-user-create-confirm]').disabled = !reviewedCreation;
            find('[data-user-create]').disabled = busy || blocked || pending !== null || !reviewedCreation
                || !find('[data-user-create-confirm]').checked;
        }
        find('[data-user-pending]').hidden = pending === null;
        find('[data-user-pending-text]').textContent = pending
            ? pending.action === 'create' ? `Unconfirmed account creation for ${pending.name} (${pending.email}). Reload and inspect the corresponding account.`
                : `Unconfirmed ${pending.action} for account ${pending.id}, original version ${pending.access_version}. Reload and inspect this account.` : '';
    };
    class RequestFailure extends Error {
        constructor(text, definitive = false, denied = false) { super(text); this.definitive = definitive; this.denied = denied; }
    }
    const request = async (path, method = 'GET', body = null) => {
        const abort = new AbortController;
        const timeout = window.setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch(path, { method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } : {}) },
                ...(body ? { body: JSON.stringify(body) } : {}), signal: abort.signal });
            if (!response.ok) {
                const denied = [401, 403, 419].includes(response.status);
                throw new RequestFailure(denied ? 'Access denied or session expired. Sign in again; keep any pending operation details.'
                    : response.status === 422 ? 'The server rejected the input. Check the account details.'
                        : 'Account operation was not confirmed. Reload current accounts before another action.',
                [401, 403, 419, 422, 429].includes(response.status), denied);
            }
            if (!response.headers.get('content-type')?.includes('application/json')) throw new RequestFailure('Unexpected server response.');
            return await response.json();
        } finally { window.clearTimeout(timeout); }
    };
    const inspect = (record) => {
        if (busy || blocked) return;
        if (pending) {
            const corresponds = pending.action === 'create' ? record.name === pending.name && record.email === pending.email : record.id === pending.id;
            if (!corresponds) { message('Select the account matching the unconfirmed operation before another state action.'); return; }
            if (pending.action === 'create' && find('[data-user-create-controls]')) {
                find('[data-user-name]').value = ''; find('[data-user-email]').value = '';
                creationReviewed = null; find('[data-user-create-confirm]').checked = false;
                find('[data-user-create-review-text]').hidden = true;
            }
            pending = null;
            find('[data-user-status]').textContent = 'Current account read. This does not prove which previous request completed. Review its current state before another action.';
        }
        selected = record; reviewed = null;
        find('[data-user-confirm]').checked = false; find('[data-user-review-text]').hidden = true;
        find('[data-user-selected]').textContent = `${record.id} · ${record.name} · ${record.email} · ${record.account_state} · access version ${record.access_version}`;
        refresh();
    };
    const browse = async (requestedPage, criteria = filters()) => {
        if (busy || blocked || !Number.isInteger(requestedPage) || requestedPage < 1 || requestedPage > 10000) return;
        if (typeof criteria.search !== 'string' || [...criteria.search].length > 255 || /[\x00-\x1f\x7f]/.test(criteria.search)
            || !['all', 'pending', 'active', 'disabled'].includes(criteria.state)) {
            message('Enter a search of at most 255 characters and select a valid account state.'); return;
        }
        busy = true; clearList(); refresh(); find('[data-user-error]').hidden = true;
        find('[data-user-list-status]').textContent = 'Loading currently accessible accounts…';
        try {
            const result = await request(`${base}/search`, 'POST', { page: requestedPage, ...criteria });
            if (!result || result.page !== requestedPage || typeof result.has_more !== 'boolean' || !Array.isArray(result.data)
                || result.data.length > 25 || !result.data.every(validRecord)
                || new Set(result.data.map((row) => row.id)).size !== result.data.length) throw new RequestFailure('Invalid account list. No current account confirmed.');
            for (const record of result.data) {
                const row = document.createElement('tr');
                for (const value of [record.id, record.name, record.email, record.account_state, record.access_version]) {
                    const cell = document.createElement('td'); cell.textContent = String(value); row.append(cell);
                }
                const cell = document.createElement('td'); const select = document.createElement('button');
                select.type = 'button'; select.dataset.userSelect = ''; select.textContent = pending ? 'Inspect / reconcile account' : 'Select account';
                select.addEventListener('click', () => inspect(record)); cell.append(select); row.append(cell); find('[data-user-rows]').append(row);
            }
            page = requestedPage; hasMore = result.has_more; activeFilters = { ...criteria };
            find('[data-user-list-status]').textContent = `Page ${page} · ${result.data.length} accounts. Results can change between pages.`;
        } catch (failure) {
            if (failure instanceof RequestFailure && failure.denied) blocked = true;
            clearList(); message(failure instanceof RequestFailure ? failure.message : 'Account list unavailable. No automatic retry occurred.');
        } finally { busy = false; refresh(); }
    };
    const mutate = async (operation) => {
        if (busy || blocked || pending) return;
        find('[data-user-search]').value = operation.action === 'create' ? operation.email : selected?.email || '';
        find('[data-user-state]').value = 'all'; activeFilters = null;
        busy = true; pending = operation; clearList(); refresh(); find('[data-user-error]').hidden = true;
        find('[data-user-status]').textContent = 'Waiting for explicit server confirmation. Do not repeat the operation.';
        try {
            const result = operation.action === 'create'
                ? await request(base, 'POST', { name: operation.name, email: operation.email })
                : operation.action === 'invite'
                    ? await request(`${base}/${operation.id}/invitation`, 'POST', {})
                    : await request(`${base}/${operation.id}/${operation.action}`, 'POST', { expected_version: operation.access_version });
            if (operation.action === 'create') {
                if (!identity(result?.data?.id)) throw new RequestFailure('Unexpected creation acknowledgement.');
                find('[data-user-status]').textContent = `Server acknowledged account creation: ${result.data.id}. Reload the list to inspect current state. No invitation or permission grant occurred.`;
                find('[data-user-name]').value = ''; find('[data-user-email]').value = '';
                creationReviewed = null; find('[data-user-create-confirm]').checked = false; find('[data-user-create-review-text]').hidden = true;
            } else if (operation.action === 'invite') {
                if (result?.data?.user_id !== operation.id || typeof result.data.activation_path !== 'string'
                    || !result.data.activation_path.startsWith('/invitation/')) {
                    throw new RequestFailure('Unexpected invitation acknowledgement.');
                }
                const link = find('[data-user-activation-link]');
                const pathCode = find('[data-user-activation-path]');
                const notice = find('[data-user-activation-notice]');
                if (link && pathCode && notice) {
                    link.href = result.data.activation_path;
                    pathCode.textContent = `${location.origin}${result.data.activation_path}`;
                    notice.hidden = false;
                }
                find('[data-user-status]').textContent = `One-time 24-hour activation link issued for account ${operation.id}. Share it securely with the user.`;
            } else {
                const expectedState = operation.action === 'disable' ? 'disabled' : 'active';
                if (result?.data?.user_id !== operation.id || result.data.account_state !== expectedState
                    || result.data.access_version !== operation.access_version + 1) throw new RequestFailure('Unexpected state-change acknowledgement.');
                find('[data-user-status]').textContent = `Server acknowledged ${operation.action} for account ${operation.id}. Reload before another action. No new permission or warehouse access was granted.`;
            }
            pending = null;
        } catch (failure) {
            if (failure instanceof RequestFailure && failure.definitive) pending = null;
            if (failure instanceof RequestFailure && failure.denied) blocked = true;
            message(failure instanceof RequestFailure ? failure.message : 'Response not confirmed. The operation may have completed; reload and reconcile. No automatic retry occurred.');
        } finally { busy = false; refresh(); }
    };
    find('[data-user-list-load]').addEventListener('click', () => browse(1));
    for (const selector of ['[data-user-search]', '[data-user-state]']) {
        find(selector).addEventListener(selector === '[data-user-search]' ? 'input' : 'change', () => {
            if (busy || blocked) return;
            activeFilters = null; clearList(); refresh();
        });
    }
    find('[data-user-list-reset]').addEventListener('click', () => {
        if (busy || blocked) return;
        find('[data-user-search]').value = ''; find('[data-user-state]').value = 'all';
        activeFilters = null; clearList(); refresh();
    });
    find('[data-user-list-previous]').addEventListener('click', () => { if (page > 1 && activeFilters) browse(page - 1, activeFilters); });
    find('[data-user-list-next]').addEventListener('click', () => { if (page !== null && hasMore && activeFilters) browse(page + 1, activeFilters); });
    find('[data-user-review]').addEventListener('click', () => {
        if (busy || blocked || pending || !stateAction()) return;
        reviewed = actionSnapshot(); find('[data-user-confirm]').checked = false;
        const panel = find('[data-user-review-text]'); panel.textContent = reviewed; panel.hidden = false; panel.focus(); refresh();
    });
    find('[data-user-confirm]').addEventListener('change', refresh);
    for (const action of ['disable', 'reactivate', 'invite']) {
        find(`[data-user-${action}]`)?.addEventListener('click', () => {
            if (stateAction() !== action || reviewed !== actionSnapshot() || !find('[data-user-confirm]').checked) return;
            mutate({ action, id: selected.id, access_version: selected.access_version });
        });
    }
    if (find('[data-user-create-controls]')) {
        const invalidate = () => {
            creationReviewed = null; find('[data-user-create-confirm]').checked = false;
            find('[data-user-create-review-text]').hidden = true; refresh();
        };
        for (const field of ['name', 'email']) find(`[data-user-${field}]`).addEventListener('input', invalidate);
        find('[data-user-create-review]').addEventListener('click', () => {
            if (busy || blocked || pending || !can('create')) return;
            const data = creation();
            if (!data.name || data.name.length > 255 || !data.email || data.email.length > 255
                || /[\x00-\x1f\x7f]/.test(data.name + data.email) || !find('[data-user-email]').checkValidity()) {
                message('Enter a name and a valid email address. No password is requested.'); return;
            }
            creationReviewed = JSON.stringify(data); find('[data-user-create-confirm]').checked = false;
            const panel = find('[data-user-create-review-text]');
            panel.textContent = JSON.stringify({ ...data, initial_state: 'pending', invitation_delivery: 'disabled', permissions_granted: false }, null, 2);
            panel.hidden = false; panel.focus(); refresh();
        });
        find('[data-user-create-confirm]').addEventListener('change', refresh);
        find('[data-user-create]').addEventListener('click', () => {
            if (!can('create') || creationReviewed !== JSON.stringify(creation()) || !find('[data-user-create-confirm]').checked) return;
            mutate({ action: 'create', ...creation() });
        });
    }
    window.addEventListener('beforeunload', (event) => {
        if (busy || pending || creation().name || creation().email) { event.preventDefault(); event.returnValue = ''; }
    });
    refresh(); find('[data-user-status]').textContent = 'Ready. Reload accounts explicitly. No request has been sent.';
});
