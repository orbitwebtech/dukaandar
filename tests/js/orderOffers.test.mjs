// Offers Phase 3: the order form's offers helpers (resources/js/lib/orderOffers.js) - what the form sends to the offers preview
// and with a save, how a preview answer is read back onto the form rows, the reward rows, the save gate and the offers panel.
// Node's built-in test runner, no dependencies:  node --test tests/js/orderOffers.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cleanOrderLine } from '../../resources/js/lib/orderTotals.js';
import {
    PREVIEW_DEBOUNCE_MS, OFFER_KIND_LABELS, offerIdList, submittedOrderLine, submittedItems, offerPreviewBody, previewDelay, keyPreviewResult,
    offerTotalsInput, offerRowsInfo, rewardRow, rewardStockShort, hasRewardRow, usedVariantIds, scannerTarget, submitGate, offerPayloadFields,
    seedFromSavedOrder, previewErrorKind, previewErrorText, offersPanelModel, offersLive, orderDiscountNote, totalChangedNotice, reasonText,
    engineManualPaise, ANSWER_REUSE_MS, answerCounts, shownOfferResult, savedRewardName,
} from '../../resources/js/lib/orderOffers.js';

const row = (over = {}) => ({ _key: 'r1', product_id: 1, variant_id: null, qty: 1, unit_price: '599.00', line_discount_type: 'flat', line_discount_value: 0, ...over });

// ---------------------------------------------------------------- what is sent

test('a row is submitted exactly as before; a reward row adds reward: true (and only then)', () => {
    const rows = [
        row(), row({ _key: 'r2', qty: '3', unit_price: '12.345', line_discount_type: 'percent', line_discount_value: '7' }),
        row({ _key: 'r3', product_id: null, qty: '', unit_price: '' }), row({ _key: 'r4', reward: false }), row({ _key: 'r5', reward: undefined }),
    ];
    for (const r of rows) {
        assert.equal(JSON.stringify(submittedOrderLine(r)), JSON.stringify(cleanOrderLine(r)), r._key);
    }
    const reward = row({ _key: 'r6', product_id: 9, unit_price: '99.50', reward: true });
    assert.equal(JSON.stringify(submittedOrderLine(reward)), JSON.stringify({ ...cleanOrderLine(reward), reward: true }));
});

test('while offers are not live the lines carry no reward key at all (the payload of before)', () => {
    const rows = [row(), row({ _key: 'r2', reward: true })];
    assert.equal(JSON.stringify(submittedItems(rows, false)), JSON.stringify(rows.map(cleanOrderLine)));
    assert.deepEqual(submittedItems(rows, true).map((l) => l.reward), [undefined, true]);
});

test('offer ids: whole numbers above 0, once each, ascending', () => {
    assert.deepEqual(offerIdList([5, '3', 5, 0, -2, 'x', 2.5, null, 12]), [3, 5, 12]);
    assert.deepEqual(offerIdList(undefined), []);
});

test('the preview body: the submitted lines with their row keys, the slot exactly as the save sends it, removed ids, re-check, status', () => {
    const items = [row(), row({ _key: 'r2', product_id: 2, reward: true, unit_price: '99.50' })];
    const body = offerPreviewBody({ items, couponCode: '', discountType: 'flat', discountValue: '0', removedOfferIds: [9, 4, 9], recheck: false, status: 'confirmed' });
    assert.deepEqual(body, {
        items: [{ ...cleanOrderLine(items[0]), key: 'r1' }, { ...cleanOrderLine(items[1]), reward: true, key: 'r2' }],
        coupon_code: null, discount_type: null, discount_value: 0, removed_offer_ids: [4, 9], recheck_offers: false, status: 'confirmed',
    });
    const withSlot = offerPreviewBody({ items, couponCode: 'PCT10', discountType: 'percent', discountValue: '10', removedOfferIds: [], recheck: true, status: 'draft' });
    assert.deepEqual([withSlot.coupon_code, withSlot.discount_type, withSlot.discount_value, withSlot.recheck_offers, withSlot.status],
        ['PCT10', 'percent', 10, true, 'draft']);
});

