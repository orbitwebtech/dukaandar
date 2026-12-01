// Orders N2: while a coupon is on the order, the order discount IS that coupon's discount (resources/js/lib/couponDiscount.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/couponDiscount.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalizeCode, initialCouponDiscount, discountForCouponCode, isCouponDiscountLocked } from '../../resources/js/lib/couponDiscount.js';
import { orderTotals } from '../../resources/js/lib/orderTotals.js';

const PCT10 = { code: 'PCT10', type: 'percent', value: '10.00' };
const NONE = { discount_type: 'flat', discount_value: 0 };

test('normalizeCode: trimmed and upper case, like the server reads a code', () => {
    assert.equal(normalizeCode(' pct10 '), 'PCT10');
    assert.equal(normalizeCode(null), '');
    assert.equal(normalizeCode(undefined), '');
});

test('initialCouponDiscount: an edited order with a coupon starts with that coupon in charge of the discount', () => {
    assert.deepEqual(initialCouponDiscount({ coupon_code: 'pct10', discount_type: 'percent', discount_value: '10.00' }), PCT10);
    assert.deepEqual(initialCouponDiscount({ coupon_code: 'FLAT50', discount_type: 'flat', discount_value: '50.00' }), { code: 'FLAT50', type: 'flat', value: '50.00' });
    assert.equal(initialCouponDiscount({ coupon_code: null, discount_type: 'percent', discount_value: '5.00' }), null, 'a manual discount is not a coupon');
    assert.equal(initialCouponDiscount(undefined), null, 'a new order');
    assert.equal(initialCouponDiscount({ coupon_code: '' }), null);
});

test('removing the coupon code removes its discount (cleared, edited, or replaced by another code)', () => {
    assert.deepEqual(discountForCouponCode('', 'PCT10', PCT10), NONE);
    assert.deepEqual(discountForCouponCode('  ', 'PCT10', PCT10), NONE, 'spaces only = no code (the server trims it)');
    assert.deepEqual(discountForCouponCode('PCT1', 'PCT10', PCT10), NONE, 'one character deleted');
    assert.deepEqual(discountForCouponCode('FLAT50', 'PCT10', PCT10), NONE, 'another code typed over it (Apply sets the new one)');
});

test('typing the same code again restores its discount (any case, surrounding spaces)', () => {
    assert.deepEqual(discountForCouponCode('PCT10', 'PCT1', PCT10), { discount_type: 'percent', discount_value: '10.00' });
    assert.deepEqual(discountForCouponCode('pct10 ', '', PCT10), { discount_type: 'percent', discount_value: '10.00' });
});

test('a discount the user entered after removing the coupon is never touched by further typing in the code field', () => {
    assert.equal(discountForCouponCode('P', '', PCT10), null);
    assert.equal(discountForCouponCode('PC', 'P', PCT10), null);
    assert.equal(discountForCouponCode('XYZ', 'XY', PCT10), null);
    assert.equal(discountForCouponCode('', 'XYZ', PCT10), null, 'clearing a code that was never applied');
});

test('without a coupon in charge, the code field never changes the discount (manual discounts, codes not applied)', () => {
    for (const [code, prev] of [['', ''], ['PCT10', 'PCT1'], ['', 'PCT10'], ['FLAT50', '']]) {
        assert.equal(discountForCouponCode(code, prev, null), null, JSON.stringify([code, prev]));
    }
});

test('the discount fields are locked exactly while the code is the coupon in charge', () => {
    assert.equal(isCouponDiscountLocked('PCT10', PCT10), true);
    assert.equal(isCouponDiscountLocked(' pct10', PCT10), true);
    assert.equal(isCouponDiscountLocked('', PCT10), false);
    assert.equal(isCouponDiscountLocked('PCT1', PCT10), false);
    assert.equal(isCouponDiscountLocked('PCT10', null), false);
    assert.equal(isCouponDiscountLocked('', null), false);
});

