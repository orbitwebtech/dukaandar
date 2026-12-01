// Orders audit H1: the order form's check of the manual order discount (resources/js/lib/discountLimits.js) gives the same
// verdict and the same message as the server (app/Support/DiscountLimits.php), and the totals preview stays unchanged for
// valid discounts. Node's built-in test runner:  node --test tests/js/discountLimits.test.mjs
// tests/fixtures/order_discount_limits.json is SHARED with tests/Feature/OrderDiscountLimitsTest.php (the server).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { toPaise, orderDiscountError, subtotalExceeded, ORDER_PERCENT } from '../../resources/js/lib/discountLimits.js';
import { orderTotals, round2 } from '../../resources/js/lib/orderTotals.js';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/order_discount_limits.json', import.meta.url), 'utf8'));

// A fixture case as the form holds it: each row its own product (ids 1..n) with the row's GST rate
const formOf = (c) => {
    const productById = {};
    const items = c.rows.map((row, i) => {
        productById[i + 1] = { tax_rate: String(row.tax_rate) };
        return { product_id: i + 1, variant_id: null, ...row };
    });
    return { items, productById };
};
const lineErrorsIn = (errors) => Object.keys(errors || {}).some((key) => key.startsWith('items.'));

// ---------------------------------------------------------------- the shared fixture

test('fixture: every valid case previews exactly the totals the server saves, and the form lets it through', () => {
    for (const c of fixture.cases.filter((x) => x.expected.accepted)) {
        const { items, productById } = formOf(c);
        const t = orderTotals({ items, productById, savedItems: [], pricesIncludeTax: c.prices_include_tax, discountType: c.discount_type,
            discountValue: c.discount_value, couponCode: '', shippingCost: c.shipping_cost });
        const e = c.expected.totals;
        assert.deepEqual([t.subtotal, t.discount, t.taxTotal, t.shipping, t.grandTotal, t.lineTotals.map(round2)],
            [e.subtotal, e.discount, e.tax, e.shipping, e.total, e.line_totals], c.name);
        assert.equal(orderDiscountError({ discountType: c.discount_type, discountValue: c.discount_value, couponCode: '', subtotal: t.rawSubtotal }), null, c.name);
    }
});

test('fixture: the form refuses exactly the order discounts the server refuses, with the same message', () => {
    let checked = 0;
    for (const c of fixture.cases.filter((x) => !x.expected.accepted && !lineErrorsIn(x.expected.errors))) {
        const { items, productById } = formOf(c);
        const t = orderTotals({ items, productById, savedItems: [], pricesIncludeTax: c.prices_include_tax, discountType: c.discount_type,
            discountValue: c.discount_value, couponCode: '', shippingCost: c.shipping_cost });
        assert.equal(orderDiscountError({ discountType: c.discount_type, discountValue: c.discount_value, couponCode: '', subtotal: t.rawSubtotal }),
            c.expected.errors.discount_value ?? null, c.name);
        checked++;
    }
    assert.ok(checked >= 8, `order-level refusals checked: ${checked}`);
    // (line errors are the server's: shown under the row; the form's own check is for the order discount - D2)
});

// ---------------------------------------------------------------- the rule

test('paise: amounts are compared at 2 decimals, so float noise never decides', () => {
    assert.equal(3 * 33.30, 99.89999999999999);
    assert.equal(toPaise(3 * 33.30), toPaise(99.90));
    assert.equal(toPaise(3 * 33.33), 9999);
    assert.equal(toPaise(0.1 + 0.2), 30);
    assert.equal(toPaise(92.9907), 9299);
    assert.equal(toPaise('200.00'), 20000);
});

