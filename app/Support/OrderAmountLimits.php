<?php

namespace App\Support;

/**
 * Orders audit L3: upper limits for the amounts an order holds.
 *  - Business limits on what is typed, checked by OrderController's validation before anything is read or written:
 *    unit price up to ₹10,00,000 and shipping up to ₹1,00,000, each with at most 2 decimals (exponent forms such as 1e3
 *    and infinite values like 1e400 are refused); quantity up to 10,000 on every order, cancelled ones included (their
 *    stock is not checked); notes up to 2,000 characters - counted as characters, so Hindi text gets the same 2,000
 *    (utf8mb4: at most 8,000 bytes, and the TEXT column holds 65,535).
 *  - Column capacity of what is calculated, checked inside the order transaction on exactly the values about to be
 *    written: every amount must fit its MySQL column, or MySQL strict mode refuses the write (an HTTP 500).
 * Discounts keep H1's limits (App\Support\DiscountLimits), unchanged; the stored discount values are only checked against
 * their column capacity here, with this class's own messages. The order form applies the business limits itself from
 * forForm(), sent with the page - the form keeps no copy of them.
 */
final class OrderAmountLimits
{
    public const UNIT_PRICE_MAX = 1000000;   // ₹10,00,000
    public const SHIPPING_MAX = 100000;      // ₹1,00,000
    public const QTY_MAX = 10000;
    public const NOTES_MAX = 2000;           // characters

    // the largest value each column type of an order can hold (database/migrations)
    public const DECIMAL_10_2_MAX = 99999999.99;
    public const DECIMAL_12_2_MAX = 9999999999.99;
    public const INT_MAX = 2147483647;

    public const QTY_TOO_LARGE = "The quantity can't be more than 10,000.";
    public const UNIT_PRICE_TOO_LARGE = "The unit price can't be more than ₹10,00,000.";
    public const UNIT_PRICE_DECIMALS = 'The unit price can have at most 2 decimal places.';
    public const SHIPPING_TOO_LARGE = "Shipping can't be more than ₹1,00,000.";
    public const SHIPPING_DECIMALS = 'Shipping can have at most 2 decimal places.';
    public const NOTES_TOO_LONG = "Notes can't be longer than 2,000 characters.";

    /** The error key of an order-level capacity refusal - the order form lists it near Save. */
    public const ORDER_KEY = 'order_total';

    public static function lineTooLarge(string $what): string
    {
        return "This line is too large to save: its {$what} would be more than an order line can hold. Reduce the quantity or price.";
    }

    public static function orderTooLarge(string $what): string
    {
        return "This order is too large to save: its {$what} would be more than an order can hold. Reduce quantities, prices or the discount.";
    }

    /** The limits the order form applies itself (sent with the create / edit page). */
    public static function forForm(): array
    {
        return ['unit_price_max' => self::UNIT_PRICE_MAX, 'shipping_max' => self::SHIPPING_MAX, 'qty_max' => self::QTY_MAX, 'notes_max' => self::NOTES_MAX];
    }

