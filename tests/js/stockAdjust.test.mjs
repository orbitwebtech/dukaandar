// P2: Adjust Stock form + Stock History helpers (resources/js/lib/stockAdjust.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/stockAdjust.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    MAX_QUANTITY, reasonOptions, reasonAfterDirectionChange, parseQuantity, stockAfter, validateAdjustment,
    movementTypeLabel, formatChange, movementActor, movementReference,
} from '../../resources/js/lib/stockAdjust.js';

// The server's list (StockAdjustmentReasons::forForm, presets C6)
const REASONS = {
    increase: [['received_without_bill', 'Received without purchase bill'], ['found_in_count', 'Found during stock count'], ['customer_return', 'Returned by customer'], ['count_correction', 'Stock count correction'], ['other', 'Other']].map(([value, label]) => ({ value, label })),
    decrease: [['damaged', 'Damaged'], ['expired', 'Expired'], ['lost_or_stolen', 'Lost or stolen'], ['used_internally', 'Used internally / sample'], ['returned_to_supplier', 'Returned to supplier'], ['count_correction', 'Stock count correction'], ['other', 'Other']].map(([value, label]) => ({ value, label })),
};
const ok = { current: 10, direction: 'increase', quantity: '3', reason: 'found_in_count', note: '' };

test('reason options follow the direction', () => {
    assert.equal(reasonOptions(REASONS, 'increase').length, 5);
    assert.equal(reasonOptions(REASONS, 'decrease').length, 7);
    assert.deepEqual(reasonOptions(REASONS, 'sideways'), []);
    assert.deepEqual(reasonOptions(undefined, 'increase'), []);
});

test('switching direction keeps only a reason that exists for the new direction', () => {
    assert.equal(reasonAfterDirectionChange(REASONS, 'decrease', 'count_correction'), 'count_correction');
    assert.equal(reasonAfterDirectionChange(REASONS, 'decrease', 'other'), 'other');
    assert.equal(reasonAfterDirectionChange(REASONS, 'decrease', 'customer_return'), '');
    assert.equal(reasonAfterDirectionChange(REASONS, 'increase', 'damaged'), '');
});

test('quantity: whole numbers from 1 to 1,000,000 only', () => {
    assert.equal(parseQuantity('5'), 5);
    assert.equal(parseQuantity(' 12 '), 12);
    assert.equal(parseQuantity(String(MAX_QUANTITY)), MAX_QUANTITY);
    for (const bad of ['', '0', '-1', '1.5', '1e3', 'abc', '1000001', null, undefined]) assert.equal(parseQuantity(bad), null, String(bad));
});

test('the preview adds or removes exactly the quantity (negative stock included)', () => {
    assert.equal(stockAfter(10, 'increase', '5'), 15);
    assert.equal(stockAfter(10, 'decrease', '10'), 0);
    assert.equal(stockAfter(-4, 'increase', '6'), 2);
    assert.equal(stockAfter(10, 'increase', ''), null);
});

test('a valid adjustment has no errors', () => {
    assert.deepEqual(validateAdjustment(ok, REASONS), {});
    assert.deepEqual(validateAdjustment({ ...ok, direction: 'decrease', quantity: '10', reason: 'damaged' }, REASONS), {});
});

test('D6: a decrease larger than the stock is refused, also from zero or negative stock', () => {
    assert.equal(validateAdjustment({ ...ok, direction: 'decrease', quantity: '11', reason: 'damaged' }, REASONS).quantity, "Only 10 in stock - you can't remove 11.");
    assert.equal(validateAdjustment({ ...ok, current: 0, direction: 'decrease', quantity: '1', reason: 'damaged' }, REASONS).quantity, 'There is no stock to remove (current stock: 0).');
    assert.equal(validateAdjustment({ ...ok, current: -4, direction: 'decrease', quantity: '1', reason: 'damaged' }, REASONS).quantity, 'There is no stock to remove (current stock: -4).');
    assert.deepEqual(validateAdjustment({ ...ok, current: -4, direction: 'increase', quantity: '1' }, REASONS), {}, 'an increase is always allowed');
});

