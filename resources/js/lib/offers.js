// Offers Phase 1: labels, plain-language summaries and form state for the offers pages (Vendor/Offers/Index + Form).
// Display only - the server (App\Services\OfferService) validates and saves. No imports, so node can test it directly:
//   node --test tests/js/offers.test.mjs

export const OFFER_TYPES = [
    { value: 'percent_off', label: 'Percentage discount', example: 'e.g. 20% off a category, or 10% off the whole order' },
    { value: 'amount_off', label: 'Fixed amount off', example: 'e.g. ₹500 off orders of ₹3,999 or more' },
    { value: 'buy_x_get_y', label: 'Buy X Get Y', example: 'e.g. Buy 2 Get 1 Free' },
    { value: 'order_reward', label: 'Special price on order value', example: 'e.g. a chosen product for ₹99 on orders of ₹4,999 or more' },
];

export const TYPE_LABELS = Object.fromEntries(OFFER_TYPES.map((t) => [t.value, t.label]));

export const SCOPE_OPTIONS = [
    { value: 'order', label: 'Whole order' },
    { value: 'products', label: 'Selected products' },
    { value: 'categories', label: 'Selected categories' },
];

export const BUY_SCOPE_OPTIONS = [
    { value: 'order', label: 'Any product' },
    { value: 'products', label: 'Selected products' },
    { value: 'categories', label: 'Selected categories' },
];

export const GET_SCOPE_OPTIONS = [
    { value: 'same', label: 'The same items' },
    { value: 'products', label: 'Other products' },
    { value: 'categories', label: 'Other categories' },
];

export const STATUS_META = {
    active: { label: 'Active', color: 'success' },
    scheduled: { label: 'Scheduled', color: 'blue' },
    expired: { label: 'Expired', color: 'gray' },
    inactive: { label: 'Inactive', color: 'gray' },
};

export const TIERS_MAX = 10;

/** ₹ with Indian digit grouping, paise only when there are any: ₹3,999 · ₹1,00,000 · ₹99.50 (as OfferService::rupees). */
export function formatRupees(value) {
    const amount = Number(value) || 0;
    const hasPaise = Math.round(Math.abs(amount) * 100) % 100 !== 0;
    return '₹' + amount.toLocaleString('en-IN', { minimumFractionDigits: hasPaise ? 2 : 0, maximumFractionDigits: 2 });
}

/** 20 -> "20%", 12.5 -> "12.5%". */
export function formatPercent(value) {
    return `${Number(value)}%`;
}

/** "Cap", "Cap and Shirt", "Cap, Shirt and 3 more" - names of a selection (deleted rows, without a name, are skipped). */
export function listNames(items = [], max = 2) {
    const names = items.map((i) => i?.name).filter(Boolean);
    if (names.length <= 1) return names[0] ?? '';
    if (names.length <= max) return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
    return `${names.slice(0, max).join(', ')} and ${names.length - max} more`;
}

function selectionText(scope, items) {
    if (scope === 'categories') return `${items.length === 1 ? 'category' : 'categories'} ${listNames(items)}`;
    return listNames(items);
}

const minText = (offer) => (Number(offer.min_order_value) > 0 ? ` · orders of ${formatRupees(offer.min_order_value)} or more` : '');

/** P5 Quantity Tiers: an offer row's quantity tiers ([{min_qty, discount_value}], as the list / form send them), lowest first. */
export function quantityTiersOf(offer) {
    return (offer?.tiers ?? []).filter((t) => t.min_qty !== null && t.min_qty !== undefined)
        .slice().sort((a, b) => Number(a.min_qty) - Number(b.min_qty));
}

