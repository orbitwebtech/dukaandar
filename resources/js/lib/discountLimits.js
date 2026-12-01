// Orders audit H1: the order form's own check of the manual order discount, before it saves - the same rule and the same
// message as the server's (app/Support/DiscountLimits.php), which stays authoritative and also checks the line discounts.
//  - A percentage may not be more than 100 (compared exactly: 100.004 is too much).
//  - A flat amount may not be more than the subtotal after line discounts, compared in whole paise (at 2 decimals).
//  - With a coupon on the order the discount is the coupon's (the fields hold its terms, locked - N2 / N10): not checked.
// MIRRORS PHP - keep in step with DiscountLimits::errors(). Tests: tests/js/discountLimits.test.mjs, which shares
// tests/fixtures/order_discount_limits.json with tests/Feature/OrderDiscountLimitsTest.php.
import { round2 } from './orderTotals.js';

export const ORDER_PERCENT = "The order discount can't be more than 100%.";

/** Whole paise of an amount, at 2 decimals (99.89999999999999 and 99.90 are both 9990) - DiscountLimits::paise(). */
export const toPaise = (amount) => Math.round(round2(amount) * 100);

// number_format($amount, 2): "1,234.50"
const formatAmount = (amount) => round2(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export const subtotalExceeded = (subtotal) => `The order discount can't be more than the subtotal (₹${formatAmount(subtotal)}).`;

/**
 * The message for a manual order discount over its limit, or null. subtotal: the order's unrounded subtotal after line
 * discounts (orderTotals().rawSubtotal - the server's subtotal for valid lines). couponCode: as typed; a code of only spaces
 * is no coupon (the server trims it away).
 */
export function orderDiscountError({ discountType, discountValue, couponCode, subtotal }) {
    if (String(couponCode ?? '').trim() !== '') return null;
    const value = parseFloat(discountValue) || 0;
    if (!(value > 0)) return null;
    if (discountType === 'percent') return value > 100 ? ORDER_PERCENT : null; // no type counts as flat, as on the server
    return toPaise(value) > toPaise(subtotal) ? subtotalExceeded(subtotal) : null;
}