test('quantity, direction and reason are required; the reason must belong to the direction', () => {
    assert.ok(validateAdjustment({ ...ok, quantity: '' }, REASONS).quantity);
    assert.ok(validateAdjustment({ ...ok, quantity: '0' }, REASONS).quantity);
    assert.ok(validateAdjustment({ ...ok, direction: '' }, REASONS).direction);
    assert.equal(validateAdjustment({ ...ok, reason: '' }, REASONS).reason, 'Choose a reason.');
    assert.equal(validateAdjustment({ ...ok, reason: 'damaged' }, REASONS).reason, 'Choose a reason from the list.');
});

test('D7: Other needs a note; notes are at most 500 characters', () => {
    assert.equal(validateAdjustment({ ...ok, reason: 'other' }, REASONS).note, 'Add a note when the reason is Other.');
    assert.ok(validateAdjustment({ ...ok, reason: 'other', note: '   ' }, REASONS).note);
    assert.deepEqual(validateAdjustment({ ...ok, reason: 'other', note: 'Sample for the photo shoot' }, REASONS), {});
    assert.ok(validateAdjustment({ ...ok, note: 'x'.repeat(501) }, REASONS).note);
    assert.deepEqual(validateAdjustment({ ...ok, note: 'x'.repeat(500) }, REASONS), {});
});

test('history: type names, signed changes and the actor', () => {
    assert.equal(movementTypeLabel('manual_decrease'), 'Stock removed');
    assert.equal(movementTypeLabel('opening_balance'), 'Opening balance');
    assert.equal(movementTypeLabel('something_new'), 'something_new');
    assert.equal(formatChange(5), '+5');
    assert.equal(formatChange(-3), '−3');
    assert.equal(movementActor({ user_name: 'Asha' }), 'Asha');
    assert.equal(movementActor({ user_name: null }), 'System');
});

test('history: order links only with orders.read (G4), purchase links only with purchases.read, deleted ones as text', () => {
    const path = (p) => `/store/s${p}`;
    assert.deepEqual(movementReference({ type: 'sale', order_id: 7, reference_label: 'ORD-0007' }, { path, canReadOrders: true }), { text: 'ORD-0007', href: '/store/s/orders/7' });
    // G4 (D-G4-6): without orders.read the order number stays, without a link - and no link is the default
    assert.deepEqual(movementReference({ type: 'sale', order_id: 7, reference_label: 'ORD-0007' }, { path, canReadOrders: false }), { text: 'ORD-0007', href: null });
    assert.deepEqual(movementReference({ type: 'order_edit', order_id: 8, reference_label: 'ORD-0008' }, { path }), { text: 'ORD-0008', href: null });
    assert.deepEqual(movementReference({ type: 'sale', order_id: 7, reference_label: 'ORD-0007' }, { path, canReadPurchases: true }), { text: 'ORD-0007', href: null });
    assert.deepEqual(movementReference({ type: 'purchase', purchase_id: 3, reference_label: 'Purchase #3' }, { path }), { text: 'Purchase #3', href: null });
    assert.deepEqual(movementReference({ type: 'purchase', purchase_id: 3, reference_label: 'Purchase #3' }, { path, canReadPurchases: true }), { text: 'Purchase #3', href: '/store/s/purchases/3' });
    assert.deepEqual(movementReference({ type: 'sale_reversal', order_id: null, reference_label: 'ORD-0009' }), { text: 'ORD-0009 (order deleted)', href: null });
    assert.deepEqual(movementReference({ type: 'purchase_edit', purchase_id: null, reference_label: 'Purchase #4' }), { text: 'Purchase #4 (bill deleted)', href: null });
    assert.deepEqual(movementReference({ type: 'import', reference_label: 'CSV import' }), { text: 'CSV import', href: null });
    assert.equal(movementReference({ type: 'manual_increase', reference_label: null }), null);
});
