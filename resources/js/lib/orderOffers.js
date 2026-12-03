// Offers Phase 3: the order form's offers - what Form.jsx sends to the offers preview (POST /orders/offers-preview, or
// /orders/{order}/offers-preview for an edit) and with a save, how a preview answer is read back onto the form rows, the reward
// rows, the save gate and the offers panel's content. Pure (no React, no fetch), so node can test it directly:
//   node --test tests/js/orderOffers.test.mjs   (and tests/js/orderOfferTotals.test.mjs for the totals with offers)
// The server decides (App\Services\OrderOfferPricing - the same pricing for the preview and the save); the form shows its
// answer and sends back the fingerprint of what it showed (Q9), so a save is refused when the offers changed since.
import { cleanOrderLine, lineAmount, round2 } from './orderTotals.js';
import { lineStock, stockKey } from './orderStock.js';
import { formatRupees } from './offers.js';

/** Typing (a quantity, a price, a discount) is checked once it pauses this long; any other change at once. */
export const PREVIEW_DEBOUNCE_MS = 350;

/** What each offer applied to an order does (order_offers.kind), as Orders/Show.jsx names it. */
export const OFFER_KIND_LABELS = { item: 'Item offer', order: 'Order discount', reward: 'Special price' };

// Why an offer doesn't apply (OfferCalculator's reason codes, OrderOfferPricing's offer_not_running / unknown_terms)
const REASONS = {
    minimum_not_reached: "The order hasn't reached its minimum order value yet.",
    no_tier_reached: "The order hasn't reached its first order value yet.",
    better_offer: 'Another offer gives a bigger saving.',
    not_enough_items: "There aren't enough of its items in the order yet.",
    no_matching_items: 'None of its items are in the order.',
    order_discount_taken: 'The order has a coupon or a manual discount: an order gets one or the other.',
    kept_saved_offer: 'This order keeps the offer it was saved with.',
    no_usable_reward: "Its reward item can't be sold right now.",
    reward_not_in_cart: 'The order qualifies: add the reward item to use it.',
    invalid_settings: 'Its settings need attention.',
    offer_not_running: 'It has ended, been switched off or been deleted since it was added.',
    unknown_terms: "Its saved terms can't be read.",
};

/** A reason code in plain words. */
export function reasonText(code) {
    return REASONS[code] ?? "It doesn't apply to this order.";
}

const ERROR_TEXT = {
    network: 'Check the internet connection, then try again.',
    expired: 'The page has expired. Reload it, then try again.',
    forbidden: "You don't have permission to check the offers of this order.",
    missing: 'This order no longer exists. Reload the page.',
    invalid: "The order's lines could not be read for offers.",
    busy: 'Too many checks at once. Wait a moment, then try again.',
    server: 'Something went wrong while checking. Try again.',
};

/** What went wrong with a preview request, by its HTTP status (0: no answer at all). */
export function previewErrorKind(status) {
    if (!status) return 'network';
    if (status === 401 || status === 419) return 'expired';
    if (status === 403) return 'forbidden';
    if (status === 404) return 'missing';
    if (status === 422) return 'invalid';
    if (status === 429) return 'busy';
    return 'server';
}

/** previewErrorKind() in plain words. */
export function previewErrorText(kind) {
    return ERROR_TEXT[kind] ?? ERROR_TEXT.server;
}

/** The save gate's notice when the offers changed the total while the save waited for them. total: already formatted. */
export function totalChangedNotice(total) {
    return `The offers changed the total to ${total}. Check it and save again.`;
}

// ---------------------------------------------------------------- what is sent

/** Offer ids as whole numbers above 0, once each, ascending (as the server keeps them). */
export function offerIdList(ids) {
    const out = new Set();
    for (const id of ids ?? []) {
        const n = Number(id);
        if (id !== null && id !== '' && Number.isInteger(n) && n > 0) out.add(n);
    }
    return [...out].sort((a, b) => a - b);
}