test('no order discount, or a coupon on the order: nothing to check', () => {
    for (const discountValue of ['', 0, '0', null, undefined, 'abc']) {
        assert.equal(orderDiscountError({ discountType: 'flat', discountValue, couponCode: '', subtotal: 50 }), null, String(discountValue));
    }
    // with a coupon the discount fields hold the coupon's terms (N2 / N10): the server caps a coupon, it is not refused
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 300, couponCode: 'FLAT300', subtotal: 200 }), null);
    assert.equal(orderDiscountError({ discountType: 'percent', discountValue: 150, couponCode: ' old150 ', subtotal: 200 }), null);
    // a code of only spaces is no coupon (the server trims it to nothing): the manual discount is checked
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 300, couponCode: '   ', subtotal: 200 }), subtotalExceeded(200));
});

test('percent: up to exactly 100, compared without rounding', () => {
    for (const ok of [100, '100', '100.00', 99.99, 0.01]) {
        assert.equal(orderDiscountError({ discountType: 'percent', discountValue: ok, couponCode: null, subtotal: 200 }), null, String(ok));
    }
    for (const over of [100.01, '100.004', 150, 1500]) {
        assert.equal(orderDiscountError({ discountType: 'percent', discountValue: over, couponCode: null, subtotal: 200 }), ORDER_PERCENT, String(over));
    }
    assert.equal(ORDER_PERCENT, "The order discount can't be more than 100%.");
});

test('flat: up to exactly the subtotal (at 2 decimals); the message names the subtotal like the server', () => {
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: '200', couponCode: '', subtotal: 200 }), null);
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 92.99, couponCode: '', subtotal: 92.9907 }), null);
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 99.90, couponCode: '', subtotal: 3 * 33.30 }), null);
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 200.01, couponCode: '', subtotal: 200 }),
        "The order discount can't be more than the subtotal (₹200.00).");
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 93, couponCode: '', subtotal: 92.9907 }),
        "The order discount can't be more than the subtotal (₹92.99).");
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 1234.51, couponCode: '', subtotal: 1234.5 }),
        "The order discount can't be more than the subtotal (₹1,234.50).");
    assert.equal(orderDiscountError({ discountType: 'flat', discountValue: 1, couponCode: '', subtotal: 0 }),
        "The order discount can't be more than the subtotal (₹0.00).");
    // no type counts as flat, as on the server
    assert.equal(orderDiscountError({ discountType: null, discountValue: 250, couponCode: '', subtotal: 200 }), subtotalExceeded(200));
});

// ---------------------------------------------------------------- the totals preview

test('preview: a coupon percentage counts at most 100 % (CouponService::discountOnTerms), a manual one is unchanged', () => {
    const productById = { 1: { tax_rate: '18.00' } };
    const items = [{ product_id: 1, variant_id: null, qty: 2, unit_price: 100, line_discount_type: 'flat', line_discount_value: 0 }];
    const coupon = orderTotals({ items, productById, pricesIncludeTax: false, discountType: 'percent', discountValue: 150, couponCode: 'OLD150', shippingCost: 10 });
    // H2: GST is charged on the amount after the discount - with the whole subtotal off, only shipping remains (was 200, 36, 46)
    assert.deepEqual([coupon.discount, coupon.taxTotal, coupon.grandTotal], [200, 0, 10], 'like the server: the whole subtotal off, shipping remains');
    const valid = orderTotals({ items, productById, pricesIncludeTax: false, discountType: 'percent', discountValue: 12.5, couponCode: 'PCT125', shippingCost: 0 });
    // H2: 200 - 25 = 175 taxable, GST 18 % = 31.50, total 206.50 (was 211)
    assert.deepEqual([valid.discount, valid.grandTotal], [25, 206.5], 'a coupon up to 100 % unchanged');
    // a manual 150 % is refused by the form and the server; its preview is left exactly as it was
    const manual = orderTotals({ items, productById, pricesIncludeTax: false, discountType: 'percent', discountValue: 150, couponCode: '', shippingCost: 10 });
    assert.deepEqual([manual.discount, manual.grandTotal], [300, 10]);
});
