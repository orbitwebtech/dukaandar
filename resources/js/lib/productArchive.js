// P3: archive / restore / permanent delete - confirmation texts and what the page itself shows about stock.
// The server re-checks everything (C4) on locked rows; nothing here decides whether a delete is allowed.

/** The word typed to confirm a permanent delete. */
export const CONFIRM_WORD = 'DELETE';

/** "Color: Red, Size: M" from a variant's attributes (object or [{key, value}]); falls back to its SKU or id. */
export function variantLabel(v) {
    let attrs = v?.attributes;
    if (typeof attrs === 'string') {
        try { attrs = JSON.parse(attrs); } catch { attrs = null; }
    }
    const pairs = Array.isArray(attrs)
        ? attrs.map((a) => [a?.key, a?.value])
        : Object.entries(attrs && typeof attrs === 'object' ? attrs : {});
    const text = pairs.filter(([k, val]) => k && val !== undefined && val !== null && val !== '').map(([k, val]) => `${k}: ${val}`).join(', ');
    return text || v?.sku || (v?.id ? `#${v.id}` : 'variant');
}

/** Archive confirmation (D4): archiving keeps everything and can be undone. */
export function archiveConfirmText(product) {
    return `Archive "${product.name}"?\n\n`
        + 'It will be hidden from product lists, order and purchase pickers and stock reports. Its stock, variants, '
        + 'stock history and past orders and purchases are kept, and you can restore it from the Archived view.';
}

/** Restore confirmation (D5): the status the product had is kept. */
export function restoreConfirmText(product) {
    return `Restore "${product.name}"? It comes back ${product.status === 'draft' ? 'as a draft' : 'as active'}, `
        + 'with its stock, variants and stock history unchanged.';
}

/** Non-zero stock as shown on this page (the product row and each variant). Informational: the server re-reads it. */
export function displayedStockProblems(product) {
    const out = [];
    const own = Number(product?.stock_qty || 0);
    if (own !== 0) out.push(`${own} in stock`);
    for (const v of product?.variants || []) {
        const qty = Number(v?.stock_qty || 0);
        if (qty !== 0) out.push(`${variantLabel(v)}: ${qty}`);
    }
    return out;
}

/** The permanent-delete button is enabled only once the confirmation word is typed exactly (case-sensitive). */
export function canConfirmPermanentDelete(typed) {
    return String(typed ?? '').trim() === CONFIRM_WORD;
}

/** What a permanent delete removes, in words. */
export function permanentDeleteSummary(product) {
    const n = (product?.variants || []).length;
    const sku = product?.sku ? ` (SKU ${product.sku})` : '';
    const variants = n > 0 ? `, its ${n} ${n === 1 ? 'variant' : 'variants'}` : '';
    return `This permanently deletes "${product?.name}"${sku}${variants} and its stock history. It cannot be undone.`;
}
