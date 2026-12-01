// Orders audit M5: the order status dropdowns (order page and Edit form).
//  - statusOptions(): every status, in order; those the server does not allow from the order's saved status are greyed
//    out (disabled), never hidden. The allowed list comes from the server with the page (allowedStatuses) - no copy of
//    the rules is kept here; the server refuses a blocked change anyway.
//  - statusChangeConfirmation(): what the confirmation box says a change of status will do - the effects the server
//    applies for that change (stock and its reservation (M6), whether the order counts in sales, the coupon, a payment note).

export const ORDER_STATUSES = ['draft', 'confirmed', 'delivered', 'cancelled'];

export const STATUS_LABELS = { draft: 'Draft', confirmed: 'Confirmed', delivered: 'Delivered', cancelled: 'Cancelled' };

const label = (status) => STATUS_LABELS[status] ?? status;

// orders that count in sales, reports and the customer's totals (Customer::updateStats, ReportController)
const COUNTED = ['confirmed', 'delivered'];

/** The dropdown options. No list (a new order): nothing is greyed out. */
export function statusOptions(allowedStatuses) {
    const allowed = Array.isArray(allowedStatuses) ? allowedStatuses : ORDER_STATUSES;
    return ORDER_STATUSES.map((value) => ({ value, label: label(value), disabled: !allowed.includes(value) }));
}

const items = (n) => `${n} item${n === 1 ? '' : 's'}`;

/**
 * The confirmation box for changing an order from `from` to `to`.
 *  - itemCount: the quantity a delivery would take out of stock / a confirmation would reserve (all lines summed);
 *  - takenCount: the quantity the order holds - what a delivered order took (put back when the delivery is undone or
 *    cancelled) or a confirmed order reserved (released when it is cancelled or goes back to Draft) - defaults to
 *    itemCount (the order page; the Edit form passes the saved lines' quantity);
 *  - couponCode: the coupon a cancel releases / a reactivation takes back;
 *  - paymentStatus: the payment status the order keeps.
 */
export function statusChangeConfirmation({ orderNumber, from, to, itemCount = 0, takenCount = itemCount, couponCode = '', paymentStatus = '' }) {
    const effects = [];

    // M6: a confirmed order's items are reserved for it - confirming reserves them, cancelling / going back to Draft
    // releases them, delivering uses the reservation, undoing a delivery reserves them again
    if (to === 'delivered' && from !== 'delivered') {
        effects.push(from === 'confirmed'
            ? `The ${items(itemCount)} reserved for it will be taken out of stock.`
            : `${items(itemCount)} will be taken out of stock.`);
    } else if (from === 'delivered' && to !== 'delivered') {
        effects.push(to === 'confirmed'
            ? `The ${items(takenCount)} it took will be put back into stock and reserved for it again.`
            : `The ${items(takenCount)} it took will be put back into stock.`);
    } else if (to === 'confirmed' && from !== 'confirmed') {
        effects.push(`${items(itemCount)} will be reserved for it (taken out of stock only when it is delivered). If not enough is available, the change will be refused.`);
    } else if (from === 'confirmed' && to !== 'confirmed') {
        effects.push(`The ${items(takenCount)} reserved for it will be released for other orders.`);
    } else {
        effects.push('No stock moves.');
    }

    const wasCounted = COUNTED.includes(from);
    const willCount = COUNTED.includes(to);
    if (!wasCounted && willCount) {
        effects.push("It will count in sales and in the customer's totals.");
    } else if (wasCounted && !willCount) {
        effects.push("It will no longer count in sales or in the customer's totals.");
    }

    const code = (couponCode ?? '').trim();
    if (code !== '' && to === 'cancelled' && from !== 'cancelled') {
        effects.push(`Coupon ${code} will be released, so the customer can use it again.`);
    } else if (code !== '' && from === 'cancelled' && to !== 'cancelled') {
        effects.push(`Coupon ${code} will be taken back from the customer's unused copies. If none is left, the change will be refused.`);
    }

    if (to === 'cancelled' && (paymentStatus === 'paid' || paymentStatus === 'partial')) {
        effects.push(`It is marked ${paymentStatus === 'paid' ? 'Paid' : 'Partial'}: the payment status does not change, so handle any refund separately.`);
    }

    return {
        title: `Change order ${orderNumber} from ${label(from)} to ${label(to)}?`,
        effects,
        confirmLabel: `Yes, mark as ${label(to)}`,
        cancelLabel: `Keep ${label(from)}`,
    };
}