/** One form row as the form submits it: exactly cleanOrderLine(), plus reward: true on a line added as an offer's reward. */
export function submittedOrderLine(item) {
    return { ...cleanOrderLine(item), ...(item.reward ? { reward: true } : {}) };
}

/** The lines a save sends: while offers are not live exactly as before (no reward key), else with the reward marks. */
export function submittedItems(items, live) {
    return items.map(live ? submittedOrderLine : cleanOrderLine);
}

/**
 * The offers preview's request body: the lines as the save submits them, each with its row key (the server keys its answer
 * by position; the keys let the form read it back onto its rows), the order-discount slot exactly as the save sends it (a
 * coupon code, the manual discount), the offers removed from the order, "Re-check offers" and the status being saved.
 */
export function offerPreviewBody({ items, couponCode, discountType, discountValue, removedOfferIds = [], recheck = false, status }) {
    return {
        items: items.map((row) => ({ ...submittedOrderLine(row), key: row._key })),
        coupon_code: couponCode || null,
        discount_type: discountValue > 0 ? discountType : null,
        discount_value: parseFloat(discountValue) || 0,
        removed_offer_ids: offerIdList(removedOfferIds),
        recheck_offers: !!recheck,
        status: status || 'confirmed',
    };
}

/**
 * How long to wait before asking the preview about $next (the body last asked about, or scheduled: $prev): at once for a
 * change of product, variant or reward mark, a line added or removed, a removed / restored offer, "Re-check offers", the
 * status or a coupon code started / cleared; PREVIEW_DEBOUNCE_MS for typing (quantities, prices, discounts, a coupon code).
 */
export function previewDelay(prev, next) {
    if (!prev) return 0;
    if (prev.items.length !== next.items.length) return 0;
    for (let i = 0; i < next.items.length; i++) {
        const a = prev.items[i];
        const b = next.items[i];
        if (a.key !== b.key || a.product_id !== b.product_id || (a.variant_id ?? null) !== (b.variant_id ?? null) || !!a.reward !== !!b.reward) return 0;
    }
    if (JSON.stringify(prev.removed_offer_ids) !== JSON.stringify(next.removed_offer_ids)) return 0;
    if (prev.recheck_offers !== next.recheck_offers || prev.status !== next.status) return 0;
    if (!prev.coupon_code !== !next.coupon_code) return 0;
    return PREVIEW_DEBOUNCE_MS;
}

/**
 * The save's offer fields: none while offers are not live (the payload of before); else the fingerprint of the offers shown
 * and - only when there are any - the removed offers and "Re-check offers" (left out, the server reads them as none / no).
 */
export function offerPayloadFields({ live, fingerprint, removedOfferIds = [], recheck = false }) {
    if (!live) return {};
    const removed = offerIdList(removedOfferIds);
    return {
        ...(typeof fingerprint === 'string' ? { offers_fingerprint: fingerprint } : {}),
        ...(removed.length ? { removed_offer_ids: removed } : {}),
        ...(recheck ? { recheck_offers: true } : {}),
    };
}

/** Whether the form checks offers: the store may run some, the edited order has saved or removed offers, or a save was refused for them. */
export function offersLive({ offersActive = false, order = null, removedOffers = [], offersError = null }) {
    return !!offersActive || (order?.order_offers?.length ?? 0) > 0 || (removedOffers?.length ?? 0) > 0
        || (order?.removed_offer_ids?.length ?? 0) > 0 || !!offersError;
}

// ---------------------------------------------------------------- reading the answer back

const rekey = (map, keys) => {
    const out = {};
    for (const [index, value] of Object.entries(map ?? {})) {
        const key = keys[Number(index)];
        if (key !== undefined) out[key] = value;
    }
    return out;
};

/** The item a row has - what an answer about it was worked out for (product, variant, reward mark). */
const rowItem = (row) => ({ product_id: row.product_id ?? null, variant_id: row.variant_id || null, reward: !!row.reward });

