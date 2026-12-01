// Orders audit M6: the stock shown on an order line - stock on hand, the units other Confirmed orders reserve (sent by the
// server with the page as reservedStock, keyed like the server's stockKey(): 'v:{variant id}' / 'p:{product id}'), and
// what is available for this order. A hint only: the form never blocks on stock (the server checks it - and an edit is
// never refused for quantities it does not add).

/** The stock row an order line uses: its variant, the simple product, or none (a variable product without a variant). */
export function stockKey(product, variantId) {
    if (!product) return null;
    if (variantId) return `v:${variantId}`;
    return product.type === 'variable' ? null : `p:${product.id}`;
}

/**
 * { onHand, reserved, available } for a line, or null when it uses no stock row.
 *  - reservedStock: the units other Confirmed orders reserve (an edited order's own reservation is not in it);
 *  - ownTaken: what an edited DELIVERED order took (it comes back before the new lines apply).
 */
export function lineStock({ product, variantId = null, reservedStock = {}, ownTaken = 0 }) {
    const key = stockKey(product, variantId);
    if (!key) return null;

    let onHand;
    if (key.startsWith('v:')) {
        const variant = (product.variants ?? []).find((v) => v.id === variantId);
        if (!variant) return null;
        onHand = Number(variant.stock_qty) || 0;
    } else {
        onHand = Number(product.stock_qty) || 0;
    }
    onHand += Number(ownTaken) || 0;
    const reserved = Number(reservedStock?.[key]) || 0;

    return { onHand, reserved, available: onHand - reserved };
}

/**
 * The line's hint: { text, tone: 'ok' | 'over' | 'out' } (null without a stock row). Without reservations the wording is
 * the one the form always used. needsStock false (the order is being saved as Cancelled): shown without a warning.
 */
export function stockHint(stock, qty, { needsStock = true } = {}) {
    if (!stock) return null;
    const { onHand, reserved, available } = stock;
    const outText = onHand <= 0 || reserved <= 0 ? 'Out of stock' : `None available (${reserved} reserved)`;
    const okText = reserved > 0 ? `${available} available (${reserved} reserved)` : `${available} in stock`;

    if (available <= 0) return { text: outText, tone: needsStock ? 'out' : 'ok' };
    if (!needsStock) return { text: okText, tone: 'ok' };
    if (Number(qty) > available) {
        return { text: reserved > 0 ? `Only ${available} available (${reserved} reserved)` : `Only ${available} in stock`, tone: 'over' };
    }
    return { text: okText, tone: 'ok' };
}
