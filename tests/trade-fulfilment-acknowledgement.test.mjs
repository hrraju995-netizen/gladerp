import { test } from 'node:test';
import assert from 'node:assert/strict';
import { draftCorrection, editedPayable, replacementPreview, receiptReplacementOptions, isIndependentFulfilmentReviewer, matchesFulfilmentEditAcknowledgement as matches } from '../resources/js/trade-fulfilment-acknowledgement.js';

// Pure synthetic response checks. No browser, server, environment file, PDO or database.
const lineKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
const secondKey = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
test('receipt choices submit the allocation behind each receipt and reject stale or invalid results', () => {
    const option = { receipt_key: secondKey, allocation_key: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
        received_at: '2026-12-29 12:05:00+06', amount_bdt: '109.250000' };
    const result = { receipt_key: lineKey, eligible: true, required: true, options: [option] };
    const [choice] = receiptReplacementOptions(result, lineKey);
    assert.equal(choice.value, option.allocation_key);
    assert.ok(choice.label.includes(secondKey) && choice.label.includes('BDT 109.25'));
    assert.deepEqual(receiptReplacementOptions({ ...result, options: [] }, lineKey), []);
    assert.throws(() => receiptReplacementOptions(result, secondKey));
    for (const options of [[option, option], [{ ...option, receipt_key: lineKey }], [{ ...option, amount_bdt: null }],
        [{ ...option, allocation_key: 'invalid' }]]) {
        assert.throws(() => receiptReplacementOptions({ ...result, options }, lineKey));
    }
});

test('preview compares only the selected allocation, keeps exact prices and clears on deselection', () => {
    const allocation = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    const other = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    const item = { name: 'Paper', code: 'P1', quantity: '0.5', unit: 'pack', unit_price_bdt: '0.01', amount_bdt: '0.005' };
    const result = { receipt_key: lineKey, eligible: true,
        original: { bill_key: other, charges: null, amount_bdt: '0.005', goods_total_bdt: '9007199254740993.01', items: [item] },
        options: [
            { allocation_key: other, receipt_key: secondKey, amount_bdt: '5.00', goods_total_bdt: '9007199254740998.00',
                change_bdt: '4.99', projected_payable_bdt: null, items: [{ ...item, name: 'Ink', quantity: '1', unit_price_bdt: '5.00', amount_bdt: '5' }] },
            { allocation_key: allocation, receipt_key: secondKey, amount_bdt: '0.001', goods_total_bdt: '9007199254740993.00',
                change_bdt: '-0.01', projected_payable_bdt: null, items: [{ ...item, quantity: '0.1', amount_bdt: '0.001' }] },
        ] };
    const comparison = replacementPreview(result, lineKey, allocation);
    assert.deepEqual(comparison.amounts, []);
    assert.match(comparison.note, /not yet determined/);
    assert.deepEqual(comparison.rows[0], ['Current', 'Paper (P1)', '0.5 pack', '0.01', '0.005']);
    assert.deepEqual(comparison.rows[1], ['Replacement', 'Paper (P1)', '0.1 pack', '0.01', '0.001']);
    assert.match(comparison.totals, /9007199254740993\.01 → After 9007199254740993\.00 · Change -0\.01/);
    assert.match(replacementPreview(result, lineKey, other).totals, /Change \+4\.99/);
    assert.equal(replacementPreview(result, lineKey, ''), null);
    assert.throws(() => replacementPreview(result, secondKey, allocation));
    assert.throws(() => replacementPreview(result, lineKey, lineKey));
    result.original.items = [];
    assert.throws(() => replacementPreview(result, lineKey, allocation));
});

test('payable comparison displays fixed charges, signed AIT, and only verified estimates', () => {
    const allocation = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    const items = [{ name: 'Ink', code: 'P2', unit: 'pack', quantity: '2', unit_price_bdt: '50.00', amount_bdt: '100.00' }];
    const charges = { discount_bdt: '10.00', vat_tax_bdt: '5.00', ait_sign: 'deduct', ait_bdt: '2.00',
        freight_bdt: '4.00', other_charges_bdt: '1.00', payable_bdt: '98.00' };
    const option = { allocation_key: allocation, receipt_key: secondKey, amount_bdt: '120.00', goods_total_bdt: '120.00',
        projected_payable_bdt: '118.00', change_bdt: '20.00', items: [{ ...items[0], unit_price_bdt: '60.00', amount_bdt: '120.00' }] };
    const result = { receipt_key: lineKey, eligible: true, original: { bill_key: lineKey, charges, items,
        amount_bdt: '100.00', goods_total_bdt: '100.00' }, options: [option] };
    const compare = () => replacementPreview(result, lineKey, allocation);
    assert.deepEqual(compare().amounts, [
        ['Goods subtotal', '100.00', '120.00'], ['Discount', '−10.00', '−10.00'], ['VAT / Tax', '+5.00', '+5.00'],
        ['Advance income tax (AIT)', '−2.00', '−2.00'], ['Freight', '+4.00', '+4.00'],
        ['Other charges', '+1.00', '+1.00'], ['Final payable', '98.00', '118.00'],
    ]);
    assert.match(compare().note, /\+20\.00/);
    charges.ait_sign = 'add';
    charges.payable_bdt = '102.00';
    option.projected_payable_bdt = '122.00';
    assert.equal(compare().amounts[3][1], '+2.00');
    option.projected_payable_bdt = null;
    assert.deepEqual(compare().amounts.at(-1), ['Final payable', '102.00', 'Needs review']);
    assert.match(compare().note, /cannot use/);
    charges.ait_sign = 'none';
    assert.throws(compare);
    result.original.charges = null;
    option.projected_payable_bdt = '122.00';
    assert.throws(compare);
});