/**
 * The preview's answer read back onto the form rows: its maps by position (lines, ignored_lines, each item offer's lines /
 * units, the reward's lines, each warning's line) keyed by the row keys that were sent ($keys, in order), and its row errors
 * (items.N.field) as rowErrors { row key: { field: message } }. Everything else as the server sent it. $sentItems (optional,
 * the rows as they were sent, in the same order): kept as sent { row key: item } - a row's offer then counts only while the
 * row still has that item (lineFor()).
 */
export function keyPreviewResult(payload, keys, sentItems = null) {
    if (!payload) return null;
    const sent = sentItems ? Object.fromEntries(sentItems.map((row, i) => [keys[i], rowItem(row)]).filter(([key]) => key !== undefined)) : null;
    const rowErrors = {};
    for (const [field, message] of Object.entries(payload.errors ?? {})) {
        const m = /^items\.(\d+)\.(.+)$/.exec(field);
        const key = m ? keys[Number(m[1])] : undefined;
        if (key !== undefined) (rowErrors[key] ??= {})[m[2]] = message;
    }
    return {
        ...payload,
        lines: rekey(payload.lines, keys),
        ignored_lines: rekey(payload.ignored_lines, keys),
        item_offers: (payload.item_offers ?? []).map((offer) => ({ ...offer, lines: rekey(offer.lines, keys), units: rekey(offer.units, keys) })),
        reward: payload.reward ? { ...payload.reward, lines: rekey(payload.reward.lines, keys) } : null,
        warnings: (payload.warnings ?? []).map((w) => ({ ...w, line: keys[Number(w.line)] ?? w.line })),
        rowErrors,
        keys: [...keys],
        ...(sent ? { sent } : {}),
    };
}

/**
 * The answer's line for a row - while the row still has the item the answer was worked out for (a product, variant or reward
 * mark changed since: none until the next answer; a quantity or price typed: still the answer's line until then).
 */
function lineFor(result, row) {
    const line = result?.lines?.[row._key];
    return line && !changedSince(result, row) ? line : null;
}

/** The row's item (product, variant, reward mark) is no longer the one the answer was worked out for. */
function changedSince(result, row) {
    const sent = result?.sent?.[row._key];
    if (!sent) return false;
    const now = rowItem(row);
    return sent.product_id !== now.product_id || sent.variant_id !== now.variant_id || sent.reward !== now.reward;
}

/**
 * A row's manual line discount as the offers engine counts it, in whole paise: the save's amount for the submitted line
 * (OrderOfferPricing::manualLineDiscount(): a percentage of qty x unit price, else the flat value), made the line's exact
 * reduction (engineLines(): round(gross - DiscountLimits::money(gross - amount), 2)), then OfferCalculator's paise(). A line
 * with one (not 0) gets no item offer and can't be a reward (R4); a discount under half a paisa is none - such a line keeps
 * its offer, and the save takes the offer off it.
 */
export function engineManualPaise(row) {
    const line = cleanOrderLine(row);
    const gross = line.qty * line.unit_price;
    const amount = line.line_discount_value > 0
        ? (line.line_discount_type === 'percent' ? line.qty * line.unit_price * (line.line_discount_value / 100) : line.line_discount_value)
        : 0;
    return Math.round(round2(gross - round2(gross - amount)) * 100);
}

/**
 * orderTotals()'s offers input from an answer (keyed by row key): each row's offer discount - none on a row with a manual
 * line discount as the engine counts it (R4: such a line gets no item offer and can't be a reward; engineManualPaise()), nor
 * on a row whose item changed since the answer - and the order-discount offer. null without an answer.
 */
export function offerTotalsInput(items, result) {
    if (!result) return null;
    return {
        lines: items.map((row) => {
            const line = lineFor(result, row);
            const manual = engineManualPaise(row) !== 0;
            return { discount: !line || manual ? 0 : Number(line.discount) || 0, reward: !!line?.reward };
        }),
        orderDiscount: Number(result.order_offer?.discount) || 0,
    };
}