test('preview timing: typing waits 350 ms; a change of product, variant, lines, reward, removed offers, re-check, status or coupon goes at once', () => {
    const body = (over = {}, rowOver = {}) => offerPreviewBody({ items: [row(rowOver), row({ _key: 'r2', product_id: 2 })], couponCode: '', discountType: 'flat',
        discountValue: 0, removedOfferIds: [], recheck: false, status: 'confirmed', ...over });
    const before = body();
    assert.equal(PREVIEW_DEBOUNCE_MS, 350);
    assert.equal(previewDelay(null, before), 0, 'the first check');
    assert.equal(previewDelay(before, body({}, { qty: 4 })), 350, 'quantity typed');
    assert.equal(previewDelay(before, body({}, { unit_price: '550' })), 350, 'price typed');
    assert.equal(previewDelay(before, body({}, { line_discount_value: '5' })), 350, 'line discount typed');
    assert.equal(previewDelay(before, body({ discountValue: '15' })), 350, 'order discount typed');
    assert.equal(previewDelay(before, body({}, { product_id: 3 })), 0, 'product changed');
    assert.equal(previewDelay(before, body({}, { variant_id: 7 })), 0, 'variant changed');
    assert.equal(previewDelay(before, body({}, { reward: true })), 0, 'reward added / made normal');
    assert.equal(previewDelay(before, offerPreviewBody({ items: [row()], couponCode: '', discountType: 'flat', discountValue: 0, removedOfferIds: [],
        recheck: false, status: 'confirmed' })), 0, 'line removed');
    assert.equal(previewDelay(before, body({}, { _key: 'r9' })), 0, 'a different row in that place');
    assert.equal(previewDelay(before, body({ removedOfferIds: [3] })), 0, 'offer removed');
    assert.equal(previewDelay(before, body({ recheck: true })), 0, 're-check');
    assert.equal(previewDelay(before, body({ status: 'draft' })), 0, 'status');
    assert.equal(previewDelay(before, body({ couponCode: 'P' })), 0, 'a coupon code started');
    assert.equal(previewDelay(body({ couponCode: 'PC' }), body({ couponCode: 'PCT' })), 350, 'a coupon code being typed');
    assert.equal(previewDelay(body({ couponCode: 'PCT' }), body()), 0, 'the coupon code cleared');
    // the order discount fields are typed (a coupon's Apply asks for an immediate check itself)
    assert.equal(previewDelay(before, body({ discountType: 'percent', discountValue: '10' })), 350, 'the discount type and value typed');
});

// ---------------------------------------------------------------- reading the answer back

const answer = () => ({
    fingerprint: 'abc', kept: false,
    lines: { 0: { offer_id: 4, discount: 239.6, reward: false, reward_units: 0 }, 1: { offer_id: null, discount: 0, reward: false, reward_units: 0 },
        2: { offer_id: 6, discount: 99.5, reward: true, reward_units: 1 } },
    item_offers: [{ offer_id: 4, name: 'Kurta 20%', type: 'percent_off', discount: 239.6, lines: { 0: 239.6 }, units: {}, saved: false }],
    order_offer: { offer_id: 5, name: '300 off', type: 'amount_off', discount: 300, tier_min: 3000, saved: false },
    reward: { offer_id: 6, name: 'Free belt', type: 'order_reward', discount: 99.5, tier_min: 999, special_price: 0, lines: { 2: { units: 1, discount: 99.5 } }, saved: false },
    suggestions: [{ type: 'reach_tier', offer_id: 5, missing: 43.6, message: 'Add ₹43.60 more to get ₹500 off ("300 off").' }],
    warnings: [{ line: 2, code: 'reward_units_limited', message: 'Only 1 of the 2 units get the special price.' }],
    not_applied: { 7: 'better_offer' }, saved_not_applied: {}, ignored_lines: { 3: 'unknown_product' }, offer_names: { 4: 'Kurta 20%', 5: '300 off', 6: 'Free belt', 7: 'Kurta 10%' },
    removed_offers: [], errors: { 'items.2.reward': 'Only 1 of these get the special price. Change the quantity to 1, or add the other units as a normal line.' },
    checked_at: '2026-12-02T10:00:00+00:00',
});

test('the answer is read back by row key (the server keys it by position, the rows as they were sent)', () => {
    const keyed = keyPreviewResult(answer(), ['a', 'b', 'c', 'd']);
    assert.deepEqual(Object.keys(keyed.lines), ['a', 'b', 'c']);
    assert.equal(keyed.lines.c.reward_units, 1);
    assert.deepEqual(keyed.item_offers[0].lines, { a: 239.6 });
    assert.deepEqual(keyed.reward.lines, { c: { units: 1, discount: 99.5 } });
    assert.deepEqual(keyed.ignored_lines, { d: 'unknown_product' });
    assert.equal(keyed.warnings[0].line, 'c');
    assert.deepEqual(keyed.rowErrors, { c: { reward: answer().errors['items.2.reward'] } });
    assert.deepEqual(keyed.keys, ['a', 'b', 'c', 'd']);
    assert.equal(keyed.fingerprint, 'abc');
    // a position the form no longer knows is dropped
    assert.deepEqual(Object.keys(keyPreviewResult(answer(), ['a']).lines), ['a']);
    assert.equal(keyPreviewResult(null, ['a']), null);
});

