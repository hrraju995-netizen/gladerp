document.querySelectorAll('[data-assignment-workspace]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const controls = find('[data-controls]');
    const status = find('[data-status]');
    const template = new URL(root.dataset.endpoint, location.origin);
    if (template.origin !== location.origin || !template.pathname.includes('__USER__') || !root.dataset.csrf) return;
    let loaded = null, reviewed = null, busy = false, blocked = false;
    const identity = (value) => {
        if (typeof value !== 'string' && !Number.isSafeInteger(value)) throw new Error('Invalid identity in input or response.');
        const id = String(value);
        if (!/^[1-9][0-9]*$/.test(id) || id.length > 19 || (id.length === 19 && id > '9223372036854775807')) {
            throw new Error('Use a valid positive integer ID.');
        }
        return id;
    };
    const selection = (values) => {
        if (!Array.isArray(values) || values.length > 1000) throw new Error('Select at most 1000 warehouses.');
        const ids = values.map(identity);
        if (new Set(ids).size !== ids.length) throw new Error('Remove duplicate warehouse IDs.');
        return ids.sort((a, b) => a.length - b.length || (a < b ? -1 : a > b ? 1 : 0));
    };
    const clearReview = () => {
        reviewed = null;
        if (find('[data-review-panel]')) {
            find('[data-review-panel]').hidden = true;
            find('[data-confirm]').checked = false;
            find('[data-save]').disabled = true;
        }
    };
    const clear = () => {
        loaded = null; clearReview(); find('[data-current]').hidden = true;
        find('[data-user-summary]').textContent = ''; find('[data-current-list]').textContent = '';
        if (find('[data-warehouse-ids]')) find('[data-warehouse-ids]').value = '';
        root.querySelectorAll('[data-directory]').forEach((directory) => {
            directory.querySelector('[data-directory-results]').replaceChildren();
            directory.querySelector('[data-directory-previous]').disabled = true;
            directory.querySelector('[data-directory-next]').disabled = true;
            directory.querySelector('[data-directory-page]').textContent = 'Search to refresh results.';
        });
    };
    const endpoint = (user) => new URL(template.pathname.replace('__USER__', identity(user)), location.origin);
    const request = async (user, payload = null) => {
        let response;
        try {
            response = await fetch(endpoint(user), {
                method: payload ? 'PUT' : 'GET', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(payload ? {
                    'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf,
                } : {}) }, ...(payload ? { body: JSON.stringify(payload) } : {}),
            });
        } catch {
            if (payload) blocked = true;
            throw new Error(payload ? 'Save outcome unknown. Reload and reconcile before retrying.' : 'Could not load assignments. Try again.');
        }
        if (!response.ok) {
            if ([401, 403, 419].includes(response.status)) { blocked = true; clear(); }
            if ([404, 409].includes(response.status)) clear();
            if (payload && ![401, 403, 404, 409, 419, 422, 429].includes(response.status)) blocked = true;
            throw new Error(({
                401: 'Sign in again.', 403: 'Administrator access denied.', 404: 'User unavailable.',
                409: 'Assignments changed. Load the current selection and review again.', 419: 'Session expired. Reload and sign in again.',
                422: 'Check the selection: newly assigned warehouses must exist and be active.', 429: 'Wait before trying again.',
            })[response.status] || 'Operation not confirmed. Reload and reconcile before continuing.');
        }
        try {
            if (!response.headers.get('content-type')?.includes('application/json')) throw new Error();
            const result = (await response.json()).data;
            if (!result || identity(result.user_id) !== identity(user) || !Number.isInteger(result.version)
                || result.version < 1 || result.version > 2147483647) throw new Error();
            return { ...result, user_id: identity(result.user_id), warehouse_ids: selection(result.warehouse_ids) };
        } catch {
            if (payload) blocked = true;
            throw new Error('Invalid response. Reload and reconcile before continuing.');
        }
    };
    const perform = async (operation) => {
        if (busy || blocked) return;
        busy = true; controls.disabled = true; root.setAttribute('aria-busy', 'true'); status.textContent = 'Working…';
        try { await operation(); } catch (error) { status.textContent = error.message; }
        finally { busy = false; controls.disabled = blocked; root.removeAttribute('aria-busy'); }
    };
    find('[data-user-id]').addEventListener('input', () => { clear(); status.textContent = 'User changed. Load assignments again.'; });
    find('[data-load]').addEventListener('click', () => perform(async () => {
        clear();
        const result = await request(identity(find('[data-user-id]').value));
        if (typeof result.name !== 'string') throw new Error('Invalid user response. Load again.');
        loaded = result;
        find('[data-user-summary]').textContent = `${result.name} · User ${result.user_id} · Version ${result.version}`;
        find('[data-current-list]').textContent = `Current warehouse IDs: ${result.warehouse_ids.join(', ') || 'None'}`;
        if (find('[data-warehouse-ids]')) find('[data-warehouse-ids]').value = result.warehouse_ids.join('\n');
        find('[data-current]').hidden = false; status.textContent = 'Current assignments loaded. Verify the user before editing.';
    }));
    find('[data-warehouse-ids]')?.addEventListener('input', () => { clearReview(); status.textContent = 'Selection changed. Review again before saving.'; });
    find('[data-review]')?.addEventListener('click', () => {
        clearReview();
        try {
            if (!loaded) throw new Error('Load the user first.');
            const desired = selection(find('[data-warehouse-ids]').value.split(/\r?\n/).map((value) => value.trim()).filter(Boolean));
            const added = desired.filter((id) => !loaded.warehouse_ids.includes(id));
            const removed = loaded.warehouse_ids.filter((id) => !desired.includes(id));
            if (!added.length && !removed.length) { status.textContent = 'No changes to save.'; return; }
            reviewed = desired;
            find('[data-added]').textContent = `Add: ${added.join(', ') || 'None'}`;
            find('[data-removed]').textContent = `Remove: ${removed.join(', ') || 'None'}`;
            find('[data-removal-warning]').hidden = desired.length !== 0;
            find('[data-review-panel]').hidden = false; find('[data-review-panel]').focus();
            status.textContent = 'Review changes and confirm. Nothing has been saved.';
        } catch (error) { status.textContent = error.message; }
    });
    find('[data-confirm]')?.addEventListener('change', () => { find('[data-save]').disabled = reviewed === null || !find('[data-confirm]').checked; });
    find('[data-save]')?.addEventListener('click', () => perform(async () => {
        if (!loaded || reviewed === null || !find('[data-confirm]').checked) throw new Error('Load, review and confirm first.');
        const expected = [...reviewed], version = loaded.version;
        const result = await request(loaded.user_id, { warehouse_ids: expected, expected_version: version });
        if (result.version !== version + 1 || JSON.stringify(result.warehouse_ids) !== JSON.stringify(expected)) {
            blocked = true; throw new Error('Saved selection could not be confirmed. Reload and reconcile.');
        }
        clear(); status.textContent = 'Assignments saved. Load again to inspect current access. No other permissions changed.';
    }));
    root.querySelectorAll('[data-directory]').forEach((directory) => {
        const element = (selector) => directory.querySelector(selector);
        const warehouses = directory.dataset.directory === 'warehouses';
        const base = new URL(directory.dataset.directoryEndpoint, location.origin);
        if (base.origin !== location.origin) return;
        let page = 1, search = '';
        const load = async (requestedPage) => {
            if (warehouses && !loaded) throw new Error('Load a user before selecting warehouses.');
            element('[data-directory-results]').replaceChildren();
            element('[data-directory-previous]').disabled = true; element('[data-directory-next]').disabled = true;
            element('[data-directory-page]').textContent = 'Loading…';
            const url = new URL(base);
            url.search = new URLSearchParams({ search, page: String(requestedPage) });
            let response;
            try {
                response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', redirect: 'error', headers: { Accept: 'application/json' } });
            } catch { throw new Error('Directory request failed. Search again to retry.'); }
            if ([401, 403, 419].includes(response.status)) {
                blocked = true; clear(); throw new Error('Directory access denied or session expired. Sign in again.');
            }
            if (!response.ok) throw new Error('Directory unavailable. Check search length and try again later.');
            let result;
            try {
                if (!response.headers.get('content-type')?.includes('application/json')) throw new Error();
                result = await response.json();
                if (!Array.isArray(result.data) || result.data.length > 25 || result.current_page !== requestedPage) throw new Error();
                result.data.forEach((item) => {
                    identity(item.id);
                    if (typeof item.name !== 'string' || (warehouses && typeof item.code !== 'string')) throw new Error();
                });
            } catch { throw new Error('Invalid directory response. Search again before choosing.'); }
            result.data.forEach((item) => {
                const id = identity(item.id);
                const row = document.createElement('li'); const label = document.createElement('span');
                label.textContent = warehouses ? `${item.code} · ${item.name} · ID ${id}` : `${item.name} · User ${id}`;
                const button = document.createElement('button'); button.type = 'button';
                button.textContent = warehouses ? 'Add to selection' : 'Choose user';
                button.setAttribute('aria-label', `${button.textContent}: ${label.textContent}`);
                button.addEventListener('click', () => {
                    if (busy || blocked) return;
                    if (!warehouses) {
                        clear(); find('[data-user-id]').value = id; find('[data-load]').focus();
                        status.textContent = `Selected ${item.name} (User ${id}). Load current assignments before editing.`;
                        return;
                    }
                    try {
                        if (!loaded) throw new Error('Load a user first.');
                        const ids = selection(find('[data-warehouse-ids]').value.split(/\r?\n/).map((value) => value.trim()).filter(Boolean));
                        if (ids.includes(id)) { status.textContent = 'Warehouse is already selected.'; return; }
                        find('[data-warehouse-ids]').value = selection([...ids, id]).join('\n');
                        clearReview(); status.textContent = `${item.code} added to the draft selection. Review before saving.`;
                    } catch (error) { status.textContent = error.message; }
                });
                row.append(label, button); element('[data-directory-results]').append(row);
            });
            page = requestedPage;
            element('[data-directory-page]').textContent = `Page ${page} · ${result.data.length} matches`;
            element('[data-directory-previous]').disabled = page <= 1;
            element('[data-directory-next]').disabled = !result.next_page_url || page >= 1000000;
            status.textContent = result.data.length ? 'Choose a result. Nothing has been saved.' : 'No matching identities.';
        };
        element('[data-directory-load]').addEventListener('click', () => perform(async () => {
            search = element('[data-directory-search]').value; await load(1);
        }));
        element('[data-directory-previous]').addEventListener('click', () => perform(() => load(Math.max(1, page - 1))));
        element('[data-directory-next]').addEventListener('click', () => perform(() => load(Math.min(1000000, page + 1))));
    });
    controls.disabled = false; status.textContent = 'Ready. Find a user by name or enter a known ID, then load assignments.';
});
