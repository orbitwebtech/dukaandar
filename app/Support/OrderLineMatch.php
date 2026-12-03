<?php

namespace App\Support;

use App\Models\OrderItem;

/**
 * Orders N1 / Offers Phase 3: whether a submitted order line is the same as a line already on the order - the same product,
 * variant, quantity, unit price and line discount. The rule an edited order's lines keep their cost snapshot and GST rate
 * by (OrderController::isSameOrderLine()), and the one its saved offers are kept by (App\Services\OrderOfferPricing).
 * N1: mirrored by isSameOrderLine() in resources/js/lib/orderTotals.js (the form's totals preview) - change both.
 */
final class OrderLineMatch
{
    public static function same(OrderItem $old, array $line): bool
    {
        // A zero discount means "no discount" whatever its type; a missing type counts as flat
        $discount = fn ($type, $value) => (float) $value > 0 ? [$type ?: 'flat', round((float) $value, 2)] : [null, 0.0];

        return (int) $old->product_id === (int) $line['product_id']
            && (int) $old->variant_id === (int) ($line['variant_id'] ?? 0)
            && (int) $old->qty === (int) $line['qty']
            && round((float) $old->unit_price, 2) === round((float) $line['unit_price'], 2)
            && $discount($old->line_discount_type, $old->line_discount_value)
                === $discount($line['line_discount_type'] ?? null, $line['line_discount_value'] ?? 0);
    }
}