test('the totals input: each row its offer discount by key, none with a manual line discount (R4), the order offer', () => {
    const result = keyPreviewResult(answer(), ['a', 'b', 'c']);
    const items = [row({ _key: 'a' }), row({ _key: 'b' }), row({ _key: 'c', reward: true }), row({ _key: 'new' })];
    assert.deepEqual(offerTotalsInput(items, result), {
        lines: [{ discount: 239.6, reward: false }, { discount: 0, reward: false }, { discount: 99.5, reward: true }, { discount: 0, reward: false }],
        orderDiscount: 300,
    });
    // a line discount typed on the offer's line: the offer no longer counts there (the next preview confirms it)
    items[0] = row({ _key: 'a', line_discount_value: '10' });
    assert.equal(offerTotalsInput(items, result).lines[0].discount, 0);
    // rows reordered: the discount follows its row
    assert.deepEqual(offerTotalsInput([items[2], items[1]], result).lines.map((l) => l.discount), [99.5, 0]);
    assert.equal(offerTotalsInput(items, null), null);
});

test('R4 as the engine counts it: a manual line discount in whole paise - one under half a paisa is none', () => {
    assert.equal(engineManualPaise(row({ unit_price: '40', line_discount_type: 'percent', line_discount_value: '0.01' })), 0, '0.01 % of 40 = 0.004');
    assert.equal(engineManualPaise(row({ unit_price: '33.33', line_discount_type: 'percent', line_discount_value: '0.01' })), 0, '0.01 % of 33.33');
    assert.equal(engineManualPaise(row({ unit_price: '499', line_discount_type: 'percent', line_discount_value: '0.01' })), 5, '0.01 % of 499 = 0.0499');
    assert.equal(engineManualPaise(row({ qty: 2, unit_price: '599', line_discount_value: '100' })), 10000, 'a flat 100');
    assert.equal(engineManualPaise(row({ unit_price: '100', line_discount_value: '0.004' })), 0, 'a flat 0.004');
    assert.equal(engineManualPaise(row({ unit_price: '100', line_discount_value: '0.006' })), 1, 'a flat 0.006');
    assert.equal(engineManualPaise(row({ unit_price: '599', line_discount_type: 'percent', line_discount_value: '100' })), 59900, 'all of it');
    assert.equal(engineManualPaise(row()), 0, 'none');
    assert.equal(engineManualPaise(row({ line_discount_type: 'percent', line_discount_value: 0 })), 0, 'a zero percentage');
    assert.equal(engineManualPaise(row({ line_discount_type: 'percent', line_discount_value: '' })), 0, 'cleared');
});

test('the totals input: a line discount under half a paisa is no manual discount - the line keeps its offer, as the save gives it', () => {
    // the real preview for 1 x 40 with 0.01 % off and a 20 % item offer: the line gets 8.00 off (the save stores 40 - 0.004 - 8 = 32.00)
    const payload = { ...answer(), lines: { 0: { offer_id: 4, discount: 8, reward: false, reward_units: 0 } },
        item_offers: [{ offer_id: 4, name: 'Kurta 20%', type: 'percent_off', discount: 8, lines: { 0: 8 }, units: {}, saved: false }],
        order_offer: null, reward: null, warnings: [], errors: {} };
    const items = [row({ _key: 'a', unit_price: '40', line_discount_type: 'percent', line_discount_value: '0.01' })];
    const result = keyPreviewResult(payload, ['a'], items);
    assert.deepEqual(offerTotalsInput(items, result), { lines: [{ discount: 8, reward: false }], orderDiscount: 0 });
    assert.equal(offerRowsInfo(items, result, offerTotalsInput(items, result)).a.discount, 8, 'the row badge counts it too');
    // 0.01 % of 499 is 5 paise: a manual discount - an older answer's offer no longer counts on that line
    const typed = [row({ _key: 'a', unit_price: '499', line_discount_type: 'percent', line_discount_value: '0.01' })];
    assert.equal(offerTotalsInput(typed, result).lines[0].discount, 0);
});