test('editing charges changes only the projected payable and compares against the saved settlement', () => {
    const charges = Object.freeze({ discount_bdt: '10.00', vat_tax_bdt: '5.00', freight_bdt: '4.00',
        other_charges_bdt: '1.00', ait_sign: 'deduct', ait_bdt: '2.00', payable_bdt: '98.00' });
    const before = { goods_total_bdt: '100.00', charges };
    const after = { goods_total_bdt: '120.00' };
    const fields = { discount_bdt: '20', vat_tax_bdt: '7.5', freight_bdt: '1.01',
        other_charges_bdt: '0.19', ait_sign: 'deduct', ait_bdt: '3.20' };
    const calculate = (changes) => editedPayable(before, after, { ...fields, ...changes });
    assert.deepEqual(calculate().amounts, [
        ['Goods subtotal', '100.00', '120.00'], ['Discount', '−10.00', '−20.00'], ['VAT / Tax', '+5.00', '+7.50'],
        ['Advance income tax (AIT)', '−2.00', '−3.20'], ['Freight', '+4.00', '+1.01'],
        ['Other charges', '+1.00', '+0.19'], ['Final payable', '98.00', '105.50'],
    ]);
    assert.match(calculate().note, /\+7\.50/);
    assert.equal(calculate({ ait_sign: 'add' }).amounts.at(-1)[2], '111.90');
    assert.equal(calculate({ ait_sign: 'none', ait_bdt: '0' }).amounts.at(-1)[2], '108.70');
    assert.match(calculate({ discount_bdt: '30' }).note, /-2\.50/);
    assert.match(calculate({ discount_bdt: '27.50' }).note, / 0\.00/);
    const pending = editedPayable({ ...before, charges: null }, after, fields);
    assert.deepEqual(pending.amounts.at(-1), ['Final payable', '—', '105.50']);
    assert.match(pending.note, /not yet determined/);
    assert.equal(editedPayable(before, { goods_total_bdt: '9007199254740993.01' }, fields).amounts.at(-1)[2], '9007199254740978.51');
});

test('invalid charge edits clear the estimate without losing the current payable', () => {
    const before = { goods_total_bdt: '100.00', charges: { payable_bdt: '100.00' } };
    const fields = { discount_bdt: '0', vat_tax_bdt: '0', freight_bdt: '0', other_charges_bdt: '0', ait_sign: 'none', ait_bdt: '0' };
    for (const edit of [{ discount_bdt: '100' }, { vat_tax_bdt: '-1' }, { freight_bdt: '3.001' },
        { other_charges_bdt: '' }, { vat_tax_bdt: '1e2' }, { ait_sign: 'add' }, { ait_bdt: '1' },
        { ait_sign: 'deduct', ait_bdt: '100' }, { ait_sign: 'invalid' }, { freight_bdt: '9'.repeat(34) }]) {
        const view = editedPayable(before, before, { ...fields, ...edit });
        assert.deepEqual(view.amounts.at(-1), ['Final payable', '100.00', '—']);
        assert.doesNotMatch(view.note, /Payable change/);
    }
    assert.equal(editedPayable(before, before, { ...fields, discount_bdt: '99.99' }).amounts.at(-1)[2], '0.01');
});

test('draft charges require a matching corrected invoice and explicit freight treatment', () => {
    const before = { bill_key: lineKey, goods_total_bdt: '100.00', charges: null };
    const after = { goods_total_bdt: '120.00' };
    const fields = { discount_bdt: '20', vat_tax_bdt: '7.5', freight_bdt: '1.01',
        other_charges_bdt: '0.19', ait_sign: 'deduct', ait_bdt: '3.20' };
    const payload = draftCorrection(before, after, fields, '108.70', 'gross_document', 'expense_or_income');
    assert.deepEqual(payload, { ...fields, bill_key: lineKey, goods_subtotal_bdt: '120.00', printed_total_bdt: '108.70',
        printed_total_basis: 'gross_document', freight_treatment: 'expense_or_income' });
    assert.equal(draftCorrection(before, after, fields, '105.50', 'net_settlement', 'capitalize_inventory').printed_total_bdt, '105.50');
    assert.throws(() => draftCorrection(before, after, fields, '108.70', 'net_settlement', 'expense_or_income'));
    assert.throws(() => draftCorrection(before, after, fields, '105.50', 'net_settlement', 'none'));
    assert.throws(() => draftCorrection(before, after, { ...fields, discount_bdt: '120' }, '105.50', 'net_settlement', 'expense_or_income'));
    assert.equal(draftCorrection(before, after, { ...fields, freight_bdt: '0' }, '104.49', 'net_settlement', '').freight_treatment, 'none');
});

