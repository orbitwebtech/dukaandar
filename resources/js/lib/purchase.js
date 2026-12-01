// Shared helpers for the Purchase pages. Totals here are a PREVIEW only;
// the server (PurchaseService::lineTotals) recalculates and its values are what get saved.

export const GST_PRESETS = [0, 5, 12, 18, 28];

// Mirror PurchaseService::ALLOW_NEW_SIMPLE_CARDS / ALLOW_NEW_VARIABLE_CARDS: which product types a
// brand-new card may create. Saved expense lines can always be converted to either type.
export const NEW_SIMPLE_PRODUCT_CARDS_ENABLED = true;    // Phase 4
export const NEW_VARIABLE_PRODUCT_CARDS_ENABLED = true;  // Phase 5

export const inr = (n) => '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export const formatDate = (d) =>
    d ? new Date(d).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

const round2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;

// The most a purchase line's Qty may be (PurchaseService: max:1000000)
export const QTY_MAX = 1000000;

/**
 * Preview of PurchaseService::lineTotals(). qty null: an expense line without a quantity - its cost is the line amount.
 * Any other blank qty counts as 0 (a product line needs a quantity; the server refuses a blank one).
 */
export function lineTotals(qty, cost, gstPercent) {
    const amount = qty === null ? (Number(cost) || 0) : (Number(qty) || 0) * (Number(cost) || 0);
    const subtotal = round2(amount);
    const gst = round2((subtotal * (Number(gstPercent) || 0)) / 100);
    return { subtotal, gst, total: round2(subtotal + gst) };
}

export function sumTotals(list) {
    return list.reduce(
        (acc, t) => ({ subtotal: round2(acc.subtotal + t.subtotal), gst: round2(acc.gst + t.gst), total: round2(acc.total + t.total) }),
        { subtotal: 0, gst: 0, total: 0 },
    );
}

/** GST options: the presets plus the current value if it is not one of them (e.g. a saved 3%). */
export function gstOptions(current) {
    const n = Number(current);
    return GST_PRESETS.includes(n) || current === '' || current === null || current === undefined
        ? GST_PRESETS
        : [...GST_PRESETS, n].sort((a, b) => a - b);
}