test('a row whose item or reward mark changed since the check gets no offer until the next answer (its quantity and price may change)', () => {
    const sent = [row({ _key: 'a', product_id: 1 }), row({ _key: 'b', product_id: 2 }), row({ _key: 'c', product_id: 9, reward: true })];
    const result = keyPreviewResult(answer(), ['a', 'b', 'c'], sent);
    assert.deepEqual(result.sent, { a: { product_id: 1, variant_id: null, reward: false }, b: { product_id: 2, variant_id: null, reward: false },
        c: { product_id: 9, variant_id: null, reward: true } });
    const now = [row({ _key: 'a', product_id: 3 }), row({ _key: 'b', product_id: 2, qty: 5, unit_price: '1' }), row({ _key: 'c', product_id: 9, reward: false })];
    assert.deepEqual(offerTotalsInput(now, result).lines, [{ discount: 0, reward: false }, { discount: 0, reward: false }, { discount: 0, reward: false }]);
    const info = offerRowsInfo(now, result, offerTotalsInput(now, result));
    assert.deepEqual([info.a.offerName, info.c.reward, info.c.rewardName], [null, false, null]);
    assert.deepEqual(info.c.errors, [], 'made a normal line: the reward error of the old answer no longer shows');
    assert.deepEqual(offerRowsInfo(sent, result, offerTotalsInput(sent, result)).c.errors, [answer().errors['items.2.reward']], 'unchanged: it does');
    // unchanged item (a quantity typed): the offer still shows until the next answer
    const typed = [row({ _key: 'a', product_id: 1, qty: 7 })];
    assert.equal(offerTotalsInput(typed, result).lines[0].discount, 239.6);
    assert.equal(offerRowsInfo(typed, result, offerTotalsInput(typed, result)).a.offerName, 'Kurta 20%');
    // a variant swapped
    const variants = keyPreviewResult(answer(), ['a'], [row({ _key: 'a', product_id: 12, variant_id: 31 })]);
    assert.equal(offerTotalsInput([row({ _key: 'a', product_id: 12, variant_id: 32 })], variants).lines[0].discount, 0);
    assert.equal(offerTotalsInput([row({ _key: 'a', product_id: 12, variant_id: 31 })], variants).lines[0].discount, 239.6);
});

test('row info: the offer and its name, the reward units, the preview errors and the quantity fix', () => {
    const result = keyPreviewResult(answer(), ['a', 'b', 'c']);
    const items = [row({ _key: 'a', qty: 2 }), row({ _key: 'b' }), row({ _key: 'c', reward: true, qty: 2 })];
    const info = offerRowsInfo(items, result, offerTotalsInput(items, result));
    assert.deepEqual(info.a, { discount: 239.6, offerId: 4, offerName: 'Kurta 20%', reward: false, rewardName: null, rewardUnits: 0, errors: [], fixQty: null });
    assert.deepEqual(info.b, { discount: 0, offerId: null, offerName: null, reward: false, rewardName: null, rewardUnits: 0, errors: [], fixQty: null });
    assert.deepEqual(info.c, { discount: 99.5, offerId: 6, offerName: 'Free belt', reward: true, rewardName: 'Free belt', rewardUnits: 1,
        errors: [answer().errors['items.2.reward']], fixQty: 1 });
    assert.deepEqual(offerRowsInfo(items, null, null), {});
});

// ---------------------------------------------------------------- reward rows

const products = {
    9: { id: 9, name: 'Belt', type: 'simple', selling_price: '99.50', stock_qty: 5, variants: [] },
    12: { id: 12, name: 'Lehenga', type: 'variable', selling_price: null, stock_qty: 0, variants: [{ id: 31, price: '2999.00', stock_qty: 2 }, { id: 32, price: '2499.00', stock_qty: 0 }] },
};

test('Add reward: a row of the reward item at its regular price, the tier quantity, marked as a reward', () => {
    assert.deepEqual(rewardRow({ product_id: 9, variant_id: null, qty: 1, special_price: 0 }, products),
        { product_id: 9, variant_id: null, qty: 1, unit_price: '99.50', line_discount_type: 'flat', line_discount_value: 0, reward: true });
    assert.deepEqual(rewardRow({ product_id: 12, variant_id: 31, qty: 2, special_price: 1999 }, products),
        { product_id: 12, variant_id: 31, qty: 2, unit_price: '2999.00', line_discount_type: 'flat', line_discount_value: 0, reward: true });
    assert.equal(rewardRow({ product_id: 99, variant_id: null, qty: 1 }, products), null, 'not in the product list');
    assert.equal(rewardRow({ product_id: 12, variant_id: 77, qty: 1 }, products), null, 'a variant not in the list');
});