const offerName = (result, id) => {
    if (id === null || id === undefined || !result) return null;
    const applied = [...(result.item_offers ?? []), result.order_offer, result.reward].find((o) => o && Number(o.offer_id) === Number(id));
    return applied?.name ?? result.offer_names?.[id] ?? null;
};

/**
 * What each row shows of the offers, by row key: the discount counted in the totals ($input: offerTotalsInput()), its offer
 * and name, whether it is a reward line and its units at the special price, the preview's errors for it, and - for a reward
 * line with more units than the offer covers - the quantity that fixes it.
 */
export function offerRowsInfo(items, result, input) {
    const out = {};
    if (!result) return out;
    items.forEach((row, i) => {
        const line = lineFor(result, row);
        const reward = !!line?.reward;
        const units = reward ? Number(line.reward_units) || 0 : 0;
        const qty = parseInt(row.qty) || 1;
        const offerId = line?.offer_id ?? null;
        out[row._key] = {
            discount: input?.lines?.[i]?.discount ?? 0,
            offerId,
            offerName: offerName(result, offerId),
            reward,
            rewardName: reward ? (result.reward && Number(result.reward.offer_id) === Number(offerId) ? result.reward.name : offerName(result, offerId)) : null,
            rewardUnits: units,
            errors: changedSince(result, row) ? [] : Object.values(result.rowErrors?.[row._key] ?? {}),
            fixQty: reward && units > 0 && units < qty ? units : null,
        };
    });
    return out;
}

// ---------------------------------------------------------------- reward rows

/**
 * The row Add reward puts on the order for an add_reward hint: the reward item at its REGULAR price (a simple product's
 * selling_price, a variant's price - the special price comes off as the offer's discount), the tier's quantity, marked as a
 * reward. Without a row key (the form adds it). null when the item is not in the form's product list.
 */
export function rewardRow(reward, productById) {
    const product = productById?.[reward.product_id];
    if (!product) return null;
    let price = product.selling_price;
    if (reward.variant_id) {
        const variant = (product.variants ?? []).find((v) => v.id === reward.variant_id);
        if (!variant) return null;
        price = variant.price;
    }
    return {
        product_id: reward.product_id,
        variant_id: reward.variant_id ?? null,
        qty: Number(reward.qty) || 1,
        unit_price: price ?? '',
        line_discount_type: 'flat',
        line_discount_value: 0,
        reward: true,
    };
}

/**
 * Q8: the reward item is short - what is available for this order (orderStock.js lineStock(): on hand, plus what an edited
 * delivered order took back ($ownTaken by stock key), less what other Confirmed orders reserve) less the units already on the
 * order's rows of that item is under the tier's quantity. Never short when the order needs no stock (cancelled) or the item
 * has no stock row to tell (the server decides).
 */
export function rewardStockShort({ product, variantId = null, qty = 1, items = [], productById = {}, reservedStock = {}, ownTaken = {}, needsStock = true }) {
    if (!needsStock || !product) return false;
    const key = stockKey(product, variantId ?? null);
    if (!key) return false;
    const stock = lineStock({ product, variantId: variantId ?? null, reservedStock, ownTaken: Number(ownTaken?.[key]) || 0 });
    if (!stock) return false;
    const onRows = items
        .filter((row) => row.product_id && stockKey(productById[row.product_id], row.variant_id ?? null) === key)
        .reduce((sum, row) => sum + (parseInt(row.qty) || 0), 0);
    return stock.available - onRows < (Number(qty) || 1);
}

/**
 * The name of the saved offer a reward line of the edited order was given for (its order_offers row), or null - the row's
 * badge keeps it once an answer no longer names the line's offer (the order doesn't earn the reward now).
 */
