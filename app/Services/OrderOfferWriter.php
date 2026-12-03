<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderOffer;
use App\Support\OfferSnapshot;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Offers Phase 3: writes the offers applied to an order (order_offers) from App\Services\OrderOfferPricing's result, inside
 * the order's own transaction (it opens none: a savepoint would change the order flows' statement windows).
 *  - rows(): one row per applied offer, keyed by offer id, in position order - the item offers in the engine's order, then
 *    the order-discount offer, then the reward. An offer kept from the order's saved offers ('saved' in the result) keeps
 *    its saved name, type and terms unchanged; an offer applied now takes them from the offer as evaluated
 *    (App\Support\OfferSnapshot::terms()).
 *  - sync(): a diff by offer id against the order's saved rows - a row in both is updated by its primary key and only when
 *    a field differs; a saved row no longer applied is deleted by its primary key; a new one is inserted. Never a delete
 *    by order_id (a range), an upsert or firstOrCreate: primary-key writes take record locks only. No saved rows and no new
 *    ones: no query at all (an order without offers costs nothing).
 * Invariant (with the order's lines): sum of order_offers.discount_amount = sum of the lines' offer_discount_amount +
 * orders.offer_discount_amount.
 */
class OrderOfferWriter
{
    /**
     * The order_offers rows for a pricing result: [offer id => [offer_id, kind, position, name, type, terms, tier_min,
     * special_price, discount_amount]]. $models: the offers judged, by id (OrderOfferPricing::price()'s 'models'); $saved:
     * the order's saved rows ('saved'). An offer applied twice, a kept offer without a saved row or a new one without its
     * model is a LogicException.
     */
    public function rows(array $result, Collection $models, Collection $saved): array
    {
        $old = [];
        foreach ($saved as $row) {
            $old[(int) $row->offer_id] = $row;
        }

        $rows = [];
        $add = function (string $kind, array $applied, array $amounts) use (&$rows, $old, $models) {
            $id = (int) $applied['offer_id'];
            if (array_key_exists($id, $rows)) {
                throw new LogicException("Offer #{$id} is applied to the order more than once.");
            }
            if (($applied['saved'] ?? false) === true) {
                $row = $old[$id] ?? throw new LogicException("Offer #{$id} is kept from the order's saved offers, but the order has no saved row for it.");
                $snapshot = ['name' => $row->name, 'type' => $row->type, 'terms' => $row->terms];
            } else {
                $offer = $models->get($id);
                if (!$offer instanceof Offer) {
                    throw new LogicException("Offer #{$id} is applied, but the offer it was judged on is missing.");
                }
                $snapshot = ['name' => $offer->name, 'type' => $offer->type, 'terms' => OfferSnapshot::terms($offer)];
            }
            $rows[$id] = ['offer_id' => $id, 'kind' => $kind, 'position' => count($rows)] + $snapshot + $amounts;
        };

        foreach ($result['item_offers'] as $applied) {
            // P5 Quantity Tiers: an item offer's tier_min is the quantity tier it reached (null for any other item offer)
            $add(OrderOffer::KIND_ITEM, $applied, ['tier_min' => $applied['tier_min'] ?? null, 'special_price' => null, 'discount_amount' => (float) $applied['discount']]);
        }
        if ($applied = $result['order_offer']) {
            $add(OrderOffer::KIND_ORDER, $applied, ['tier_min' => $applied['tier_min'] ?? null, 'special_price' => null,
                'discount_amount' => (float) $applied['discount']]);
        }
        if ($applied = $result['reward']) {
            $add(OrderOffer::KIND_REWARD, $applied, ['tier_min' => $applied['tier_min'], 'special_price' => $applied['special_price'],
                'discount_amount' => (float) $applied['discount']]);
        }

        return $rows;
    }

    /**
     * Writes $rows (rows()) for $order against its saved rows $saved, and returns [offer id => order_offers.id] for the
     * lines' order_offer_id. Runs inside the caller's transaction (opens none). See the class doc for the statements.
     */
    public function sync(Order $order, Collection $saved, array $rows): array
    {
        if ($saved->isEmpty() && $rows === []) {
            return [];
        }

        $old = [];
        foreach ($saved as $row) {
            $id = (int) $row->offer_id;
            if (array_key_exists($id, $old)) {
                throw new LogicException("The order's saved offers have offer #{$id} more than once.");
            }
            if ((int) $row->order_id !== (int) $order->getKey()) {
                throw new LogicException("Saved offer row #{$row->getKey()} is not one of this order's.");
            }
            $old[$id] = $row;
        }
        foreach ($rows as $offerId => $attributes) {
            if ((int) ($attributes['offer_id'] ?? $offerId) !== (int) $offerId) {
                throw new LogicException("The row for offer #{$offerId} names offer #{$attributes['offer_id']}: each offer is applied once.");
            }
        }

        $gone = [];
        foreach ($old as $offerId => $row) {
            if (!array_key_exists($offerId, $rows)) {
                $gone[] = $row->getKey();
            }
        }
        if ($gone) {
            OrderOffer::whereKey($gone)->delete();
        }

        $ids = [];
        foreach ($rows as $offerId => $attributes) {
            $row = $old[(int) $offerId] ?? null;
            if ($row) {
                $row->fill(['offer_id' => (int) $offerId] + $attributes);
                if ($row->isDirty()) {
                    $row->save(); // UPDATE ... WHERE id = ?
                }
            } else {
                $row = OrderOffer::create(['order_id' => $order->getKey(), 'offer_id' => (int) $offerId] + $attributes);
            }
            $ids[(int) $offerId] = (int) $row->getKey();
        }

        return $ids;
    }
}