test('Add reward is short of stock when what is available, less the units already on the order, is under the tier quantity (Q8)', () => {
    const p = products[9];
    assert.equal(rewardStockShort({ product: p, variantId: null, qty: 1, items: [], productById: products }), false, '5 in stock');
    assert.equal(rewardStockShort({ product: p, variantId: null, qty: 1, items: [row({ product_id: 9, qty: 5 })], productById: products }), true, 'all 5 on the order');
    assert.equal(rewardStockShort({ product: p, variantId: null, qty: 1, items: [row({ product_id: 9, qty: '4' })], productById: products }), false, '1 left');
    assert.equal(rewardStockShort({ product: p, variantId: null, qty: 1, items: [], productById: products, reservedStock: { 'p:9': 5 } }), true, 'all reserved');
    assert.equal(rewardStockShort({ product: p, variantId: null, qty: 1, items: [row({ product_id: 9, qty: 5 })], productById: products, ownTaken: { 'p:9': 5 } }),
        false, 'an edited delivered order gets back what it took');
    assert.equal(rewardStockShort({ product: products[12], variantId: 31, qty: 3, items: [], productById: products }), true, 'variant: 2 for 3');
    assert.equal(rewardStockShort({ product: products[12], variantId: 32, qty: 1, items: [], productById: products }), true, 'variant out of stock');
    assert.equal(rewardStockShort({ product: products[12], variantId: 32, qty: 1, items: [], productById: products, needsStock: false }), false, 'cancelled: no stock needed');
    assert.equal(rewardStockShort({ product: products[12], variantId: null, qty: 1, items: [], productById: products }), false, 'no stock row: the server decides');
});

test('reward rows: found by item; a variant picker and the scanner keep normal and reward rows apart', () => {
    const items = [row({ _key: 'n', product_id: 12, variant_id: 31 }), row({ _key: 'r', product_id: 12, variant_id: 32, reward: true }),
        row({ _key: 'm', product_id: 12, variant_id: 33 }), row({ _key: 's', product_id: 9 })];
    assert.equal(hasRewardRow(items, 12, 32), true);
    assert.equal(hasRewardRow(items, 12, 31), false);
    assert.equal(hasRewardRow(items, 9, null), false);
    // a normal row's picker hides the variants of the other NORMAL rows only; a reward row's, those of other reward rows
    assert.deepEqual(usedVariantIds(items, items[0]), [33]);
    assert.deepEqual(usedVariantIds(items, items[1]), []);
    assert.deepEqual(usedVariantIds(items, items[2]), [31]);
    // a scan of the reward's item bumps (or adds) a normal row, never the reward row
    assert.equal(scannerTarget(items, 12, 31)._key, 'n');
    assert.equal(scannerTarget(items, 12, 32), null);
    assert.equal(scannerTarget(items, 9, undefined)._key, 's');
});

// ---------------------------------------------------------------- the save gate and the payload

test('the save gate: a failed check blocks, a stale one waits, a changed total stops, else the save goes', () => {
    assert.equal(submitGate({ fresh: false, failed: true, shownTotal: 100, total: 100 }), 'failed');
    assert.equal(submitGate({ fresh: false, failed: false, shownTotal: 100, total: 100 }), 'wait');
    assert.equal(submitGate({ fresh: true, failed: false, shownTotal: 100, total: 90 }), 'changed');
    assert.equal(submitGate({ fresh: true, failed: false, shownTotal: 100.004, total: 100 }), 'proceed', 'compared to the paisa');
    assert.equal(submitGate({ fresh: true, failed: false, shownTotal: 100, total: 100 }), 'proceed');
    assert.equal(totalChangedNotice('₹1,234.5'), 'The offers changed the total to ₹1,234.5. Check it and save again.');
});

test('a kept answer counts while the form stays at its state; coming back to it, only a good one at most 30 s old (else asked again)', () => {
    assert.equal(ANSWER_REUSE_MS, 30000);
    const visit = { n: 3, since: 100000 }; // the form came back to this state (its 3rd visit of a state) at t = 100 s
    assert.equal(answerCounts({ ok: true, at: 1000, visit: 3 }, visit), true, 'it came during this visit (however old)');
    assert.equal(answerCounts({ ok: false, at: 99000, visit: 3 }, visit), true, 'a failure during this visit waits for Retry or a change');
    assert.equal(answerCounts({ ok: true, at: 70000, visit: 1 }, visit), true, 'from an earlier visit, 30 s old when the form came back');
    assert.equal(answerCounts({ ok: true, at: 69999, visit: 1 }, visit), false, 'older: not fresh any more, asked again');
    assert.equal(answerCounts({ ok: true, at: 99500, visit: 0 }, visit), true, 'it came while the form was at another state, just before it came back');
    assert.equal(answerCounts({ ok: false, at: 99999, visit: 2 }, visit), false, 'a failure from an earlier visit: coming back is a change, asked again');
    assert.equal(answerCounts(null, visit), false);
    assert.equal(answerCounts({ ok: true, at: 99999, visit: 3 }, null), false);
});

