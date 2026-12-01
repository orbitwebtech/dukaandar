<?php

namespace App\Support;

/**
 * Product price limits (follow-up of Orders L3):
 *  - a selling price - a simple product's selling price or any variant's price - can be at most ₹10,00,000, the highest
 *    unit price an order takes (OrderAmountLimits::UNIT_PRICE_MAX), so every product can be ordered at its own price;
 *  - a cost price (product or variant) has no business limit, only its column's: DECIMAL(10,2), at most ₹9,99,99,999.99.
 * Both numbers are read from OrderAmountLimits (unchanged); this class adds none of its own. Applied by the product form
 * (ProductController::store() / update()), purchases wherever a price is written to a product (PurchaseService) and the
 * CSV import. The product and purchase forms apply them in the browser from forForm() / forPurchaseForm(), sent with
 * the page - the forms keep no copy of them.
 */
final class ProductPriceLimits
{
    public const SELLING_PRICE_MAX = OrderAmountLimits::UNIT_PRICE_MAX;   // ₹10,00,000
    public const COST_PRICE_MAX = OrderAmountLimits::DECIMAL_10_2_MAX;    // ₹9,99,99,999.99

    public const SELLING_PRICE_TOO_LARGE = "The selling price can't be more than ₹10,00,000.";
    public const VARIANT_PRICE_TOO_LARGE = "The price can't be more than ₹10,00,000.";         // on the variant's own card
    public const COST_PRICE_TOO_LARGE = "The cost price can't be more than ₹9,99,99,999.99.";
    public const VARIANT_COST_TOO_LARGE = "The cost can't be more than ₹9,99,99,999.99.";     // on the variant's own card
    public const PURCHASE_NEW_COST_TOO_LARGE = "The cost can't be more than ₹9,99,99,999.99 (it becomes the product's cost price).";
    public const PURCHASE_UPDATE_COST_TOO_LARGE = "The cost can't be more than ₹9,99,99,999.99 while 'Update cost price' is ticked.";

    /**
     * The rules of a selling price. $presence: 'required', 'nullable' or 'required_with:variants'. `bail` + L3's finite()
     * right after `numeric`: a JSON 1e400 arrives as INF, which the min / max rules can't compare (they throw: an HTTP 500).
     * $limited false drops only the maximum (every other check stays): for a value the request carries but the save
     * never uses - the product form's hidden section (a variable product's selling_price, a simple product's variants).
     */
    public static function sellingRules(string $presence, string $tooLarge, bool $limited = true): array
    {
        return array_merge(['bail', $presence, 'numeric', OrderAmountLimits::finite($tooLarge), 'min:0'],
            $limited ? ['max:' . self::SELLING_PRICE_MAX] : []);
    }

    /** The rules of a cost that is written to a product's or variant's cost price (see sellingRules(), also for $limited). */
    public static function costRules(string $presence, string $tooLarge, bool $limited = true): array
    {
        // written with exactly 2 decimals, whatever PHP's float-to-string precision setting
        return array_merge(['bail', $presence, 'numeric', OrderAmountLimits::finite($tooLarge), 'min:0'],
            $limited ? ['max:' . number_format(self::COST_PRICE_MAX, 2, '.', '')] : []);
    }

    /** Whether a cost, already checked to be a number, is more than a cost price can hold. */
    public static function costTooLarge(int|float|string $cost): bool
    {
        return (float) $cost > self::COST_PRICE_MAX;
    }

    /** The messages of the product form's price rules (ProductController::store() / update()). */
    public static function productMessages(): array
    {
        return [
            'selling_price.max' => self::SELLING_PRICE_TOO_LARGE,
            'cost_price.max' => self::COST_PRICE_TOO_LARGE,
            'variants.*.price.max' => self::VARIANT_PRICE_TOO_LARGE,
            'variants.*.cost_price.max' => self::VARIANT_COST_TOO_LARGE,
        ];
    }

    /** The limits the product form applies itself (sent with the create / edit page). */
    public static function forForm(): array
    {
        return ['selling_price_max' => self::SELLING_PRICE_MAX, 'cost_price_max' => self::COST_PRICE_MAX];
    }

    /** The limits the purchase form applies itself (sent with the create / edit page). */
    public static function forPurchaseForm(): array
    {
        return ['selling_price_max' => self::SELLING_PRICE_MAX, 'product_cost_max' => self::COST_PRICE_MAX];
    }

    /** CSV import: whether an amount read from the file (already rounded to 2 decimals) is over the selling-price limit. */
    public static function sellingTooLarge(int|float $amount): bool
    {
        return $amount > self::SELLING_PRICE_MAX;
    }

    /** CSV import, simple product: the warning of an over-limit selling price (the product is imported as Draft without it). */
    public static function csvSellingWarning(string $at, string $shown): string
    {
        return "{$at}: selling_price \"{$shown}\" is more than ₹10,00,000 (the highest price an order can take) — imported as Draft without selling_price. Enter a selling price of at most ₹10,00,000 and make the product Active before selling it.";
    }

    /** CSV import, variant row: the warning of an over-limit variant_price (that variant is skipped). */
    public static function csvVariantWarning(string $at, string $shown): string
    {
        return "{$at}: variant_price \"{$shown}\" is more than ₹10,00,000 (the highest price an order can take) — variant skipped.";
    }
}
