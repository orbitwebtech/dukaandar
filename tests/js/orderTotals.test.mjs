// Orders N1: the order form's totals (resources/js/lib/orderTotals.js) equal what the server saves, to the paisa.
// Node's built-in test runner, no dependencies:  node --test tests/js/orderTotals.test.mjs
// tests/fixtures/order_totals_parity.json is SHARED with tests/Feature/OrderEditTotalsTest.php, which checks through the app
// that each case's "page" data is what the page sends and that saving its form stores exactly its "expected" totals.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { round2, cleanOrderLine, lineAmount, savedLineTaxRates, orderTotals } from '../../resources/js/lib/orderTotals.js';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/order_totals_parity.json', import.meta.url), 'utf8'));

// ---------------------------------------------------------------- the shared fixture

// Products by SKU -> ids for this test (the PHP test maps the same SKUs to its own ids)
const ids = {};
let next = 1;
for (const [sku, item] of Object.entries(fixture.catalog)) {
    const productId = next++;
    ids[sku] = [productId, null];
    for (const variantSku of Object.keys(item.variants || {})) ids[variantSku] = [productId, 100 + next++];
}
const withIds = (row) => ({ ...row, product_id: ids[row.sku][0], variant_id: ids[row.sku][1] });

/** What Form.jsx computes for a case: its page data (edit or create) and its form fields. */
const preview = (c) => {
    const productById = Object.fromEntries(Object.entries(c.page.rates).map(([sku, rate]) => [ids[sku][0], { id: ids[sku][0], tax_rate: rate }]));
    return orderTotals({
        items: c.form.rows.map(withIds),
        productById,
        savedItems: c.final === 'edit' ? c.page.items.map(withIds) : [],
        pricesIncludeTax: !!c.page.prices_include_tax,
        discountType: c.form.discount_type,
        discountValue: c.form.discount_value,
        couponCode: c.form.coupon_code,
        shippingCost: c.form.shipping_cost,
    });
};

for (const c of fixture.cases) {
    test(`parity: ${c.name}`, () => {
        const t = preview(c);
        assert.deepEqual(t.lineRates, c.expected.line_rates, 'GST rate of each line');
        assert.deepEqual(
            { subtotal: t.subtotal, tax_total: t.taxTotal, discount_amount: t.discount, total: t.grandTotal },
            { subtotal: Number(c.expected.subtotal), tax_total: Number(c.expected.tax_total), discount_amount: Number(c.expected.discount_amount), total: Number(c.expected.total) },
            'the preview equals the saved order exactly',
        );
    });
}

test('the fixture covers every planned situation', () => {
    const names = fixture.cases.map((c) => c.name).join('\n');
    for (const word of ['N1 reproduction', 'inclusive', 'different saved rates', 'shipping', 'coupon', 'New order', 'no changes', 'Rounding']) {
        assert.ok(names.includes(word), word);
    }
    assert.ok(fixture.cases.some((c) => c.final === 'create') && fixture.cases.some((c) => c.final === 'edit'));
});

// ---------------------------------------------------------------- round2 = PHP 8.4 round($x, 2)

test('round2 gives exactly what PHP round($x, 2) gives (shared table)', () => {
    for (const [value, expected] of fixture.round2) assert.equal(round2(value), expected, `round2(${value})`);
});

test('round2: half away from zero, never -0, non-numbers as 0', () => {
    assert.equal(round2(2.5), 2.5);
    assert.equal(round2(-2.675), -2.68);
    assert.ok(Object.is(round2(-0.004), 0));
    assert.equal(round2(''), 0);
    assert.equal(round2(undefined), 0);
    assert.equal(round2('12.345'), 12.35);
});

// ---------------------------------------------------------------- the submitted lines are unchanged

// The cleaning Form.jsx handleSubmit did inline before N1, kept here verbatim as the reference
const legacyClean = (item) => ({
    product_id: item.product_id,
    variant_id: item.variant_id || null,
    qty: parseInt(item.qty) || 1,
    unit_price: parseFloat(item.unit_price) || 0,
    line_discount_type: item.line_discount_value > 0 ? item.line_discount_type : null,
    line_discount_value: parseFloat(item.line_discount_value) || 0,
});

test('cleanOrderLine sends exactly what the form sent before', () => {
    const rows = [
        { _key: 'a', product_id: 1, variant_id: null, qty: 1, unit_price: '99.50', line_discount_type: 'flat', line_discount_value: 0 },
        { _key: 'b', product_id: 2, variant_id: 7, qty: '3', unit_price: 300.5, line_discount_type: 'percent', line_discount_value: '7.00' },
        { _key: 'c', product_id: 3, variant_id: '', qty: '', unit_price: '', line_discount_type: 'flat', line_discount_value: '0.00' },
        { _key: 'd', product_id: 4, variant_id: undefined, qty: '2.7', unit_price: '12.345', line_discount_type: 'flat', line_discount_value: '5' },
        { _key: 'e', product_id: null, variant_id: null, qty: 0, unit_price: 'x', line_discount_type: 'percent', line_discount_value: -1 },
    ];
    for (const row of rows) assert.deepEqual(cleanOrderLine(row), legacyClean(row), row._key);
});

// ---------------------------------------------------------------- line amounts

// Form.jsx calcLineTotal before N1, as the reference for ordinary input
const legacyLine = (qty, unitPrice, type, value) => {
    const base = Number(qty || 0) * Number(unitPrice || 0);
    if (!base) return 0;
    if (type === 'flat') return Math.max(0, base - Number(value || 0));
    if (type === 'percent') return Math.max(0, base * (1 - Number(value || 0) / 100));
    return base;
};

