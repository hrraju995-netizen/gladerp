import { test } from 'node:test';
import assert from 'node:assert/strict';
import { confirmedBillBalances, readSupplierBillDraft } from '../resources/js/supplier-bill-draft.js';

test('matches confirmed balances by receipt line and checks the last decimal at full precision', () => {
    const rows = [{ key: 'a', received: '999999999999999999.999998' }, { key: 'b', received: '1.000000' }];
    const balances = { b: '0.000000', a: rows[0].received };
    assert.deepEqual(confirmedBillBalances(rows, balances), [rows[0].received, '0.000000']);
    assert.equal(confirmedBillBalances(rows, { ...balances, a: '999999999999999999.999999' }), null);
});

test('withholds all balances for missing, duplicate, unexpected or malformed line data', () => {
    const rows = [{ key: 'a', received: '1.000000' }, { key: 'b', received: '2.000000' }];
    for (const balances of [null, [], { a: '1.000000' }, { a: '1.000000', c: '0.000000' },
        { a: 1, b: '0.000000' }, { a: '1.000000', b: '-1.000000' }]) {
        assert.equal(confirmedBillBalances(rows, balances), null);
    }
    assert.equal(confirmedBillBalances([rows[0], rows[0]], { a: '1.000000', b: '0.000000' }), null);
});

const row = (key, quantity, price, available = '1') => ({
    order_line_key: key, quantity, unit_price_bdt: price, available,
});

test('matches the saved allocation fixture to twelve decimal places', () => {
    const draft = readSupplierBillDraft([row('a', '0.600000', '12.340000'), row('b', '0.600001', '0.000001')]);
    assert.equal(draft.decimal, '7.404000600001');
    assert.deepEqual(draft.lineAmounts, ['7.404', '0.000000600001']);
    assert.deepEqual(draft.lines[1], { order_line_key: 'b', quantity: '0.600001', unit_price_bdt: '0.000001' });
});

test('keeps the exact price and quantity beyond floating-point precision', () => {
    assert.equal(readSupplierBillDraft([row('a', '9007199254740993', '1.000001', '9007199254740993')]).decimal,
        '9007208261940247.740993');
});

test('skips unused lines and distinguishes an empty draft', () => {
    const empty = row('a', '', '');
    assert.deepEqual(readSupplierBillDraft([empty]), { lines: [], lineAmounts: [null], decimal: null });
    const draft = readSupplierBillDraft([empty, row('b', '1', '10.005')]);
    assert.equal(draft.decimal, '10.005');
    assert.deepEqual(draft.lineAmounts, [null, '10.005']);
});

test('suppresses partial totals for an incomplete or invalid selected line', () => {
    for (const [invalid, field] of [[row('b', '1', ''), 'price'], [row('b', '', '1'), 'quantity'],
        [row('b', '1.000001', '2'), 'quantity'], [row('b', '1', '1.0000001'), 'price'],
        [row('b', '1', '1000000000000'), 'price']]) {
        const result = readSupplierBillDraft([row('a', '1', '1'), invalid]);
        assert.equal(result.index, 1);
        assert.equal(result.field, field);
        assert.equal(result.decimal, undefined);
        assert.equal(result.lineAmounts, undefined);
        assert.equal(result.lines, undefined);
    }
});
