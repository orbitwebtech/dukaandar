// Offers Phase 3: the order form's totals WITH offers (resources/js/lib/orderTotals.js orderTotals({..., offers})) equal what the
// server saves, to the paisa. Node's built-in test runner, no dependencies:  node --test tests/js/orderOfferTotals.test.mjs
// tests/fixtures/order_offer_totals_parity.json is SHARED with tests/Feature/OrderOfferTotalsParityTest.php, which sets each case
// up with real offers, checks that the real offers preview answers exactly the case's "preview" and that saving the form through
// the real controller stores exactly its "expected" (and, for an edit, that the edit page sends exactly its "page").
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { orderTotals, round2 } from '../../resources/js/lib/orderTotals.js';
import { keyPreviewResult, offerTotalsInput, seedFromSavedOrder } from '../../resources/js/lib/orderOffers.js';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/order_offer_totals_parity.json', import.meta.url), 'utf8'));
const existing = JSON.parse(readFileSync(new URL('../fixtures/order_totals_parity.json', import.meta.url), 'utf8'));

// ---------------------------------------------------------------- ids for this test (the PHP test has its own)

const ids = {}; // sku -> [product id, variant id or null]
let next = 1;
for (const [sku, item] of Object.entries(fixture.catalog)) {
    const productId = next++;
    ids[sku] = [productId, null];
    for (const variantSku of Object.keys(item.variants || {})) ids[variantSku] = [productId, 500 + next++];
}
const productSku = (sku) => Object.keys(fixture.catalog).find((s) => ids[s][0] === ids[sku][0]);
const offerIds = Object.fromEntries(Object.keys(fixture.offers).map((label, i) => [label, 900 + i]));

/** Form rows as Form.jsx holds them: the case's rows with ids and a row key. */
const formRows = (rows, prefix) => rows.map((row, i) => {
    const { sku, ...rest } = row;
    return { _key: `${prefix}_${i}`, ...rest, product_id: ids[sku][0], variant_id: ids[sku][1] };
});

/** The preview's JSON as the server sends it (lines keyed by position), from the fixture's preview. */
const previewPayload = (preview) => ({
    fingerprint: 'f', kept: preview.kept ?? false,
    lines: Object.fromEntries(preview.lines.map((line, i) => [String(i), {
        offer_id: line.offer ? offerIds[line.offer] : null, discount: line.discount, reward: line.reward, reward_units: line.reward_units,
    }])),
    item_offers: [], reward: null, suggestions: [], warnings: [], not_applied: {}, saved_not_applied: {}, ignored_lines: {}, offer_names: {},
    removed_offers: [], errors: {}, checked_at: '2026-12-02T10:00:00+00:00',
    order_offer: preview.order_offer
        ? { offer_id: offerIds[preview.order_offer.offer], name: fixture.offers[preview.order_offer.offer].name, type: fixture.offers[preview.order_offer.offer].type,
            discount: preview.order_offer.discount, tier_min: null, saved: false }
        : null,
});

const productsWithRates = (rates) => {
    const out = {};
    for (const [sku, rate] of Object.entries(rates)) out[ids[productSku(sku)][0]] = { id: ids[productSku(sku)][0], tax_rate: rate };
    return out;
};

/** The edit page's saved lines (savedItems / order.items) with ids. */
const pageItems = (page) => page.items.map((item, i) => {
    const { sku, offer, ...rest } = item;
    return { id: 7000 + i, ...rest, product_id: ids[sku][0], variant_id: ids[sku][1], order_offer_id: offer ? 8000 + page.order_offers.findIndex((r) => r.offer === offer) : null };
});
const pageOrder = (page) => ({
    discount_type: page.discount_type, discount_value: page.discount_value, coupon_code: page.coupon_code, shipping_cost: page.shipping_cost,
    offer_discount_amount: page.offer_discount_amount,
    items: pageItems(page),
    order_offers: page.order_offers.map((r, i) => ({ id: 8000 + i, offer_id: offerIds[r.offer], kind: r.kind, name: r.name, type: fixture.offers[r.offer].type,
        discount_amount: r.discount_amount })),
});

/** What the form computes for a form + an offers result (keyed by row key). */
const totalsFor = ({ rows, form, rates, savedItems = [], pricesIncludeTax, result }) => orderTotals({
    items: rows,
    productById: productsWithRates(rates),
    savedItems,
    pricesIncludeTax,
    discountType: form.discount_type,
    discountValue: form.discount_value,
    couponCode: form.coupon_code,
    shippingCost: form.shipping_cost,
    offers: offerTotalsInput(rows, result),
});

