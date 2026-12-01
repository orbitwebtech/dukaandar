// Orders audit M5: the order status dropdowns (resources/js/lib/orderStatus.js) - which statuses are greyed out, and what
// the confirmation box says a change will do. Node's built-in test runner, no dependencies:  node --test tests/js/orderStatus.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ORDER_STATUSES, statusOptions, statusChangeConfirmation } from '../../resources/js/lib/orderStatus.js';

const disabled = (options) => options.filter((o) => o.disabled).map((o) => o.value);

// ---------------------------------------------------------------- greyed-out statuses

test('every status is listed, in order, with its label', () => {
    assert.deepEqual(ORDER_STATUSES, ['draft', 'confirmed', 'delivered', 'cancelled']);
    assert.deepEqual(statusOptions(['draft', 'confirmed', 'delivered', 'cancelled']).map((o) => [o.value, o.label]),
        [['draft', 'Draft'], ['confirmed', 'Confirmed'], ['delivered', 'Delivered'], ['cancelled', 'Cancelled']]);
});

test('the statuses the server does not allow are greyed out, not hidden', () => {
    assert.deepEqual(disabled(statusOptions(['confirmed', 'delivered', 'cancelled'])), ['draft'], 'a delivered order');
    assert.deepEqual(disabled(statusOptions(['draft', 'confirmed', 'cancelled'])), ['delivered'], 'a cancelled order');
    assert.deepEqual(disabled(statusOptions(['draft', 'confirmed', 'delivered', 'cancelled'])), [], 'a draft or confirmed order');
    assert.equal(statusOptions(['draft', 'confirmed', 'cancelled']).length, 4);
});

test('without a list (a new order) nothing is greyed out', () => {
    assert.deepEqual(disabled(statusOptions(null)), []);
    assert.deepEqual(disabled(statusOptions(undefined)), []);
});

// ---------------------------------------------------------------- the confirmation box

const order = { orderNumber: 'ORD-0007', itemCount: 3, couponCode: '', paymentStatus: 'pending' };

test('title and buttons name the order and both statuses', () => {
    const c = statusChangeConfirmation({ ...order, from: 'confirmed', to: 'delivered' });
    assert.equal(c.title, 'Change order ORD-0007 from Confirmed to Delivered?');
    assert.equal(c.confirmLabel, 'Yes, mark as Delivered');
    assert.equal(c.cancelLabel, 'Keep Confirmed');
});

// M6: a confirmed order's items are reserved for it - reserving, releasing and using the reservation are explained
test('delivering takes the items out of stock - a confirmed order uses its reservation (a draft also starts counting)', () => {
    assert.deepEqual(statusChangeConfirmation({ ...order, from: 'confirmed', to: 'delivered' }).effects,
        ['The 3 items reserved for it will be taken out of stock.']);
    assert.deepEqual(statusChangeConfirmation({ ...order, itemCount: 1, from: 'draft', to: 'delivered' }).effects,
        ['1 item will be taken out of stock.', "It will count in sales and in the customer's totals."]);
});

test('undoing a delivery puts back what the order took and reserves it again', () => {
    assert.deepEqual(statusChangeConfirmation({ ...order, itemCount: 5, takenCount: 3, from: 'delivered', to: 'confirmed' }).effects,
        ['The 3 items it took will be put back into stock and reserved for it again.']);
});

test('cancelling a delivered, paid order with a coupon lists every effect', () => {
    assert.deepEqual(statusChangeConfirmation({ ...order, couponCode: 'PCT10', paymentStatus: 'paid', from: 'delivered', to: 'cancelled' }).effects, [
        'The 3 items it took will be put back into stock.',
        "It will no longer count in sales or in the customer's totals.",
        'Coupon PCT10 will be released, so the customer can use it again.',
        'It is marked Paid: the payment status does not change, so handle any refund separately.',
    ]);
});

test('cancelling a confirmed order releases its reservation; a draft moves nothing', () => {
    assert.deepEqual(statusChangeConfirmation({ ...order, couponCode: 'PCT10', paymentStatus: 'partial', from: 'confirmed', to: 'cancelled' }).effects, [
        'The 3 items reserved for it will be released for other orders.',
        "It will no longer count in sales or in the customer's totals.",
        'Coupon PCT10 will be released, so the customer can use it again.',
        'It is marked Partial: the payment status does not change, so handle any refund separately.',
    ]);
    assert.deepEqual(statusChangeConfirmation({ ...order, from: 'draft', to: 'cancelled' }).effects, ['No stock moves.'], 'a draft was not counted anyway');
});

test('reactivating a cancelled order reserves its items and takes its coupon back, or is refused', () => {
    assert.deepEqual(statusChangeConfirmation({ ...order, couponCode: 'PCT10', from: 'cancelled', to: 'confirmed' }).effects, [
        '3 items will be reserved for it (taken out of stock only when it is delivered). If not enough is available, the change will be refused.',
        "It will count in sales and in the customer's totals.",
        "Coupon PCT10 will be taken back from the customer's unused copies. If none is left, the change will be refused.",
    ]);
    assert.deepEqual(statusChangeConfirmation({ ...order, from: 'cancelled', to: 'draft' }).effects, ['No stock moves.']);
});

test('draft and confirmed: confirming reserves the items, going back to draft releases them', () => {
    assert.deepEqual(statusChangeConfirmation({ ...order, from: 'draft', to: 'confirmed' }).effects, [
        '3 items will be reserved for it (taken out of stock only when it is delivered). If not enough is available, the change will be refused.',
        "It will count in sales and in the customer's totals.",
    ]);
    assert.deepEqual(statusChangeConfirmation({ ...order, from: 'confirmed', to: 'draft' }).effects,
        ['The 3 items reserved for it will be released for other orders.', "It will no longer count in sales or in the customer's totals."]);
});

test('a payment note only when cancelling', () => {
    const effects = statusChangeConfirmation({ ...order, paymentStatus: 'paid', from: 'confirmed', to: 'delivered' }).effects;
    assert.equal(effects.some((e) => e.includes('payment')), false);
});