// ------------------------------------------------------------------ the form's wiring, step by step
// What Form.jsx does: the coupon code field's onChange applies discountForCouponCode (with the code as it was), and a
// successful Apply puts the coupon's discount in the fields and makes it the coupon in charge.
function form(order) {
    const state = {
        couponDiscount: initialCouponDiscount(order),
        data: { coupon_code: order?.coupon_code || '', discount_type: order?.discount_type || 'flat', discount_value: order?.discount_value || 0 },
    };
    return {
        state,
        type(code) {
            const discount = discountForCouponCode(code, state.data.coupon_code, state.couponDiscount);
            state.data = { ...state.data, coupon_code: code, ...(discount || {}) };
        },
        applied(json) { // the Apply button's valid answer
            state.data = { ...state.data, discount_type: json.discount_type, discount_value: json.discount_value };
            state.couponDiscount = { code: normalizeCode(state.data.coupon_code), type: json.discount_type, value: json.discount_value };
        },
        manual(type, value) {
            assert.equal(this.locked(), false, 'manual discount fields are editable');
            state.data = { ...state.data, discount_type: type, discount_value: value };
        },
        locked() { return isCouponDiscountLocked(state.data.coupon_code, state.couponDiscount); },
        discount() { return [state.data.discount_type, state.data.discount_value]; },
    };
}

test('edit: remove the coupon, enter a manual discount, type the coupon again, replace it with another one', () => {
    const f = form({ coupon_code: 'PCT10', discount_type: 'percent', discount_value: '10.00' });
    assert.deepEqual([f.locked(), f.discount()], [true, ['percent', '10.00']], 'opens locked to the coupon');

    f.type(''); // cleared in one go (select all + delete)
    assert.deepEqual([f.locked(), f.discount()], [false, ['flat', 0]], 'its discount went with it');
    f.manual('flat', '20');
    for (const code of ['P', 'PC', 'PCT', 'PCT1']) f.type(code);
    assert.deepEqual(f.discount(), ['flat', '20'], 'typing keeps the manual discount...');
    f.type('PCT10');
    assert.deepEqual([f.locked(), f.discount()], [true, ['percent', '10.00']], '...until the coupon is typed again: restored and locked');

    f.type('FLAT50'); // pasted over it
    assert.deepEqual([f.locked(), f.discount()], [false, ['flat', 0]], 'the old coupon discount is removed');
    f.applied({ discount_type: 'flat', discount_value: 50 });
    assert.deepEqual([f.locked(), f.discount()], [true, ['flat', 50]], 'Apply puts the new coupon in charge');
    f.type('');
    assert.deepEqual([f.locked(), f.discount()], [false, ['flat', 0]]);
});

test('create: Apply locks the discount to the coupon; clearing the code removes it (the old L4 leftover is gone)', () => {
    const f = form(undefined);
    f.manual('flat', '15');
    f.type('PCT10');
    assert.deepEqual([f.locked(), f.discount()], [false, ['flat', '15']], 'a typed but not applied code changes nothing');
    f.applied({ discount_type: 'percent', discount_value: 10 });
    assert.deepEqual([f.locked(), f.discount()], [true, ['percent', 10]]);
    f.type('');
    assert.deepEqual([f.locked(), f.discount()], [false, ['flat', 0]]);
});

test('an order with a manual discount and no coupon: the code field never touches the discount', () => {
    const f = form({ coupon_code: null, discount_type: 'percent', discount_value: '5.00' });
    for (const code of ['X', 'XY', '', 'PCT10']) f.type(code);
    assert.deepEqual([f.locked(), f.discount()], [false, ['percent', '5.00']]);
});

test('the totals preview (N1) follows: no discount once the coupon is removed, the rounded coupon discount when it is back', () => {
    const items = [{ product_id: 1, variant_id: null, qty: 3, unit_price: '77.77', line_discount_type: 'flat', line_discount_value: 0 }];
    const productById = { 1: { tax_rate: '18.00' } };
    const totalsOf = (f) => orderTotals({ items, productById, pricesIncludeTax: false, discountType: f.state.data.discount_type,
        discountValue: f.state.data.discount_value, couponCode: f.state.data.coupon_code, shippingCost: 0 });

    const f = form({ coupon_code: 'PCT125', discount_type: 'percent', discount_value: '12.50' });
    // H2: GST on the amount after the coupon: 233.31 - 29.16 (12.5 %, rounded) = 204.15, GST 18 % = 36.75 (was 42.00 on 233.31)
    assert.deepEqual([totalsOf(f).discount, totalsOf(f).grandTotal], [29.16, 240.9], '204.15 + 36.75 GST');
    f.type('');
    assert.deepEqual([totalsOf(f).discount, totalsOf(f).grandTotal], [0, 275.31], 'no discount: 233.31 + 42.00');
    f.type('PCT125');
    assert.deepEqual([totalsOf(f).discount, totalsOf(f).grandTotal], [29.16, 240.9]);
});
