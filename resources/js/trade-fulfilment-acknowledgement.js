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

function paisa(value) {
    if (typeof value !== 'string' || !/^(0|[1-9][0-9]{0,33})(\.\d{1,2})?$/.test(value)) return null;
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole + fraction.padEnd(2, '0'));
}

function bdt(value) {
    const digits = (value < 0n ? -value : value).toString().padStart(3, '0');
    return (value < 0n ? '-' : '') + digits.slice(0, -2) + '.' + digits.slice(-2);
}

function comparisonRows(before, after, revised) {
    const signed = (amount, subtract = false) => !amount ? '—' : amount === '0.00' ? amount : (subtract ? '−' : '+') + amount;
    const column = (charges) => [
        signed(charges?.discount_bdt, true), signed(charges?.vat_tax_bdt),
        signed(charges?.ait_bdt, charges?.ait_sign === 'deduct'), signed(charges?.freight_bdt),
        signed(charges?.other_charges_bdt), charges?.payable_bdt ?? '—',
    ];
    const current = column(before.charges);
    const estimate = column(revised);
    return [
        ['Goods subtotal', before.goods_total_bdt, after.goods_total_bdt],
        ...['Discount', 'VAT / Tax', 'Advance income tax (AIT)', 'Freight', 'Other charges', 'Final payable']
            .map((label, index) => [label, current[index], estimate[index]]),
    ];
}

export function editedPayable(before, after, fields) {
    const invalid = (note) => ({ amounts: comparisonRows(before, after, null), note });
    const goods = paisa(after.goods_total_bdt);
    const discount = paisa(fields.discount_bdt);
    const vat = paisa(fields.vat_tax_bdt);
    const freight = paisa(fields.freight_bdt);
    const other = paisa(fields.other_charges_bdt);
    const ait = paisa(fields.ait_bdt);
    const sign = fields.ait_sign;
    if ([goods, discount, vat, freight, other, ait].includes(null)) {
        return invalid('Enter all amounts in BDT using non-negative numbers with up to two decimal places.');
    }
    if (!['none', 'add', 'deduct'].includes(sign) || (sign === 'none') !== (ait === 0n)) {
        return invalid('Enter a positive AIT amount for Add or Deduct, or select None.');
    }
    if (discount >= goods) return invalid('Discount must be less than the revised goods subtotal.');
    const net = goods - discount + vat + freight + other + (sign === 'deduct' ? -ait : ait);
    if (net <= 0n || net >= 10n ** 36n) return invalid('Payable must be positive and fit within 34 whole digits.');
    const revised = { discount_bdt: bdt(discount), vat_tax_bdt: bdt(vat), freight_bdt: bdt(freight),
        other_charges_bdt: bdt(other), ait_sign: sign, ait_bdt: bdt(ait), payable_bdt: bdt(net) };
    const original = paisa(before.charges?.payable_bdt);
    const note = original === null ? 'Current payable not yet determined. Only the revised estimate is available.'
        : `Payable change (BDT) ${net > original ? '+' : ''}${bdt(net - original)}.`;
    return { amounts: comparisonRows(before, after, revised), note, payable: revised.payable_bdt };
}

export function draftCorrection(before, after, fields, printed, basis, treatment) {
    const { payable, note } = editedPayable(before, after, fields);
    if (!payable) throw new Error(note);
    if (paisa(fields.freight_bdt) === 0n) treatment = 'none';
    else if (!['expense_or_income', 'capitalize_inventory'].includes(treatment)) throw new Error('Select a freight treatment.');
    const expected = paisa(payable) + (basis === 'gross_document' && fields.ait_sign === 'deduct' ? paisa(fields.ait_bdt) : 0n);
    if (!['gross_document', 'net_settlement'].includes(basis) || paisa(printed) !== expected) {
        throw new Error(`Check the corrected invoice. The selected basis requires BDT ${bdt(expected)}.`);
    }
    return { bill_key: before.bill_key, goods_subtotal_bdt: after.goods_total_bdt, ...fields,
        freight_treatment: treatment, printed_total_bdt: printed, printed_total_basis: basis };
}

function payableComparison(before, after, change) {
    const charges = before.charges;
    const projected = after.projected_payable_bdt;
    if (charges === null && projected === null) {
        return { amounts: [], note: 'Payable not yet determined. Enter charges to estimate the new payable.' };
    }
    const money = (value) => typeof value === 'string' && /^\d+\.\d{2}$/.test(value);
    if (!charges || ![charges.discount_bdt, charges.vat_tax_bdt, charges.ait_bdt, charges.freight_bdt,
        charges.other_charges_bdt, charges.payable_bdt].every(money) || !['none', 'add', 'deduct'].includes(charges.ait_sign)
        || (charges.ait_sign === 'none') !== (charges.ait_bdt === '0.00') || charges.payable_bdt === '0.00'
        || (projected !== null && (!money(projected) || projected === '0.00'))) throw new Error('Invalid payable preview');
    return {
        amounts: comparisonRows(before, after, { ...charges, payable_bdt: projected ?? 'Needs review' }),
        note: projected === null
            ? 'The revised bill cannot use the current charges. Review them after approval.'
            : `Payable change (BDT) ${change}. The estimate keeps all charge amounts fixed. Reconfirm them after approval.`,
    };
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
        ...payableComparison(before, after, change),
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