test('what the form shows: the answer shown, else the saved offers - an edit page as it opened never shows another state\'s answer', () => {
    const own = { key: 'K0', ok: true, result: { fingerprint: 'kept-fp' } };
    const other = { key: 'K1', ok: true, result: { fingerprint: 'fp-qty3' } };
    const seed = { seeded: true };
    assert.equal(shownOfferResult({ live: false, shown: own, bodyKey: 'K0', unchanged: true, seed }), null, 'offers not live');
    assert.equal(shownOfferResult({ live: true, shown: own, bodyKey: 'K0', unchanged: false, seed }), own.result, 'its own answer');
    assert.equal(shownOfferResult({ live: true, shown: other, bodyKey: 'K0', unchanged: false, seed }), other.result, 'changed: the newest answer while its check is on its way');
    assert.equal(shownOfferResult({ live: true, shown: null, bodyKey: 'K0', unchanged: false, seed }), seed, 'no answer yet: the saved offers');
    assert.equal(shownOfferResult({ live: true, shown: null, bodyKey: 'K0', unchanged: false, seed: null }), null, 'a new order before its first answer');
    assert.equal(shownOfferResult({ live: true, shown: own, bodyKey: 'K0', unchanged: true, seed }), own.result, 'as it opened: its own answer');
    // as it opened, the save goes at once with the page's fingerprint (KEPT: the saved offers) - so that is what is shown, even
    // after a failed start check and an edit put back, or while the start check is still on its way
    assert.equal(shownOfferResult({ live: true, shown: other, bodyKey: 'K0', unchanged: true, seed }), seed, 'as it opened: never another state\'s answer');
    assert.equal(shownOfferResult({ live: true, shown: other, bodyKey: 'K0', unchanged: true, seed: null }), null, 'a legacy order as it opened: no offers, as KEPT saves it');
});

test('a saved reward line keeps the name of its offer for its badge (also once the order no longer earns it)', () => {
    const order = { order_offers: [{ id: 501, offer_id: 11, name: 'Kurta 20%' }, { id: 503, offer_id: 13, name: 'Blue lehenga deal' }] };
    assert.equal(savedRewardName(order, { is_reward: true, order_offer_id: 503 }), 'Blue lehenga deal');
    assert.equal(savedRewardName(order, { is_reward: true, order_offer_id: '503' }), 'Blue lehenga deal', 'ids compared as numbers');
    assert.equal(savedRewardName(order, { is_reward: false, order_offer_id: 501 }), null, 'not a reward line');
    assert.equal(savedRewardName(order, { is_reward: true, order_offer_id: null }), null, 'no saved offer row');
    assert.equal(savedRewardName(order, { is_reward: true, order_offer_id: 999 }), null, 'an unknown row');
    assert.equal(savedRewardName(null, { is_reward: true, order_offer_id: 503 }), null, 'a new order');
});

test('the save payload: nothing new while offers are not live; else the fingerprint, removed offers and re-check (only when there are any)', () => {
    const before = { customer_id: 1, items: [{ product_id: 1 }], coupon_code: null, status: 'confirmed', order_version: undefined };
    assert.equal(JSON.stringify({ ...before, ...offerPayloadFields({ live: false, fingerprint: 'x', removedOfferIds: [3], recheck: true }) }), JSON.stringify(before));
    assert.deepEqual(offerPayloadFields({ live: true, fingerprint: 'none', removedOfferIds: [], recheck: false }), { offers_fingerprint: 'none' });
    assert.deepEqual(offerPayloadFields({ live: true, fingerprint: 'abc', removedOfferIds: [9, 3, 9], recheck: true }),
        { offers_fingerprint: 'abc', removed_offer_ids: [3, 9], recheck_offers: true });
    assert.deepEqual(offerPayloadFields({ live: true, fingerprint: null, removedOfferIds: [], recheck: false }), {});
});

test('offers are live with running offers in the store, saved or removed offers on the order, or an offers error', () => {
    assert.equal(offersLive({ offersActive: false, order: null, removedOffers: [], offersError: null }), false);
    assert.equal(offersLive({ offersActive: true, order: null }), true);
    assert.equal(offersLive({ offersActive: false, order: { order_offers: [{ id: 1 }] } }), true);
    assert.equal(offersLive({ offersActive: false, order: { order_offers: [] }, removedOffers: [{ offer_id: 3, name: 'X' }] }), true);
    assert.equal(offersLive({ offersActive: false, order: { order_offers: [] }, removedOffers: [] }), false);
    assert.equal(offersLive({ offersActive: false, order: null, offersError: 'The offers on this order changed ...' }), true);
});

// ---------------------------------------------------------------- the edit page before its first preview

