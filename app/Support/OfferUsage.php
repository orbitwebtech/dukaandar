<?php

namespace App\Support;

use App\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * Offers Phase 3 (Q5 / Q13): how many orders used each offer - worked out when asked, never stored: this store's orders that
 * are a sale (Confirmed or Delivered) and not deleted, with an order_offers row of the offer. So the count follows the order:
 * a draft or cancelled order doesn't count (it counts again once confirmed or reactivated), a deleted one never does, and an
 * offer edited or deleted since keeps its count (its rows stay with the orders). One plain read for any number of offers.
 */
final class OfferUsage
{
    /** The statuses an order counts in: a sale. */
    public const COUNTED_STATUSES = ['confirmed', 'delivered'];

    /** [offer id => orders using it] for $offerIds of $store; an offer no counted order used is left out (0). */
    public static function counts(Store $store, array $offerIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $offerIds)));
        if ($ids === []) {
            return [];
        }

        // one row per order and offer (order_offers is unique on order_id + offer_id), so COUNT(*) counts orders
        return DB::table('order_offers')
            ->join('orders', 'orders.id', '=', 'order_offers.order_id')
            ->where('orders.store_id', $store->id)
            ->whereIn('order_offers.offer_id', $ids)
            ->whereIn('orders.status', self::COUNTED_STATUSES)
            ->whereNull('orders.deleted_at') // M4: a raw join skips the soft-delete scope
            ->groupBy('order_offers.offer_id')
            ->select('order_offers.offer_id', DB::raw('COUNT(*) as uses'))
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->offer_id => (int) $row->uses])
            ->all();
    }
}
