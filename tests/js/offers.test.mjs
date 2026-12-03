// Offers Phase 1: the offers pages' labels, summaries and form state (resources/js/lib/offers.js). Display only - the
// server validates and saves. Node's built-in test runner, no dependencies:  node --test tests/js/offers.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    OFFER_TYPES, TYPE_LABELS, STATUS_META, formatRupees, formatPercent, listNames, offerSummary, formatDateTime, scheduleText,
    isTiered, newTier, initialOfferForm, offerPayload, productOption, itemPrice,
} from '../../resources/js/lib/offers.js';

const row = (over) => ({ targets: [], get_targets: [], tiers: [], min_order_value: null, max_discount: null, ...over });

test('the four types, labelled; every status has a badge', () => {
    assert.deepEqual(OFFER_TYPES.map((t) => t.value), ['percent_off', 'amount_off', 'buy_x_get_y', 'order_reward']);
    assert.equal(TYPE_LABELS.buy_x_get_y, 'Buy X Get Y');
    assert.deepEqual(Object.keys(STATUS_META), ['active', 'scheduled', 'expired', 'inactive']);
});

test('rupees with Indian grouping, paise only when there are any (like the server)', () => {
    assert.equal(formatRupees(3999), '₹3,999');
    assert.equal(formatRupees(100000), '₹1,00,000');
    assert.equal(formatRupees(10000000), '₹1,00,00,000');
    assert.equal(formatRupees(99.5), '₹99.50');
    assert.equal(formatRupees('300.50'), '₹300.50');
    assert.equal(formatRupees(0), '₹0');
    assert.equal(formatRupees(null), '₹0');
    assert.equal(formatPercent(20), '20%');
    assert.equal(formatPercent('12.50'), '12.5%');
});

test('selection names: one, two, or the first two and a count', () => {
    assert.equal(listNames([]), '');
    assert.equal(listNames([{ name: 'Cap' }]), 'Cap');
    assert.equal(listNames([{ name: 'Cap' }, { name: 'Shirt' }]), 'Cap and Shirt');
    assert.equal(listNames([{ name: 'Cap' }, { name: 'Shirt' }, { name: 'Saree' }, { name: 'Belt' }]), 'Cap, Shirt and 2 more');
    assert.equal(listNames([{ name: null }, { name: 'Cap' }]), 'Cap', 'a deleted row (no name) is skipped');
});

test('percentage offers', () => {
    assert.equal(offerSummary(row({ type: 'percent_off', applies_to: 'order', discount_value: 20 })), '20% off the whole order');
    assert.equal(offerSummary(row({ type: 'percent_off', applies_to: 'order', discount_value: 10, max_discount: 500, min_order_value: 1000 })),
        '10% off the whole order · up to ₹500 off · orders of ₹1,000 or more');
    assert.equal(offerSummary(row({ type: 'percent_off', applies_to: 'products', discount_value: 15, targets: [{ name: 'Cap' }, { name: 'Shirt' }] })),
        '15% off Cap and Shirt');
    assert.equal(offerSummary(row({ type: 'percent_off', applies_to: 'categories', discount_value: 30, targets: [{ name: 'Kurtis' }] })),
        '30% off category Kurtis');
});

test('fixed amount offers: order-value tiers, or each unit of chosen items', () => {
    assert.equal(offerSummary(row({ type: 'amount_off', applies_to: 'order', tiers: [
        { min_order_value: 3999, discount_value: 500 }, { min_order_value: 5999, discount_value: 1000 },
    ] })), '₹500 off orders of ₹3,999 or more · ₹1,000 off orders of ₹5,999 or more');
    assert.equal(offerSummary(row({ type: 'amount_off', applies_to: 'order', tiers: [{ min_order_value: 0, discount_value: 100 }] })), '₹100 off any order');
    assert.equal(offerSummary(row({ type: 'amount_off', applies_to: 'categories', discount_value: 50, min_order_value: 999,
        targets: [{ name: 'Kurtis' }, { name: 'Caps' }] })), '₹50 off each unit of categories Kurtis and Caps · orders of ₹999 or more');
});

test('Buy X Get Y offers', () => {
    const base = { type: 'buy_x_get_y', buy_qty: 2, get_qty: 1, get_discount_percent: 100, get_applies_to: 'same' };
    assert.equal(offerSummary(row({ ...base, applies_to: 'order' })), 'Buy 2 Get 1 free');
    assert.equal(offerSummary(row({ ...base, applies_to: 'categories', targets: [{ name: 'Kurtis' }], max_uses_per_order: 2 })),
        'Buy 2 Get 1 free · on category Kurtis · up to 2 times per order');
    assert.equal(offerSummary(row({ ...base, applies_to: 'products', targets: [{ name: 'Shirt' }], buy_qty: 3, get_qty: 2,
        get_applies_to: 'products', get_targets: [{ name: 'Cap' }], get_discount_percent: 50, max_uses_per_order: 1 })),
        'Buy 3 of Shirt, get 2 of Cap at 50% off · up to 1 time per order');
    assert.equal(offerSummary(row({ ...base, applies_to: 'order', get_applies_to: 'categories', get_targets: [{ name: 'Caps' }], min_order_value: 500 })),
        'Buy 2 of any products, get 1 of category Caps free · orders of ₹500 or more');
});

