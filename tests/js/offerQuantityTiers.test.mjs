// P5 Quantity Tiers: the offer form's quantity tiers (resources/js/lib/offers.js) - their own rows (qty_tiers) next to the
// order-value tier rows (unchanged), what the form sends, and the list's summary line.
// Node's built-in test runner, no dependencies:  node --test tests/js/offerQuantityTiers.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    isQuantityEligible, newQuantityTier, newTier, initialOfferForm, offerPayload, offerSummary, quantityTiersOf,
} from '../../resources/js/lib/offers.js';

const kurti = [{ kind: 'category', id: 4, name: 'Kurti' }];

test('only a percentage or fixed-amount offer on chosen products or categories can discount by quantity', () => {
    assert.equal(isQuantityEligible('percent_off', 'products'), true);
    assert.equal(isQuantityEligible('amount_off', 'categories'), true);
    assert.equal(isQuantityEligible('percent_off', 'order'), false);
    assert.equal(isQuantityEligible('amount_off', 'order'), false);
    assert.equal(isQuantityEligible('buy_x_get_y', 'products'), false);
    assert.equal(isQuantityEligible('order_reward', 'order'), false);
});

test('a new offer starts with one discount for any quantity and two empty quantity rows', () => {
    const form = initialOfferForm();
    assert.equal(form.quantity_tiers, false);
    assert.equal(form.qty_tiers.length, 2);
    assert.deepEqual({ ...form.qty_tiers[0], key: 'k' }, { key: 'k', min_qty: '', discount_value: '' });
    assert.notEqual(newQuantityTier().key, newQuantityTier().key);
    // the order-value tier row is exactly as before
    assert.deepEqual({ ...form.tiers[0], key: 'k' }, { ...newTier(), key: 'k' });
});

test('an offer with quantity tiers opens in quantity mode, its tiers lowest first; the order-value rows stay empty', () => {
    const form = initialOfferForm({ type: 'percent_off', applies_to: 'categories', category_ids: [4], discount_value: null,
        tiers: [{ min_qty: 5, discount_value: 15 }, { min_qty: 3, discount_value: 10 }] });
    assert.equal(form.quantity_tiers, true);
    assert.deepEqual(form.qty_tiers.map(({ key, ...t }) => t), [{ min_qty: '3', discount_value: '10' }, { min_qty: '5', discount_value: '15' }]);
    assert.equal(form.discount_value, '');
    assert.equal(form.tiers.length, 1, 'one empty order-value row, as for any offer without them');
    assert.equal(form.tiers[0].min_order_value, '');
});

test('quantity mode sends the quantity rows as the tiers (without keys) and quantity_tiers: true', () => {
    const form = { ...initialOfferForm(), type: 'amount_off', applies_to: 'categories', category_ids: [4], quantity_tiers: true,
        qty_tiers: [{ key: 'a', min_qty: '3', discount_value: '50' }, { key: 'b', min_qty: '6', discount_value: '100' }] };
    const payload = offerPayload(form);
    assert.equal(payload.quantity_tiers, true);
    assert.deepEqual(payload.tiers, [{ min_qty: '3', discount_value: '50' }, { min_qty: '6', discount_value: '100' }]);
    assert.equal('qty_tiers' in payload, false, 'the quantity rows never go as such');
});

test('otherwise the order-value rows go as before and quantity_tiers: false - also if the flag is on for an offer that cannot use it', () => {
    const tiered = { ...initialOfferForm(), type: 'amount_off', applies_to: 'order', quantity_tiers: true,
        tiers: [{ ...newTier(), min_order_value: '3999', discount_value: '500' }] };
    const payload = offerPayload(tiered);
    assert.equal(payload.quantity_tiers, false);
    assert.deepEqual(payload.tiers, [{ min_order_value: '3999', discount_value: '500', reward_product_id: null, reward_variant_id: null, reward_price: '', reward_qty: '1' }]);

    const plain = offerPayload({ ...initialOfferForm(), type: 'percent_off', applies_to: 'categories', discount_value: '20' });
    assert.equal(plain.quantity_tiers, false);
    assert.equal(plain.discount_value, '20');
});

test('the list summary names the tiers, then what they cover, the cap and the minimum', () => {
    assert.equal(offerSummary({ type: 'percent_off', applies_to: 'categories', targets: kurti, max_discount: 500, min_order_value: null,
        tiers: [{ min_qty: 3, discount_value: 10 }, { min_qty: 5, discount_value: 15 }] }),
        '3+ items: 10% off · 5+ items: 15% off — category Kurti · up to ₹500 off');
    assert.equal(offerSummary({ type: 'amount_off', applies_to: 'categories', targets: kurti, min_order_value: 1000,
        tiers: [{ min_qty: 3, discount_value: 50 }, { min_qty: 6, discount_value: 100 }] }),
        '3+ items: ₹50 off each · 6+ items: ₹100 off each — category Kurti · orders of ₹1,000 or more');
    // without quantity tiers: exactly as before
    assert.equal(offerSummary({ type: 'percent_off', applies_to: 'categories', targets: kurti, discount_value: 20, tiers: [] }), '20% off category Kurti');
    assert.deepEqual(quantityTiersOf({ tiers: [{ min_order_value: 3999, discount_value: 500 }] }), []);
});
