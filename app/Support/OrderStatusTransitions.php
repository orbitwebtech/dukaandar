<?php

namespace App\Support;

/**
 * Orders audit M5 (Option A, user decisions 2026-11-30): which changes of an order's status are allowed.
 *  - Refused: Delivered -> Draft (to undo a delivery, change it to Confirmed or cancel it) and Cancelled -> Delivered
 *    (reactivate it to Confirmed first, then deliver it - the stock is checked at delivery as always).
 *  - Allowed: every other change, including undoing a delivery (Delivered -> Confirmed: the stock is put back) and
 *    reactivating a cancelled order (Cancelled -> Draft / Confirmed: M1 takes its coupon back). Saving without changing
 *    the status is always allowed.
 * OrderController checks this under the order's row lock, before anything is written, on the order page's status
 * dropdown and on the Edit form. The pages get allowedFrom() and grey out the other statuses - they keep no copy of the
 * rules. Creating an order is not a change of status: a new order may still start in any status.
 */
final class OrderStatusTransitions
{
    public const STATUSES = ['draft', 'confirmed', 'delivered', 'cancelled'];

    /** from => [to => why it is refused] */
    private const REFUSED = [
        'delivered' => [
            'draft' => "A delivered order can't be moved back to Draft. To undo the delivery, change it to Confirmed (its stock is put back) or cancel it.",
        ],
        'cancelled' => [
            'delivered' => "A cancelled order can't be marked as Delivered directly. Change it to Confirmed first (this takes its coupon back, if it had one), then mark it as Delivered.",
        ],
    ];

    /** Why changing an order from $from to $to is refused; null when it is allowed (including no change at all). */
    public static function refusal(string $from, string $to): ?string
    {
        return self::REFUSED[$from][$to] ?? null;
    }

    /** The statuses an order in $from can be saved with - $from itself included - in the dropdowns' order. */
    public static function allowedFrom(string $from): array
    {
        return array_values(array_filter(self::STATUSES, fn (string $to) => self::refusal($from, $to) === null));
    }
}
