function scaled(value) {
    if (typeof value !== 'string' || !/^(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/.test(value)) return null;
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole + fraction.padEnd(6, '0'));
}

function exactBillAmount(value) {
    const digits = value.toString().padStart(13, '0');
    const fraction = digits.slice(-12).replace(/0+$/, '');
    return digits.slice(0, -12) + (fraction ? '.' + fraction : '');
}

export function confirmedBillBalances(rows, balances) {
    if (!balances || typeof balances !== 'object' || Array.isArray(balances)
        || !rows.length || Object.keys(balances).length !== rows.length) return null;
    const fixedQuantity = /^(0|[1-9][0-9]{0,17})\.[0-9]{6}$/;
    const seen = new Set();
    const amounts = [];
    for (const { key, received } of rows) {
        if (!key || seen.has(key) || !Object.hasOwn(balances, key)) return null;
        const value = balances[key];
        if (typeof received !== 'string' || typeof value !== 'string'
            || !fixedQuantity.test(received) || !fixedQuantity.test(value)
            || scaled(value) > scaled(received)) return null;
        seen.add(key);
        amounts.push(value);
    }
    return amounts;
}

export function readSupplierBillDraft(rows) {
    const lines = [];
    const lineAmounts = rows.map(() => null);
    let total = 0n;
    for (const [index, row] of rows.entries()) {
        if (row.quantity === '' && row.unit_price_bdt === '') continue;
        const amount = scaled(row.quantity);
        const limit = scaled(row.available);
        if (amount === null || limit === null || amount <= 0n || amount > limit) {
            return { issue: 'Enter a positive quantity within the available amount, with up to six decimal places.', index, field: 'quantity' };
        }
        const price = scaled(row.unit_price_bdt);
        if (price === null || price <= 0n || price >= 10n ** 18n) {
            return { issue: 'Enter a positive BDT price per stock unit, with up to 12 integer digits and six decimal places.', index, field: 'price' };
        }
        lines.push({ order_line_key: row.order_line_key, quantity: row.quantity, unit_price_bdt: row.unit_price_bdt });
        const lineAmount = amount * price;
        lineAmounts[index] = exactBillAmount(lineAmount);
        total += lineAmount;
    }
    // Each operand carries six decimal places. Preserve all twelve in the sum.
    return { lines, lineAmounts, decimal: lines.length ? exactBillAmount(total) : null };
}