    /**
     * A validation rule for unit price and shipping, placed right after `numeric`: refuses a non-finite number before
     * Laravel's min / max rules see it - a JSON 1e400 arrives as INF, which they can't compare (they throw: an HTTP 500).
     * Infinity gets the field's "can't be more than" message, anything else non-finite Laravel's usual "must be a number".
     */
    public static function finite(string $tooLarge): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) use ($tooLarge) {
            if (is_float($value) && !is_finite($value)) {
                $fail($value > 0 ? $tooLarge : trans('validation.numeric', ['attribute' => $attribute]));
            }
        };
    }

    /** The messages of the limited order fields' validation rules (OrderController::store() / update()). */
    public static function messages(): array
    {
        return [
            'items.*.qty.max' => self::QTY_TOO_LARGE,
            'items.*.unit_price.max' => self::UNIT_PRICE_TOO_LARGE,
            'items.*.unit_price.decimal' => self::UNIT_PRICE_DECIMALS,
            'shipping_cost.max' => self::SHIPPING_TOO_LARGE,
            'shipping_cost.decimal' => self::SHIPPING_DECIMALS,
            'notes.max' => self::NOTES_TOO_LONG,
        ];
    }

    /**
     * The amounts an order is about to write that don't fit their columns, or null when everything fits. $lines: the
     * processed lines exactly as written (line_total, tax_amount, line_discount_amount, line_discount_value, unit_price,
     * qty), keyed like the submitted items; $order: subtotal, discount_value, discount_amount, tax_total, shipping_cost
     * and total exactly as written. Returns ['errors' => [field => message], 'banner' => the first message] - a line's
     * error under that line (items.N.qty; "Item N: ..." in the banner), the order's in the list near Save (order_total).
     * Offers Phase 3, checked after all of those (absent = 0, so a call without them is checked exactly as before): a line's
     * offer_discount_amount and offer_units, the order's offer_discount_amount, and the discount_amount of each of $offers
     * (the order_offers rows about to be written) - the offer amounts named "discount".
     * Pure arithmetic, no query.
     */
    public static function capacityRefusal(array $lines, array $order, array $offers = []): ?array
    {
        $errors = [];
        $banner = null;
        foreach ($lines as $i => $line) {
            $what = self::firstOver([
                ['total', $line['line_total'] ?? 0, self::DECIMAL_12_2_MAX],
                ['GST', $line['tax_amount'] ?? 0, self::DECIMAL_10_2_MAX],
                ['discount', $line['line_discount_amount'] ?? 0, self::DECIMAL_10_2_MAX],
                ['discount', $line['line_discount_value'] ?? 0, self::DECIMAL_10_2_MAX],
                // backstops - the field limits keep these far below their columns
                ['total', $line['unit_price'] ?? 0, self::DECIMAL_10_2_MAX],
                ['total', $line['qty'] ?? 0, self::INT_MAX],
                // Offers Phase 3 (backstops too: never more than the line amount / its quantity)
                ['discount', $line['offer_discount_amount'] ?? 0, self::DECIMAL_12_2_MAX],
                ['discount', $line['offer_units'] ?? 0, self::INT_MAX],
            ]);
            if ($what !== null) {
                $errors["items.{$i}.qty"] = self::lineTooLarge($what);
                $banner ??= 'Item ' . (is_int($i) ? $i + 1 : $i) . ': ' . self::lineTooLarge($what);
            }
        }

        $checks = [
            ['subtotal', $order['subtotal'] ?? 0, self::DECIMAL_12_2_MAX],
            ['discount', $order['discount_value'] ?? 0, self::DECIMAL_10_2_MAX],
            ['discount', $order['discount_amount'] ?? 0, self::DECIMAL_12_2_MAX],
            // GST total and shipping can't exceed their columns while the subtotal fits (GST at most 100 %, shipping at
            // most ₹1,00,000); checked anyway, and named as part of the total
            ['total', $order['tax_total'] ?? 0, self::DECIMAL_12_2_MAX],
            ['total', $order['shipping_cost'] ?? 0, self::DECIMAL_12_2_MAX],
            ['total', $order['total'] ?? 0, self::DECIMAL_12_2_MAX],
            // Offers Phase 3: the order-discount offer's amount, and what each applied offer took off (order_offers)
            ['discount', $order['offer_discount_amount'] ?? 0, self::DECIMAL_12_2_MAX],
        ];
        foreach ($offers as $offer) {
            $checks[] = ['discount', $offer['discount_amount'] ?? 0, self::DECIMAL_12_2_MAX];
        }
        $what = self::firstOver($checks);
        if ($what !== null) {
            $errors[self::ORDER_KEY] = self::orderTooLarge($what);
            $banner ??= self::orderTooLarge($what);
        }

        return $errors ? ['errors' => $errors, 'banner' => $banner] : null;
    }

    /** The name of the first amount over its column, or null - compared at 2 decimals (overflow-safe); non-finite is over. */
    private static function firstOver(array $checks): ?string
    {
        foreach ($checks as [$what, $value, $max]) {
            $amount = is_numeric($value) ? abs((float) $value) : INF;
            if (!is_finite($amount) || DiscountLimits::paise($amount) > DiscountLimits::paise($max)) {
                return $what;
            }
        }
        return null;
    }
}