export function savedRewardName(order, item) {
    if (!item?.is_reward || item.order_offer_id === null || item.order_offer_id === undefined) return null;
    return (order?.order_offers ?? []).find((r) => Number(r.id) === Number(item.order_offer_id))?.name ?? null;
}

/** The order already has a reward row of this item. */
export function hasRewardRow(items, productId, variantId) {
    return items.some((row) => row.reward && row.product_id === productId && (row.variant_id ?? null) === (variantId ?? null));
}

/** The variants a row's picker hides: those of the other rows of the same product with the same reward mark. */
export function usedVariantIds(allItems, item) {
    return allItems
        .filter((other) => other._key !== item._key && other.product_id === item.product_id && other.variant_id && !!other.reward === !!item.reward)
        .map((other) => other.variant_id);
}

/** The row a scanned item bumps: a normal row of that product / variant (never a reward row), or null (a new row). */
export function scannerTarget(items, productId, variantId) {
    return items.find((row) => !row.reward && row.product_id === productId && (row.variant_id ?? null) === (variantId ?? null)) ?? null;
}

// ---------------------------------------------------------------- the save gate

/**
 * Whether a save may go: 'failed' (the offers could not be checked for the form as it is - blocked, Retry), 'wait' (no
 * answer that counts yet for the form as it is - answerCounts()), 'changed' (the answer changed the grand total from the one
 * shown when Save was clicked - not saved, the notice asks to check it) or 'proceed'.
 */
export function submitGate({ fresh, failed, shownTotal, total }) {
    if (failed) return 'failed';
    if (!fresh) return 'wait';
    if (round2(shownTotal) !== round2(total)) return 'changed';
    return 'proceed';
}

/** How old a kept answer may be when the form comes back to its state and uses it again without asking (ms). */
export const ANSWER_REUSE_MS = 30000;

/**
 * Whether a kept offers answer about a form state is the form's own answer while the form is at that state (the one shown
 * as it, and fresh for the save gate and coupon Apply): one that came during this visit of the state counts until the form
 * changes; one kept from an earlier visit only when it is a good answer at most ANSWER_REUSE_MS old as the form came back -
 * else the state is asked about again (a failure from an earlier visit too: coming back is a change). answer: { ok, at,
 * visit } (visit 0: it came while the form was at another state); visit: { n, since } - this visit's number and when it began.
 */
export function answerCounts(answer, visit) {
    if (!answer || !visit) return false;
    if (answer.visit === visit.n) return true;
    return !!answer.ok && visit.since - answer.at <= ANSWER_REUSE_MS;
}

/**
 * The offers result the form shows - its rows, panel and totals (null while offers are not live): the answer shown ($shown:
 * the form's own, else the newest while a newer check is on its way), else the edited order's saved offers ($seed). While the
 * edit page is as it opened ($unchanged: a save then goes at once with the page's fingerprint of the saved offers, the KEPT
 * path) only an answer about the form as it is ($bodyKey), else the saved offers - never another state's answer, so the
 * totals shown are the ones that save keeps.
 */
export function shownOfferResult({ live, shown = null, bodyKey, unchanged = false, seed = null }) {
    if (!live) return null;
    if (unchanged && shown?.key !== bodyKey) return seed;
    return shown?.result ?? seed;
}

// ---------------------------------------------------------------- the edit page before its first preview

const money = (value) => round2(Number(value) || 0);

/**
 * The edited order's saved offers in the preview's shape (keyed by the form's row keys), so the form shows them - and its
 * totals are the saved ones - before its first preview answers: each line its offer (order_offer_id -> order_offers row), offer
 * discount, reward mark and units; the item offers, the order-discount offer (orders.offer_discount_amount) and the reward,
 * all saved. $items: the form's rows, built from order.items in the same order. null when the order has no offers.
 */
