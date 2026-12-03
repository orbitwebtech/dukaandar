<?php

namespace App\Support;

/**
 * Orders audit H1: the limits of the discounts typed on an order, and the paise rounding of the order's saved amounts.
 *  - A line discount may not be more than 100 % or more than the line amount (qty x unit price).
 *  - A manual order discount (an order without a coupon) may not be more than 100 % or more than the subtotal after the
 *    line discounts. Over the limit is refused, never reduced. A coupon's discount is not checked here: CouponService
 *    caps it (a flat coupon at the subtotal as before, a percentage at 100 %).
 *  - Money is compared in whole paise (at 2 decimals), so float noise never refuses a valid boundary: 3 x 33.30 is
 *    99.89999999999999 in floating point and still takes a 99.90 discount. Percentages are compared exactly (100.004 % is
 *    refused: rounded, it would let a big line go below 0).
 * The order discount check is mirrored by resources/js/lib/discountLimits.js (the order form's check) - change both.
 */
final class DiscountLimits
{
    public const LINE_PERCENT = "The line discount can't be more than 100%.";
    public const ORDER_PERCENT = "The order discount can't be more than 100%.";
    public const COUPON_PERCENT = "A percentage discount can't be more than 100%.";

    public static function lineAmountExceeded(float $lineAmount): string
    {
        return "The line discount can't be more than the line amount (₹" . number_format(self::money($lineAmount), 2) . ').';
    }

    public static function subtotalExceeded(float $subtotal): string
    {
        return "The order discount can't be more than the subtotal (₹" . number_format(self::money($subtotal), 2) . ').';
    }

    /**
     * Offers Phase 3: the manual order discount checked again on the subtotal the order is saved with - after its line
     * discounts AND its item offers / special prices (errors() checks it before the offers). A flat amount (or no type) may
     * not be more than that subtotal: its message, or null when it fits. A percentage always fits here (errors() keeps it
     * at 100 % at most).
     */
    public static function orderDiscountOverSubtotal(?string $type, $value, float $subtotal): ?string
    {
        $value = (float) ($value ?? 0);
        if ($type === 'percent' || $value <= 0 || self::paise($value) <= self::paise($subtotal)) {
            return null;
        }

        return self::subtotalExceeded($subtotal);
    }

    /**
     * An amount rounded to paise as it is saved - never -0.0. A discount equal to its amount can leave a remainder like
     * -0.00000000000001 (3 x 33.30 less 99.90), which round() makes -0.0; adding 0.0 turns that into 0.0. Any other value
     * is exactly round($amount, 2).
     */
    public static function money(float $amount): float
    {
        return round($amount, 2) + 0.0;
    }

    /**
     * Whole paise of an amount, at 2 decimals (99.89999999999999 and 99.90 are both 9990), as a float: exact for any real
     * amount, and still correctly ordered for a crafted huge one (an int cast would overflow above about 9.2 x 10^16).
     */
    public static function paise(float $amount): float
    {
        return round(round($amount, 2) * 100);
    }

    /**
     * The discount errors of a validated order request (field => message), [] when every discount is within its limit.
     * Pure arithmetic on the submitted values - no query - so OrderController checks it before anything is read, locked
     * or written. $items: the validated lines, keyed as submitted (the error keys use those keys). $couponCode: as
     * submitted; an order with a coupon takes its discount from the coupon (OrderController::store() / update() don't use
     * the manual fields then), so the manual order discount is only checked without one.
     */
    public static function errors(array $items, ?string $discountType, $discountValue, ?string $couponCode): array
    {
        $errors = [];
        $subtotal = 0;
        foreach ($items as $i => $item) {
            // the line amount and its discount exactly as OrderController::store() / update() work them out
            $lineSubtotal = $item['qty'] * $item['unit_price'];
            $value = (float) ($item['line_discount_value'] ?? 0);
            $isPercent = ($item['line_discount_type'] ?? null) === 'percent'; // no type counts as flat, as there
            $lineDiscount = $value > 0
                ? ($isPercent ? $lineSubtotal * ($item['line_discount_value'] / 100) : $item['line_discount_value'])
                : 0;
            $subtotal += $lineSubtotal - $lineDiscount;

            if ($value > 0 && $isPercent && $value > 100) {
                $errors["items.{$i}.line_discount_value"] = self::LINE_PERCENT;
            } elseif ($value > 0 && !$isPercent && self::paise($value) > self::paise((float) $lineSubtotal)) {
                $errors["items.{$i}.line_discount_value"] = self::lineAmountExceeded((float) $lineSubtotal);
            }
        }

        $value = (float) ($discountValue ?? 0);
        if (!empty($couponCode) || $value <= 0) {
            return $errors;
        }
        if ($discountType === 'percent') { // no type counts as flat, as in OrderController
            if ($value > 100) {
                $errors['discount_value'] = self::ORDER_PERCENT;
            }
        } elseif (!$errors && self::paise($value) > self::paise((float) $subtotal)) {
            // only against a real subtotal: with a line over its limit there is none (that line is reported instead)
            $errors['discount_value'] = self::subtotalExceeded((float) $subtotal);
        }

        return $errors;
    }
}