test('special-price rewards by order value', () => {
    assert.equal(offerSummary(row({ type: 'order_reward', applies_to: 'order', tiers: [
        { min_order_value: 2999, reward_name: 'Belt', reward_price: 0, reward_qty: 1 },
        { min_order_value: 4999, reward_name: 'Silk Saree (Color: Red)', reward_price: 99, reward_qty: 2 },
    ] })), 'Orders of ₹2,999 or more: Belt free · Orders of ₹4,999 or more: 2 × Silk Saree (Color: Red) for ₹99');
    assert.equal(offerSummary(row({ type: 'order_reward', tiers: [{ min_order_value: 999, reward_name: null, reward_price: 49.5, reward_qty: 1 }] })),
        'Orders of ₹999 or more: a deleted product for ₹49.50');
    assert.equal(offerSummary(row({ type: 'unknown' })), '');
});

test('schedule as entered, never shifted by time zone', () => {
    assert.equal(formatDateTime('2026-12-05 10:00'), '5 Dec 2026, 10:00');
    assert.equal(formatDateTime('2026-01-31T23:59'), '31 Jan 2026, 23:59');
    assert.equal(scheduleText({ starts_at: null, ends_at: null }), 'Always');
    assert.equal(scheduleText({ starts_at: '2026-12-05 10:00', ends_at: null }), 'From 5 Dec 2026, 10:00');
    assert.equal(scheduleText({ starts_at: null, ends_at: '2026-12-31 23:59' }), 'Until 31 Dec 2026, 23:59');
    assert.equal(scheduleText({ starts_at: '2026-12-05 10:00', ends_at: '2026-12-10 21:30' }), '5 Dec 2026, 10:00 – 10 Dec 2026, 21:30');
});

test('which types use tiers', () => {
    assert.equal(isTiered('amount_off', 'order'), true);
    assert.equal(isTiered('amount_off', 'products'), false);
    assert.equal(isTiered('order_reward', 'order'), true);
    assert.equal(isTiered('percent_off', 'order'), false);
    assert.equal(isTiered('buy_x_get_y', 'order'), false);
});

test('a new offer starts with sensible defaults and one empty tier', () => {
    const form = initialOfferForm();
    assert.equal(form.type, 'percent_off');
    assert.equal(form.applies_to, 'order');
    assert.deepEqual([form.buy_qty, form.get_qty, form.get_applies_to, form.get_discount_percent, form.priority, form.active], ['1', '1', 'same', '100', '0', true]);
    assert.equal(form.tiers.length, 1);
    assert.deepEqual({ ...form.tiers[0], key: undefined }, { key: undefined, min_order_value: '', discount_value: '', reward_product_id: null,
        reward_variant_id: null, reward_price: '', reward_qty: '1' });
    assert.notEqual(newTier().key, newTier().key, 'each tier row has its own key');
});

test('an edited offer fills the form; the payload drops only the tier keys', () => {
    const form = initialOfferForm({
        id: 7, name: 'Diwali', description: null, type: 'order_reward', applies_to: 'order', discount_value: null, max_discount: null,
        min_order_value: null, product_ids: [], category_ids: [], buy_qty: null, get_qty: null, get_applies_to: null, get_product_ids: [],
        get_category_ids: [], get_discount_percent: null, max_uses_per_order: null,
        tiers: [{ min_order_value: 4999, discount_value: null, reward_product_id: 3, reward_variant_id: 9, reward_price: 99, reward_qty: 1 }],
        starts_at: '2026-12-05T10:00', ends_at: null, priority: 2, active: false,
    });
    assert.deepEqual([form.name, form.description, form.discount_value, form.priority, form.active, form.starts_at, form.ends_at],
        ['Diwali', '', '', '2', false, '2026-12-05T10:00', '']);
    assert.deepEqual([form.buy_qty, form.get_applies_to, form.get_discount_percent], ['1', 'same', '100'], 'defaults if switched to Buy X Get Y');
    assert.deepEqual({ ...form.tiers[0], key: 'k' }, { key: 'k', min_order_value: '4999', discount_value: '', reward_product_id: 3,
        reward_variant_id: 9, reward_price: '99', reward_qty: '1' });

    const payload = offerPayload(form);
    assert.deepEqual(payload.tiers, [{ min_order_value: '4999', discount_value: '', reward_product_id: 3, reward_variant_id: 9, reward_price: '99', reward_qty: '1' }]);
    assert.equal(payload.name, 'Diwali');
    assert.ok(form.tiers[0].key, 'the form keeps its keys');
});

test('product choices and reward prices', () => {
    assert.deepEqual(productOption({ id: 1, name: 'Cap', sku: 'CAP', status: 'active', archived: false }), { value: 1, label: 'Cap (CAP)' });
    assert.equal(productOption({ id: 2, name: 'Hat', sku: null, status: 'active', archived: true }).label, 'Hat — archived');
    assert.equal(productOption({ id: 3, name: 'Belt', sku: 'B', status: 'draft', archived: false }).label, 'Belt (B) — draft');
    const saree = { type: 'variable', price: null, variants: [{ id: 9, price: 300.5 }] };
    assert.equal(itemPrice(saree, 9), 300.5);
    assert.equal(itemPrice(saree, null), null);
    assert.equal(itemPrice({ type: 'simple', price: 99.5, variants: [] }, null), 99.5);
    assert.equal(itemPrice(undefined, null), null);
});