export function seedFromSavedOrder(order, items) {
    const rows = order?.order_offers ?? [];
    if (!order || rows.length === 0) return null;
    const rowById = new Map(rows.map((r) => [Number(r.id), r]));
    const lines = {};
    const itemParts = {};
    const itemUnits = {};
    const rewardParts = {};
    (order.items ?? []).forEach((item, i) => {
        const key = items[i]?._key;
        if (key === undefined) return;
        const row = item.order_offer_id === null || item.order_offer_id === undefined ? null : rowById.get(Number(item.order_offer_id)) ?? null;
        const discount = money(item.offer_discount_amount);
        const units = Number(item.offer_units) || 0;
        lines[key] = { offer_id: row ? Number(row.offer_id) : null, discount, reward: !!item.is_reward, reward_units: row?.kind === 'reward' ? units : 0 };
        if (row?.kind === 'item') {
            (itemParts[row.id] ??= {})[key] = discount;
            itemUnits[row.id] ??= {};
            if (units > 0) itemUnits[row.id][key] = units;
        } else if (row?.kind === 'reward') {
            (rewardParts[row.id] ??= {})[key] = { units, discount };
        }
    });
    const applied = (r) => ({ offer_id: Number(r.offer_id), name: r.name, type: r.type });
    const orderRow = rows.find((r) => r.kind === 'order');
    const rewardRowSaved = rows.find((r) => r.kind === 'reward');
    return {
        fingerprint: null,
        kept: true,
        seeded: true,
        lines,
        item_offers: rows.filter((r) => r.kind === 'item').map((r) => ({ ...applied(r), discount: money(r.discount_amount), lines: itemParts[r.id] ?? {},
            units: itemUnits[r.id] ?? {}, saved: true })),
        order_offer: orderRow ? { ...applied(orderRow), discount: money(order.offer_discount_amount), tier_min: null, saved: true } : null,
        reward: rewardRowSaved ? { ...applied(rewardRowSaved), discount: money(rewardRowSaved.discount_amount), tier_min: null, special_price: null,
            lines: rewardParts[rewardRowSaved.id] ?? {}, saved: true } : null,
        suggestions: [],
        warnings: [],
        not_applied: {},
        saved_not_applied: {},
        ignored_lines: {},
        offer_names: Object.fromEntries(rows.map((r) => [Number(r.offer_id), r.name])),
        removed_offers: [],
        errors: {},
        rowErrors: {},
        keys: items.map((row) => row._key),
        sent: Object.fromEntries(items.map((row) => [row._key, rowItem(row)])),
    };
}

// ---------------------------------------------------------------- the offers panel

const paise = (v) => Math.round((Number(v) || 0) * 100);

/**
 * What the offers panel shows for an answer (keyed by row key, or the seed): the applied offers (name, kind, saving, saved),
 * their total saving, the offers removed from the order ($removedOffers [{offer_id, name}]), the hints (an add_reward one
 * with what its Add button may do: available, or disabled - 'Out of stock' (Q8) / 'Not available' - or already on the order),
 * why the other offers don't apply, the saved offers that no longer apply (an edit) and whether "Re-check offers" is shown
 * (an edit, not already re-checking). $items / $productById / $reservedStock / $ownTaken / $needsStock: for the reward's stock.
 */