const original = (kind = 'purchase') => ({
    draft_key: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', order_key: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
    order_kind: kind, warehouse_id: '9007199254740993', creator_id: '7', last_editor_id: '7',
    order_version: 4, version: 2, lines: [{ order_line_key: lineKey, product_id: '9007199254740995', quantity: '1.000000' }],
});
const request = (quantity = '2') => [{ order_line_key: lineKey, quantity }];

test('only a distinct reviewer with exact string identities can approve a submitted document', () => {
    const document = { state: 'submitted', creator_id: '9007199254740992', last_editor_id: '11', submitted_by: '12' };
    const reviewer = '9007199254740993';
    assert.equal(isIndependentFulfilmentReviewer(reviewer, document), true);
    for (const id of [document.creator_id, document.last_editor_id, document.submitted_by, '', 13]) {
        assert.equal(isIndependentFulfilmentReviewer(id, document), false);
    }
    for (const override of [{ state: 'draft' }, { state: 'approved' }, { submitted_by: null }, { last_editor_id: 11 }]) {
        assert.equal(isIndependentFulfilmentReviewer(reviewer, { ...document, ...override }), false);
    }
});

test('both document kinds accept exact changed quantities at the next version without mutating input', () => {
    for (const kind of ['purchase', 'sales']) {
        const before = original(kind);
        const submitted = request('999999999999999999.123456');
        const saved = { ...before, version: 3, last_editor_id: '8', lines: [{ ...before.lines[0], quantity: submitted[0].quantity }] };
        const snapshot = JSON.stringify({ before, submitted, saved });
        assert.equal(matches(saved, before, submitted), true);
        assert.equal(JSON.stringify({ before, submitted, saved }), snapshot);
    }
});

test('equivalent decimal strings accept only a no-op acknowledgement with unchanged editor and version', () => {
    const before = original();
    assert.equal(matches(before, before, request('1')), true);
    assert.equal(matches({ ...before, version: 3 }, before, request('1.0')), false);
    assert.equal(matches({ ...before, last_editor_id: '8' }, before, request('1.000000')), false);
});

test('stale, jumped, same-version changed and different-quantity responses are rejected', () => {
    const before = original();
    const saved = { ...before, version: 3, lines: [{ ...before.lines[0], quantity: '2.000000' }] };
    for (const version of [1, 2, 4, '3']) assert.equal(matches({ ...saved, version }, before, request()), false);
    assert.equal(matches({ ...saved, lines: before.lines }, before, request()), false);
    assert.equal(matches({ ...saved, lines: [{ ...before.lines[0], quantity: '2.000001' }] }, before, request()), false);
});

test('order, warehouse, creator, line and product identities cannot change silently', () => {
    const before = original();
    const saved = { ...before, version: 3, lines: [{ ...before.lines[0], quantity: '2.000000' }] };
    for (const [field, value] of [['draft_key', secondKey], ['order_key', secondKey], ['order_kind', 'sales'],
        ['warehouse_id', '9007199254740994'], ['creator_id', '8'], ['order_version', 5]]) {
        assert.equal(matches({ ...saved, [field]: value }, before, request()), false);
    }
    assert.equal(matches({ ...saved, lines: [{ ...saved.lines[0], product_id: '9007199254740996' }] }, before, request()), false);
    assert.equal(matches({ ...saved, lines: [{ ...saved.lines[0], order_line_key: secondKey }] }, before, request()), false);
});

test('adding, removing and reordering lines must match the submitted sequence', () => {
    const before = original();
    const added = { order_line_key: secondKey, product_id: '12', quantity: '0.000001' };
    const saved = { ...before, version: 3, lines: [...before.lines, added] };
    const submitted = [...request('1'), { order_line_key: secondKey, quantity: '0.000001' }];
    assert.equal(matches(saved, before, submitted), true);
    assert.equal(matches({ ...saved, lines: [...saved.lines].reverse() }, before, submitted), false);
    assert.equal(matches(saved, before, request('1')), false);
    assert.equal(matches({ ...saved, lines: [added] }, before, [submitted[1]]), true);
});

test('invalid quantities, duplicate keys and version overflow fail closed', () => {
    const before = original();
    for (const quantity of ['0', '-1', '1e3', '01', '1.1234567', '1000000000000000000', 2, null]) {
        assert.equal(matches(before, before, request(quantity)), false);
    }
    assert.equal(matches(before, before, [...request('1'), ...request('1')]), false);
    assert.equal(matches(before, before, []), false);
    assert.equal(matches(null, before, request()), false);
    const maximum = { ...before, version: 2147483647 };
    assert.equal(matches(maximum, maximum, request('1')), true);
    assert.equal(matches({ ...maximum, version: 2147483648 }, maximum, request()), false);
});
