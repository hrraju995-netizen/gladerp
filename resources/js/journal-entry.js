for (const form of document.querySelectorAll('[data-journal-entry]')) {
    const lines = form.querySelector('[data-lines]');
    const controls = form.querySelector('[data-controls]');
    const status = form.querySelector('[data-status]');
    const result = form.querySelector('[data-result]');
    const add = form.querySelector('[data-add]');
    const save = form.querySelector('[data-save-draft]');
    let reviewedDraft = null;
    function invalidate() {
        reviewedDraft = null;
        if (save) save.disabled = true;
        result.replaceChildren();
        status.textContent = '';
    }
    function numberLines() {
        Array.from(lines.children).forEach((line, index) => {
            line.querySelector('legend').textContent = 'লাইন ' + (index + 1);
            line.querySelector('[data-remove]').disabled = lines.children.length <= 2;
        });
        add.disabled = lines.children.length >= 500;
        invalidate();
    }
    function appendLine(side) {
        const line = form.querySelector('[data-line]').content.firstElementChild.cloneNode(true);
        line.querySelector('[data-side]').value = side;
        line.querySelector('[data-remove]').addEventListener('click', () => {
            line.remove();
            numberLines();
            add.focus();
        });
        lines.append(line);
        numberLines();
        return line;
    }
    appendLine('debit');
    appendLine('credit');
    add.addEventListener('click', () => appendLine('debit').querySelector('select').focus());
    form.addEventListener('input', invalidate);
    controls.disabled = false;

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (controls.disabled || !form.reportValidity()) return;
        invalidate();
        const draft = Array.from(lines.children, (line) => ({
            account_id: line.querySelector('[data-account]').value,
            side: line.querySelector('[data-side]').value,
            amount: line.querySelector('[data-amount]').value.trim(),
        }));
        controls.disabled = true;
        status.textContent = 'খসড়া যাচাই হচ্ছে…';
        try {
            const response = await fetch(form.action, {
                method: 'POST', mode: 'same-origin', credentials: 'same-origin', redirect: 'error',
                headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                body: JSON.stringify({lines: draft}),
            });
            if (response.status === 422) {
                const body = await response.json();
                status.textContent = Object.entries(body.errors ?? {}).map(([key, messages]) => {
                    const index = /^lines\.(\d+)/.exec(key);
                    return (index ? 'লাইন ' + (Number(index[1]) + 1) + ' — ' : '') + messages.join(' ');
                }).join(' ') || 'খাত ও অঙ্ক পরীক্ষা করুন।';
                return;
            }
            if (!response.ok) throw new Error();
            const review = await response.json();
            if (review.currency !== 'BDT' || typeof review.balanced_total !== 'string' ||
                !Array.isArray(review.lines) || review.lines.length !== draft.length) throw new Error();
            const items = review.lines.map((line, index) => {
                const sent = draft[index];
                if (line.account_id !== sent.account_id || line.amount !== sent.amount || line.side !== sent.side ||
                    typeof line.code !== 'string' || typeof line.name !== 'string') throw new Error();
                const item = document.createElement('li');
                item.textContent = [line.code, line.name, line.side === 'debit' ? 'ডেবিট' : 'ক্রেডিট', line.amount + ' BDT'].join(' · ');
                return item;
            });
            result.replaceChildren(...items);
            status.textContent = 'মোট ডেবিট ও মোট ক্রেডিট প্রত্যেকটি ' + review.balanced_total + ' BDT। খসড়া যাচাই হয়েছে।';
            if (save && globalThis.crypto?.randomUUID && /^[a-f0-9]{64}$/.test(review.review_hash)) {
                reviewedDraft = {lines: draft, review_hash: review.review_hash, draft_key: crypto.randomUUID()};
                save.disabled = false;
            }
        } catch {
            status.textContent = 'খসড়া যাচাই নিশ্চিত হয়নি। লাইনগুলো এই পৃষ্ঠায় আছে।';
        } finally {
            controls.disabled = false;
        }
    });
    save?.addEventListener('click', async () => {
        if (!reviewedDraft || save.disabled) return;
        controls.disabled = true;
        save.disabled = true;
        const key = reviewedDraft.draft_key;
        status.textContent = 'খসড়া সংরক্ষণ হচ্ছে…';
        try {
            const response = await fetch(save.dataset.saveDraft, {
                method: 'POST', mode: 'same-origin', credentials: 'same-origin', redirect: 'error',
                headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                body: JSON.stringify(reviewedDraft),
            });
            if (response.status === 409 || response.status === 422) {
                invalidate();
                controls.disabled = false;
                status.textContent = 'এই খসড়া গ্রহণ করা যায়নি। তথ্য মিলিয়ে আবার যাচাই করুন। খসড়া নম্বর ' + key;
                return;
            }
            if (!response.ok) throw new Error();
            const saved = await response.json();
            if (saved.draft_key !== key || saved.review_hash !== reviewedDraft.review_hash || saved.state !== 'draft') throw new Error();
            status.textContent = 'খসড়া সংরক্ষিত হয়েছে। খসড়া নম্বর ' + key;
            const lookup = document.querySelector('[data-open-saved]');
            if (lookup) {
                lookup.elements.draft_key.value = key;
                const url = new URL(lookup.action);
                url.searchParams.set('draft_key', key);
                const link = document.createElement('a');
                link.href = url.href;
                link.textContent = 'সংরক্ষিত খসড়া খুলুন';
                status.append(' ', link);
            }
        } catch {
            status.textContent = 'সংরক্ষণ নিশ্চিত হয়নি। একই খসড়া নম্বর দিয়ে পুনরায় চেষ্টা করুন। নম্বর ' + key;
            save.disabled = false;
        }
    });
}

