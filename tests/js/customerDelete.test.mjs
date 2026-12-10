// Customers audit CU-M5: the customer list's delete confirmation (resources/js/lib/customerDelete.js). The counts come
// from the server (tests/Feature/CustomerDeleteWarningTest.php). Option B (approved 2026-12-07): open orders (draft or
// confirmed) block the delete - the server refuses it with the same message (tests/Feature/CustomerOpenOrdersDeleteTest.php).
//   node --test tests/js/customerDelete.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { deleteCustomerSummary, openOrdersMessage } from '../../resources/js/lib/customerDelete.js';

const row = (over = {}) => ({ id: 7, name: 'Asha Patel', orders_count: 0, open_orders_count: 0, active_coupons_count: 0, ...over });

// the exact messages tests/Feature/CustomerOpenOrdersDeleteTest.php expects from the server
const SERVER_ONE = "Asha Patel can't be deleted because they have 1 open order (draft or confirmed). Deliver, cancel or delete it first: draft and confirmed orders must be resolved before a customer can be deleted.";
const SERVER_THREE = "Asha Patel can't be deleted because they have 3 open orders (draft or confirmed). Deliver, cancel or delete them first: draft and confirmed orders must be resolved before a customer can be deleted.";

test('a customer with nothing attached: what happens, what is kept, no warnings, no restore', () => {
    const s = deleteCustomerSummary(row());
    assert.equal(s.blocked, false);
    assert.equal(s.title, 'Delete Asha Patel?');
    assert.equal(s.effect, 'Asha Patel will be removed from your customer list and can no longer be chosen for new orders.');
    assert.equal(s.kept, 'They have no orders. Their coupon history is kept.');
    assert.deepEqual(s.warnings, []);
    assert.match(s.undo, /can't be restored from the app/);
    assert.match(s.undo, /same WhatsApp number creates a new customer/);
});

test('finished orders are said to be kept, with the right count, and do not block', () => {
    assert.equal(deleteCustomerSummary(row({ orders_count: 1 })).kept, 'Their 1 order, invoices, coupons and stock history are kept and still show their name.');
    assert.equal(deleteCustomerSummary(row({ orders_count: 12 })).kept, 'Their 12 orders, invoices, coupons and stock history are kept and still show their name.');
    assert.equal(deleteCustomerSummary(row({ orders_count: 12 })).blocked, false, 'delivered / cancelled orders alone never block');
    assert.deepEqual(deleteCustomerSummary(row({ orders_count: 12 })).warnings, []);
});

test('open orders block the delete with the server\'s message (option B)', () => {
    const one = deleteCustomerSummary(row({ orders_count: 3, open_orders_count: 1, active_coupons_count: 1 }));
    assert.equal(one.blocked, true);
    assert.equal(one.title, "Asha Patel can't be deleted yet");
    assert.equal(one.blockedMessage, SERVER_ONE);
    assert.deepEqual([one.effect, one.kept, one.undo, one.warnings], ['', '', '', []], 'nothing about deleting is offered');

    const three = deleteCustomerSummary(row({ orders_count: 5, open_orders_count: 3 }));
    assert.equal(three.blocked, true);
    assert.equal(three.blockedMessage, SERVER_THREE);
    assert.equal(openOrdersMessage('Asha Patel', 1), SERVER_ONE);
    assert.equal(openOrdersMessage('Asha Patel', 3), SERVER_THREE);
});

test('active coupons are still warned about when the delete is allowed', () => {
    assert.deepEqual(deleteCustomerSummary(row({ orders_count: 2, active_coupons_count: 1 })).warnings,
        ["1 active coupon issued to them will stay unused: a deleted customer can't be chosen for a new order."]);
    assert.deepEqual(deleteCustomerSummary(row({ active_coupons_count: 3 })).warnings,
        ["3 active coupons issued to them will stay unused: a deleted customer can't be chosen for a new order."]);
});

test('missing or odd counts never break the dialog', () => {
    for (const odd of [{}, { orders_count: null }, { orders_count: '2', open_orders_count: '1' }, { orders_count: -3, active_coupons_count: 'x' }, { open_orders_count: -2 }]) {
        const s = deleteCustomerSummary({ name: 'X', ...odd });
        assert.equal(typeof s.title, 'string');
        assert.ok(Array.isArray(s.warnings));
    }
    assert.equal(deleteCustomerSummary({ name: 'X', orders_count: '2', open_orders_count: '1' }).blocked, true, 'numeric strings are counted');
    assert.equal(deleteCustomerSummary({ name: 'X', open_orders_count: -2 }).blocked, false, 'a negative count is none');
    assert.equal(deleteCustomerSummary(null).title, 'Delete this customer?');
});