const assertExpected = (t, expected, label) => {
    assert.deepEqual(
        { subtotal: t.subtotal, discount_amount: t.discount, offer_discount_amount: t.offerDiscount, tax_total: t.taxTotal, total: t.grandTotal },
        { subtotal: Number(expected.subtotal), discount_amount: Number(expected.discount_amount), offer_discount_amount: Number(expected.offer_discount_amount),
            tax_total: Number(expected.tax_total), total: Number(expected.total) },
        `${label}: the form's totals equal the saved order`,
    );
    assert.deepEqual(t.lineTotals.map(round2), expected.lines.map((l) => Number(l.line_total)), `${label}: each line total`);
    assert.equal(t.offerLineDiscount, round2(expected.lines.reduce((sum, l) => sum + Number(l.offer_discount_amount), 0)), `${label}: the item offers and special prices`);
};

// ---------------------------------------------------------------- the shared cases

for (const c of fixture.cases) {
    test(`offer parity (new order): ${c.name}`, () => {
        const rows = formRows(c.create.form.rows, 'new');
        const result = keyPreviewResult(previewPayload(c.create.preview), rows.map((r) => r._key));
        assertExpected(totalsFor({ rows, form: c.create.form, rates: c.rates, pricesIncludeTax: c.incl, result }), c.create.expected, 'create');
    });

    if (!c.edit) continue;

    test(`offer parity (edit): ${c.name}`, () => {
        const { page } = c.edit;
        const savedItems = pageItems(page);
        // before any preview the form shows the saved order's offers (seedFromSavedOrder): exactly the saved totals
        const initial = savedItems.map((item, i) => ({
            _key: `edit_${i}`, product_id: item.product_id, variant_id: item.variant_id || null, qty: item.qty, unit_price: item.unit_price,
            line_discount_type: item.line_discount_type || 'flat', line_discount_value: item.line_discount_value || 0, ...(item.is_reward ? { reward: true } : {}),
        }));
        const seed = seedFromSavedOrder(pageOrder(page), initial);
        const form = { discount_type: page.discount_type || 'flat', discount_value: page.discount_value || 0, coupon_code: page.coupon_code || '', shipping_cost: page.shipping_cost || 0 };
        assertExpected(totalsFor({ rows: initial, form, rates: page.rates, savedItems, pricesIncludeTax: page.prices_include_tax, result: seed }),
            c.create.expected, 'the edit page before its first preview');

        // the edited form with the edit preview
        const rows = formRows(c.edit.form.rows, 'edit');
        const result = keyPreviewResult(previewPayload(c.edit.preview), rows.map((r) => r._key));
        assertExpected(totalsFor({ rows, form: c.edit.form, rates: page.rates, savedItems, pricesIncludeTax: page.prices_include_tax, result }),
            c.edit.expected, 'edit');
    });
}

test('the fixture covers every planned situation', () => {
    const names = fixture.cases.map((c) => c.name).join('\n');
    for (const word of ['Item percent offer', 'Amount off each unit', 'order discount offer by tiers', 'Buy 2 Get 1', 'special price', 'free reward',
        'coupon', 'D3', 'manual line discount (R4', 'inclusive', 'exclusive', 'mixed GST', 'Rounding at half-paisa', 'shipping', 'Edit:', 'KEPT', 'saved terms',
        'under half a paisa']) {
        assert.ok(names.includes(word), word);
    }
    assert.ok(fixture.cases.some((c) => c.incl) && fixture.cases.some((c) => !c.incl));
    assert.ok(fixture.cases.filter((c) => c.edit).length >= 2);
});

// ---------------------------------------------------------------- without offers: exactly as before

test('offers null (or left out) gives exactly the totals of before - every existing parity case', () => {
    const exIds = {};
    let n = 1;
    for (const [sku, item] of Object.entries(existing.catalog)) {
        const productId = n++;
        exIds[sku] = [productId, null];
        for (const variantSku of Object.keys(item.variants || {})) exIds[variantSku] = [productId, 100 + n++];
    }
    const withIds = (row) => ({ ...row, product_id: exIds[row.sku][0], variant_id: exIds[row.sku][1] });
    for (const c of existing.cases) {
        const productById = Object.fromEntries(Object.entries(c.page.rates).map(([sku, rate]) => [exIds[sku][0], { id: exIds[sku][0], tax_rate: rate }]));
        const input = {
            items: c.form.rows.map(withIds), productById, savedItems: c.final === 'edit' ? c.page.items.map(withIds) : [],
            pricesIncludeTax: !!c.page.prices_include_tax, discountType: c.form.discount_type, discountValue: c.form.discount_value,
            couponCode: c.form.coupon_code, shippingCost: c.form.shipping_cost,
        };
        const before = orderTotals(input);
        const withNull = orderTotals({ ...input, offers: null });
        assert.deepEqual(withNull, before, c.name);
        assert.equal(before.offerDiscount, 0);
        assert.equal(before.offerLineDiscount, 0);
        assert.deepEqual({ subtotal: before.subtotal, tax_total: before.taxTotal, discount_amount: before.discount, total: before.grandTotal },
            { subtotal: Number(c.expected.subtotal), tax_total: Number(c.expected.tax_total), discount_amount: Number(c.expected.discount_amount), total: Number(c.expected.total) },
            `${c.name}: still the saved totals`);
    }
});

