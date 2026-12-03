// P5 Quantity Tiers: the order form's totals with quantity-tier offers equal what the server saves, to the paisa - a copy of the
// accepted tests/js/orderOfferTotals.test.mjs (Offers Phase 3, unchanged) run on its own fixture.  node --test tests/js/orderOfferQtyTierTotals.test.mjs
// tests/fixtures/order_offer_qty_tier_parity.json is SHARED with tests/Feature/OrderOfferQuantityTierParityTest.php, which sets each case
// up with real offers, checks that the real offers preview answers exactly the case's "preview" and that saving the form through
// the real controller stores exactly its "expected" (and, for an edit, that the edit page sends exactly its "page").
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { orderTotals, round2 } from '../../resources/js/lib/orderTotals.js';
import { keyPreviewResult, offerTotalsInput, seedFromSavedOrder } from '../../resources/js/lib/orderOffers.js';

const fixture = JSON.parse(readFileSync(new URL('../fixtures/order_offer_qty_tier_parity.json', import.meta.url), 'utf8'));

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

// ---------------------------------------------------------------- P5 Quantity Tiers: what the fixture covers
test('the quantity-tier fixture covers both tier kinds, a capped tier, variants, an order offer, inclusive GST and below-the-first-tier', () => {
    const offers = Object.values(fixture.offers);
    assert.ok(offers.some((o) => o.type === 'percent_off' && (o.tiers ?? []).some((t) => t.min_qty)));
    assert.ok(offers.some((o) => o.type === 'amount_off' && o.applies_to !== 'order' && (o.tiers ?? []).some((t) => t.min_qty)));
    assert.ok(offers.some((o) => o.max_discount && (o.tiers ?? []).some((t) => t.min_qty)));
    assert.ok(fixture.cases.some((c) => c.incl) && fixture.cases.some((c) => !c.incl));
    assert.ok(fixture.cases.some((c) => c.create.preview.order_offer));
    assert.ok(fixture.cases.some((c) => c.create.preview.lines.every((l) => l.offer === null)));
    assert.ok(fixture.cases.some((c) => c.create.form.rows.some((r) => r.sku.startsWith('LEH-'))));
});