test('lineAmount: the same line totals as before (to the paisa), never below 0', () => {
    const rows = [
        [1, '99.50', 'flat', 0], [3, '33.33', 'percent', '7'], [2, 455.55, 'percent', '12.5'], [5, '77.77', 'flat', '9.99'],
        ['', '99.50', 'flat', 0], [2, '', 'flat', 0], [1, '100', 'flat', '150'], [1, '100', 'percent', '150'],
    ];
    for (const [qty, unit_price, line_discount_type, line_discount_value] of rows) {
        const now = lineAmount({ qty, unit_price, line_discount_type, line_discount_value });
        assert.equal(round2(now), round2(legacyLine(qty, unit_price, line_discount_type, line_discount_value)), JSON.stringify([qty, unit_price, line_discount_type, line_discount_value]));
        assert.ok(now >= 0);
    }
});

// ---------------------------------------------------------------- saved-line matching (OrderController::savedLineTaxRates)

const savedLine = (product_id, qty, tax_rate, extra = {}) => ({ product_id, variant_id: null, qty, unit_price: '100.00', line_discount_type: null, line_discount_value: '0.00', tax_rate, ...extra });
const formLine = (product_id, qty, extra = {}) => ({ product_id, variant_id: null, qty, unit_price: '100.00', line_discount_type: 'flat', line_discount_value: 0, ...extra });

test('matching: identical lines first, then the same product + variant; each saved line once; others unmatched', () => {
    const saved = [savedLine(1, 1, '5.00'), savedLine(1, 2, '18.00'), savedLine(2, 1, '12.00', { variant_id: 9 })];
    // reordered and unchanged: each keeps its own rate
    assert.deepEqual(savedLineTaxRates(saved, [formLine(1, 2), formLine(1, 1)]), { 0: 18, 1: 5 });
    // the second line made identical to the first saved line takes 5%; nothing left for a third
    assert.deepEqual(savedLineTaxRates(saved, [formLine(1, 1), formLine(1, 5), formLine(1, 7)]), { 0: 5, 1: 18 });
    // a quantity change: the first unmatched saved line of that product, in id order
    assert.deepEqual(savedLineTaxRates(saved, [formLine(1, 3)]), { 0: 5 });
    // a different variant, or a variant on a simple line, never matches
    assert.deepEqual(savedLineTaxRates(saved, [formLine(2, 1, { variant_id: 8 }), formLine(2, 1)]), {});
    assert.deepEqual(savedLineTaxRates(saved, [formLine(2, 1, { variant_id: 9 })]), { 0: 12 });
    // a new order has no saved lines
    assert.deepEqual(savedLineTaxRates([], [formLine(1, 1)]), {});
});

test('matching: a zero discount is no discount whatever its type; a price compares to 2 decimals', () => {
    const saved = [savedLine(1, 1, '5.00', { line_discount_type: 'percent', line_discount_value: '0.00' }), savedLine(1, 1, '18.00', { line_discount_type: 'percent', line_discount_value: '10.00' })];
    assert.deepEqual(savedLineTaxRates(saved, [formLine(1, 1, { line_discount_type: 'percent', line_discount_value: '10' }), formLine(1, 1, { unit_price: 100.001 })]), { 0: 18, 1: 5 });
});

// ---------------------------------------------------------------- totals

test('totals: a new order uses each product current rate and the given mode', () => {
    const productById = { 1: { tax_rate: '18.00' }, 2: { tax_rate: '5.00' } };
    const items = [formLine(1, 1, { unit_price: '99.50' }), formLine(2, 2, { unit_price: '50' })];
    const ex = orderTotals({ items, productById, pricesIncludeTax: false, discountType: 'flat', discountValue: 0, couponCode: '', shippingCost: 0 });
    assert.deepEqual([ex.lineRates, ex.subtotal, ex.taxTotal, ex.grandTotal], [[18, 5], 199.5, 22.91, 222.41]);
    const inc = orderTotals({ items, productById, pricesIncludeTax: true, discountType: 'flat', discountValue: 0, couponCode: '', shippingCost: 0 });
    assert.deepEqual([inc.taxTotal, inc.grandTotal], [19.94, 199.5]); // 15.18 + 4.76, included
});

test('totals: an edited line keeps its saved rate even when its product is not in the active list', () => {
    const t = orderTotals({ items: [formLine(42, 1)], productById: {}, savedItems: [savedLine(42, 1, '12.00')], pricesIncludeTax: false,
        discountType: 'flat', discountValue: 0, couponCode: '', shippingCost: 0 });
    assert.deepEqual([t.lineRates, t.taxTotal, t.grandTotal], [[12], 12, 112]);
});

test('totals: discounts never take the order below 0 and the flat one is capped at the subtotal (unchanged rules)', () => {
    const productById = { 1: { tax_rate: '0.00' } };
    const t = orderTotals({ items: [formLine(1, 1)], productById, pricesIncludeTax: false, discountType: 'flat', discountValue: '250', couponCode: '', shippingCost: '10' });
    assert.deepEqual([t.discount, t.grandTotal], [100, 10]);
    const p = orderTotals({ items: [formLine(1, 1)], productById, pricesIncludeTax: false, discountType: 'percent', discountValue: '150', couponCode: '', shippingCost: 0 });
    assert.equal(p.grandTotal, 0);
});

test('totals: the coupon minimum is checked against the unrounded subtotal', () => {
    const t = orderTotals({ items: [formLine(1, 3, { unit_price: '33.33', line_discount_type: 'percent', line_discount_value: '7' })], productById: {},
        pricesIncludeTax: false, discountType: 'flat', discountValue: 0, couponCode: '', shippingCost: 0 });
    assert.equal(t.subtotal, 92.99);
    assert.ok(Math.abs(t.rawSubtotal - 92.9907) < 1e-9);
});
