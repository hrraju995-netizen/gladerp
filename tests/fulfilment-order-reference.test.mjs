import { test } from 'node:test';
import assert from 'node:assert/strict';
import { reviewFulfilmentOrderLines } from '../resources/js/fulfilment-order-reference.js';

const order = { workflow: { version: 3 }, lines: [
    { line_key: 'a', product_id: '7', quantity: '9007199254740993.000001' },
    { line_key: 'b', product_id: '7', quantity: '0.000002' },
] };
const draft = (key, quantity) => ({ order_version: '3', lines: [{ order_line_key: key, quantity }] });

test('matches the specific Order line even when two lines share a product', () => {
    assert.deepEqual(reviewFulfilmentOrderLines(order, draft('b', '0.000001')).rows,
        [['7', 'b', '0.000002', '0.000001']]);
    assert.ok(reviewFulfilmentOrderLines(order, draft('b', '0.000003')).issue);
});

test('allows the exact ordered quantity and rejects one millionth above it', () => {
    assert.ok(reviewFulfilmentOrderLines(order, draft('a', '9007199254740993.000001')).rows);
    assert.ok(reviewFulfilmentOrderLines(order, draft('a', '9007199254740993.000002')).issue);
});

test('rejects an unknown line or a different Order revision', () => {
    assert.ok(reviewFulfilmentOrderLines(order, draft('c', '1')).issue);
    assert.ok(reviewFulfilmentOrderLines(order, { ...draft('a', '1'), order_version: '2' }).issue);
});