test('seed: the saved order shows its offers before the first preview - each line its offer, discount, reward mark and units', () => {
    const order = {
        offer_discount_amount: '300.00',
        items: [
            { id: 1, product_id: 1, order_offer_id: 11, offer_discount_amount: '239.60', offer_units: 0, is_reward: false },
            { id: 2, product_id: 2, order_offer_id: 12, offer_discount_amount: '399.00', offer_units: 1, is_reward: false },
            { id: 3, product_id: 9, order_offer_id: 14, offer_discount_amount: '99.50', offer_units: 1, is_reward: true },
            { id: 4, product_id: 3, order_offer_id: null, offer_discount_amount: '0.00', offer_units: 0, is_reward: false },
        ],
        order_offers: [
            { id: 11, offer_id: 4, kind: 'item', name: 'Kurta 20%', type: 'percent_off', discount_amount: '239.60' },
            { id: 12, offer_id: 8, kind: 'item', name: 'Buy 2 Get 1', type: 'buy_x_get_y', discount_amount: '399.00' },
            { id: 13, offer_id: 5, kind: 'order', name: '300 off', type: 'amount_off', discount_amount: '300.00' },
            { id: 14, offer_id: 6, kind: 'reward', name: 'Free belt', type: 'order_reward', discount_amount: '99.50' },
        ],
    };
    const items = ['a', 'b', 'c', 'd'].map((k) => row({ _key: k }));
    const seed = seedFromSavedOrder(order, items);
    assert.deepEqual(seed.lines, {
        a: { offer_id: 4, discount: 239.6, reward: false, reward_units: 0 }, b: { offer_id: 8, discount: 399, reward: false, reward_units: 0 },
        c: { offer_id: 6, discount: 99.5, reward: true, reward_units: 1 }, d: { offer_id: null, discount: 0, reward: false, reward_units: 0 },
    });
    assert.deepEqual(seed.item_offers.map((o) => [o.offer_id, o.name, o.discount, o.lines, o.units, o.saved]),
        [[4, 'Kurta 20%', 239.6, { a: 239.6 }, {}, true], [8, 'Buy 2 Get 1', 399, { b: 399 }, { b: 1 }, true]]);
    assert.deepEqual(seed.order_offer, { offer_id: 5, name: '300 off', type: 'amount_off', discount: 300, tier_min: null, saved: true });
    assert.deepEqual([seed.reward.offer_id, seed.reward.discount, seed.reward.lines, seed.reward.saved], [6, 99.5, { c: { units: 1, discount: 99.5 } }, true]);
    assert.deepEqual(seed.offer_names, { 4: 'Kurta 20%', 8: 'Buy 2 Get 1', 5: '300 off', 6: 'Free belt' });
    assert.equal(seed.kept, true);
    assert.deepEqual(offerTotalsInput(items, seed), {
        lines: [{ discount: 239.6, reward: false }, { discount: 399, reward: false }, { discount: 99.5, reward: true }, { discount: 0, reward: false }],
        orderDiscount: 300,
    });
    // an order without offers: nothing to seed (its totals are computed as always)
    assert.equal(seedFromSavedOrder({ offer_discount_amount: '0.00', items: [{ id: 1, order_offer_id: null, offer_discount_amount: '0.00' }], order_offers: [] }, items), null);
    assert.equal(seedFromSavedOrder(null, items), null);
});

// ---------------------------------------------------------------- errors and the panel

test('a failed preview: what went wrong, by status', () => {
    assert.deepEqual([0, 401, 419, 403, 404, 422, 429, 500, 503].map(previewErrorKind),
        ['network', 'expired', 'expired', 'forbidden', 'missing', 'invalid', 'busy', 'server', 'server']);
    for (const kind of ['network', 'expired', 'forbidden', 'missing', 'invalid', 'busy', 'server']) {
        assert.ok(previewErrorText(kind).length > 10, kind);
    }
    assert.equal(previewErrorText('???'), previewErrorText('server'));
});

