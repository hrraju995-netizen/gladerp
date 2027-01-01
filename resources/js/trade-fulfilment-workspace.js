// Protected-route UI source. Initialization never sends a request or writes a draft.
import { renderQuantityDocumentReview } from './quantity-document-review.js';
import { reviewFulfilmentOrderLines } from './fulfilment-order-reference.js';
import { draftCorrection, editedPayable, replacementPreview, receiptReplacementOptions, isIndependentFulfilmentReviewer, matchesFulfilmentEditAcknowledgement } from './trade-fulfilment-acknowledgement.js';

document.querySelectorAll('[data-fulfilment-workspace]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const kind = root.dataset.kind;
    const orderKey = root.dataset.orderKey;
    const csrf = root.dataset.csrf;
    const validKey = (value) => typeof value === 'string'
        && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(value);
    const identity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
        && (value.length < 19 || value <= '9223372036854775807');
    const version = (value) => Number.isInteger(value) && value >= 1 && value <= 2147483647;
    const quantity = (value) => typeof value === 'string' && /^(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/.test(value)
        && !/^0(\.0+)?$/.test(value);
    let base;
    try {
        const endpoint = new URL(root.dataset.endpoint, location.origin);
        if (!['purchase', 'sales'].includes(kind) || !validKey(orderKey) || !csrf || !crypto.randomUUID
            || endpoint.origin !== location.origin || endpoint.username || endpoint.password || endpoint.search || endpoint.hash
            || endpoint.pathname.replace(/\/$/, '') !== `/trade/${kind}/orders/${orderKey}/fulfilment-drafts`) return;
        base = endpoint.pathname.replace(/\/$/, '');
    } catch { return; }
    const controls = find('[data-fulfil-controls]');
    const details = find('[data-fulfil-details]');
    const keyInput = find('[data-fulfil-key]');
    const orderVersion = find('[data-fulfil-order-version]');
    const lines = find('[data-fulfil-lines]');
    const confirm = find('[data-fulfil-confirm]');
    const panel = find('[data-fulfil-review-panel]');
    const status = find('[data-fulfil-status]');
    const error = find('[data-fulfil-error]');
    const sourceRoot = find('[data-fulfil-order-source]');
    let orderSourceEndpoint = null;
    if (sourceRoot) {
        try {
            const target = new URL(sourceRoot.dataset.orderSourceEndpoint, location.origin);
            if (target.origin === location.origin && !target.username && !target.password && !target.search && !target.hash
                && target.pathname === `/trade/${kind}/orders/${orderKey}`) orderSourceEndpoint = target.pathname;
        } catch { /* An invalid optional reference endpoint remains unavailable. */ }
    }
    const can = (action) => root.getAttribute(`data-can-${action}`) === 'true';
    let current = null, creating = false, newKey = null, busy = false, pending = null, baseline = null, reviewed = null, postingRecorded = false;
    let listPage = null, listHasMore = false;
    let sourceOrder = null;
    const clearOrderReference = () => {
        sourceOrder = null;
        sourceRoot?.querySelector('[data-fulfil-order-rows]').replaceChildren();
        if (sourceRoot) sourceRoot.querySelector('[data-fulfil-order-status]').textContent = 'No approved Order reference confirmed. Load it again before choosing lines.';
    };
    const clearList = () => {
        listPage = null; listHasMore = false; find('[data-fulfil-list-rows]').replaceChildren();
        find('[data-fulfil-list-status]').textContent = 'List cleared. Refresh to obtain current accessible drafts.';
    };
    const contents = () => ({ order_version: orderVersion.value, lines: [...lines.children].map((row) => ({
        order_line_key: row.querySelector('[data-fulfil-line-key]').value,
        quantity: row.querySelector('[data-fulfil-quantity]').value,
    })) });
    const snapshot = () => JSON.stringify(contents());
    const dirty = () => creating || (baseline !== null && baseline !== snapshot());
    const validLines = (items) => Array.isArray(items) && items.length >= 1 && items.length <= 1000
        && items.every((line) => line && validKey(line.order_line_key) && quantity(line.quantity))
        && new Set(items.map((line) => line.order_line_key)).size === items.length;
    const validContents = () => /^[1-9][0-9]{0,9}$/.test(orderVersion.value)
        && version(Number(orderVersion.value)) && validLines(contents().lines);
    const validDraft = (data, key) => data && data.draft_key === key && data.order_key === orderKey && data.order_kind === kind
        && validKey(data.draft_key) && identity(data.warehouse_id) && identity(data.creator_id) && identity(data.last_editor_id)
        && ((data.state === 'draft' && data.submitted_by === null && data.approved_by === null)
            || (data.state === 'submitted' && data.version >= 2 && identity(data.submitted_by) && data.approved_by === null)
            || (data.state === 'approved' && data.version >= 3 && identity(data.submitted_by) && identity(data.approved_by)
                && ![data.creator_id, data.last_editor_id, data.submitted_by].includes(data.approved_by)))
        && version(data.version) && version(data.order_version) && validLines(data.lines)
        && data.lines.every((line) => identity(line.product_id));
    const reason = find('[data-return-reason]');
    const returnNotice = find('[data-fulfil-last-return]');
    const postingNotice = find('[data-fulfil-posting-status]');
    const correction = find('[data-reverse-receipt]');
    const reverseForm = correction?.querySelector('form');
    const picker = reverseForm?.querySelector('[data-replacement-picker]');
    const replacement = picker?.querySelector('select');
    const refreshReplacements = picker?.querySelector('[data-refresh-replacements]');
    const reverseButton = reverseForm?.querySelector('button[type="submit"]');
    const preview = picker?.querySelector('[data-replacement-preview]');
    const editor = preview?.querySelector('[data-charge-editor]');
    const chargeFields = Object.fromEntries(Array.from(editor?.querySelectorAll('[data-charge]') ?? [],
        (input) => [input.dataset.charge, input]));
    let lookup = 0, loadedChoices = null, selectedOption = null;
    const saveCharges = preview?.querySelector('[data-save-correction]');
    const confirmation = preview?.querySelector('[data-correction-confirm]');
    const correctionInputs = preview?.querySelector('[data-correction-inputs]');
    const chargeValues = () => Object.fromEntries(Object.entries(chargeFields).map(([field, input]) => [field, input.value]));
    const toggleChargeSaving = () => {
        if (!saveCharges) return;
        confirmation.disabled = confirmation.hidden = !saveCharges.checked;
        correctionInputs.replaceChildren();
        confirmation.querySelector('[data-correction-error]').textContent = '';
    };
    saveCharges?.addEventListener('change', toggleChargeSaving);
    const renderRows = (section, rows) => {
        const body = preview.querySelector(`[data-preview-${section}]`);
        body.replaceChildren();
        for (const values of rows) {
            const row = body.insertRow();
            for (const value of values) row.insertCell().textContent = value;
        }
    };
    const renderPayable = ({ amounts, note }) => {
        renderRows('amounts', amounts);
        preview.querySelector('[data-preview-settlement]').hidden = !amounts.length;
        preview.querySelector('[data-preview-note]').textContent = note;
    };
    const setCharges = (charges) => {
        for (const [field, input] of Object.entries(chargeFields)) {
            input.value = charges?.[field] ?? (field === 'ait_sign' ? 'none' : '');
        }
        chargeFields.ait_bdt.disabled = chargeFields.ait_sign.value === 'none';
        if (chargeFields.ait_bdt.disabled) chargeFields.ait_bdt.value = '0.00';
    };
    editor?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') event.preventDefault();
    });
    editor?.addEventListener('input', (event) => {
        if (!selectedOption || selectedOption.allocation_key !== replacement.value || preview.hidden) return;
        if (event.target === chargeFields.ait_sign) {
            const amount = chargeFields.ait_bdt;
            if (amount.disabled) amount.value = '';
            amount.disabled = chargeFields.ait_sign.value === 'none';
            if (amount.disabled) amount.value = '0.00';
        }
        if (saveCharges) {
            saveCharges.checked = true;
            toggleChargeSaving();
        }
        renderPayable(editedPayable(loadedChoices.original, selectedOption, chargeValues()));
    });
    const clearPreview = () => {
        preview.hidden = true;
        selectedOption = null;
        if (saveCharges) {
            saveCharges.checked = false;
            confirmation.querySelector('[data-printed-total]').value = '';
            confirmation.querySelector('[data-total-basis]').selectedIndex = 0;
            confirmation.querySelector('[data-freight-treatment]').selectedIndex = 0;
            toggleChargeSaving();
        }
        setCharges(null);
        preview.querySelector('[data-preview-items]').replaceChildren();
        preview.querySelector('[data-preview-amounts]').replaceChildren();
        preview.querySelector('[data-preview-settlement]').hidden = true;
        for (const field of ['bill', 'receipts', 'totals', 'note']) preview.querySelector(`[data-preview-${field}]`).textContent = '';
    };
    const showReplacement = () => {
        clearPreview();
        if (!loadedChoices) return;
        try {
            const comparison = replacementPreview(loadedChoices, reverseForm.dataset.receipt, replacement.value);
            if (!comparison) return;
            selectedOption = loadedChoices.options.find((option) => option.allocation_key === replacement.value);
            setCharges(loadedChoices.original.charges);
            renderRows('items', comparison.rows);
            renderPayable(comparison);
            for (const field of ['bill', 'receipts', 'totals']) preview.querySelector(`[data-preview-${field}]`).textContent = comparison[field];
            preview.hidden = false;
        } catch {
            loadedChoices = null;
            replacement.disabled = reverseButton.disabled = true;
            picker.querySelector('[data-replacement-status]').textContent = 'Comparison unavailable. Refresh receipts before continuing.';
        }
    };
    replacement?.addEventListener('change', showReplacement);
    editor?.querySelector('[data-reset-charges]').addEventListener('click', showReplacement);
    const loadReplacements = async () => {
        const receipt = reverseForm.dataset.receipt;
        if (!picker || !correction.open || correction.hidden || !validKey(receipt)) return;
        const sequence = ++lookup;
        loadedChoices = null;
        clearPreview();
        const notice = picker.querySelector('[data-replacement-status]');
        picker.hidden = false;
        refreshReplacements.disabled = replacement.disabled = reverseButton.disabled = true;
        replacement.replaceChildren(new Option('Loading receipts…', ''));
        notice.textContent = 'Checking this bill and available receipts…';
        try {
            const result = await request(`${base}/${receipt}/replacements`, 'GET');
            if (sequence !== lookup) return;
            const options = receiptReplacementOptions(result, receipt);
            loadedChoices = result;
            picker.hidden = !result.eligible;
            replacement.required = result.required;
            replacement.disabled = !options.length;
            replacement.replaceChildren(new Option(result.required ? 'Select a receipt' : 'Keep only the other receipts', ''),
                ...options.map(({ label, value }) => new Option(label, value)));
            notice.textContent = options.length
                ? (result.required ? 'Choose a replacement for the only receipt on this bill.' : 'Optional. Select a receipt to replace the one being reversed.')
                : 'No eligible receipts on this order.' + (result.required ? ' A replacement is required to continue.' : '');
            reverseButton.disabled = result.required && !options.length;
        } catch {
            if (sequence !== lookup) return;
            replacement.replaceChildren(new Option('Receipts unavailable', ''));
            notice.textContent = 'Could not check replacement receipts. Refresh to retry.';
        } finally {
            if (sequence === lookup) refreshReplacements.disabled = false;
        }
    };
    correction?.addEventListener('toggle', loadReplacements);
    refreshReplacements?.addEventListener('click', loadReplacements);
    reverseForm?.addEventListener('submit', (event) => {
        if ((replacement?.value && preview.hidden) || reverseButton.disabled || busy || pending || dirty() || correction.hidden || reverseForm.dataset.receipt !== current?.draft_key) {
            event.preventDefault();
            message('Reload the posted receipt before reversing.');
            return;
        }
        correctionInputs?.replaceChildren();
        if (!saveCharges?.checked) return;
        try {
            if (!selectedOption || replacement.value !== selectedOption.allocation_key) throw new Error('Select the replacement receipt again.');
            const payload = draftCorrection(loadedChoices.original, selectedOption, chargeValues(),
                confirmation.querySelector('[data-printed-total]').value, confirmation.querySelector('[data-total-basis]').value,
                confirmation.querySelector('[data-freight-treatment]').value);
            for (const [field, value] of Object.entries(payload)) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = `correction[${field}]`;
                input.value = value;
                correctionInputs.append(input);
            }
        } catch (error) {
            event.preventDefault();
            confirmation.querySelector('[data-correction-error]').textContent = error.message;
        }
    });
    const showPostingRecord = (recorded, reversal = null) => {
        if (reverseForm) {
            correction.open = false;
            correction.hidden = recorded !== true || !validKey(current?.draft_key) || !!reversal;
            reverseForm.reset();
            if (picker) {
                ++lookup;
                loadedChoices = null;
                clearPreview();
                picker.hidden = replacement.disabled = reverseButton.disabled = true;
                replacement.replaceChildren();
            }
            reverseForm.removeAttribute('action');
            delete reverseForm.dataset.receipt;
            if (!correction.hidden) {
                const key = current.draft_key;
                reverseForm.dataset.receipt = key;
                reverseForm.action = reverseForm.dataset.action.replace('__receipt__', key);
                reverseForm.elements.reversal_key.value = reverseForm.dataset.retryReceipt === key && validKey(reverseForm.dataset.retryKey)
                    ? reverseForm.dataset.retryKey : crypto.randomUUID();
            }
        }
        const link = find('[data-fulfil-bill-link]');
        if (link) {
            link.hidden = recorded !== true || !validKey(current?.draft_key);
            if (link.hidden) link.removeAttribute('href');
            else link.href = `${base}/${current.draft_key}/supplier-bill`;
        }
        if (!postingNotice) return;
        postingNotice.hidden = typeof recorded !== 'boolean';
        postingNotice.textContent = reversal ? `Receipt reversed. Reason: ${reversal}` : postingNotice.hidden ? '' : recorded
            ? 'Stock posting recorded for this receipt version.'
            : 'No stock posting record found for this receipt.';
    };
    const showLastReturn = (entry) => {
        returnNotice.textContent = entry ? `Returned at version ${entry.version}: ${entry.reason}` : '';
        returnNotice.hidden = !entry;
    };
    const reviewerId = root.dataset.reviewerId;
    const independenceNotice = find('[data-fulfil-independence]');
    const reviewActions = ['submit', 'approve', 'return'];
    const reviewEligible = (action) => !dirty() && (action === 'submit' ? current?.state === 'draft' : current?.state === 'submitted')
        && (action !== 'approve' || isIndependentFulfilmentReviewer(reviewerId, current))
        && (action === 'return' ? Boolean(reason?.value.trim()) : !reason?.value);
    const eligible = (action) => can(action) && !busy && !pending && validContents() && reviewed === snapshot() && confirm.checked
        && (action === 'create' ? creating : action === 'edit' ? current?.state === 'draft' : action === 'post' ? !dirty() && current?.state === 'approved' && !postingRecorded && !reason?.value : reviewEligible(action));
    const refresh = () => {
        const balanceLink = find('[data-draft-balance-link]');
        if (balanceLink) {
            balanceLink.hidden = kind !== 'sales' || current?.state !== 'draft' || !validKey(current.draft_key) || dirty() || busy || Boolean(pending);
            if (balanceLink.hidden) balanceLink.removeAttribute('href');
            else balanceLink.href = `${base}/${current.draft_key}/delivery-balances?expected_version=${current.version}`;
        }
        if (independenceNotice) {
            independenceNotice.hidden = current?.state !== 'submitted' || isIndependentFulfilmentReviewer(reviewerId, current);
            independenceNotice.textContent = independenceNotice.hidden ? '' : 'Approval requires a verified reviewer other than the creator, latest editor and submitter.';
        }
        if (sourceRoot) {
            sourceRoot.querySelector('[data-fulfil-order-load]').disabled = orderSourceEndpoint === null || busy || pending !== null;
            sourceRoot.querySelectorAll('[data-fulfil-order-add]').forEach((button) => {
                button.disabled = busy || pending !== null || !sourceOrder || lines.children.length >= 1000
                    || !(creating || (current?.state === 'draft' && can('edit'))) || !can(creating ? 'create' : 'edit')
                    || orderVersion.value !== String(sourceOrder.workflow.version)
                    || [...lines.querySelectorAll('[data-fulfil-line-key]')].some((input) => input.value === button.dataset.fulfilOrderAdd);
            });
        }
        if (reason) reason.disabled = current?.state !== 'submitted' || busy || Boolean(pending);
        controls.disabled = busy || pending !== null;
        details.disabled = busy || pending !== null || !(creating || (current?.state === 'draft' && can('edit')));
        orderVersion.disabled = !creating;
        find('[data-fulfil-add]').disabled = lines.children.length >= 1000;
        find('[data-fulfil-review]').disabled = !creating && !current;
        confirm.disabled = busy || pending !== null || reviewed === null || reviewed !== snapshot();
        root.querySelectorAll('[data-fulfil-action]').forEach((button) => { button.disabled = !eligible(button.dataset.fulfilAction); });
        find('[data-fulfil-pending]').hidden = pending === null;
        find('[data-fulfil-pending-text]').textContent = pending?.stale
            ? 'This document changed. Reload the current version and review it again.'
            : pending ? `Unconfirmed ${pending.action} for draft ${pending.key}. Reload it before another change.` : '';
        find('[data-fulfil-retry]').hidden = pending?.action !== 'create';
        find('[data-fulfil-retry]').disabled = busy;
        find('[data-fulfil-reconcile]').disabled = busy;
        find('[data-fulfil-list-controls]').disabled = busy || pending !== null;
        find('[data-fulfil-list-previous]').disabled = listPage === null || listPage <= 1;
        find('[data-fulfil-list-next]').disabled = listPage === null || !listHasMore;
        root.querySelectorAll('[data-fulfil-list-open]').forEach((button) => { button.disabled = busy || pending !== null; });
    };
    const invalidate = () => { reviewed = null; confirm.checked = false; panel.hidden = true; error.hidden = true; refresh(); };
    const message = (text) => { error.textContent = text; error.hidden = false; };
    const hasUnsavedInput = () => dirty() || Boolean(reason?.value);
    const discardAllowed = () => !hasUnsavedInput()
        || window.confirm('Discard the current draft input, including any return reason?');
    const addLine = (line = { order_line_key: '', quantity: '' }) => {
        if (lines.children.length >= 1000) return;
        const row = document.createElement('tr');
        for (const [field, marker, maximum] of [['order_line_key', 'fulfilLineKey', 36], ['quantity', 'fulfilQuantity', 25]]) {
            const cell = document.createElement('td');
            const input = document.createElement('input');
            input.type = 'text'; input.autocomplete = 'off'; input.spellcheck = false; input.maxLength = maximum;
            input.dataset[marker] = ''; input.value = line[field];
            if (field === 'quantity') input.inputMode = 'decimal';
            input.setAttribute('aria-label', `${field === 'quantity' ? 'Quantity' : 'Order line key'} for row ${lines.children.length + 1}`);
            cell.append(input); row.append(cell);
        }
        const cell = document.createElement('td');
        const remove = document.createElement('button');
        remove.type = 'button'; remove.textContent = 'Remove line';
        remove.addEventListener('click', () => {
            if (busy || pending || details.disabled) return;
            if ([...row.querySelectorAll('input')].some((input) => input.value !== '')
                && !window.confirm('Remove this line from the unsaved draft?')) return;
            row.remove(); invalidate(); find('[data-fulfil-add]').focus();
        });
        cell.append(remove); row.append(cell); lines.append(row);
    };
    const clear = () => {
        showPostingRecord(null);
        showLastReturn(null);
        if (reason) reason.value = '';
        current = null; creating = false; newKey = null; baseline = null; postingRecorded = false;
        orderVersion.value = ''; lines.replaceChildren();
        find('[data-fulfil-current]').textContent = 'No confirmed draft loaded.';
        invalidate();
    };
    const display = (data) => {
        if (reason) reason.value = '';
        current = data; creating = false; newKey = null; keyInput.value = data.draft_key;
        orderVersion.value = String(data.order_version); lines.replaceChildren(); data.lines.forEach(addLine);
        baseline = snapshot();
        find('[data-fulfil-current]').textContent = `${data.state} · ${data.draft_key} · version ${data.version} · warehouse ${data.warehouse_id} · Order version ${data.order_version}`;
        invalidate();
    };
    class RequestFailure extends Error {
        constructor(text, definitive = false, denied = false) { super(text); this.definitive = definitive; this.denied = denied; }
    }
    class VersionConflict extends RequestFailure {}
    const request = async (path, method, body = null) => {
        const abort = new AbortController;
        const timeout = window.setTimeout(() => abort.abort(), 15000);
        try {
            const response = await fetch(path, { method, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } : {}) },
                ...(body ? { body } : {}), signal: abort.signal });
            if (!response.ok) {
                if (response.status === 409 && response.headers.get('content-type')?.includes('application/json')) {
                    const conflict = await response.json();
                    if (conflict?.code === 'fulfilment_version_changed') {
                        throw new VersionConflict('The document changed before this action was saved.');
                    }
                }
                const messages = { 401: 'Sign-in required.', 403: 'Access denied.', 409: 'Input or access rejected. Reload before continuing.',
                    419: 'Session expired. Sign in again.', 422: 'Check draft keys, version and quantities.', 429: 'Too many requests.' };
                throw new RequestFailure(messages[response.status] || 'The server did not confirm the operation.',
                    [401, 403, 409, 419, 422, 429].includes(response.status), [401, 403, 419].includes(response.status));
            }
            if (!response.headers.get('content-type')?.includes('application/json')) throw new RequestFailure('Unexpected server response.');
            return await response.json();
        } finally { window.clearTimeout(timeout); }
    };
    const load = async (key, reconcile = false) => {
        if (busy || (pending && !reconcile)) return;
        if (!validKey(key)) { message('Enter an exact lowercase draft UUID.'); return; }
        if (!discardAllowed()) return;
        busy = true; clear(); status.textContent = 'Loading current draft and access checks…';
        try {
            const result = await request(`${base}/${key}`, 'GET');
            if (!validDraft(result?.data, key)) throw new RequestFailure('Unexpected server draft.');
            const entry = result.last_return;
            if (entry !== null && (!entry || result.data.state !== 'draft' || !version(entry.version)
                || entry.version < 3 || entry.version > result.data.version || typeof entry.reason !== 'string'
                || !entry.reason.trim())) throw new RequestFailure('Unexpected document return details.');
            const approvedReceipt = kind === 'purchase' && result.data.state === 'approved';
            if (approvedReceipt ? typeof result.posting_recorded !== 'boolean' : result.posting_recorded !== null) {
                throw new RequestFailure('Unexpected posting status. Reload the document.');
            }
            pending = null; display(result.data);
            postingRecorded = result.posting_recorded === true || !!result.receipt_reversal;
            showPostingRecord(result.posting_recorded, result.receipt_reversal);
            showLastReturn(entry);
            status.textContent = 'Current draft loaded. This confirms its present state, not which earlier request succeeded.';
        } catch (failure) {
            if (failure instanceof RequestFailure && failure.denied) { clearList(); clearOrderReference(); }
            message(failure instanceof RequestFailure ? failure.message : 'Draft could not be loaded. No automatic retry occurred.');
            status.textContent = 'No current draft confirmed. A changed Order may require administrator review.';
        } finally { busy = false; refresh(); }
    };
    const matchesReview = (data, { before, action }) => {
        const expectedState = { submit: 'submitted', approve: 'approved', return: 'draft' }[action];
        return data.state === expectedState && data.version === before.version + 1
            && ['order_version', 'creator_id', 'last_editor_id', 'warehouse_id'].every((key) => data[key] === before[key])
            && (action !== 'approve' || (data.submitted_by === before.submitted_by && data.approved_by === reviewerId))
            && (action !== 'submit' || data.submitted_by === reviewerId)
            && data.lines.length === before.lines.length && data.lines.every((line, i) =>
                ['quantity', 'order_line_key', 'product_id'].every((key) => line[key] === before.lines[i][key]));
    };
    const send = async (operation) => {
        if (busy) return;
        const wasUnconfirmed = pending !== null;
        busy = true; pending = operation; clearList(); invalidate(); status.textContent = 'Waiting for the server. Keep this draft key.';
        try {
            const result = await request(operation.path, operation.action === 'edit' ? 'PATCH' : 'POST', operation.body);
            if (operation.action === 'create') {
                if (result?.data?.draft_key !== operation.key || typeof result.replayed !== 'boolean') throw new RequestFailure('Unexpected create acknowledgement.');
                pending = null; clear(); keyInput.value = operation.key;
                status.textContent = result.replayed ? 'Server confirmed the original create request. Load the draft to inspect its current state.'
                    : 'Server confirmed draft creation. Load the draft to inspect or edit it. No stock or accounts were posted.';
            } else if (operation.action === 'post') {
                if (!validDraft(result?.data, operation.key) || result.posting_recorded !== true) {
                    throw new RequestFailure('Posting response did not confirm stock movement. Reload using the original draft key.');
                }
                pending = null; display(result.data); postingRecorded = true;
                showPostingRecord(true);
                status.textContent = result.replayed
                    ? 'Stock movement already posted (idempotent replay verified).'
                    : 'Stock movement posted to warehouse ledger.';
                if (kind === 'sales') {
                    status.textContent += result.cogs_journal_entry_id
                        ? ' COGS ' + result.cogs_bdt + ' BDT · Journal #' + result.cogs_journal_entry_id
                        : ' No linked COGS journal. Review this previous delivery with accounting.';
                }
            } else {
                if (!validDraft(result?.data, operation.key)
                    || (operation.action === 'edit'
                        ? result.data.state !== 'draft' || !matchesFulfilmentEditAcknowledgement(result.data, operation.before, operation.lines)
                        : !matchesReview(result.data, operation))) {
                    throw new RequestFailure('Draft response did not match the submitted edit. Reconcile using the original draft key.');
                }
                pending = null; display(result.data);
                showPostingRecord(null);
                if (postingNotice && result.data.state === 'approved') {
                    postingNotice.hidden = false;
                    postingNotice.textContent = 'Reload this approved receipt to check its stock posting record.';
                }
                if (operation.action === 'return') showLastReturn({ version: result.data.version, reason: JSON.parse(operation.body).reason });
                else if (operation.action !== 'edit') showLastReturn(null);
                status.textContent = 'Server confirmed draft changes. No stock or accounts were posted.';
            }
        } catch (failure) {
            if (failure instanceof VersionConflict && operation.action !== 'create') {
                pending = { ...operation, stale: true };
                message(failure.message);
                status.textContent = 'Reload this document before taking another action.';
                return;
            }
            if (failure instanceof RequestFailure && failure.definitive) {
                if (!wasUnconfirmed) pending = null;
                if (failure.denied) { clear(); clearOrderReference(); }
            }
            message(failure instanceof RequestFailure ? failure.message : 'Response not received. The operation may have completed.');
            status.textContent = pending ? 'Outcome unconfirmed. Reconcile using the original draft key; do not create a replacement.' : 'Request rejected. No success is claimed.';
        } finally { busy = false; refresh(); }
    };
    const browse = async (page) => {
        if (busy || pending || !Number.isInteger(page) || page < 1 || page > 10000) return;
        busy = true; clearList(); refresh();
        find('[data-fulfil-list-status]').textContent = 'Loading accessible drafts…';
        try {
            const filterState = find('[data-fulfil-list-state]').value;
            const expectedState = filterState === 'posted' && kind === 'purchase' ? 'approved' : filterState;
            const query = new URLSearchParams({ page: String(page) });
            if (filterState) query.set('state', filterState);
            const result = await request(`${base}?${query}`, 'GET');
            if (!result || result.page !== page || typeof result.has_more !== 'boolean' || !Array.isArray(result.data)
                || result.data.length > 25 || !result.data.every((row) => row && validKey(row.draft_key)
                    && ['draft', 'submitted', 'approved'].includes(row.state)
                    && (!expectedState || row.state === expectedState)
                    && version(row.version) && version(row.order_version) && typeof row.requires_review === 'boolean')
                || new Set(result.data.map((row) => row.draft_key)).size !== result.data.length) {
                throw new RequestFailure('Unexpected server draft list.');
            }
            for (const item of result.data) {
                const row = document.createElement('tr');
                const reviewStatus = { draft: 'Draft', submitted: 'Submitted', approved: 'Approved' }[item.state];
                for (const value of [item.draft_key, reviewStatus, item.version, item.order_version,
                    item.requires_review ? 'Order changed — review required' : 'Order revision matches']) {
                    const cell = document.createElement('td'); cell.textContent = String(value); row.append(cell);
                }
                const cell = document.createElement('td'); const open = document.createElement('button');
                open.type = 'button'; open.dataset.fulfilListOpen = ''; open.textContent = 'Open document';
                open.addEventListener('click', () => load(item.draft_key));
                cell.append(open); row.append(cell); find('[data-fulfil-list-rows]').append(row);
            }
            listPage = page; listHasMore = result.has_more;
            find('[data-fulfil-list-status]').textContent = result.data.length ? `Page ${page} · ${result.data.length} drafts. Results can change between pages.` : `Page ${page} · no accessible drafts found.`;
        } catch (failure) {
            clearList();
            if (failure instanceof RequestFailure && failure.denied) { clear(); clearOrderReference(); }
            find('[data-fulfil-list-status]').textContent = failure instanceof RequestFailure ? failure.message : 'Draft list unavailable. No automatic retry occurred.';
        } finally { busy = false; refresh(); }
    };
    const act = (action) => {
        if (!['create', 'edit', 'post', ...reviewActions].includes(action) || !eligible(action)) return;
        const key = creating ? newKey : current.draft_key;
        const data = contents();
        if (action === 'post') {
            send({ action: 'post', key, before: current, path: `${base}/${key}/post`, body: JSON.stringify({ expected_version: current.version }) });
            return;
        }
        if (reviewActions.includes(action)) {
            const payload = { expected_version: current.version };
            if (action === 'return') payload.reason = reason.value.trim();
            send({ action, key, before: current, path: `${base}/${key}/${action}`, body: JSON.stringify(payload) });
            return;
        }
        const payload = action === 'create' ? { draft_key: key, expected_order_version: Number(data.order_version), lines: data.lines }
            : { expected_version: current.version, lines: data.lines };
        send({ action, key, body: JSON.stringify(payload), before: action === 'edit' ? current : null, lines: data.lines,
            path: action === 'create' ? base : `${base}/${key}` });
    };
    const loadOrderReference = async () => {
        if (!sourceRoot || !orderSourceEndpoint || busy || pending) return;
        busy = true; clearOrderReference(); invalidate();
        sourceRoot.querySelector('[data-fulfil-order-status]').textContent = 'Loading the approved Order with current Order permissions and warehouse checks…';
        try {
            const result = await request(orderSourceEndpoint, 'GET');
            const data = result?.data;
            if (!data || data.kind !== kind || data.order_key !== orderKey || !identity(data.warehouse_id)
                || data.workflow?.state !== 'approved' || !version(data.workflow.version)
                || !Array.isArray(data.lines) || data.lines.length < 1 || data.lines.length > 1000
                || !data.lines.every((line) => line && validKey(line.line_key) && identity(line.product_id) && quantity(line.quantity))
                || new Set(data.lines.map((line) => line.line_key)).size !== data.lines.length) {
                throw new RequestFailure('No valid approved Order reference was returned.');
            }
            sourceOrder = data;
            for (const item of data.lines) {
                const row = document.createElement('tr');
                for (const value of [item.product_id, item.line_key, item.quantity]) {
                    const cell = document.createElement('td'); cell.textContent = value; row.append(cell);
                }
                const cell = document.createElement('td');
                const add = document.createElement('button');
                add.type = 'button'; add.textContent = 'Add to draft'; add.dataset.fulfilOrderAdd = item.line_key;
                add.disabled = true;
                add.addEventListener('click', () => {
                    if (busy || pending || details.disabled || !sourceOrder || !can(creating ? 'create' : 'edit')
                        || orderVersion.value !== String(sourceOrder.workflow.version) || lines.children.length >= 1000
                        || [...lines.querySelectorAll('[data-fulfil-line-key]')].some((input) => input.value === item.line_key)) return;
                    const emptyRow = lines.children.length === 1 && [...lines.firstElementChild.querySelectorAll('input')].every((input) => input.value === '')
                        ? lines.firstElementChild : null;
                    if (emptyRow) emptyRow.querySelector('[data-fulfil-line-key]').value = item.line_key;
                    else addLine({ order_line_key: item.line_key, quantity: '' });
                    invalidate();
                    (emptyRow || lines.lastElementChild).querySelector('[data-fulfil-quantity]').focus();
                    status.textContent = 'Order line added locally. Enter the intended partial quantity, then Review. No draft has been saved.';
                });
                cell.append(add); row.append(cell); sourceRoot.querySelector('[data-fulfil-order-rows]').append(row);
            }
            if (creating && orderVersion.value === '') { orderVersion.value = String(data.workflow.version); invalidate(); }
            sourceRoot.querySelector('[data-fulfil-order-status]').textContent = `Approved Order version ${data.workflow.version} · warehouse ${data.warehouse_id}. Ordered quantities are reference values, not remaining capacity. New partial draft uses this version; the server rechecks it on Save.`;
        } catch (failure) {
            clearOrderReference();
            if (failure instanceof RequestFailure && failure.denied) { clearList(); clear(); }
            sourceRoot.querySelector('[data-fulfil-order-status]').textContent = failure instanceof RequestFailure
                ? failure.message : 'Order reference unavailable. No automatic retry occurred.';
        } finally { busy = false; refresh(); }
    };
    reason?.addEventListener('input', invalidate);
    details.addEventListener('input', invalidate);
    confirm.addEventListener('change', refresh);
    find('[data-fulfil-add]').addEventListener('click', () => { if (!details.disabled) { addLine(); invalidate(); } });
    find('[data-fulfil-new]')?.addEventListener('click', () => {
        if (busy || pending || !can('create') || !discardAllowed()) return;
        clear(); creating = true; newKey = crypto.randomUUID(); keyInput.value = newKey; addLine();
        if (sourceOrder) orderVersion.value = String(sourceOrder.workflow.version);
        find('[data-fulfil-current]').textContent = `Unsaved draft ${newKey}`;
        invalidate(); status.textContent = 'Prepare a partial draft. Review and Save are separate actions.'; orderVersion.focus();
    });
    find('[data-fulfil-load]').addEventListener('click', () => load(keyInput.value));
    sourceRoot?.querySelector('[data-fulfil-order-load]').addEventListener('click', loadOrderReference);
    find('[data-fulfil-list-state]').addEventListener('change', () => {
        clearList();
        find('[data-fulfil-list-status]').textContent = 'Select Show documents to apply this filter.';
        refresh();
    });
    find('[data-fulfil-list-search]').addEventListener('click', () => browse(1));
    find('[data-fulfil-list-previous]').addEventListener('click', () => { if (listPage > 1) browse(listPage - 1); });
    find('[data-fulfil-list-next]').addEventListener('click', () => { if (listPage !== null && listHasMore) browse(listPage + 1); });
    find('[data-fulfil-review]').addEventListener('click', () => {
        if (busy || pending || (!creating && !current)) return;
        if (!validContents()) { invalidate(); message('Use a valid approved Order version, distinct line keys and 1–1000 positive quantities.'); return; }
        const data = contents();
        const reference = sourceOrder && (creating || current?.state === 'draft')
            ? reviewFulfilmentOrderLines(sourceOrder, data) : null;
        if (reference?.issue) { invalidate(); message(reference.issue); return; }
        reviewed = snapshot(); confirm.checked = false; error.hidden = true;
        renderQuantityDocumentReview(find('[data-fulfil-review-text]'), [
            ['Document', kind === 'purchase' ? 'Goods Receipt draft' : 'Delivery draft'],
            ['Order key', orderKey], ['Draft key', creating ? newKey : current.draft_key],
            ['Review source', creating ? 'New unsaved draft' : dirty() ? 'Unsaved changes to the loaded draft' : 'Loaded draft; not a fresh server read'],
            ['Return reason', reason?.value.trim() || '—'], ['Loaded draft version', current?.version ?? 'Not saved'], ['Requested approved Order version', data.order_version],
            ...(current ? [['Creator ID', current.creator_id], ['Latest editor ID', current.last_editor_id],
                ['Submitted by', current.submitted_by ?? '—'], ['Approved by', current.approved_by ?? '—']] : []),
        ], reference ? ['Product ID', 'Order line key', 'Ordered quantity', 'Draft quantity'] : ['Order line key', 'Quantity'],
        reference?.rows ?? data.lines.map((line) => [line.order_line_key, line.quantity]));
        panel.hidden = false; refresh(); panel.focus();
    });
    root.querySelectorAll('[data-fulfil-action]').forEach((button) => button.addEventListener('click', () => act(button.dataset.fulfilAction)));
    find('[data-fulfil-retry]').addEventListener('click', () => { if (pending?.action === 'create' && !busy) send(pending); });
    find('[data-fulfil-reconcile]').addEventListener('click', () => { if (pending) load(pending.key, true); });
    window.addEventListener('beforeunload', (event) => {
        if (hasUnsavedInput() || pending || busy) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    refresh(); status.textContent = 'Ready. Load a draft or prepare a new partial draft. No request has been sent.';
});
