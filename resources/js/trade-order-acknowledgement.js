// Checks a validated response against the original operation; not proof of commit or authorization.
const content = (document) => JSON.stringify({
    party_id: document.party_id, warehouse_id: document.warehouse_id,
    lines: document.lines.map((line) => {
        const [integer, fraction = ''] = line.quantity.split('.');
        return [line.line_key, line.product_id, `${integer}.${fraction.padEnd(6, '0')}`];
    }),
});

// Replay may return a later revision. Require an explicit reload rather than presenting it as a new draft save.
export const classifyTradeOrderCreation = (response, submitted) => {
    const actual = response?.data;
    if (!actual?.workflow || !submitted || actual.kind !== submitted.kind || actual.order_key !== submitted.order_key
        || typeof response.replayed !== 'boolean') return null;
    if (response.replayed) return response.status === 200 ? 'reconcile' : null;
    const workflow = actual.workflow;
    return response.status === 201 && workflow.state === 'draft' && workflow.version === 1
        && workflow.creator_id === workflow.last_editor_id && workflow.submitted_by === null && workflow.approved_by === null
        && content(actual) === content(submitted) ? 'created' : null;
};

export const matchesTradeOrderAcknowledgement = (actual, before, action, submitted) => {
    if (!actual || !before || !actual.workflow || !before.workflow || !['edit', 'submit', 'approve', 'return'].includes(action)) return false;
    const previous = before.workflow;
    const next = actual.workflow;
    if (actual.kind !== before.kind || actual.order_key !== before.order_key || next.creator_id !== previous.creator_id) return false;
    const expectedContent = action === 'edit' ? submitted : before;
    if (content(actual) !== content(expectedContent)) return false;
    const changed = action !== 'edit' || content(before) !== content(submitted);
    const expectedVersion = previous.version + (changed ? 1 : 0);
    if (!Number.isInteger(previous.version) || previous.version < 1 || expectedVersion > 2147483647 || next.version !== expectedVersion) return false;
    if (action === 'edit') {
        return previous.state === 'draft' && next.state === 'draft' && next.submitted_by === null && next.approved_by === null
            && (changed || next.last_editor_id === previous.last_editor_id);
    }
    if (next.last_editor_id !== previous.last_editor_id) return false;
    if (action === 'submit') return previous.state === 'draft' && next.state === 'submitted' && next.submitted_by !== null && next.approved_by === null;
    if (action === 'return') return previous.state === 'submitted' && next.state === 'draft' && next.submitted_by === null && next.approved_by === null;
    return previous.state === 'submitted' && next.state === 'approved' && next.submitted_by === previous.submitted_by
        && next.approved_by !== null && ![next.creator_id, next.last_editor_id, next.submitted_by].includes(next.approved_by);
};