test('the panel: applied offers with kind and saving, removed ones, hints (Add reward), why others do not apply, no longer applies', () => {
    const result = keyPreviewResult({
        ...answer(),
        suggestions: [
            { type: 'reach_tier', offer_id: 5, missing: 43.6, message: 'Add ₹43.60 more to get ₹500 off ("300 off").' },
            { type: 'add_reward', offer_id: 6, tier_min: 999, product_id: 9, variant_id: null, qty: 1, special_price: 0, message: 'The order qualifies: add Belt for free ("Free belt").' },
            { type: 'add_reward', offer_id: 16, tier_min: 999, product_id: 12, variant_id: 32, qty: 1, special_price: 99, message: 'The order qualifies: add Lehenga for ₹99.' },
            { type: 'add_reward', offer_id: 17, tier_min: 999, product_id: 99, variant_id: null, qty: 1, special_price: 0, message: 'The order qualifies: add Hat for free.' },
        ],
        saved_not_applied: { 8: 'offer_not_running' }, offer_names: { ...answer().offer_names, 8: 'Old deal', 16: 'Lehenga deal', 17: 'Hat deal' },
    }, ['a', 'b', 'c']);
    const items = [row({ _key: 'a' }), row({ _key: 'b' })];
    const model = offersPanelModel({ result, removedOffers: [{ offer_id: 3, name: 'Saree 10%' }], isEdit: true, recheck: false, items, productById: products });
    assert.deepEqual(model.applied, [
        { offerId: 4, name: 'Kurta 20%', kind: 'item', kindLabel: OFFER_KIND_LABELS.item, saving: 239.6, saved: false },
        { offerId: 5, name: '300 off', kind: 'order', kindLabel: 'Order discount', saving: 300, saved: false },
        { offerId: 6, name: 'Free belt', kind: 'reward', kindLabel: 'Special price', saving: 99.5, saved: false },
    ]);
    assert.equal(model.saving, 639.1);
    assert.deepEqual(model.removed, [{ offerId: 3, name: 'Saree 10%' }]);
    assert.deepEqual(model.hints.map((h) => [h.type, h.message, h.add && { available: h.add.available, disabledReason: h.add.disabledReason }]), [
        ['reach_tier', 'Add ₹43.60 more to get ₹500 off ("300 off").', null],
        ['add_reward', 'The order qualifies: add Belt for free ("Free belt").', { available: true, disabledReason: null }],
        ['add_reward', 'The order qualifies: add Lehenga for ₹99.', { available: false, disabledReason: 'Out of stock' }],
        ['add_reward', 'The order qualifies: add Hat for free.', { available: false, disabledReason: 'Not available' }],
    ]);
    assert.deepEqual(model.hints[1].add.suggestion.product_id, 9);
    assert.deepEqual(model.notApplied, [{ offerId: 7, name: 'Kurta 10%', code: 'better_offer', reason: reasonText('better_offer') }]);
    assert.deepEqual(model.noLongerApplies, [{ offerId: 8, name: 'Old deal', code: 'offer_not_running', reason: reasonText('offer_not_running') }]);
    assert.equal(model.showRecheck, true);
    // a new order never offers a re-check; nor an edit already being re-checked
    assert.equal(offersPanelModel({ result, isEdit: false, items, productById: products }).showRecheck, false);
    assert.equal(offersPanelModel({ result, isEdit: true, recheck: true, items, productById: products }).showRecheck, false);
    // a reward row already on the order: no second Add
    const withReward = offersPanelModel({ result, isEdit: false, items: [...items, row({ _key: 'z', product_id: 9, reward: true })], productById: products });
    assert.equal(withReward.hints[1].add.already, true);
    assert.equal(withReward.hints[1].add.available, false);
    // nothing checked yet
    assert.deepEqual(offersPanelModel({ result: null, removedOffers: [], isEdit: false, items, productById: products }),
        { applied: [], saving: 0, removed: [], hints: [], notApplied: [], noLongerApplies: [], showRecheck: false, recheck: false });
});

test('reasons are plain words; an unknown one still reads', () => {
    for (const code of ['minimum_not_reached', 'no_tier_reached', 'better_offer', 'not_enough_items', 'no_matching_items', 'order_discount_taken',
        'kept_saved_offer', 'no_usable_reward', 'reward_not_in_cart', 'invalid_settings', 'offer_not_running', 'unknown_terms']) {
        assert.ok(reasonText(code).length > 10 && !reasonText(code).includes('_'), code);
    }
    assert.equal(reasonText('something_new'), "It doesn't apply to this order.");
});

test('D3 notes under Order Discount: the order offer in the slot, or the order offers a coupon / manual discount keeps out', () => {
    const result = keyPreviewResult(answer(), ['a', 'b', 'c']);
    assert.equal(orderDiscountNote({ result, slotTaken: false, format: (v) => `₹${v}` }),
        'The offer "300 off" takes ₹300 off this order. A coupon or a manual discount replaces it.');
    const taken = keyPreviewResult({ ...answer(), order_offer: null, not_applied: { 5: 'order_discount_taken', 7: 'better_offer' } }, ['a']);
    assert.equal(orderDiscountNote({ result: taken, slotTaken: true, format: (v) => `₹${v}` }),
        'The offer "300 off" doesn\'t apply while the order has a coupon or a manual discount: an order gets one or the other.');
    assert.equal(orderDiscountNote({ result: null, slotTaken: false }), null);
    assert.equal(orderDiscountNote({ result: keyPreviewResult({ ...answer(), order_offer: null }, ['a']), slotTaken: false }), null);
});