export function offersPanelModel({ result, removedOffers = [], isEdit = false, recheck = false, items = [], productById = {}, reservedStock = {},
    ownTaken = {}, needsStock = true }) {
    const nameOf = (id) => offerName(result, id) ?? removedOffers.find((r) => Number(r.offer_id) === Number(id))?.name ?? 'Offer';
    const applied = [];
    for (const o of result?.item_offers ?? []) {
        applied.push({ offerId: Number(o.offer_id), name: o.name, kind: 'item', kindLabel: OFFER_KIND_LABELS.item, saving: money(o.discount), saved: !!o.saved });
    }
    if (result?.order_offer) {
        const o = result.order_offer;
        applied.push({ offerId: Number(o.offer_id), name: o.name, kind: 'order', kindLabel: OFFER_KIND_LABELS.order, saving: money(o.discount), saved: !!o.saved });
    }
    if (result?.reward) {
        const o = result.reward;
        applied.push({ offerId: Number(o.offer_id), name: o.name, kind: 'reward', kindLabel: OFFER_KIND_LABELS.reward, saving: money(o.discount), saved: !!o.saved });
    }
    const hints = (result?.suggestions ?? []).map((s, i) => {
        const hint = { key: `${s.type}:${s.offer_id}:${i}`, type: s.type, offerId: Number(s.offer_id), message: s.message, saved: !!s.saved, add: null };
        if (s.type === 'add_reward') {
            const product = productById[s.product_id];
            const variantOk = !s.variant_id || (product?.variants ?? []).some((v) => v.id === s.variant_id);
            const already = hasRewardRow(items, s.product_id, s.variant_id ?? null);
            const short = product && variantOk
                ? rewardStockShort({ product, variantId: s.variant_id ?? null, qty: s.qty, items, productById, reservedStock, ownTaken, needsStock })
                : false;
            const disabledReason = !product || !variantOk ? 'Not available' : short ? 'Out of stock' : null;
            hint.add = { suggestion: s, offerName: nameOf(s.offer_id), already, available: !already && disabledReason === null, disabledReason };
        }
        return hint;
    });
    const listed = (map) => Object.entries(map ?? {}).map(([id, code]) => ({ offerId: Number(id), name: nameOf(id), code, reason: reasonText(code) }));
    return {
        applied,
        saving: applied.reduce((sum, o) => sum + paise(o.saving), 0) / 100,
        removed: removedOffers.map((r) => ({ offerId: Number(r.offer_id), name: r.name })),
        hints,
        notApplied: listed(result?.not_applied),
        noLongerApplies: listed(result?.saved_not_applied),
        showRecheck: !!isEdit && !recheck && !!result,
        recheck: !!recheck,
    };
}

/**
 * D3, the note under Order Discount: the order-discount offer holding the slot ("... takes ₹Y off this order. A coupon or a
 * manual discount replaces it."), or - while a coupon / manual discount holds it - the order-discount offers it keeps out.
 * null when neither. $format: money as shown (default formatRupees).
 */
export function orderDiscountNote({ result, slotTaken, format = formatRupees }) {
    if (!result) return null;
    if (!slotTaken) {
        const o = result.order_offer;
        return o ? `The offer "${o.name}" takes ${format(money(o.discount))} off this order. A coupon or a manual discount replaces it.` : null;
    }
    const names = Object.entries(result.not_applied ?? {}).filter(([, code]) => code === 'order_discount_taken')
        .map(([id]) => offerName(result, id) ?? 'Offer');
    if (result.order_offer && !names.includes(result.order_offer.name)) names.push(result.order_offer.name);
    if (names.length === 0) return null;
    const quoted = names.map((n) => `"${n}"`);
    const list = quoted.length === 1 ? quoted[0] : `${quoted.slice(0, -1).join(', ')} and ${quoted[quoted.length - 1]}`;
    return `The offer${names.length === 1 ? '' : 's'} ${list} ${names.length === 1 ? "doesn't" : "don't"} apply while the order has a coupon or a manual discount: `
        + 'an order gets one or the other.';
}

/** Units on the rows of an edited DELIVERED order by stock key - what it took comes back before its new lines apply (M6). */
export function ownTakenByStockKey(order, productById) {
    const out = {};
    if (order?.status !== 'delivered') return out;
    for (const item of order.items ?? []) {
        const key = stockKey(productById[item.product_id], item.variant_id ?? null);
        if (key) out[key] = (out[key] ?? 0) + (Number(item.qty) || 0);
    }
    return out;
}

/** A row's amount before its offer (after its manual line discount), rounded as the saved line - the struck-through amount. */
export function grossLineTotal(item) {
    return round2(lineAmount(item));
}
