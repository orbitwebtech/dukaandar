// Customers audit CU-M5: what the customer list's delete confirmation says. Deleting a customer is a soft delete
// (CustomerController::destroy): they leave the customer list and the order picker, and everything they have - orders,
// invoices, coupons, stock history - is kept. The counts come with each list row (orders_count, open_orders_count,
// active_coupons_count).
// Option B (approved 2026-12-07): a customer with an open order (draft or confirmed) can't be deleted - the dialog
// explains it and offers no Delete button. The server refuses such a delete anyway (the counts are as of page load).

const count = (value) => Math.max(0, Number(value) || 0);
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

/** Why a customer with open orders can't be deleted - the server's message (CustomerController::openOrdersMessage). */
export function openOrdersMessage(name, open) {
    return open === 1
        ? `${name} can't be deleted because they have 1 open order (draft or confirmed). Deliver, cancel or delete it first: draft and confirmed orders must be resolved before a customer can be deleted.`
        : `${name} can't be deleted because they have ${open} open orders (draft or confirmed). Deliver, cancel or delete them first: draft and confirmed orders must be resolved before a customer can be deleted.`;
}

/**
 * The confirmation's parts for one customer row:
 *  - blocked (open orders): title + blockedMessage only, no delete;
 *  - otherwise: title, effect (what happens), kept (what stays), warnings (active coupons), undo (no restore in the app).
 */
export function deleteCustomerSummary(customer) {
    const name = customer?.name || 'this customer';
    const orders = count(customer?.orders_count);
    const open = count(customer?.open_orders_count);
    const coupons = count(customer?.active_coupons_count);

    if (open > 0) {
        return {
            blocked: true,
            title: `${name} can't be deleted yet`,
            blockedMessage: openOrdersMessage(name, open),
            effect: '', kept: '', warnings: [], undo: '',
        };
    }

    const warnings = [];
    if (coupons > 0) {
        warnings.push(`${plural(coupons, 'active coupon', 'active coupons')} issued to them will stay unused: `
            + 'a deleted customer can\'t be chosen for a new order.');
    }

    return {
        blocked: false,
        title: `Delete ${name}?`,
        blockedMessage: '',
        effect: `${name} will be removed from your customer list and can no longer be chosen for new orders.`,
        kept: orders > 0
            ? `Their ${plural(orders, 'order', 'orders')}, invoices, coupons and stock history are kept and still show their name.`
            : 'They have no orders. Their coupon history is kept.',
        warnings,
        undo: 'Deleted customers can\'t be restored from the app. If they come back, adding the same WhatsApp number '
            + 'creates a new customer, and their past orders stay with this deleted record.',
    };
}