/** One line describing an offer row of the list (the row the server's OfferController::listRow() sends). */
export function offerSummary(offer) {
    const quantity = quantityTiersOf(offer); // P5 Quantity Tiers
    switch (offer.type) {
        case 'percent_off': {
            const on = offer.applies_to === 'order' ? 'the whole order' : selectionText(offer.applies_to, offer.targets);
            const cap = Number(offer.max_discount) > 0 ? ` · up to ${formatRupees(offer.max_discount)} off` : '';
            if (quantity.length) {
                return `${quantity.map((t) => `${t.min_qty}+ items: ${formatPercent(t.discount_value)} off`).join(' · ')} — ${on}${cap}${minText(offer)}`;
            }
            return `${formatPercent(offer.discount_value)} off ${on}${cap}${minText(offer)}`;
        }
        case 'amount_off': {
            if (offer.applies_to !== 'order' && quantity.length) {
                return `${quantity.map((t) => `${t.min_qty}+ items: ${formatRupees(t.discount_value)} off each`).join(' · ')} — ${selectionText(offer.applies_to, offer.targets)}${minText(offer)}`;
            }
            if (offer.applies_to === 'order') {
                return (offer.tiers ?? []).map((t) => (Number(t.min_order_value) > 0
                    ? `${formatRupees(t.discount_value)} off orders of ${formatRupees(t.min_order_value)} or more`
                    : `${formatRupees(t.discount_value)} off any order`)).join(' · ');
            }
            return `${formatRupees(offer.discount_value)} off each unit of ${selectionText(offer.applies_to, offer.targets)}${minText(offer)}`;
        }
        case 'buy_x_get_y': {
            const reward = Number(offer.get_discount_percent) >= 100 ? 'free' : `at ${formatPercent(offer.get_discount_percent)} off`;
            const repeats = offer.max_uses_per_order ? ` · up to ${offer.max_uses_per_order} time${offer.max_uses_per_order === 1 ? '' : 's'} per order` : '';
            const buyFrom = offer.applies_to === 'order' ? '' : ` · on ${selectionText(offer.applies_to, offer.targets)}`;
            if (offer.get_applies_to === 'same' || !offer.get_applies_to) {
                return `Buy ${offer.buy_qty} Get ${offer.get_qty} ${reward}${buyFrom}${repeats}${minText(offer)}`;
            }
            const buy = offer.applies_to === 'order' ? 'any products' : selectionText(offer.applies_to, offer.targets);
            return `Buy ${offer.buy_qty} of ${buy}, get ${offer.get_qty} of ${selectionText(offer.get_applies_to, offer.get_targets)} ${reward}${repeats}${minText(offer)}`;
        }
        case 'order_reward':
            return (offer.tiers ?? []).map((t) => {
                const item = `${Number(t.reward_qty) > 1 ? `${t.reward_qty} × ` : ''}${t.reward_name ?? 'a deleted product'}`;
                const price = Number(t.reward_price) > 0 ? `for ${formatRupees(t.reward_price)}` : 'free';
                return `Orders of ${formatRupees(t.min_order_value)} or more: ${item} ${price}`;
            }).join(' · ');
        default:
            return '';
    }
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "2026-12-05 10:00" -> "5 Dec 2026, 10:00" - read as written (no time-zone conversion). */
export function formatDateTime(value) {
    const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(value ?? '');
    if (!m) return value ?? '';
    return `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${m[1]}, ${m[4]}:${m[5]}`;
}

/** The schedule column: "Always", "From …", "Until …" or "… – …". */
export function scheduleText(offer) {
    if (offer.starts_at && offer.ends_at) return `${formatDateTime(offer.starts_at)} – ${formatDateTime(offer.ends_at)}`;
    if (offer.starts_at) return `From ${formatDateTime(offer.starts_at)}`;
    if (offer.ends_at) return `Until ${formatDateTime(offer.ends_at)}`;
    return 'Always';
}

/** Whether the type's settings are order-value tiers (fixed amount off the whole order, or special-price rewards). */
export function isTiered(type, appliesTo) {
    return (type === 'amount_off' && appliesTo === 'order') || type === 'order_reward';
}

/** P5 Quantity Tiers: whether the offer can discount by quantity - a percentage / fixed amount on chosen products or categories. */
export function isQuantityEligible(type, appliesTo) {
    return (type === 'percent_off' || type === 'amount_off') && (appliesTo === 'products' || appliesTo === 'categories');
}

let tierKey = 0;

/** An empty tier row (the key only identifies the row in the form; it is never sent). */
export function newTier() {
    tierKey += 1;
    return { key: `tier-${tierKey}`, min_order_value: '', discount_value: '', reward_product_id: null, reward_variant_id: null, reward_price: '', reward_qty: '1' };
}

/** P5 Quantity Tiers: an empty quantity tier row - from how many items, and its % / ₹ off each (the key is never sent). */
export function newQuantityTier() {
    tierKey += 1;
    return { key: `qty-tier-${tierKey}`, min_qty: '', discount_value: '' };
}

const text = (value) => (value === null || value === undefined ? '' : String(value));

/** The form's starting values: the edited offer's (the server's OfferController::formOffer()), or a new offer's defaults. */
export function initialOfferForm(offer = null) {
    // P5 Quantity Tiers: an offer's quantity tiers go to their own rows (qty_tiers); the order-value tier rows stay as they were
    const quantity = quantityTiersOf(offer).map((t) => ({ ...newQuantityTier(), min_qty: text(t.min_qty), discount_value: text(t.discount_value) }));
    const tiers = (offer?.tiers ?? []).filter((t) => t.min_qty === null || t.min_qty === undefined).map((t) => ({
        ...newTier(),
        min_order_value: text(t.min_order_value),
        discount_value: text(t.discount_value),
        reward_product_id: t.reward_product_id ?? null,
        reward_variant_id: t.reward_variant_id ?? null,
        reward_price: text(t.reward_price),
        reward_qty: text(t.reward_qty ?? 1),
    }));

    return {
        name: offer?.name ?? '',
        description: offer?.description ?? '',
        type: offer?.type ?? 'percent_off',
        applies_to: offer?.applies_to ?? 'order',
        discount_value: text(offer?.discount_value),
        max_discount: text(offer?.max_discount),
        min_order_value: text(offer?.min_order_value),
        product_ids: offer?.product_ids ?? [],
        category_ids: offer?.category_ids ?? [],
        buy_qty: text(offer?.buy_qty ?? 1),
        get_qty: text(offer?.get_qty ?? 1),
        get_applies_to: offer?.get_applies_to ?? 'same',
        get_product_ids: offer?.get_product_ids ?? [],
        get_category_ids: offer?.get_category_ids ?? [],
        get_discount_percent: text(offer?.get_discount_percent ?? 100),
        max_uses_per_order: text(offer?.max_uses_per_order),
        tiers: tiers.length ? tiers : [newTier()],
        quantity_tiers: quantity.length > 0,
        qty_tiers: quantity.length ? quantity : [newQuantityTier(), newQuantityTier()],
        starts_at: offer?.starts_at ?? '',
        ends_at: offer?.ends_at ?? '',
        priority: text(offer?.priority ?? 0),
        active: offer?.active ?? true,
    };
}

/**
 * What the form sends: everything except the tier rows' keys (the server keeps only the chosen type's settings).
 * P5 Quantity Tiers: "Discount by quantity" on an offer that may use it sends the quantity rows as its tiers and
 * quantity_tiers: true; otherwise the order-value rows as before and quantity_tiers: false. The quantity rows never go as such.
 */
export function offerPayload(form) {
    const { qty_tiers: quantityRows = [], ...rest } = form;
    const quantity = !!form.quantity_tiers && isQuantityEligible(form.type, form.applies_to);
    return {
        ...rest,
        quantity_tiers: quantity,
        tiers: quantity ? quantityRows.map(({ key, ...tier }) => tier) : form.tiers.map(({ key, ...tier }) => tier),
    };
}

/** A product's choices for a picker: "Name (SKU)", marked when archived or a draft. */
export function productOption(product) {
    const mark = product.archived ? ' — archived' : product.status !== 'active' ? ' — draft' : '';
    return { value: product.id, label: `${product.name}${product.sku ? ` (${product.sku})` : ''}${mark}` };
}

/** The price a reward item sells at: its variant's, else the product's (null when unknown). */
export function itemPrice(product, variantId) {
    if (!product) return null;
    if (product.type === 'variable') {
        const variant = (product.variants ?? []).find((v) => v.id === variantId);
        return variant ? variant.price : null;
    }
    return product.price;
}