// ---------------------------------------------------------------- the offers input rules

const line = (over = {}) => ({ _key: 'k', product_id: 1, variant_id: null, qty: 1, unit_price: '100', line_discount_type: 'flat', line_discount_value: 0, ...over });
const base = { productById: { 1: { tax_rate: '0.00' }, 2: { tax_rate: '18.00' } }, pricesIncludeTax: false, discountType: 'flat', discountValue: 0, couponCode: '', shippingCost: 0 };

test('an offer comes off its line (never below 0); a line without one is unchanged', () => {
    const items = [line({ _key: 'a', qty: 2, unit_price: '50' }), line({ _key: 'b', unit_price: '30' })];
    const t = orderTotals({ ...base, items, offers: { lines: [{ discount: 25, reward: false }, { discount: 40, reward: true }], orderDiscount: 0 } });
    assert.deepEqual(t.lineTotals, [75, 0]);
    assert.equal(t.rawSubtotal, 75);
    assert.equal(t.offerLineDiscount, 55, 'what the offers actually took off (30, not 40, on the second line)');
    assert.equal(t.grandTotal, 75);
});

test('a line discount under half a paisa is no manual discount to the engine: the line keeps its offer, and the totals are the saved ones', () => {
    // 1 x 40 with 0.01 % off (0.004) and a 20 % item offer: the real preview gives the line 8.00 off, the save stores 40 - 0.004 - 8 = 32.00
    const items = [line({ _key: 'a', unit_price: '40', line_discount_type: 'percent', line_discount_value: '0.01' })];
    const result = keyPreviewResult({ fingerprint: 'f', kept: false, lines: { 0: { offer_id: 4, discount: 8, reward: false, reward_units: 0 } }, item_offers: [],
        order_offer: null, reward: null, suggestions: [], warnings: [], not_applied: {}, saved_not_applied: {}, ignored_lines: {}, offer_names: {},
        removed_offers: [], errors: {}, checked_at: 'x' }, ['a'], items);
    const t = orderTotals({ ...base, items, offers: offerTotalsInput(items, result) });
    assert.deepEqual([t.subtotal, t.offerLineDiscount, t.grandTotal], [32, 8, 32]);
    assert.equal(round2(t.lineTotals[0]), 32);
});

test('D3: the order-discount offer only without a coupon or manual discount; GST shares it over all lines', () => {
    const items = [line({ _key: 'a', product_id: 2, unit_price: '1000' }), line({ _key: 'b', product_id: 2, unit_price: '500' })];
    const offers = { lines: [{ discount: 0, reward: false }, { discount: 0, reward: true }], orderDiscount: 150 };
    const t = orderTotals({ ...base, items, offers });
    // 150 shared 100 / 50: (900 + 450) x 18% = 243.00; total 1,500 + 243 - 150
    assert.deepEqual([t.discount, t.offerDiscount, t.taxTotal, t.grandTotal], [0, 150, 243, 1593]);
    // a manual discount holds the slot: the offer amount is ignored
    const manual = orderTotals({ ...base, items, offers, discountType: 'flat', discountValue: '100' });
    assert.deepEqual([manual.discount, manual.offerDiscount, manual.taxTotal, manual.grandTotal], [100, 0, 252, 1652]);
    // so does a coupon (rounded as before)
    const coupon = orderTotals({ ...base, items, offers, discountType: 'percent', discountValue: 10, couponCode: 'TEN' });
    assert.deepEqual([coupon.discount, coupon.offerDiscount], [150, 0]);
    // inclusive: the grand total is the subtotal less the offer
    const incl = orderTotals({ ...base, items, offers, pricesIncludeTax: true });
    assert.deepEqual([incl.offerDiscount, incl.grandTotal], [150, 1350]);
});
