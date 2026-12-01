// Orders N2: while a coupon is on the order, the order discount IS that coupon's discount.
// The server keeps no separate "coupon discount": a coupon's type and value are saved in the order's discount_type /
// discount_value and only coupon_code says they came from a coupon. So the order form keeps them together: while the code
// field holds the coupon in charge, the Order Discount fields show its discount and are locked; when the code is cleared or
// changed, that discount is removed with it (the fields are free for a manual discount); when the same code is typed again,
// its discount comes back. The coupon in charge is the edited order's own coupon, or the last one "Apply" accepted.
// N10: the edited order's own coupon always comes back on the terms the order saved (the terms the server keeps it on),
// even after another coupon was applied; "Apply" is not used for it (activeCouponFor, isOriginalCouponCode;
// tests: tests/js/couponOriginalTerms.test.mjs, tests/Feature/OrderCouponOriginalTermsTest.php).
// (tests: tests/js/couponDiscount.test.mjs; the server side of the contract: tests/Feature/OrderCouponRemovalTest.php)

/** A coupon code as the server reads it: trimmed, upper case. */
export const normalizeCode = (code) => String(code ?? '').trim().toUpperCase();

/** The coupon in charge of the discount when the form opens: the edited order's own coupon, or none (new order). */
export function initialCouponDiscount(order) {
    if (!order?.coupon_code) return null;
    return { code: normalizeCode(order.coupon_code), type: order.discount_type || 'flat', value: order.discount_value ?? 0 };
}

/**
 * Orders N10 (D6): the coupon whose discount a code brings, or null. originalCoupon: the edited order's OWN coupon on the
 * terms the order saved (initialCouponDiscount(order); none for a new order) - its code always brings those terms, the terms
 * the server keeps it on, even after another coupon was applied. Otherwise the coupon in charge (couponDiscount: the last
 * one "Apply" accepted, or the order's own one) when the code is its code.
 */
export function activeCouponFor(code, couponDiscount, originalCoupon = null) {
    const c = normalizeCode(code);
    if (!c) return null;
    if (originalCoupon && c === originalCoupon.code) return originalCoupon;
    if (couponDiscount && c === couponDiscount.code) return couponDiscount;
    return null;
}

/** N10 (D6): the code is the edited order's own coupon (its saved terms are kept: "Apply" is not used for it). */
export const isOriginalCouponCode = (code, originalCoupon) => !!originalCoupon && normalizeCode(code) === originalCoupon.code;

/**
 * The Order Discount fields after the coupon code field changes from previousCode to code, or null to leave them as they
 * are. couponDiscount: the coupon in charge ({ code, type, value }) or null; originalCoupon (N10): the edited order's own
 * coupon on its saved terms, or null (see activeCouponFor).
 *  - the code is a coupon's (activeCouponFor): that coupon's discount (restored after the code was cleared or edited)
 *  - the code was a coupon's and now is not (cleared, edited, another code typed): no discount - the coupon's discount
 *    goes with it ("Apply" sets a new coupon's discount)
 *  - otherwise: untouched - a manual discount the user entered, or no coupon in charge at all
 */
export function discountForCouponCode(code, previousCode, couponDiscount, originalCoupon = null) {
    const coupon = activeCouponFor(code, couponDiscount, originalCoupon);
    if (coupon) {
        return { discount_type: coupon.type, discount_value: coupon.value };
    }
    if (activeCouponFor(previousCode, couponDiscount, originalCoupon)) {
        return { discount_type: 'flat', discount_value: 0 };
    }
    return null;
}

/** The Order Discount fields are locked while the code field holds a coupon's code (activeCouponFor). */
export const isCouponDiscountLocked = (code, couponDiscount, originalCoupon = null) => !!activeCouponFor(code, couponDiscount, originalCoupon);

/**
 * Orders L4: the code field holds a code that no coupon is in charge of - typed but never applied (or a replacement typed
 * over an applied one). The server would apply such a code on save while the form's totals don't show it, so the order is
 * not saved until the code is applied or cleared. An applied coupon and the edited order's own coupon (N10) are never
 * pending; an empty code is never pending.
 */
export const pendingCouponCode = (code, couponDiscount, originalCoupon = null) =>
    normalizeCode(code) !== '' && !activeCouponFor(code, couponDiscount, originalCoupon);

/**
 * Orders L4: the Apply success message to show, or null. couponState: the last Apply answer ({ status, message, subtotal }
 * - subtotal: the order subtotal the coupon was checked against). Hidden once the subtotal has changed since (its amount
 * no longer applies; the discount fields still say which coupon is in charge), and hidden when the server refused the
 * coupon after that Apply (hasCouponError) - so it never stands next to a coupon error.
 */
export function couponSuccessMessage(couponState, { rawSubtotal, hasCouponError }) {
    if (couponState?.status !== 'valid' || hasCouponError) return null;
    if (typeof couponState.subtotal === 'number' && Math.abs(couponState.subtotal - Number(rawSubtotal || 0)) >= 0.005) return null;
    return couponState.message;
}
