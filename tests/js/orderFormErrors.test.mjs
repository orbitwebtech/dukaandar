// Orders audit H3: which server errors the order form shows where (resources/js/lib/orderFormErrors.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/orderFormErrors.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { rowErrorMessages, customerStepError, unhandledErrorMessages, SELECT_CUSTOMER } from '../../resources/js/lib/orderFormErrors.js';

// ---------------------------------------------------------------- Fix-1: product rows

test('a stock refusal is shown under ITS row only', () => {
    const errors = { 'items.0.qty': 'Only 1 in stock for Linen Shirt' };
    assert.deepEqual(rowErrorMessages(errors, 0), ['Only 1 in stock for Linen Shirt']);
    assert.deepEqual(rowErrorMessages(errors, 1), []);
});

test('product, quantity, price and discount errors of a row are all shown, in field order', () => {
    const errors = {
        'items.1.line_discount_value': 'The discount must be at least 0.',
        'items.1.unit_price': 'The price must be at least 0.',
        'items.1.qty': 'Only 2 in stock for Kurta',
        'items.1.product_id': 'Kurta has been archived and can\'t be added to an order.',
        'items.1.line_discount_type': 'The discount type is invalid.',
    };
    assert.deepEqual(rowErrorMessages(errors, 1), [
        'Kurta has been archived and can\'t be added to an order.', 'Only 2 in stock for Kurta',
        'The price must be at least 0.', 'The discount type is invalid.', 'The discount must be at least 0.',
    ]);
});

test('a variant error the row already shows (variable product) is not repeated; on other rows it is shown', () => {
    const errors = { 'items.0.variant_id': 'Choose a variant of Silk Saree.', 'items.0.qty': 'Only 1 in stock for Silk Saree (Color: Red)' };
    assert.deepEqual(rowErrorMessages(errors, 0, ['variant_id']), ['Only 1 in stock for Silk Saree (Color: Red)']);
    assert.deepEqual(rowErrorMessages(errors, 0), ['Choose a variant of Silk Saree.', 'Only 1 in stock for Silk Saree (Color: Red)']);
});

test('an empty row does not repeat the product error its picker already shows', () => {
    assert.deepEqual(rowErrorMessages({ 'items.2.product_id': 'The items.2.product_id field is required.' }, 2, ['product_id']), []);
});

test('the same text on two fields of a row is shown once', () => {
    assert.deepEqual(rowErrorMessages({ 'items.0.qty': 'Out of stock: Shirt', 'items.0.product_id': 'Out of stock: Shirt' }, 0), ['Out of stock: Shirt']);
});

test('row helper: array messages, missing errors and unrelated keys are safe', () => {
    assert.deepEqual(rowErrorMessages({ 'items.0.qty': ['First', 'Second'] }, 0), ['First']);
    assert.deepEqual(rowErrorMessages(null, 0), []);
    assert.deepEqual(rowErrorMessages(undefined, 0), []);
    assert.deepEqual(rowErrorMessages({ 'items.10.qty': 'other row', 'items.1.foo': 'not a row field', 'customer_id': 'x' }, 1), []);
});

// ---------------------------------------------------------------- Fix-3: the customer picker

test('no customer chosen and quick-add closed: the picker says what to do', () => {
    const errors = { 'new_customer.name': "Enter the new customer's name.", 'new_customer.whatsapp': "Enter the new customer's WhatsApp number." };
    assert.equal(SELECT_CUSTOMER, 'Select a customer, or add a new customer.');
    assert.equal(customerStepError(errors, { showNewCustomer: false, customerId: null }), SELECT_CUSTOMER);
    assert.equal(customerStepError({ 'new_customer.whatsapp': 'x' }, { showNewCustomer: false, customerId: '' }), SELECT_CUSTOMER);
});

test('the quick-add panel shows its own errors: nothing extra under the picker', () => {
    assert.equal(customerStepError({ 'new_customer.name': 'x' }, { showNewCustomer: true, customerId: null }), null);
});

test('a customer_id error is shown as before; stale quick-add errors after picking a customer are not', () => {
    assert.equal(customerStepError({ customer_id: 'The selected customer is not available in this store.' }, { showNewCustomer: false, customerId: 7 }),
        'The selected customer is not available in this store.');
    assert.equal(customerStepError({ 'new_customer.name': 'x' }, { showNewCustomer: false, customerId: 7 }), null);
    assert.equal(customerStepError({}, { showNewCustomer: false, customerId: null }), null);
    assert.equal(customerStepError(null, { showNewCustomer: false, customerId: null }), null);
});

// ---------------------------------------------------------------- Fix-5: the catch-all list

test('errors the form shows inline are not listed again', () => {
    const errors = {
        customer_id: 'a', 'new_customer.name': 'b', 'new_customer.whatsapp': 'c', order_date: 'd', sales_user_id: 'e', shipping_cost: 'f', coupon_code: 'g',
        discount_value: 'n', // H1: shown under the Order Discount value field
        'items.0.product_id': 'h', 'items.0.variant_id': 'i', 'items.0.qty': 'j', 'items.0.unit_price': 'k', 'items.0.line_discount_type': 'l', 'items.0.line_discount_value': 'm',
    };
    assert.deepEqual(unhandledErrorMessages(errors), []);
});

test('every other error is listed (in order, once each)', () => {
    const errors = {
        items: 'The items field is required.', discount_value: 'The discount value must be at least 0.', discount_type: 'Bad discount type.',
        payment_method: 'Bad payment method.', payment_status: 'Bad payment status.', status: 'Bad status.', notes: 'Notes too long.',
        new_customer: 'The new customer field must be an array.', 'items.0.foo': 'Unknown line field.', something_new: 'Bad payment status.',
    };
    assert.deepEqual(unhandledErrorMessages(errors), [ // H1: discount_value is now shown inline (under its field), not listed here
        'The items field is required.', 'Bad discount type.', 'Bad payment method.', 'Bad payment status.',
        'Bad status.', 'Notes too long.', 'The new customer field must be an array.', 'Unknown line field.',
    ]);
});

test('errors of rows that are no longer on the form are not listed', () => {
    assert.deepEqual(unhandledErrorMessages({ 'items.3.qty': 'Only 1 in stock for Shirt' }), []);
    assert.deepEqual(unhandledErrorMessages({ 'items.0.qty': 'Only 1 in stock for Shirt' }), []);
});

test('catch-all: missing errors and array messages are safe', () => {
    assert.deepEqual(unhandledErrorMessages(null), []);
    assert.deepEqual(unhandledErrorMessages({ status: ['First', 'Second'] }), ['First']);
});
