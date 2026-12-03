// Orders N1: the order form's totals, computed the way OrderController computes the saved order, so the preview and the
// saved order agree to the paisa (tests: tests/js/orderTotals.test.mjs + tests/Feature/OrderEditTotalsTest.php, which
// share tests/fixtures/order_totals_parity.json).
//  - An edited order keeps its saved GST (M2): the "prices include tax" mode it was saved with (the page passes it as
//    pricesIncludeTax) and, for each line already on the order, the rate that line was saved with - matched exactly like
//    OrderController::savedLineTaxRates(). A line the server treats as new takes its product's current rate.
//  - A new order (no saved lines) uses the store's current mode and each product's current rate.
//  - Money is rounded where the server rounds it (each line before its GST, the GST total, a coupon's discount, the
//    total), with PHP 8.4's round().
// MIRRORS PHP - keep in step with OrderController store() / update() / applyLineTaxes() / savedLineTaxRates() /
// isSameOrderLine() and CouponService::calculateDiscount().
// Deliberately unchanged here (separate open issues): a discount never takes a line or the order below 0 in the preview
// (H1: a discount over its limit is refused - by the server, and for the order discount by the form, discountLimits.js -
// so valid orders never reach these clamps), GST is worked out before the order discount (H2), a coupon code typed but
// never applied (L4).

const copysign = (magnitude, sign) => ((sign < 0 || Object.is(sign, -0)) ? -Math.abs(magnitude) : Math.abs(magnitude));

/**
 * PHP 8.4 round($value, 2) (PHP_ROUND_HALF_UP), ported from _php_math_round() in ext/standard/math.c: JS numbers are the
 * same IEEE doubles, so the result is identical (e.g. 1.005 -> 1.01, but 1622.2849999999999 -> 1622.28). Never -0.
 */
export function round2(value) {
    const v = Number(value) || 0;
    if (!Number.isFinite(v) || v === 0) return Number.isFinite(v) ? 0 : v;
    let integral = v >= 0 ? Math.floor(v * 100) : Math.ceil(v * 100);
    const next = v >= 0 ? integral + 1 : integral - 1;
    if (next / 100 === v) integral = next; // v * 100 fell just short of an exact integer
    if (Math.abs(integral) >= 1e16) return v;
    if (Math.abs(v) >= Math.abs((integral + copysign(0.5, integral)) / 100)) integral += copysign(1, integral);
    const rounded = integral / 100;
    return rounded === 0 ? 0 : rounded;
}

/** One form row exactly as the form submits it (Form.jsx handleSubmit - the same cleaning as before N1). */
export function cleanOrderLine(item) {
    return {
        product_id: item.product_id,
        variant_id: item.variant_id || null,
        qty: parseInt(item.qty) || 1,
        unit_price: parseFloat(item.unit_price) || 0,
        line_discount_type: item.line_discount_value > 0 ? item.line_discount_type : null,
        line_discount_value: parseFloat(item.line_discount_value) || 0,
    };
}

/** A row's amount after its line discount, as the server works it out - never below 0 in the preview (H1 unchanged). */
export function lineAmount(item) {
    const base = Number(item.qty || 0) * Number(item.unit_price || 0);
    if (!base) return 0;
    const value = Number(item.line_discount_value || 0);
    if (!(value > 0)) return base;
    const discount = item.line_discount_type === 'percent' ? base * (value / 100) : value;
    return Math.max(0, base - discount);
}

// OrderController::isSameOrderLine(): a zero discount means "no discount" whatever its type; a missing type is flat
const discountKey = (type, value) => (Number(value) > 0 ? `${type || 'flat'}:${round2(value)}` : 'none');
const isSameOrderLine = (saved, line) =>
    Number(saved.product_id) === Number(line.product_id)
    && Number(saved.variant_id || 0) === Number(line.variant_id || 0)
    && parseInt(saved.qty) === parseInt(line.qty)
    && round2(saved.unit_price) === round2(line.unit_price)
    && discountKey(saved.line_discount_type, saved.line_discount_value) === discountKey(line.line_discount_type, line.line_discount_value);
const isSameItem = (saved, line) =>
    Number(saved.product_id) === Number(line.product_id) && Number(saved.variant_id || 0) === Number(line.variant_id || 0);

/**
 * OrderController::savedLineTaxRates(): { index: saved rate } for the submitted lines that are already on the order. Each
 * saved line is matched once - first to an identical line, then to a line of the same product + variant; the lines are
 * scanned in order and the saved lines in id order (as the edit page sends them). Unmatched lines get no entry.
 * $lines are submitted lines (cleanOrderLine).
 */
