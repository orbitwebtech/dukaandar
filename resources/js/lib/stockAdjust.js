// Adjust Stock + Stock History helpers (P2). Pure functions: no React, no Inertia - unit-tested with node --test.
// The server repeats every rule (ProductController::adjustStock); these only give instant feedback in the form.

export const MAX_QUANTITY = 1000000;

/** Reason options for a direction, from the server's list ({ increase: [{value, label}], decrease: [...] }). */
export function reasonOptions(reasons, direction) {
    return (reasons && reasons[direction]) || [];
}

/** The reason stays selected only if it also exists for the new direction (e.g. "Stock count correction", "Other"). */
export function reasonAfterDirectionChange(reasons, direction, reason) {
    return reasonOptions(reasons, direction).some((o) => o.value === reason) ? reason : '';
}

/** Whole number 1 .. 1,000,000 typed in the quantity field, or null. */
export function parseQuantity(value) {
    const text = String(value ?? '').trim();
    if (!/^\d+$/.test(text)) return null;
    const n = Number(text);
    return n >= 1 && n <= MAX_QUANTITY ? n : null;
}

/** Stock after the adjustment, or null when the quantity is not valid yet. */
export function stockAfter(current, direction, quantity) {
    const q = parseQuantity(quantity);
    if (q === null) return null;
    return direction === 'decrease' ? Number(current) - q : Number(current) + q;
}

/** Field errors the form can show before sending (the same rules the server enforces). */
export function validateAdjustment({ current, direction, quantity, reason, note }, reasons) {
    const errors = {};
    if (direction !== 'increase' && direction !== 'decrease') errors.direction = 'Choose whether to increase or decrease the stock.';

    const q = parseQuantity(quantity);
    if (String(quantity ?? '').trim() === '') errors.quantity = 'Enter how many units to add or remove.';
    else if (q === null) errors.quantity = `Enter a whole number from 1 to ${MAX_QUANTITY.toLocaleString('en-IN')}.`;
    else if (direction === 'decrease' && q > Number(current)) {
        errors.quantity = Number(current) <= 0
            ? `There is no stock to remove (current stock: ${current}).`
            : `Only ${current} in stock - you can't remove ${q}.`;
    }

    if (!reason) errors.reason = 'Choose a reason.';
    else if (!reasonOptions(reasons, direction).some((o) => o.value === reason)) errors.reason = 'Choose a reason from the list.';

    if (reason === 'other' && !String(note ?? '').trim()) errors.note = 'Add a note when the reason is Other.';
    else if (String(note ?? '').length > 500) errors.note = 'The note can be at most 500 characters.';

    return errors;
}

/** How each kind of stock movement is named in the history. */
export const MOVEMENT_TYPES = {
    opening_balance: 'Opening balance',
    initial_stock: 'Initial stock',
    import: 'CSV import',
    product_edit: 'Product edited',
    manual_increase: 'Stock added',
    manual_decrease: 'Stock removed',
    purchase: 'Purchase',
    purchase_edit: 'Purchase edited',
    sale: 'Sale',
    sale_reversal: 'Sale reversed',
    order_edit: 'Order edited',
};

export function movementTypeLabel(type) {
    return MOVEMENT_TYPES[type] || type;
}

/** "+5", "−3" (true minus sign), "0". */
export function formatChange(n) {
    const v = Number(n) || 0;
    return v > 0 ? `+${v}` : v < 0 ? `−${Math.abs(v)}` : '0';
}

/** Who made the change: the recorded name, "System" for rows without a user (e.g. the opening balance). */
export function movementActor(movement) {
    return movement.user_name || 'System';
}

/**
 * Where a movement came from, for the Details column: { text, href } - an order links to the order page (when the
 * order still exists) only when the user may read orders (G4), a purchase to the bill only when the user may read
 * purchases; otherwise text only (the order number / bill number stays).
 */
export function movementReference(movement, { canReadPurchases = false, canReadOrders = false, path = (p) => p } = {}) {
    if (!movement.reference_label) return null;
    if (movement.order_id) return { text: movement.reference_label, href: canReadOrders ? path(`/orders/${movement.order_id}`) : null };
    if (movement.purchase_id) return { text: movement.reference_label, href: canReadPurchases ? path(`/purchases/${movement.purchase_id}`) : null };
    // The order / bill no longer exists (its id was cleared when it was deleted); the label keeps its number.
    const suffix = ['sale', 'sale_reversal', 'order_edit'].includes(movement.type) ? ' (order deleted)'
        : ['purchase', 'purchase_edit'].includes(movement.type) ? ' (bill deleted)' : '';
    return { text: movement.reference_label + suffix, href: null };
}
