// Orders N10 (D6): on the Edit form, the order's OWN coupon always comes back on the terms the order saved - the terms the
// server keeps it on - never on the coupon's current terms (resources/js/lib/couponDiscount.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/couponOriginalTerms.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    normalizeCode, initialCouponDiscount, discountForCouponCode, isCouponDiscountLocked, activeCouponFor, isOriginalCouponCode,
} from '../../resources/js/lib/couponDiscount.js';
import { orderTotals } from '../../resources/js/lib/orderTotals.js';

const ORDER = { coupon_code: 'PCT10', discount_type: 'percent', discount_value: '10.00' }; // saved when the coupon was 10 %
const ORIGINAL = initialCouponDiscount(ORDER);
const FLAT50 = { code: 'FLAT50', type: 'flat', value: 50 };

test('activeCouponFor: the order\'s own coupon (original terms) first, then the last applied coupon; none for other codes', () => {
    assert.deepEqual(activeCouponFor(' pct10 ', null, ORIGINAL), ORIGINAL);
    assert.deepEqual(activeCouponFor('PCT10', FLAT50, ORIGINAL), ORIGINAL, 'another coupon applied since: the original still wins for its own code');
    assert.deepEqual(activeCouponFor('FLAT50', FLAT50, ORIGINAL), FLAT50);
    assert.equal(activeCouponFor('', FLAT50, ORIGINAL), null);
    assert.equal(activeCouponFor('OTHER', FLAT50, ORIGINAL), null);
    assert.deepEqual(activeCouponFor('FLAT50', FLAT50), FLAT50, 'a new order has no original coupon');
});

test('isOriginalCouponCode: the edited order\'s own coupon code (any case, spaces) - never on a new order', () => {
    assert.equal(isOriginalCouponCode('pct10 ', ORIGINAL), true);
    assert.equal(isOriginalCouponCode('PCT1', ORIGINAL), false);
    assert.equal(isOriginalCouponCode('', ORIGINAL), false);
    assert.equal(isOriginalCouponCode('PCT10', null), false);
});

test('D6 (2): another coupon applied, then the original code typed again - the ORIGINAL terms come back, locked', () => {
    // the coupon in charge is now FLAT50 (applied); the code field goes from FLAT50 to PCT10
    assert.deepEqual(discountForCouponCode('PCT10', 'FLAT50', FLAT50, ORIGINAL), { discount_type: 'percent', discount_value: '10.00' });
    assert.equal(isCouponDiscountLocked('PCT10', FLAT50, ORIGINAL), true);
    // and leaving the original code again removes its discount
    assert.deepEqual(discountForCouponCode('', 'PCT10', FLAT50, ORIGINAL), { discount_type: 'flat', discount_value: 0 });
    assert.equal(isCouponDiscountLocked('', FLAT50, ORIGINAL), false);
});

test('without an original coupon (a new order) the rules are exactly N2\'s', () => {
    for (const [code, prev] of [['', 'FLAT50'], ['FLAT5', 'FLAT50'], ['FLAT50', ''], ['X', ''], ['', 'X']]) {
        assert.deepEqual(discountForCouponCode(code, prev, FLAT50, null), discountForCouponCode(code, prev, FLAT50), JSON.stringify([code, prev]));
        assert.equal(isCouponDiscountLocked(code, FLAT50, null), isCouponDiscountLocked(code, FLAT50));
    }
});

