// Presentation of already validated editor contents only. No requests, totals or document mutations.
export const renderQuantityDocumentReview = (container, metadata, columns, rows) => {
    const fragment = document.createDocumentFragment();
    const description = document.createElement('dl');
    for (const [label, value] of metadata) {
        const term = document.createElement('dt'); term.textContent = label;
        const detail = document.createElement('dd'); detail.textContent = String(value);
        description.append(term, detail);
    }
    fragment.append(description);
    const region = document.createElement('div'); region.className = 'catalog-table-scroll';
    region.setAttribute('role', 'region'); region.setAttribute('aria-label', 'Reviewed quantity lines'); region.tabIndex = 0;
    const table = document.createElement('table');
    const caption = document.createElement('caption');
    caption.textContent = `${rows.length} quantity lines — no totals across products or units.`;
    const head = document.createElement('thead'); const headings = document.createElement('tr');
    for (const label of ['Line', ...columns]) {
        const cell = document.createElement('th'); cell.scope = 'col'; cell.textContent = label; headings.append(cell);
    }
    head.append(headings);
    const body = document.createElement('tbody');
    rows.forEach((values, index) => {
        const row = document.createElement('tr');
        const number = document.createElement('th'); number.scope = 'row'; number.textContent = String(index + 1); row.append(number);
        for (const value of values) {
            const cell = document.createElement('td'); cell.textContent = String(value); row.append(cell);
        }
        body.append(row);
    });
    table.append(caption, head, body); region.append(table); fragment.append(region);
    container.replaceChildren(fragment);
};