document.querySelectorAll('[data-journal-workbench]').forEach((root) => {
    const csrf = root.dataset.csrf || '';
    const status = root.querySelector('[data-jw-status]');
    const errorBox = root.querySelector('[data-jw-error]');
    const setError = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    root.querySelectorAll('[data-jw-card]').forEach((card) => {
        const draftId = card.dataset.draftId;
        const reviewHash = card.dataset.reviewHash;

        card.querySelectorAll('[data-jw-action]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                setError('');
                const action = btn.dataset.jwAction;
                let url = `/accounting/journal-drafts/${encodeURIComponent(draftId)}/review/${action}`;
                const payload = { review_hash: reviewHash };

                if (action === 'return') {
                    const reason = card.querySelector('[data-jw-reason]')?.value.trim() || '';
                    if (!reason) {
                        setError('Enter a reason before returning a journal draft.');
                        return;
                    }
                    payload.reason = reason;
                } else if (action === 'post') {
                    const postingDate = card.querySelector('[data-jw-posting-date]')?.value || '';
                    if (!/^\d{4}-\d{2}-\d{2}$/.test(postingDate)) {
                        setError('Select a valid posting date.');
                        return;
                    }
                    url = `/accounting/journal-drafts/${encodeURIComponent(draftId)}/post`;
                    payload.entry_key = crypto.randomUUID();
                    payload.posting_date = postingDate;
                }

                btn.disabled = true;
                if (status) status.textContent = `Processing ${action} on Journal Draft #${draftId}…`;
                try {
                    const response = await fetch(url, {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                        },
                        body: JSON.stringify(payload),
                    });
                    const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : null;
                    if (!response.ok) {
                        throw new Error(data?.message || `Action rejected (HTTP ${response.status}).`);
                    }
                    if (status) status.textContent = `Journal Draft #${draftId} ${action} succeeded. Reloading…`;
                    window.location.reload();
                } catch (err) {
                    setError(err.message || 'Operation could not be completed.');
                    btn.disabled = false;
                }
            });
        });
    });
});
