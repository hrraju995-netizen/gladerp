import { test } from 'node:test';
import assert from 'node:assert/strict';
import { classifyTradeOrderCreation as creation, matchesTradeOrderAcknowledgement as matches } from '../resources/js/trade-order-acknowledgement.js';

// Synthetic, prevalidated response objects only. No browser, environment files or server.
const original = (kind = 'purchase') => ({ kind, order_key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
    party_id: '9007199254740993', warehouse_id: '2',
    lines: [{ line_key: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', product_id: '3', quantity: '1.000000' }],
    workflow: { state: 'draft', version: 1, creator_id: '7', last_editor_id: '7', submitted_by: null, approved_by: null },
});
const state = (before, changes) => ({ ...before, workflow: { ...before.workflow, ...changes } });

test('fresh creation requires HTTP 201, explicit non-replay and the original draft contents', () => {
    for (const kind of ['purchase', 'sales']) {
        const draft = original(kind);
        const submitted = { ...draft, lines: [{ ...draft.lines[0], quantity: '1' }] };
        const response = { data: draft, status: 201, replayed: false };
        assert.equal(creation(response, submitted), 'created');
        for (const replayed of [undefined, null, 0, 'false']) assert.equal(creation({ ...response, replayed }, submitted), null);
        assert.equal(creation({ ...response, status: 200 }, submitted), null);
        for (const data of [{ ...draft, party_id: '8' }, { ...draft, warehouse_id: '8' },
            { ...draft, lines: [{ ...draft.lines[0], quantity: '2' }] }, state(draft, { version: 2 }),
            state(draft, { last_editor_id: '8' }), state(draft, { state: 'submitted', submitted_by: '8' })]) {
            assert.equal(creation({ ...response, data }, submitted), null);
        }
    }
});

test('replayed creation requires explicit reconciliation even if the document has advanced', () => {
    const draft = original();
    const advanced = state({ ...draft, lines: [{ ...draft.lines[0], quantity: '2' }] },
        { state: 'submitted', version: 3, last_editor_id: '8', submitted_by: '8' });
    for (const data of [draft, advanced]) assert.equal(creation({ data, status: 200, replayed: true }, draft), 'reconcile');
    assert.equal(creation({ data: advanced, status: 201, replayed: true }, draft), null);
    assert.equal(creation({ data: { ...advanced, kind: 'sales' }, status: 200, replayed: true }, draft), null);
    assert.equal(creation({ data: { ...advanced, order_key: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc' }, status: 200, replayed: true }, draft), null);
});

test('submit, independent approval and return require the exact transition for both order kinds', () => {
    for (const kind of ['purchase', 'sales']) {
        const draft = original(kind);
        const submitted = state(draft, { state: 'submitted', version: 2, submitted_by: '8' });
        const approved = state(submitted, { state: 'approved', version: 3, approved_by: '9' });
        const returned = state(submitted, { state: 'draft', version: 3, submitted_by: null });
        assert.equal(matches(submitted, draft, 'submit', draft), true);
        assert.equal(matches(approved, submitted, 'approve', submitted), true);
        assert.equal(matches(returned, submitted, 'return', submitted), true);
        assert.equal(matches(draft, draft, 'submit', draft), false);
        assert.equal(matches(returned, approved, 'return', approved), false);
        assert.equal(matches(approved, submitted, 'return', submitted), false);
    }
});

test('edit accepts normalized decimals but requires the returned contents and exact version', () => {
    const before = original();
    const equivalent = { ...before, lines: [{ ...before.lines[0], quantity: '1' }] };
    assert.equal(matches(before, before, 'edit', equivalent), true);
    const changed = { ...before, lines: [{ ...before.lines[0], quantity: '999999999999999999.123456' }] };
    const saved = state(changed, { version: 2, last_editor_id: '8' });
    assert.equal(matches(saved, before, 'edit', changed), true);
    assert.equal(matches(before, before, 'edit', changed), false);
    assert.equal(matches(state(saved, { version: 3 }), before, 'edit', changed), false);
    assert.equal(matches({ ...saved, warehouse_id: '4' }, before, 'edit', changed), false);
});

test('transition acknowledgements preserve content and prevent self-approval claims', () => {
    const submitted = state(original(), { state: 'submitted', version: 2, submitted_by: '8' });
    const approved = state(submitted, { state: 'approved', version: 3, approved_by: '9' });
    for (const actor of ['7', '8', null]) assert.equal(matches(state(approved, { approved_by: actor }), submitted, 'approve', submitted), false);
    assert.equal(matches(state(approved, { last_editor_id: '9' }), submitted, 'approve', submitted), false);
    assert.equal(matches(state(approved, { submitted_by: '9' }), submitted, 'approve', submitted), false);
    assert.equal(matches({ ...approved, party_id: '9007199254740994' }, submitted, 'approve', submitted), false);
    assert.equal(matches({ ...approved, kind: 'sales' }, submitted, 'approve', submitted), false);
    assert.equal(matches({ ...approved, lines: [{ ...approved.lines[0], quantity: '2' }] }, submitted, 'approve', submitted), false);
});

test('version overflow and unsupported actions are not acknowledged', () => {
    const before = state(original(), { version: 2147483647 });
    assert.equal(matches(before, before, 'edit', before), true);
    assert.equal(matches(state(before, { state: 'submitted', version: 2147483648, submitted_by: '8' }), before, 'submit', before), false);
    assert.equal(matches(before, before, 'delete', before), false);
});
