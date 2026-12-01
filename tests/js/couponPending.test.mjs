// Orders L4: a coupon code that was typed but never applied is "pending" - the order can't be saved until it is applied or
// cleared - and the Apply success message never shows an amount that no longer applies (resources/js/lib/couponDiscount.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/couponPending.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initialCouponDiscount, pendingCouponCode, couponSuccessMessage } from '../../resources/js/lib/couponDiscount.js';

const ORDER = { coupon_code: 'PCT10', discount_type: 'percent', discount_value: '10.00' };
const ORIGINAL = initialCouponDiscount(ORDER);
const APPLIED_FLAT50 = { code: 'FLAT50', type: 'flat', value: 50 };

// ---------------------------------------------------------------- pending

test('1. a code typed but not applied is pending (Create)', () => {
    assert.equal(pendingCouponCode('PCT10', null, null), true);
    assert.equal(pendingCouponCode(' pct10 ', null, null), true);
});

test('2. a successfully applied coupon is not pending', () => {
    assert.equal(pendingCouponCode('FLAT50', APPLIED_FLAT50, null), false);
    assert.equal(pendingCouponCode(' flat50', APPLIED_FLAT50, null), false);
});

test('3. clearing the code clears the pending state', () => {
    for (const code of ['', '   ', null, undefined]) assert.equal(pendingCouponCode(code, null, null), false, JSON.stringify(code));
    assert.equal(pendingCouponCode('', APPLIED_FLAT50, ORIGINAL), false);
});

test('4. the Edit page\'s own original coupon is never pending (N10) - even after another coupon was applied', () => {
    assert.equal(pendingCouponCode('PCT10', ORIGINAL, ORIGINAL), false);
    assert.equal(pendingCouponCode('pct10', APPLIED_FLAT50, ORIGINAL), false);
});

test('5. a replacement coupon typed but not applied is pending (Edit)', () => {
    assert.equal(pendingCouponCode('ALT20', ORIGINAL, ORIGINAL), true);
    assert.equal(pendingCouponCode('FLAT5', APPLIED_FLAT50, ORIGINAL), true, 'an applied code edited by one character');
});

// ---------------------------------------------------------------- the Apply success message

const valid = { status: 'valid', message: 'Coupon will apply ₹19.90 off (PCT10).', code: 'PCT10', subtotal: 199 };

test('the success message shows while the subtotal is the one the coupon was checked against', () => {
    assert.equal(couponSuccessMessage(valid, { rawSubtotal: 199, hasCouponError: false }), valid.message);
    assert.equal(couponSuccessMessage(valid, { rawSubtotal: 199.0000000001, hasCouponError: false }), valid.message, 'float noise is not a change');
});

test('8. after the subtotal changes, the old amount is no longer shown', () => {
    assert.equal(couponSuccessMessage(valid, { rawSubtotal: 298.5, hasCouponError: false }), null);
    assert.equal(couponSuccessMessage(valid, { rawSubtotal: 0, hasCouponError: false }), null);
});

test('9/10. a coupon error from the server (refused on save, e.g. below the minimum) hides the old success message', () => {
    assert.equal(couponSuccessMessage(valid, { rawSubtotal: 199, hasCouponError: true }), null);
    assert.equal(couponSuccessMessage(valid, { rawSubtotal: 298.5, hasCouponError: true }), null);
});

test('no success message unless the last Apply succeeded', () => {
    assert.equal(couponSuccessMessage({ status: 'idle', message: '' }, { rawSubtotal: 199, hasCouponError: false }), null);
    assert.equal(couponSuccessMessage({ status: 'invalid', message: 'Invalid coupon.' }, { rawSubtotal: 199, hasCouponError: false }), null);
    assert.equal(couponSuccessMessage(undefined, { rawSubtotal: 199, hasCouponError: false }), null);
});

// ---------------------------------------------------------------- the form's wiring
// What Form.jsx does: handleSubmit refuses while the code is pending (and marks the message as an error); Enter in the
// coupon field runs Apply - it never submits the order.
function form({ couponDiscount = null, originalCoupon = null, code = '' } = {}) {
    const s = { couponDiscount, code, submitted: 0, applyCalls: 0, blocked: false };
    return {
        s,
        submit() {
            if (pendingCouponCode(s.code, s.couponDiscount, originalCoupon)) { s.blocked = true; return; }
            s.submitted++;
        },
        enterInCouponField(applyResult) { // preventDefault + Apply; a valid answer puts the coupon in charge
            s.applyCalls++;
            if (applyResult) s.couponDiscount = applyResult;
        },
        type(next) { s.code = next; s.blocked = false; },
    };
}

test('6. a pending code blocks saving on Create and on Edit; Apply or clearing unblocks it', () => {
    const create = form({ code: 'PCT10' });
    create.submit();
    assert.deepEqual([create.s.submitted, create.s.blocked], [0, true]);
    create.enterInCouponField({ code: 'PCT10', type: 'percent', value: 10 });
    create.submit();
    assert.equal(create.s.submitted, 1, 'applied: saved');

    const cleared = form({ code: 'PCT10' });
    cleared.submit(); cleared.type(''); cleared.submit();
    assert.deepEqual([cleared.s.blocked, cleared.s.submitted], [false, 1], 'cleared: saved without a coupon');

    const edit = form({ couponDiscount: ORIGINAL, originalCoupon: ORIGINAL, code: 'PCT10' });
    edit.submit();
    assert.equal(edit.s.submitted, 1, 'the order\'s own coupon saves');
    edit.type('ALT20'); edit.submit();
    assert.deepEqual([edit.s.submitted, edit.s.blocked], [1, true], 'a typed replacement is blocked until applied');
});

test('7. Enter in the coupon field runs Apply and never submits the order (valid or not)', () => {
    const f = form({ code: 'NOPE' });
    f.enterInCouponField(null); // invalid answer: nothing in charge
    assert.deepEqual([f.s.applyCalls, f.s.submitted], [1, 0]);
    f.submit();
    assert.deepEqual([f.s.submitted, f.s.blocked], [0, true], 'still pending after a refused Apply');
});
