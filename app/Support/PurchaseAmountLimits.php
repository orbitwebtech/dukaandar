<?php

namespace App\Support;

/**
 * P2: the column capacity of a purchase's calculated amounts. A line's subtotal (qty × cost), GST amount and total
 * (purchase_items) and the bill's sums of them (purchases) are DECIMAL(12,2) columns: a calculated amount above their
 * maximum would be refused by MySQL strict mode (an HTTP 500, the purchase rolled back). The typed values are limited
 * by PurchaseService's field rules; their products are checked here, before anything is written: an over-capacity line
 * is refused under its own quantity field, an over-capacity bill under `items` (shown in the purchase form's banner).
 * The capacity is read from OrderAmountLimits (unchanged): this class has no number of its own.
 */
final class PurchaseAmountLimits
{
    /** The largest amount a purchase subtotal / GST amount / total column can hold (DECIMAL(12,2)). */
    public const CAPACITY = OrderAmountLimits::DECIMAL_12_2_MAX;

    public const LINE_TOO_LARGE = 'This line is too large to save: its total would be more than a purchase line can hold. Reduce the quantity or cost.';
    public const BILL_TOO_LARGE = 'This purchase is too large to save: its total would be more than a purchase can hold. Split it into two purchases.';

    /** The error key of a bill-level refusal: the purchase form shows it in its banner. */
    public const BILL_KEY = 'items';

    /** Whether one amount is more than the capacity - compared in whole paise (2 decimals, as stored); non-finite is over. */
    public static function tooLarge(int|float|string $amount): bool
    {
        $amount = abs((float) $amount);
        return !is_finite($amount) || round($amount * 100) > round(self::CAPACITY * 100);
    }

    /** Whether any of a subtotal / gst_amount / total set (PurchaseService::lineTotals(), or the bill's sums) is over. */
    public static function amountsTooLarge(array $amounts): bool
    {
        return self::tooLarge($amounts['subtotal'] ?? 0) || self::tooLarge($amounts['gst_amount'] ?? 0) || self::tooLarge($amounts['total'] ?? 0);
    }

    /**
     * The capacity check of a purchase about to be saved. $lines: error key => that line's amounts exactly as the writers
     * will store them (PurchaseService::lineTotals()). Returns the errors ([key => [message]]), or [] when everything fits:
     * every over-capacity line under its own key; when all lines fit, the bill - their sums, as recalculateTotals() will
     * write them - under BILL_KEY. Pure arithmetic, no query.
     */
    public static function refusal(array $lines): array
    {
        $errors = [];
        foreach ($lines as $key => $amounts) {
            if (self::amountsTooLarge($amounts)) {
                $errors[$key] = [self::LINE_TOO_LARGE];
            }
        }
        if ($errors) {
            return $errors;
        }

        // every line fits (at most CAPACITY each), so the sums in whole paise stay far inside PHP's integer range
        $paise = ['subtotal' => 0, 'gst_amount' => 0, 'total' => 0];
        foreach ($lines as $amounts) {
            foreach ($paise as $field => $sum) {
                $paise[$field] = $sum + (int) round((float) ($amounts[$field] ?? 0) * 100);
            }
        }

        return max($paise) > (int) round(self::CAPACITY * 100) ? [self::BILL_KEY => [self::BILL_TOO_LARGE]] : [];
    }
}
