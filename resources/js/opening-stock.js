document.querySelectorAll('[data-opening-stock]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const controls = find('[data-controls]');
    const status = find('[data-status]');
    let endpoint;
    try {
        endpoint = new URL(root.dataset.endpoint, location.origin);
        if (endpoint.origin !== location.origin || endpoint.username || endpoint.password || endpoint.search || endpoint.hash
            || endpoint.pathname.replace(/\/$/, '') !== '/stock/openings' || !root.dataset.csrf) return;
    } catch { return; }
    const base = endpoint.pathname.replace(/\/$/, '');
    const identity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const positiveQuantity = (value) => typeof value === 'string'
        && /^(0|[1-9][0-9]{0,17})(\.\d{1,6})?$/.test(value) && !/^0(\.0+)?$/.test(value);
    let current = null, creating = false, busy = false, reviewed = false, pending = null, uncertain = false, posted = false;
    let accessDenied = false;
    let savedEditor = null;
    const editorSnapshot = () => JSON.stringify({
        warehouse: find('[data-warehouse]').value,
        date: find('[data-date]').value,
        evidence: find('[data-evidence]').value,
        returnReason: find('[data-reason]')?.value || '',
        lines: [...find('[data-lines]').children].map((row) => [
            row.querySelector('[data-line-field="product"]').value,
            row.querySelector('[data-line-field="quantity"]').value,
        ]),
    });
    const hasUnsavedChanges = () => savedEditor !== null && editorSnapshot() !== savedEditor;
    const confirmDiscard = () => !hasUnsavedChanges()
        || window.confirm('Discard unsaved Opening Stock changes? They have not been saved.');
    const clearDirectories = () => {
        root.querySelectorAll('[data-opening-directory]').forEach((section) => {
            section.querySelector('[data-directory-results]').replaceChildren();
            section.querySelector('[data-directory-search]').value = '';
            section.querySelector('[data-directory-page]').textContent = 'No search performed.';
            section.querySelector('[data-directory-previous]').disabled = true;
            section.querySelector('[data-directory-next]').disabled = true;
            section.dispatchEvent(new Event('opening-directory-clear'));
        });
        find('[data-warehouse-label]').textContent = 'No warehouse selected by search.';
    };
    const dirty = () => {
        reviewed = false; find('[data-confirm]').checked = false; find('[data-confirm]').disabled = true;
        find('[data-review-panel]').hidden = true; refresh();
    };
    const refresh = () => {
        controls.disabled = busy || pending !== null || accessDenied;
        find('[data-details]').disabled = uncertain || !(creating ? root.dataset.canCreate === 'true' : current?.state === 'draft' && root.dataset.canEdit === 'true');
        const confirmed = reviewed && find('[data-confirm]').checked && !uncertain;
        const states = { create: creating, save: !creating && current?.state === 'draft', submit: !creating && current?.state === 'draft',
            approve: !creating && current?.state === 'submitted', post: !creating && current?.state === 'approved' && !posted, return: !creating && ['submitted', 'approved'].includes(current?.state) };
        Object.entries(states).forEach(([action, enabled]) => { const button = find(`[data-${action}]`); if (button) button.disabled = !confirmed || !enabled; });
        find('[data-retry]').hidden = pending === null;
        find('[data-retry]').disabled = busy || accessDenied;
        find('[data-pending-note]').hidden = pending === null;
        if (find('[data-new]')) find('[data-new]').disabled = uncertain;
        find('[data-add]').disabled = find('[data-lines]').children.length >= 1000;
    };
    const editable = () => !busy && !pending && !uncertain && !accessDenied
        && (creating ? root.dataset.canCreate === 'true' : current?.state === 'draft' && root.dataset.canEdit === 'true');
    const addLine = (product = '', quantity = '') => {
        if (find('[data-lines]').children.length >= 1000) throw new Error('Maximum 1000 product lines.');
        const row = document.createElement('tr');
        [['product', product, 'Product ID'], ['quantity', quantity, 'Quantity']].forEach(([key, value, label]) => {
            const cell = document.createElement('td'); const input = document.createElement('input');
            input.dataset.lineField = key; input.value = value; input.inputMode = key === 'product' ? 'numeric' : 'decimal';
            input.maxLength = key === 'product' ? 19 : 25; input.setAttribute('aria-label', label);
            input.addEventListener('input', () => {
                if (key === 'product') row.querySelector('[data-product-label]').textContent = 'Name not loaded for this ID.';
                dirty();
            });
            cell.append(input);
            if (key === 'product') {
                const label = document.createElement('p'); label.dataset.productLabel = '';
                label.textContent = 'Name not loaded for this ID.'; cell.append(label);
            }
            row.append(cell);
        });
        const cell = document.createElement('td'); const remove = document.createElement('button');
        remove.type = 'button'; remove.textContent = 'Remove line';
        remove.addEventListener('click', () => {
            if (!editable()) return;
            if ([...row.querySelectorAll('input')].some((input) => input.value !== '')
                && !window.confirm('Remove this line from the unsaved draft?')) return;
            row.remove(); dirty(); find('[data-add]').focus();
        }); cell.append(remove); row.append(cell);
        find('[data-lines]').append(row);
        return row;
    };
    const details = () => {
        const warehouse = find('[data-warehouse]').value;
        const date = find('[data-date]').value; const evidence = find('[data-evidence]').value;
        if (!identity(warehouse) || !/^\d{4}-\d{2}-\d{2}$/.test(date) || !evidence.trim()) throw new Error('Warehouse ID, date and evidence are required.');
        const seen = new Set();
        const lines = [...find('[data-lines]').children].map((row) => {
            const product = row.querySelector('[data-line-field="product"]').value;
            const quantity = row.querySelector('[data-line-field="quantity"]').value;
            if (!identity(product) || seen.has(product) || !positiveQuantity(quantity)) {
                throw new Error('Use distinct product IDs and positive quantities with at most six decimals.');
            }
            seen.add(product); return { product_id: product, quantity };
        });
        if (!lines.length) throw new Error('At least one product line is required.');
        return { warehouse_id: warehouse, effective_date: date, evidence_reference: evidence, lines };
    };
    const show = (data, expectedId = null) => {
        if (!data || !identity(data.id) || !identity(data.warehouse_id) || !Number.isInteger(data.version) || data.version < 1 || data.version > 2147483647
            || (expectedId !== null && data.id !== expectedId)
            || !identity(data.creator_id) || !identity(data.last_editor_id)
            || ![data.submitted_by, data.approved_by].every((id) => id === null || identity(id))
            || !['draft', 'submitted', 'approved'].includes(data.state) || typeof data.effective_date !== 'string' || typeof data.evidence_reference !== 'string'
            || !Array.isArray(data.lines) || !data.lines.length || data.lines.length > 1000
            || !data.lines.every((line) => line && identity(line.product_id) && positiveQuantity(line.quantity))
            || new Set(data.lines.map((line) => line.product_id)).size !== data.lines.length) throw new Error('Invalid document response. Reconcile before continuing.');
        current = data; creating = false; uncertain = false; posted = false;
        clearDirectories();
        find('[data-document-id]').value = data.id;
        find('[data-current]').textContent = `Document ${data.id} · ${data.state} · Version ${data.version} · Creator ${data.creator_id} · Latest editor ${data.last_editor_id} · Approver ${data.approved_by ?? 'none'}`;
        find('[data-warehouse]').value = data.warehouse_id; find('[data-date]').value = data.effective_date; find('[data-evidence]').value = data.evidence_reference;
        if (find('[data-reason]')) find('[data-reason]').value = '';
        find('[data-lines]').replaceChildren(); data.lines.forEach((line) => addLine(line.product_id, line.quantity));
        savedEditor = editorSnapshot(); dirty();
    };
    const request = async (url, method = 'GET', payload = null) => {
        const abort = new AbortController;
        const timeout = window.setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch(url, { method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(payload ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf } : {}) },
                ...(payload ? { body: JSON.stringify(payload) } : {}), signal: abort.signal });
            if ([401, 403, 419].includes(response.status)) {
                accessDenied = true; clearDirectories();
                find('[data-document-results]').replaceChildren(); find('[data-document-older]').disabled = true;
                dirty();
                throw new Error('Access denied or session expired. Sign in again. Keep any pending request key for reconciliation.');
            }
            if (!response.ok) throw new Error(`Request not confirmed (${response.status}). Reload/reconcile; permission and input may need review.`);
            if (!response.headers.get('content-type')?.includes('application/json')) throw new Error('Unexpected response.');
            return await response.json();
        } catch (error) {
            if (error.name === 'AbortError') throw new Error(method === 'GET'
                ? 'Read request timed out. No result is confirmed; any earlier pending write still needs reconciliation.'
                : 'Request timed out. A write may have completed. Pending creation or uncertain action must be reconciled; no automatic retry occurred.');
            if (error instanceof SyntaxError || error instanceof TypeError) throw new Error('Response could not be confirmed. Reconcile any pending or uncertain write before trying another action.');
            throw error;
        } finally { window.clearTimeout(timeout); }
    };
    const perform = async (operation) => {
        if (busy || accessDenied) return;
        busy = true; refresh(); status.textContent = 'Working…';
        try { await operation(); } catch (error) { status.textContent = error.message; }
        finally { busy = false; refresh(); }
    };
    const create = async () => {
        const result = await request(base, 'POST', pending);
        if (typeof result.replayed !== 'boolean' || (!result.replayed && (result.data?.state !== 'draft' || result.data?.version !== 1))) {
            throw new Error('Creation response does not match the operation. Reconcile before continuing.');
        }
        show(result.data); pending = null;
        status.textContent = result.replayed ? 'Existing authorized document recovered; no new create intended.' : 'Draft creation confirmed. Stock has not been posted.';
    };
    root.querySelectorAll('[data-opening-directory]').forEach((section) => {
        const kind = section.dataset.openingDirectory;
        let url;
        try {
            url = new URL(section.dataset.endpoint, location.origin);
            if (!['warehouses', 'products'].includes(kind) || url.origin !== location.origin
                || url.username || url.password || url.search || url.hash || url.pathname !== `/catalog/${kind}`) return;
        } catch { return; }
        const results = section.querySelector('[data-directory-results]');
        const previous = section.querySelector('[data-directory-previous]');
        const next = section.querySelector('[data-directory-next]');
        let page = null, search = '', hasMore = false;
        const clearResults = () => {
            page = null; hasMore = false; results.replaceChildren(); previous.disabled = true; next.disabled = true;
        };
        section.addEventListener('opening-directory-clear', clearResults);
        const load = async (requestedPage) => {
            if (pending || uncertain || accessDenied || find('[data-details]').disabled
                || !Number.isInteger(requestedPage) || requestedPage < 1 || requestedPage > 1000000) return;
            clearResults();
            if (search.length > 255) throw new Error('Search text is too long.');
            section.querySelector('[data-directory-page]').textContent = 'Loading…';
            const target = new URL(url);
            target.search = new URLSearchParams({ search, state: 'active', page: String(requestedPage) });
            const response = await request(target).catch((error) => {
                clearResults(); section.querySelector('[data-directory-page]').textContent = 'Search was not confirmed. No record selected.';
                throw error;
            });
            if (!response || !Array.isArray(response.data) || response.data.length > 25 || response.current_page !== requestedPage
                || response.per_page !== 25 || !(response.next_page_url === null || typeof response.next_page_url === 'string')
                || !response.data.every((item) => item && (typeof item.id === 'string' || Number.isSafeInteger(item.id))
                    && identity(String(item.id)) && typeof item.code === 'string' && typeof item.name === 'string'
                    && item.is_active === true && (kind !== 'products' || typeof item.unit === 'string'))
                || new Set(response.data.map((item) => String(item.id))).size !== response.data.length) {
                section.querySelector('[data-directory-page]').textContent = 'Invalid search response. No record selected.';
                throw new Error('Invalid directory response. Search again before selecting.');
            }
            page = requestedPage;
            response.data.forEach((item) => {
                const id = String(item.id);
                const label = `${item.code} — ${item.name}${kind === 'products' ? ` · ${item.unit}` : ''} · ID ${id}`;
                const li = document.createElement('li'); const button = document.createElement('button');
                button.type = 'button'; button.textContent = `${kind === 'products' ? 'Add' : 'Select'}: ${label}`;
                button.addEventListener('click', () => {
                    if (!editable() || find('[data-details]').disabled) return;
                    if (kind === 'warehouses') {
                        if (find('[data-warehouse]').value !== '' && find('[data-warehouse]').value !== id
                            && !window.confirm('Replace this draft warehouse? The change is not saved and the server will check assignment again.')) return;
                        find('[data-warehouse]').value = id; find('[data-warehouse-label]').textContent = label;
                    } else {
                        const rows = [...find('[data-lines]').children];
                        const duplicate = rows.find((row) => row.querySelector('[data-line-field="product"]').value === id);
                        if (duplicate) {
                            duplicate.querySelector('[data-product-label]').textContent = label;
                            dirty();
                            duplicate.querySelector('[data-line-field="quantity"]').focus();
                            status.textContent = 'This product is already in the document. Its quantity was not changed.';
                            return;
                        }
                        try {
                            const row = rows.find((candidate) => !candidate.querySelector('[data-line-field="product"]').value
                                && !candidate.querySelector('[data-line-field="quantity"]').value) || addLine();
                            row.querySelector('[data-line-field="product"]').value = id;
                            row.querySelector('[data-product-label]').textContent = label;
                            row.querySelector('[data-line-field="quantity"]').focus();
                        } catch (error) { status.textContent = error.message; return; }
                    }
                    dirty(); status.textContent = 'Selection changed. Review again before saving.';
                });
                li.append(button); results.append(li);
            });
            previous.disabled = page <= 1;
            hasMore = response.next_page_url !== null;
            next.disabled = !hasMore || page >= 1000000;
            section.querySelector('[data-directory-page]').textContent = `Page ${page} · ${response.data.length} active records`;
            status.textContent = response.data.length ? 'Select a search result. No selection changed automatically.' : 'No matching accessible records.';
        };
        section.querySelector('[data-directory-load]').addEventListener('click', () => perform(async () => {
            search = section.querySelector('[data-directory-search]').value; await load(1);
        }));
        previous.addEventListener('click', () => { if (page !== null && page > 1) perform(() => load(page - 1)); });
        next.addEventListener('click', () => { if (page !== null && hasMore && page < 1000000) perform(() => load(page + 1)); });
        section.querySelector('[data-directory-search]').addEventListener('input', () => {
            clearResults(); section.querySelector('[data-directory-page]').textContent = 'Search changed. Search again for matching accessible records.';
        });
    });
    find('[data-warehouse]').addEventListener('input', () => { find('[data-warehouse-label]').textContent = 'Name not loaded for this ID.'; });
    const loadDocument = async (id) => {
        if (pending) return;
        if (!identity(id)) throw new Error('Enter a valid document ID.');
        if (uncertain && id !== current?.id) throw new Error('Reload the same document to reconcile the uncertain action before opening another document.');
        if (!confirmDiscard()) { status.textContent = 'Load cancelled. Unsaved contents retained.'; return; }
        const result = await request(`${base}/${id}`); show(result.data, id); status.textContent = 'Document loaded. Review before any action.';
    };
    find('[data-load]').addEventListener('click', () => perform(() => loadDocument(find('[data-document-id]').value)));
    let documentCursor = null, documentState = 'all';
    let documentFilters = {};
    const browseDocuments = async (before = null) => {
        if (pending || uncertain) throw new Error('Reconcile the pending operation before browsing other documents.');
        find('[data-document-results]').replaceChildren();
        find('[data-document-older]').disabled = true;
        find('[data-document-page]').textContent = 'Loading documents…';
        const target = new URL(base, location.origin);
        target.search = new URLSearchParams({ state: documentState, ...documentFilters, ...(before ? { before } : {}) });
        const result = await request(target);
        const compareIds = (left, right) => left.length - right.length || left.localeCompare(right);
        if (!Array.isArray(result.data) || result.data.length > 25
            || !result.data.every((item, index, items) => item && identity(item.id) && identity(item.warehouse_id)
                && typeof item.effective_date === 'string' && ['draft', 'submitted', 'approved'].includes(item.state)
                && (documentState === 'all' || item.state === documentState)
                && (!documentFilters.warehouse_id || item.warehouse_id === documentFilters.warehouse_id)
                && (!documentFilters.date_from || (item.effective_date >= documentFilters.date_from && item.effective_date <= documentFilters.date_to))
                && Number.isInteger(item.version) && item.version > 0 && item.version <= 2147483647
                && (!before || compareIds(item.id, before) < 0)
                && (index === 0 || compareIds(item.id, items[index - 1].id) < 0))
            || !(result.next_before === null || (result.data.length === 25 && identity(result.next_before)
                && result.next_before === result.data.at(-1).id))) {
            throw new Error('Invalid document list. Search again.');
        }
        result.data.forEach((item) => {
            const row = document.createElement('li'); const button = document.createElement('button');
            button.type = 'button';
            button.textContent = `Open ${item.id} · Warehouse ${item.warehouse_id} · ${item.effective_date} · ${item.state} · Version ${item.version}`;
            button.addEventListener('click', () => perform(() => loadDocument(item.id)));
            row.append(button); find('[data-document-results]').append(row);
        });
        documentCursor = result.next_before;
        find('[data-document-older]').disabled = documentCursor === null;
        find('[data-document-page]').textContent = `${result.data.length} accessible documents · ${documentState} · Warehouse ${documentFilters.warehouse_id || 'all assigned'} · ${documentFilters.date_from ? `${documentFilters.date_from} through ${documentFilters.date_to}` : 'all dates'} · newest IDs first`;
        status.textContent = 'Document list loaded. Select a document to check its current contents.';
    };
    find('[data-document-search]').addEventListener('click', () => perform(async () => {
        const warehouse = find('[data-document-warehouse]').value;
        const from = find('[data-document-from]').value, to = find('[data-document-to]').value;
        if (warehouse && !identity(warehouse)) throw new Error('Enter a valid warehouse ID or leave it blank.');
        if (Boolean(from) !== Boolean(to) || (from && (!/^\d{4}-\d{2}-\d{2}$/.test(from) || !/^\d{4}-\d{2}-\d{2}$/.test(to) || from > to))) {
            throw new Error('Enter both dates in order, or leave both blank.');
        }
        documentFilters = { ...(warehouse ? { warehouse_id: warehouse } : {}), ...(from ? { date_from: from, date_to: to } : {}) };
        documentState = find('[data-document-state]').value; await browseDocuments();
    }));
    ['state', 'warehouse', 'from', 'to'].forEach((field) => find(`[data-document-${field}]`).addEventListener('input', () => {
        documentCursor = null;
        find('[data-document-results]').replaceChildren();
        find('[data-document-older]').disabled = true;
        find('[data-document-page]').textContent = 'Filters changed. Find latest documents to search again.';
    }));
    find('[data-document-older]').addEventListener('click', () => perform(async () => {
        if (documentCursor !== null) await browseDocuments(documentCursor);
    }));
    find('[data-new]')?.addEventListener('click', () => {
        if (pending || uncertain || busy || accessDenied) return;
        if (!confirmDiscard()) { status.textContent = 'New draft cancelled. Unsaved contents retained.'; return; }
        current = null; creating = true; find('[data-current]').textContent = 'New unsaved draft. No stock will be posted.';
        clearDirectories();
        find('[data-document-id]').value = '';
        if (find('[data-reason]')) find('[data-reason]').value = '';
        ['warehouse', 'date', 'evidence'].forEach((field) => { find(`[data-${field}]`).value = ''; });
        find('[data-lines]').replaceChildren(); addLine(); savedEditor = editorSnapshot(); dirty();
    });
    find('[data-add]').addEventListener('click', () => {
        if (!editable()) return;
        try { addLine(); dirty(); } catch (error) { status.textContent = error.message; }
    });
    ['warehouse', 'date', 'evidence', 'reason'].forEach((field) => find(`[data-${field}]`)?.addEventListener('input', dirty));
    find('[data-review]').addEventListener('click', () => {
        try {
            if (!creating && !current) throw new Error('Create or load a document first.');
            const data = details();
            find('[data-review-text]').textContent = `Warehouse ${data.warehouse_id} · ${find('[data-warehouse-label]').textContent}\nEffective date ${data.effective_date}\nEvidence: ${data.evidence_reference}\n`
                + data.lines.map((line, index) => `Product ${line.product_id} · ${find('[data-lines]').children[index].querySelector('[data-product-label]').textContent}: ${line.quantity}`).join('\n')
                + `\nReturn reason: ${find('[data-reason]')?.value || 'none'}\nApproval does not post stock.`;
            reviewed = true; find('[data-review-panel]').hidden = false; find('[data-review-panel]').focus(); find('[data-confirm]').disabled = false;
        } catch (error) { status.textContent = error.message; }
        refresh();
    });
    find('[data-confirm]').addEventListener('change', refresh);
    find('[data-create]')?.addEventListener('click', () => perform(async () => {
        if (!creating || !reviewed || !find('[data-confirm]').checked || pending) return;
        if (!globalThis.crypto?.randomUUID) throw new Error('Secure request-key generation unavailable.');
        pending = { ...details(), request_key: crypto.randomUUID() }; refresh(); await create();
    }));
    find('[data-retry]').addEventListener('click', () => perform(async () => { if (pending) await create(); }));
    ['save', 'submit', 'approve', 'return'].forEach((action) => find(`[data-${action}]`)?.addEventListener('click', () => perform(async () => {
        if (!current || uncertain || !reviewed || !find('[data-confirm]').checked) return;
        if (action !== 'save' && JSON.stringify(details()) !== JSON.stringify({ warehouse_id: current.warehouse_id, effective_date: current.effective_date, evidence_reference: current.evidence_reference, lines: current.lines })) {
            throw new Error('Save draft changes and reload before changing workflow state.');
        }
        const payload = { ...(action === 'save' ? details() : {}), expected_version: current.version };
        if (action === 'return') {
            payload.reason = find('[data-reason]').value;
            if (!payload.reason.trim()) throw new Error('A return reason is required.');
        }
        uncertain = true;
        const expectedId = current.id;
        const expectedState = { save: 'draft', submit: 'submitted', approve: 'approved', return: 'draft' }[action];
        const expectedVersion = current.version + 1;
        const result = await request(`${base}/${current.id}${action === 'save' ? '' : `/${action}`}`, action === 'save' ? 'PATCH' : 'POST', payload);
        if (result.data?.state !== expectedState || (result.data?.version !== expectedVersion
            && !(action === 'save' && result.data?.version === current.version))) {
            throw new Error('Action response does not match the expected state/version. Reload and reconcile.');
        }
        show(result.data, expectedId); status.textContent = 'Document action confirmed. Stock has not been posted.';
    })));
    find('[data-post]')?.addEventListener('click', () => perform(async () => {
        if (!current || uncertain || posted || !reviewed || !find('[data-confirm]').checked || current.state !== 'approved') return;
        uncertain = true;
        const expectedId = current.id;
        const result = await request(`${base}/${current.id}/post`, 'POST', { expected_version: current.version });
        if (result.data?.state !== 'approved' || result.posted !== true) {
            throw new Error('Opening Stock posting response was not confirmed. Reload and reconcile.');
        }
        show(result.data, expectedId);
        posted = true;
        refresh();
        status.textContent = result.replayed
            ? 'Opening Stock posting already recorded (idempotent replay verified).'
            : 'Opening Stock posted to warehouse Stock Ledger.';
    }));
    window.addEventListener('beforeunload', (event) => {
        if (pending || uncertain || hasUnsavedChanges()) { event.preventDefault(); event.returnValue = ''; }
    });
    controls.disabled = false; refresh(); status.textContent = 'Ready. No document or database data loaded automatically.';
});
