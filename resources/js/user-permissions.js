// Q03 Role & User-Wise Permission Matrix workspace adapter.
document.querySelectorAll('[data-user-permissions]').forEach((root) => {
    const find = (sel) => root.querySelector(sel);
    const endpoint = root.dataset.endpoint || '/security/permissions';
    const csrf = root.dataset.csrf || '';
    const canManage = root.dataset.canManage === 'true';

    let currentPage = 1;
    let hasMore = false;
    let selectedUser = null;
    let selectedVersion = 0;

    const status = find('[data-permission-status]');
    const errorBox = find('[data-permission-error]');
    const listControls = find('[data-permission-list-controls]');
    const editorControls = find('[data-permission-editor]');
    const tbody = find('[data-permission-rows]');

    if (listControls) listControls.disabled = false;

    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    const splitLines = (text) => String(text || '')
        .split(/[\r\n,]+/)
        .map((s) => s.trim())
        .filter((s) => s !== '');

    const refreshButtons = () => {
        const prev = find('[data-permission-previous]');
        const next = find('[data-permission-next]');
        if (prev) prev.disabled = currentPage <= 1;
        if (next) next.disabled = !hasMore;
        if (editorControls) editorControls.disabled = !selectedUser;
        root.querySelectorAll('[data-permission-role], [data-permission-grants], [data-permission-revokes], [data-permission-reason]')
            .forEach((el) => { el.disabled = !selectedUser || !canManage; });
        const saveBtn = find('[data-permission-save]');
        if (saveBtn) saveBtn.disabled = !selectedUser || !canManage;
    };

    const inspectUser = async (userId) => {
        setError('');
        try {
            status.textContent = `Loading permission profile for user #${userId}...`;
            const res = await fetch(`${endpoint}/${userId}`, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            const body = await res.json();
            if (!res.ok) throw new Error(body.message || 'Failed to inspect permission profile.');

            const payload = body.data;
            selectedUser = payload.user.id;
            selectedVersion = payload.profile.version;
            find('[data-permission-selected]').textContent = `${payload.user.name} (${payload.user.email}) · Version ${selectedVersion} · ${payload.effective_abilities.length} effective abilities`;
            root.querySelectorAll('[data-permission-role]').forEach((box) => {
                box.checked = payload.profile.roles.includes(box.dataset.permissionRole);
            });
            find('[data-permission-grants]').value = (payload.profile.granted_overrides || []).join('\n');
            find('[data-permission-revokes]').value = (payload.profile.revoked_overrides || []).join('\n');
            find('[data-permission-reason]').value = '';
            status.textContent = 'Permission profile loaded.';
            refreshButtons();
        } catch (err) {
            setError(err.message);
        }
    };

    const loadDirectory = async (page = 1) => {
        setError('');
        try {
            status.textContent = `Loading user directory page ${page}...`;
            const res = await fetch(`${endpoint}?page=${page}`, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
            });
            const body = await res.json();
            if (!res.ok) throw new Error(body.message || 'Failed to load permission directory.');

            currentPage = body.page || page;
            hasMore = Boolean(body.has_more);
            tbody.replaceChildren();
            (body.data || []).forEach((row) => {
                const tr = document.createElement('tr');
                const cells = [
                    row.id,
                    row.name,
                    row.email,
                    row.is_bootstrapped_admin ? 'Bootstrapped Super Admin' : ((row.roles || []).join(', ') || 'None'),
                    String(row.override_count || 0),
                    String(row.permission_version || 0),
                ];
                cells.forEach((val) => {
                    const td = document.createElement('td');
                    td.textContent = val;
                    tr.appendChild(td);
                });
                tr.tabIndex = 0;
                tr.style.cursor = 'pointer';
                tr.addEventListener('click', () => inspectUser(row.id));
                tbody.appendChild(tr);
            });
            status.textContent = `Loaded ${(body.data || []).length} user permission summaries.`;
            refreshButtons();
        } catch (err) {
            setError(err.message);
        }
    };

    find('[data-permission-load]')?.addEventListener('click', () => loadDirectory(1));
    find('[data-permission-previous]')?.addEventListener('click', () => {
        if (currentPage > 1) loadDirectory(currentPage - 1);
    });
    find('[data-permission-next]')?.addEventListener('click', () => {
        if (hasMore) loadDirectory(currentPage + 1);
    });
    find('[data-permission-save]')?.addEventListener('click', async () => {
        if (!selectedUser || !canManage) return;
        setError('');
        const roles = [...root.querySelectorAll('[data-permission-role]:checked')].map((el) => el.dataset.permissionRole);
        const granted = splitLines(find('[data-permission-grants]')?.value);
        const revoked = splitLines(find('[data-permission-revokes]')?.value);
        const reason = find('[data-permission-reason]')?.value.trim() || '';
        if (!reason) {
            setError('Audit reason is required before saving permissions.');
            return;
        }
        try {
            status.textContent = `Saving permission profile for user #${selectedUser}...`;
            const res = await fetch(`${endpoint}/${selectedUser}`, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    expected_version: selectedVersion,
                    roles,
                    granted_overrides: granted,
                    revoked_overrides: revoked,
                    reason,
                }),
            });
            const body = await res.json();
            if (!res.ok) throw new Error(body.message || 'Permission update rejected.');
            await inspectUser(selectedUser);
            await loadDirectory(currentPage);
        } catch (err) {
            setError(err.message);
        }
    });

    refreshButtons();
});
