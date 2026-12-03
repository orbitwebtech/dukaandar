// Orders audit H3: which of the server's validation errors the order form shows where, so none is lost.
//  - rowErrorMessages: the errors of one product row (shown under that row)
//  - customerStepError: the message under the customer picker
//  - unhandledErrorMessages: every other error, for the list near the Create / Update button
// Errors are Inertia's page errors: { 'items.0.qty': 'message', ... } (an array is tolerated: its first message is used).

export const SELECT_CUSTOMER = 'Select a customer, or add a new customer.';

// The fields of a product row, in the order their errors are shown. Offers Phase 3: reward - a line added as an offer's
// reward that the order doesn't earn (Q6), shown under its row
export const ROW_FIELDS = ['product_id', 'variant_id', 'qty', 'unit_price', 'line_discount_type', 'line_discount_value', 'reward'];

// Errors the form already shows next to their field (outside the product rows). H1: discount_value - under the Order
// Discount value field. Offers Phase 3: offers - the offers changed since the totals were shown (Q9), in the offers panel.
const INLINE_KEYS = ['customer_id', 'new_customer.name', 'new_customer.whatsapp', 'order_date', 'sales_user_id', 'shipping_cost', 'coupon_code', 'discount_value',
    'offers'];
const ROW_KEY = new RegExp(`^items\\.(\\d+)\\.(${ROW_FIELDS.join('|')})$`);

const message = (value) => {
    const m = Array.isArray(value) ? value[0] : value;
    return typeof m === 'string' && m.trim() !== '' ? m : null;
};

/** The messages of row `idx`, once each, except the fields the row already shows elsewhere (e.g. its variant picker). */
export function rowErrorMessages(errors, idx, shownElsewhere = []) {
    const out = [];
    for (const field of ROW_FIELDS) {
        if (shownElsewhere.includes(field)) continue;
        const m = message(errors?.[`items.${idx}.${field}`]);
        if (m && !out.includes(m)) out.push(m);
    }
    return out;
}

/**
 * The message under the customer picker (quick-add panel closed): a customer_id error as before; or - when no customer
 * is chosen and the server asked for a quick-add customer (new_customer.*) - what the user has to do.
 */
export function customerStepError(errors, { showNewCustomer, customerId }) {
    if (showNewCustomer) return null; // the quick-add panel shows its own errors
    const own = message(errors?.customer_id);
    if (own) return own;
    if (!customerId && (message(errors?.['new_customer.name']) || message(errors?.['new_customer.whatsapp']))) return SELECT_CUSTOMER;
    return null;
}

/**
 * Every error the form does not show next to a field, once each, in the server's order. A product-row field's error is
 * never listed here: it is shown under its row - or that row was removed since the save, and the error is stale.
 */
export function unhandledErrorMessages(errors) {
    const out = [];
    for (const [key, value] of Object.entries(errors ?? {})) {
        if (INLINE_KEYS.includes(key) || ROW_KEY.test(key)) continue;
        const m = message(value);
        if (m && !out.includes(m)) out.push(m);
    }
    return out;
}
