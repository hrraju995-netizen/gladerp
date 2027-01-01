// A response consistency check only; it cannot prove database commit or authorization.
const key = (value) => typeof value === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(value);
const version = (value) => Number.isInteger(value) && value >= 1 && value <= 2147483647;
const identity = (value) => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value)
    && (value.length < 19 || value <= '9223372036854775807');

export function receiptReplacementOptions(result, receipt) {
    if (!key(receipt) || result?.receipt_key !== receipt || typeof result.eligible !== 'boolean'
        || typeof result.required !== 'boolean' || !Array.isArray(result.options)
        || (!result.eligible && (result.required || result.options.length))) throw new Error('Invalid replacement list');
    const seen = new Set();
    return result.options.map(({ allocation_key, receipt_key, received_at, amount_bdt }) => {
        if (!key(allocation_key) || seen.has(allocation_key) || !key(receipt_key) || receipt_key === receipt
            || typeof received_at !== 'string' || !/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/.test(received_at)
            || typeof amount_bdt !== 'string' || !/^\d+(\.\d+)?$/.test(amount_bdt) || !/[1-9]/.test(amount_bdt)) {
            throw new Error('Invalid receipt allocation');
        }
        seen.add(allocation_key);
        const amount = amount_bdt.includes('.') ? amount_bdt.replace(/0+$/, '').replace(/\.$/, '') : amount_bdt;
        return { value: allocation_key, label: `${received_at.slice(0, 16)} · BDT ${amount} · Receipt ${receipt_key} · Allocation ${allocation_key.slice(0, 8)}` };
    });
}

export function replacementPreview(result, receipt, allocation) {
    if (!allocation) return null;
    if (!key(receipt) || result?.receipt_key !== receipt || result.eligible !== true || !key(allocation)) {
        throw new Error('Stale receipt selection');
    }
    const before = result.original;
    const after = result.options.find((option) => option.allocation_key === allocation);
    const decimal = (value) => typeof value === 'string' && /^\d+(\.\d+)?$/.test(value);
    if (!key(before?.bill_key) || !key(after?.receipt_key) || after.receipt_key === receipt
        || typeof after.change_bdt !== 'string' || !/^-?\d+\.\d{2}$/.test(after.change_bdt)) throw new Error('Invalid comparison');
    const rows = [];
    for (const [label, part] of [['Current', before], ['Replacement', after]]) {
        if (!decimal(part.amount_bdt) || !decimal(part.goods_total_bdt) || !Array.isArray(part.items) || !part.items.length) {
            throw new Error('Incomplete receipt totals');
        }
        for (const item of part.items) {
            if (![item.code, item.name, item.unit].every((text) => typeof text === 'string' && text.trim())
                || ![item.quantity, item.unit_price_bdt, item.amount_bdt].every(decimal)) throw new Error('Invalid receipt item');
            rows.push([label, `${item.name} (${item.code})`, `${item.quantity} ${item.unit}`, item.unit_price_bdt, item.amount_bdt]);
        }
    }
    const change = after.change_bdt.startsWith('-') || after.change_bdt === '0.00' ? after.change_bdt : '+' + after.change_bdt;
    return {
        rows,
        bill: `Bill ${before.bill_key} · Current receipt ${receipt} · Replacement ${after.receipt_key}`,
        receipts: `Allocated amount (BDT) · Current ${before.amount_bdt} → Replacement ${after.amount_bdt}`,
        totals: `Bill goods total (BDT) · Before ${before.goods_total_bdt} → After ${after.goods_total_bdt} · Change ${change}`,
    };
}

export const isIndependentFulfilmentReviewer = (reviewerId, document) => {
    if (!identity(reviewerId) || document?.state !== 'submitted') return false;
    return [document.creator_id, document.last_editor_id, document.submitted_by]
        .every((participant) => identity(participant) && participant !== reviewerId);
};
const canonicalLines = (lines) => {
    if (!Array.isArray(lines) || lines.length < 1 || lines.length > 1000) return null;
    const seen = new Set();
    const result = [];
    for (const line of lines) {
        if (!line || !key(line.order_line_key) || seen.has(line.order_line_key) || typeof line.quantity !== 'string'
            || !/^(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/.test(line.quantity) || /^0(\.0+)?$/.test(line.quantity)) return null;
        seen.add(line.order_line_key);
        const [integer, fraction = ''] = line.quantity.split('.');
        result.push([line.order_line_key, `${integer}.${fraction.padEnd(6, '0')}`]);
    }
    return result;
};

export const matchesFulfilmentEditAcknowledgement = (actual, before, requestedLines) => {
    if (!actual || !before || !key(before.draft_key) || !key(before.order_key)
        || !['purchase', 'sales'].includes(before.order_kind) || !identity(before.warehouse_id) || !identity(before.creator_id) || !identity(before.last_editor_id)
        || !version(before.version) || !version(before.order_version)) return false;
    for (const field of ['draft_key', 'order_key', 'order_kind', 'warehouse_id', 'creator_id', 'order_version']) {
        if (actual[field] !== before[field]) return false;
    }
    const previous = canonicalLines(before.lines);
    const requested = canonicalLines(requestedLines);
    const returned = canonicalLines(actual.lines);
    if (previous === null || requested === null || returned === null || JSON.stringify(returned) !== JSON.stringify(requested)) return false;
    const changed = JSON.stringify(previous) !== JSON.stringify(requested);
    const expectedVersion = before.version + (changed ? 1 : 0);
    if (!version(expectedVersion) || actual.version !== expectedVersion || !identity(actual.last_editor_id)) return false;
    if (!changed && actual.last_editor_id !== before.last_editor_id) return false;
    const products = new Map(before.lines.map((line) => [line.order_line_key, line.product_id]));
    return actual.lines.every((line) => identity(line.product_id)
        && (!products.has(line.order_line_key) || line.product_id === products.get(line.order_line_key)));
};
