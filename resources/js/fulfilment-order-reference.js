function quantityUnits(value) {
    if (typeof value !== 'string' || !/^(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/.test(value)) return null;
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole + fraction.padEnd(6, '0'));
}

// The caller supplies the loaded, validated Order. This checks one draft against ordered quantities.
export function reviewFulfilmentOrderLines(order, draft) {
    if (String(order.workflow.version) !== draft.order_version) {
        return { issue: 'The draft references a different Order version. Reload the Order and check the draft version.' };
    }
    const byKey = new Map(order.lines.map((line) => [line.line_key, line]));
    const rows = [];
    for (const [index, line] of draft.lines.entries()) {
        const ordered = byKey.get(line.order_line_key);
        if (!ordered) return { issue: `Row ${index + 1}: choose a line from the loaded Order.` };
        const requested = quantityUnits(line.quantity);
        const limit = quantityUnits(ordered.quantity);
        if (requested === null || limit === null || requested <= 0n || requested > limit) {
            return { issue: `Row ${index + 1}: enter a positive quantity up to the ordered quantity of ${ordered.quantity}.` };
        }
        rows.push([ordered.product_id, line.order_line_key, ordered.quantity, line.quantity]);
    }
    return { rows };
}