export function savedLineTaxRates(savedItems, lines) {
    const rates = {};
    const pool = (savedItems || []).map((saved) => ({ saved, used: false }));
    for (const matches of [isSameOrderLine, isSameItem]) {
        lines.forEach((line, i) => {
            if (i in rates) return;
            const hit = pool.find((p) => !p.used && matches(p.saved, line));
            if (hit) {
                rates[i] = Number(hit.saved.tax_rate) || 0;
                hit.used = true;
            }
        });
    }
    return rates;
}

/**
 * The order summary as the server will save it. items: the form rows; productById: the page's products (current rates);
 * savedItems: the edited order's saved lines (none for a new order); pricesIncludeTax: the order's saved mode when
 * editing, the store's current setting for a new order. Money values are rounded like the saved order's columns;
 * rawSubtotal is the unrounded subtotal (the server checks a coupon's minimum against it).
 * Offers Phase 3: offers - what the offers do to the order (lib/orderOffers.js offerTotalsInput(), from the offers preview):
 * { lines: [{ discount, reward }] aligned with items, orderDiscount }. An item offer / special price comes off its line
 * (OrderController: line_total = qty x unit price - manual discount - offer discount; C4), so rawSubtotal is after them and
 * a coupon / manual discount works on it. The order-discount offer only counts while there is no coupon / manual discount
 * (D3); GST shares it over ALL lines, reward lines included, like a coupon (Q2), and the grand total subtracts it. A line's
 * reward mark changes no amount. offers null (or left out): exactly the totals of before (offerDiscount and
 * offerLineDiscount 0). Tests: tests/js/orderOfferTotals.test.mjs + tests/Feature/OrderOfferTotalsParityTest.php
 * (tests/fixtures/order_offer_totals_parity.json).
 */
export function orderTotals({ items, productById, savedItems = [], pricesIncludeTax, discountType, discountValue, couponCode, shippingCost, offers = null }) {
    const saved = savedLineTaxRates(savedItems, items.map(cleanOrderLine));
    const lineOffers = items.map((item, i) => Number(offers?.lines?.[i]?.discount) || 0);
    const lineTotals = items.map((item, i) => {
        const amount = lineAmount(item);
        return lineOffers[i] > 0 ? Math.max(0, amount - lineOffers[i]) : amount;
    });
    const lineRates = items.map((item, i) => (i in saved ? saved[i] : Number(productById[item.product_id]?.tax_rate || 0)));

    const rawSubtotal = lineTotals.reduce((sum, amount) => sum + amount, 0);

    const value = parseFloat(discountValue) || 0;
    let discount = 0;
    let offerDiscount = 0; // Offers Phase 3 (D3): the order-discount offer - only when there is no coupon / manual discount
    if (value > 0) {
        // H1 (D4): a coupon's percentage counts at most 100 %, like CouponService::discountOnTerms(); a manual percentage over
        // 100 is refused (form and server), so its preview is left as it was
        const percent = couponCode ? Math.min(value, 100) : value;
        discount = discountType === 'percent' ? rawSubtotal * (percent / 100) : Math.min(rawSubtotal, value);
        if (couponCode) discount = round2(discount); // CouponService::calculateDiscount() rounds a coupon's discount
    } else if (offers) {
        offerDiscount = round2(Math.max(0, Number(offers.orderDiscount) || 0)); // DiscountLimits::money(), as the save takes it
    }
    const orderDiscount = discount + offerDiscount; // at most one of the two is above 0

    // applyLineTaxes(): each line's GST on its ROUNDED line total, the GST total rounded once. H2: GST is charged on what
    // remains of each line after the order discount, which is shared across the lines in proportion to their line totals
    const base = lineTotals.reduce((sum, amount) => sum + round2(amount), 0);
    const taxTotal = round2(lineTotals.reduce((sum, amount, i) => {
        const rate = lineRates[i];
        const line = round2(amount);
        if (!(rate > 0) || !line) return sum;
        const taxable = orderDiscount > 0 && base > 0 ? Math.max(0, line - (orderDiscount * line) / base) : line;
        return sum + (pricesIncludeTax ? (taxable * rate) / (100 + rate) : (taxable * rate) / 100);
    }, 0));
    const shipping = round2(Math.max(0, parseFloat(shippingCost) || 0));
    const grandTotal = round2((pricesIncludeTax
        ? Math.max(0, rawSubtotal - discount - offerDiscount)
        : Math.max(0, rawSubtotal + taxTotal - discount - offerDiscount)) + shipping);
    // what the item offers and special prices took off the lines (at most each line's amount)
    const offerLineDiscount = round2(items.reduce((sum, item, i) => (lineOffers[i] > 0 ? sum + Math.min(lineOffers[i], lineAmount(item)) : sum), 0));

    return { lineTotals, lineRates, rawSubtotal, subtotal: round2(rawSubtotal), taxTotal, discount: round2(discount), shipping, grandTotal,
        offerDiscount, offerLineDiscount };
}