// ------------------------------------------------------------------ the Edit form's wiring, step by step
// What Form.jsx does: the code field's onChange applies discountForCouponCode with the original coupon and remembers which
// coupon's discount it removed (for the note); Apply is disabled for the order's own coupon; a successful Apply makes the
// applied coupon the one in charge.
function editForm(order) {
    const originalCoupon = initialCouponDiscount(order);
    const s = { couponDiscount: initialCouponDiscount(order), removed: null,
        data: { coupon_code: order?.coupon_code || '', discount_type: order?.discount_type || 'flat', discount_value: order?.discount_value || 0 } };
    return {
        s,
        type(code) {
            const was = activeCouponFor(s.data.coupon_code, s.couponDiscount, originalCoupon);
            const now = activeCouponFor(code, s.couponDiscount, originalCoupon);
            if (was && !now) s.removed = was.code; else if (now) s.removed = null;
            const discount = discountForCouponCode(code, s.data.coupon_code, s.couponDiscount, originalCoupon);
            s.data = { ...s.data, coupon_code: code, ...(discount || {}) };
        },
        canApply() { return !isOriginalCouponCode(s.data.coupon_code, originalCoupon); },
        applied(json) {
            assert.equal(this.canApply(), true, 'Apply is never sent for the order\'s own coupon');
            s.data = { ...s.data, discount_type: json.discount_type, discount_value: json.discount_value };
            s.couponDiscount = { code: normalizeCode(s.data.coupon_code), type: json.discount_type, value: json.discount_value };
            s.removed = null;
        },
        locked() { return isCouponDiscountLocked(s.data.coupon_code, s.couponDiscount, originalCoupon); },
        hintCoupon() { return activeCouponFor(s.data.coupon_code, s.couponDiscount, originalCoupon)?.code ?? null; },
        discount() { return [s.data.discount_type, s.data.discount_value]; },
    };
}

test('D6 (1): Apply is disabled for the order\'s own coupon, so its current terms can never replace the saved ones', () => {
    const f = editForm(ORDER);
    assert.deepEqual([f.locked(), f.canApply(), f.discount()], [true, false, ['percent', '10.00']]);
    f.type(''); f.type('pct10');
    assert.deepEqual([f.locked(), f.canApply(), f.discount()], [true, false, ['percent', '10.00']], 'typed again: original terms, still no Apply');
});

test('D6 (2) through the form: replace with FLAT50 (Apply), type the original back, clear it, type FLAT50 again', () => {
    const f = editForm(ORDER);
    f.type('FLAT50');
    assert.deepEqual([f.locked(), f.discount(), f.s.removed], [false, ['flat', 0], 'PCT10'], 'the original\'s discount removed');
    assert.equal(f.canApply(), true);
    f.applied({ discount_type: 'flat', discount_value: 50 });
    assert.deepEqual([f.locked(), f.hintCoupon(), f.discount()], [true, 'FLAT50', ['flat', 50]]);

    f.type('PCT10'); // pasted over FLAT50
    assert.deepEqual([f.locked(), f.hintCoupon(), f.canApply(), f.discount(), f.s.removed], [true, 'PCT10', false, ['percent', '10.00'], null],
        'the original terms (10 %), locked and named - not reset, not the coupon\'s current 15 %');

    f.type('');
    assert.deepEqual([f.locked(), f.discount(), f.s.removed], [false, ['flat', 0], 'PCT10'], 'the note names the coupon actually removed');
    f.type('FLAT50');
    assert.deepEqual([f.locked(), f.hintCoupon(), f.discount()], [true, 'FLAT50', ['flat', 50]], 'the applied coupon comes back on its applied terms');
});

test('N2 behaviour kept on Edit: clear the own coupon, enter a manual discount, typing elsewhere keeps it', () => {
    const f = editForm(ORDER);
    f.type('');
    assert.deepEqual([f.locked(), f.discount(), f.s.removed], [false, ['flat', 0], 'PCT10']);
    f.s.data = { ...f.s.data, discount_type: 'flat', discount_value: '20' }; // manual entry (fields free)
    for (const code of ['X', 'XY', 'XYZ', '']) f.type(code);
    assert.deepEqual(f.discount(), ['flat', '20']);
});

test('the preview equals the kept coupon on the edited subtotal (same numbers as OrderCouponOriginalTermsTest)', () => {
    const totals = (qty, type, value) => orderTotals({ items: [{ product_id: 1, variant_id: null, qty, unit_price: '99.50', line_discount_type: 'flat', line_discount_value: 0 }],
        productById: { 1: { tax_rate: '0.00' } }, pricesIncludeTax: false, discountType: type, discountValue: value, couponCode: 'X', shippingCost: 0 });
    assert.deepEqual([totals(3, 'percent', '10.00').discount, totals(3, 'percent', '10.00').grandTotal], [29.85, 268.65], '10 % of 298.50');
    assert.deepEqual([totals(1, 'flat', '150.00').discount, totals(1, 'flat', '150.00').grandTotal], [99.5, 0], 'flat 150 capped at 99.50');
    assert.deepEqual([totals(2, 'percent', '10.00').discount, totals(2, 'percent', '10.00').grandTotal], [19.9, 179.1]);
});
