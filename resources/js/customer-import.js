const readXsrfCookie = () => {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (!match) return '';
    try {
        return decodeURIComponent(match[1]);
    } catch {
        return '';
    }
};

const makeStackedTd = (primary, secondary = [], badge = null) => {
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
        const div = document.createElement('div');
        div.className = 'cell-secondary';
        div.textContent = line;
        td.append(div);
    });
    return td;
};

document.querySelectorAll('[data-customer-import]').forEach((root) => {
    const find = (selector) => root.querySelector(selector);
    const previewUrl = root.dataset.previewUrl || '';
    const executeUrl = root.dataset.executeUrl || '';
    const directoryUrl = root.dataset.directoryUrl || '/catalog/customers/workspace';
    const csrf = root.dataset.csrf || '';

    const fileInput = find('[data-import-file]');
    const filenameLabel = find('[data-import-filename]');
    const statusBox = find('[data-import-status]');
    const errorBox = find('[data-import-error]');
    const dateInput = find('[data-import-date]');
    const offsetSelect = find('[data-import-offset]');
    const autoCodeCheck = find('[data-import-auto-code]');
    const updateExistingCheck = find('[data-import-update-existing]');
    const skipInvalidCheck = find('[data-import-skip-invalid]');

    const previewBtn = find('[data-import-preview-btn]');
    const remapBtn = find('[data-import-remap-btn]');
    const executeBtn = find('[data-import-execute-btn]');

    const previewSection = find('[data-import-preview-section]');
    const previewRowsBody = find('[data-import-preview-rows]');
    const matchedBadge = find('[data-import-matched-badge]');
    const resultSection = find('[data-import-result-section]');
    const resultSummary = find('[data-import-result-summary]');
    const resultRowsBody = find('[data-import-result-rows]');

    const mappingSelects = [...root.querySelectorAll('[data-map-field]')];

    const isBn = (document.documentElement.lang || '').toLowerCase().startsWith('bn');
    const t = (en, bn) => (isBn ? bn : en);

    let busy = false;

    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    const setBusy = (state) => {
        busy = state;
        root.setAttribute('aria-busy', state ? 'true' : 'false');
        if (previewBtn) previewBtn.disabled = state;
        if (remapBtn) remapBtn.disabled = state;
        if (executeBtn && state) executeBtn.disabled = true;
    };

    const buildFormData = (includeMapping) => {
        const file = fileInput?.files?.[0];
        if (!file) {
            throw new Error(t(
                'Please select an .xlsx, .xls, or .csv file first.',
                'প্রথমে একটি .xlsx, .xls অথবা .csv ফাইল নির্বাচন করুন।',
            ));
        }
        const formData = new FormData();
        formData.append('file', file);
        formData.append('default_opening_date', dateInput?.value || '');
        formData.append('offset_account_code', offsetSelect?.value || '3100');
        formData.append('auto_generate_codes', autoCodeCheck?.checked ? '1' : '0');
        formData.append('update_existing_contacts', updateExistingCheck?.checked ? '1' : '0');
        formData.append('skip_invalid', skipInvalidCheck?.checked ? '1' : '0');

        if (includeMapping) {
            const mapping = {};
            mappingSelects.forEach((select) => {
                const field = select.dataset.mapField;
                if (field) {
                    mapping[field] = select.value === '' ? null : Number(select.value);
                }
            });
            formData.append('mapping', JSON.stringify(mapping));
        }

        return formData;
    };

    const postForm = async (url, formData) => {
        const headers = { Accept: 'application/json' };
        const xsrf = readXsrfCookie();
        if (xsrf) {
            headers['X-XSRF-TOKEN'] = xsrf;
        } else if (csrf) {
            headers['X-CSRF-TOKEN'] = csrf;
        }

        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers,
            body: formData,
        });

        const ct = response.headers.get('content-type') || '';
        const payload = ct.includes('application/json') ? await response.json() : null;
        if (!response.ok) {
            const firstValidation = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
            throw new Error(firstValidation || payload?.message || `Request failed (${response.status}).`);
        }

        return payload?.data || {};
    };

    const populateMappingSelects = (headers, mapping) => {
        mappingSelects.forEach((select) => {
            const field = select.dataset.mapField;
            select.replaceChildren();

            const noneOption = document.createElement('option');
            noneOption.value = '';
            noneOption.textContent = field === 'name' ? '-- Select Column --' : '-- Not Mapped --';
            select.append(noneOption);

            headers.forEach((header, idx) => {
                const opt = document.createElement('option');
                opt.value = String(idx);
                opt.textContent = `Col ${idx + 1}: ${header || '(Empty Header)'}`;
                select.append(opt);
            });

            if (field && mapping[field] !== null && mapping[field] !== undefined) {
                select.value = String(mapping[field]);
            }
        });
    };

    const renderBalanceTd = (due, advance) => {
        const td = document.createElement('td');
        const dueEl = document.createElement('strong');
        dueEl.textContent = `Due: ${due || '0.00'}`;
        td.append(dueEl);
        if (advance && advance !== '0.00') {
            const advEl = document.createElement('div');
            advEl.className = 'cell-secondary text-positive';
            advEl.textContent = `Adv: ${advance}`;
            td.append(advEl);
        }
        return td;
    };

    const renderPreview = (data) => {
        populateMappingSelects(data.headers || [], data.mapping || {});
        if (matchedBadge) {
            matchedBadge.textContent = `${data.auto_matched_columns_count ?? 0} / ${mappingSelects.length} columns matched`;
        }
        find('[data-kpi-total]').textContent = String(data.total_rows ?? 0);
        find('[data-kpi-valid]').textContent = String(data.valid_count ?? 0);
        find('[data-kpi-new]').textContent = String(data.new_customers_count ?? 0);
        find('[data-kpi-due]').textContent = String(data.total_opening_due_bdt ?? '0.00');
        find('[data-kpi-advance]').textContent = String(data.total_opening_advance_bdt ?? '0.00');
        find('[data-kpi-errors]').textContent = String(data.error_count ?? 0);

        previewRowsBody.replaceChildren();
        (data.preview_rows || []).forEach((row) => {
            const tr = document.createElement('tr');

            const tdRow = document.createElement('td');
            tdRow.textContent = String(row.row_number);
            tr.append(tdRow);

            const tdCode = document.createElement('td');
            const codeEl = document.createElement('code');
            codeEl.textContent = row.code || '-';
            tdCode.append(codeEl);
            tr.append(tdCode);

            tr.append(makeStackedTd(row.name || '-', [row.company_name, row.notes ? `Note: ${row.notes}` : ''], row.customer_group || null));
            tr.append(makeStackedTd(
                row.phone || '—',
                [
                    row.contact_person ? `Contact: ${row.contact_person}` : '',
                    row.alt_phone ? `Alt: ${row.alt_phone}` : '',
                    row.email || '',
                ],
            ));
            const locMain = [row.area, row.district].filter(Boolean).join(', ') || row.address || '—';
            const locSubs = [
                (row.area || row.district) && row.address ? row.address : '',
                row.shipping_address && row.shipping_address !== row.address ? `Ship: ${row.shipping_address}` : '',
                row.tax_id ? `BIN/TIN: ${row.tax_id}` : '',
            ];
            tr.append(makeStackedTd(locMain, locSubs));

            const limitText = row.credit_limit_bdt ? `Limit: ${row.credit_limit_bdt}` : 'No limit';
            tr.append(makeStackedTd(limitText, [
                row.credit_days !== null && row.credit_days !== undefined ? `${row.credit_days} days` : '',
                row.salesperson ? `SR: ${row.salesperson}` : '',
                row.is_active === false ? 'Status: Inactive' : '',
            ]));

            tr.append(renderBalanceTd(row.opening_due_bdt, row.opening_advance_bdt));

            const tdDate = document.createElement('td');
            tdDate.textContent = row.opening_date || '-';
            tr.append(tdDate);

            const tdStatus = document.createElement('td');
            const pill = document.createElement('span');
            const statusText = row.error
                ? `Error: ${row.error}`
                : row.status === 'existing'
                    ? 'Existing Customer'
                    : 'New Customer';
            pill.className = row.error
                ? 'status-pill status-pill-error'
                : row.status === 'existing'
                    ? 'status-pill status-pill-warn'
                    : 'status-pill status-pill-ok';
            pill.textContent = statusText;
            tdStatus.append(pill);
            tr.append(tdStatus);

            previewRowsBody.append(tr);
        });

        previewSection.hidden = false;
        resultSection.hidden = true;

        const canExecute = (data.valid_count ?? 0) > 0 && ((data.error_count ?? 0) === 0 || Boolean(skipInvalidCheck?.checked));
        executeBtn.disabled = !canExecute;

        if ((data.error_count ?? 0) > 0 && !skipInvalidCheck?.checked) {
            statusBox.textContent = t(
                `${data.error_count} row(s) have validation errors. Fix them or enable "Skip invalid rows".`,
                `${data.error_count}টি সারিতে ত্রুটি পাওয়া গেছে। ত্রুটি ঠিক করুন অথবা "ত্রুটিপূর্ণ সারি বাদ দিয়ে ইমপোর্ট" টিক দিন।`,
            );
        } else {
            statusBox.textContent = t(
                `${data.valid_count} customer(s) ready to import (Due: ${data.total_opening_due_bdt} BDT, Advance: ${data.total_opening_advance_bdt ?? '0.00'} BDT).`,
                `${data.valid_count}টি কাস্টমার ইমপোর্টের জন্য প্রস্তুত (বকেয়া: ${data.total_opening_due_bdt} BDT, অগ্রিম: ${data.total_opening_advance_bdt ?? '0.00'} BDT)।`,
            );
        }
    };

    const runPreview = async (includeMapping) => {
        if (busy) return;
        setError('');
        try {
            const formData = buildFormData(includeMapping);
            setBusy(true);
            statusBox.textContent = t(
                'Reading spreadsheet and validating all columns...',
                'ফাইল পড়া এবং সব কলাম যাচাই করা হচ্ছে...',
            );
            const data = await postForm(previewUrl, formData);
            renderPreview(data);
        } catch (err) {
            setError(err.message);
            statusBox.textContent = t('Could not complete preview.', 'প্রিভিউ সম্পন্ন করা যায়নি।');
        } finally {
            setBusy(false);
        }
    };

    fileInput?.addEventListener('change', () => {
        const file = fileInput.files?.[0];
        if (filenameLabel) {
            filenameLabel.textContent = file
                ? t(
                    `Selected file: ${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB)`,
                    `নির্বাচিত ফাইল: ${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB)`,
                )
                : t(
                    'No file selected yet (.xlsx, .xls, .csv or .tsv — max 5 MB and 5,000 rows)',
                    'এখনো কোনো ফাইল সিলেক্ট করা হয়নি (.xlsx, .xls, .csv বা .tsv, সর্বোচ্চ ৫ MB এবং ৫,০০০ সারি)',
                );
        }
        setError('');
        resultSection.hidden = true;
    });

    skipInvalidCheck?.addEventListener('change', () => {
        if (!previewSection.hidden) {
            runPreview(true);
        }
    });

    previewBtn?.addEventListener('click', () => runPreview(false));
    remapBtn?.addEventListener('click', () => runPreview(true));

    executeBtn?.addEventListener('click', async () => {
        if (busy) return;
        setError('');
        try {
            const formData = buildFormData(true);
            setBusy(true);
            statusBox.textContent = t(
                'Saving customer profiles and General Ledger opening dues...',
                'ডাটাবেসে কাস্টমারের সব তথ্য ও General Ledger বকেয়া সংরক্ষণ করা হচ্ছে...',
            );
            const data = await postForm(executeUrl, formData);

            resultSummary.textContent = t(
                `Created: ${data.created_customers}, Updated: ${data.updated_customers}, Skipped: ${data.skipped_existing}, Opening GL postings: ${data.posted_opening_entries} (Total Due: ${data.total_opening_due_bdt} BDT, Advance recorded: ${data.total_opening_advance_bdt ?? '0.00'} BDT).`,
                `নতুন কাস্টমার: ${data.created_customers}, আপডেট: ${data.updated_customers}, স্কিপড: ${data.skipped_existing}, লেজার বকেয়া পোস্টিং: ${data.posted_opening_entries}টি (মোট বকেয়া: ${data.total_opening_due_bdt} BDT, অগ্রিম রেকর্ড: ${data.total_opening_advance_bdt ?? '0.00'} BDT)।`,
            );
            resultRowsBody.replaceChildren();
            (data.imported_customers || []).forEach((item) => {
                const tr = document.createElement('tr');

                const tdCode = document.createElement('td');
                const codeEl = document.createElement('code');
                codeEl.textContent = item.code;
                tdCode.append(codeEl);
                tr.append(tdCode);

                tr.append(makeStackedTd(item.name, [item.company_name], item.customer_group || null));
                tr.append(makeStackedTd(
                    item.phone || '—',
                    [item.contact_person ? `Contact: ${item.contact_person}` : '', item.email || ''],
                ));
                tr.append(makeStackedTd(
                    [item.area, item.district].filter(Boolean).join(', ') || '—',
                    [item.tax_id ? `BIN/TIN: ${item.tax_id}` : ''],
                ));
                tr.append(makeStackedTd(
                    item.credit_limit_bdt ? `Limit: ${item.credit_limit_bdt}` : 'No limit',
                    [item.credit_days !== null && item.credit_days !== undefined ? `${item.credit_days} days` : '', item.salesperson ? `SR: ${item.salesperson}` : ''],
                ));
                tr.append(renderBalanceTd(item.opening_due_bdt, item.opening_advance_bdt));

                const tdLink = document.createElement('td');
                tdLink.className = 'action-cell';
                const stmtLink = document.createElement('a');
                stmtLink.href = item.statement_url;
                stmtLink.textContent = 'Statement →';
                stmtLink.className = 'btn-secondary-inline';
                const dirLink = document.createElement('a');
                dirLink.href = item.directory_url || directoryUrl;
                dirLink.textContent = 'Directory';
                dirLink.className = 'btn-secondary-inline';
                dirLink.style.marginLeft = '6px';
                tdLink.append(stmtLink, dirLink);
                tr.append(tdLink);

                resultRowsBody.append(tr);
            });

            resultSection.hidden = false;
            executeBtn.disabled = true;
            statusBox.textContent = t(
                'Import successful! Open Customer Directory or Customer Statement to view all imported details.',
                'ইমপোর্ট সফল! এখন Customer Directory বা Customer Statement-এ গিয়ে ইমপোর্ট করা সব তথ্য দেখতে পারেন।',
            );
        } catch (err) {
            setError(err.message);
            statusBox.textContent = t(
                'Import failed — no changes were saved.',
                'ইমপোর্ট ব্যর্থ হয়েছে — কোনো ডেটা পরিবর্তন হয়নি।',
            );
        } finally {
            setBusy(false);
        }
    });
});
