<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use App\Models\SnapshotOffer;
use App\Models\Store;
use App\Support\DiscountLimits;
use App\Support\OfferSnapshot;
use App\Support\OrderLineMatch;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Offers Phase 3: the offers of an order being saved or previewed - ONE mapping from the order form's lines to the offer
 * engine (App\Services\OfferCalculator), shared by the save (OrderController::store() / update()) and the preview, so a
 * preview can never price an order differently from its save. Read-only: no transaction, no lock, no write - every read is
 * a plain read.
 *
 * price() takes one of three paths:
 *  - KEPT, an edit that changes nothing the offers depend on (Q4): the same lines in id order (App\Support\OrderLineMatch)
 *    with the same reward marks, the order-discount slot still taken or still free, the same removed offers - and no
 *    re-check asked for, not a duplicated draft's first save (offers_check_pending, Q10), not a provisional order being
 *    confirmed or delivered (U1). The saved offers stand exactly as saved: the result is built from the order's
 *    order_offers rows and its lines' offer columns. The engine does not run and nothing is refused.
 *  - RE-CHECK, any other edit: the saved offers, rebuilt from their saved terms (App\Support\OfferSnapshot), are judged
 *    first (U2), then today's running offers on what is left. Confirming / delivering a provisional order (U1 / C1) first
 *    drops the saved offers that are no longer running ('offer_not_running').
 *  - a new order: today's running offers.
 * Every engine call gets the running offers (live_offers), the removed ones (exclude_offer_ids), whether the order has a
 * coupon / manual order discount (order_discount_taken, D3), the reward tier by the reward line (reward_by_reward_line,
 * Q7) and the save time (at, D6); a RE-CHECK also the saved offers (saved_offers).
 */
class OrderOfferPricing
{
    /** The fingerprint of an order without offers: nothing applied, no reward line (a missing fingerprint counts as this, Q9). */
    public const NO_OFFERS = 'none';

    /** The most removed offers an order keeps (the save's validation refuses more). */
    public const REMOVED_MAX = 100;

    /** Why a saved offer was dropped when its order is confirmed / delivered: its offer ended, was switched off or deleted (C1). */
    public const OFFER_NOT_RUNNING = 'offer_not_running';

    /** Why a saved offer was dropped on a re-check: its terms are of a version this code can't read. */
    public const UNKNOWN_TERMS = 'unknown_terms';

    /** The name of a removed offer that no longer exists anywhere. */
    public const DELETED_OFFER = 'Deleted offer';

    public const REWARD_NOT_EARNED = "This item was added as an offer reward, but the order doesn't qualify for it now. Remove it, make it a normal line, or add more to the order.";

    public const REWARD_WITH_LINE_DISCOUNT = "A reward item can't also have a line discount. Remove the line discount, or remove the reward.";

    private const CONFIRMING = ['confirmed', 'delivered'];

    public function __construct(private OfferCalculator $engine)
    {
    }

    /** Q6: a reward line with more units than the offer covers. */
    public static function rewardUnitsLimited(int $units): string
    {
        return "Only {$units} of these get the special price. Change the quantity to {$units}, or add the other units as a normal line.";
    }

    // ================================================================== the order's lines

    /**
     * The manual line discount store() / update() take off a line: none unless the line discount value is filled in and
     * above 0; a percentage of qty x unit price, else the amount itself. No type counts as flat (Q22c). Exactly their
     * arithmetic, so the amounts match to the last bit (a value that is not a number counts as none).
     */
    public static function manualLineDiscount(array $item): float
    {
        $value = $item['line_discount_value'] ?? null;
        if (empty($value) || !is_numeric($value) || $value <= 0) {
            return 0.0;
        }
        if (($item['line_discount_type'] ?? 'flat') === 'percent') {
            $qty = $item['qty'] ?? null;
            $price = $item['unit_price'] ?? null;

            return is_numeric($qty) && is_numeric($price) ? (float) ($qty * $price * ($value / 100)) : 0.0;
        }

        return (float) $value;
    }

    /**
     * The engine's lines for the submitted items, keyed - and 'key'ed - by the submitted index (a 'key' the preview sends is
     * ignored: positions are what count). manual_discount is the exact amount the save takes off the line, rounded so that
     * the engine's whole paise equal the saved line_total: qty x unit price less it = DiscountLimits::money(gross - manual).
     * reward: the line was added as an offer's reward (true, 1, '1' or 'true'). Anything the engine can't use is passed on
     * for it to ignore (and list in ignored_lines).
     */
    public static function engineLines(array $items): array
    {
        $lines = [];
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                $lines[$i] = ['key' => $i]; // no quantity: the engine ignores it
                continue;
            }
            $line = [
                'key' => $i,
                'product_id' => $item['product_id'] ?? null,
                'variant_id' => $item['variant_id'] ?? null,
                'qty' => $item['qty'] ?? null,
                'unit_price' => $item['unit_price'] ?? null,
                'manual_discount' => 0.0,
                'reward' => self::isReward($item),
            ];
            if (is_numeric($line['qty']) && is_numeric($line['unit_price'])) {
                $gross = $line['qty'] * $line['unit_price'];
                $line['manual_discount'] = round($gross - DiscountLimits::money($gross - self::manualLineDiscount($item)), 2) + 0.0; // never -0.0
            }
            $lines[$i] = $line;
        }

        return $lines;
    }

    /** D3 / Q1: the order already has a coupon or a manual order discount - exactly store()'s / update()'s test. */
    public static function orderDiscountTaken($couponCode, $discountValue): bool
    {
        return !empty($couponCode) || (!empty($discountValue) && $discountValue > 0);
    }

    /**
     * R4: a reward line can't also have a line discount - field errors (items.N.line_discount_value), [] when none. Pure (no
     * query): store() / update() call it right after the H1 limits, before anything is read, locked or written.
     */
    public static function rewardManualDiscountErrors(array $items): array
    {
        $errors = [];
        foreach ($items as $i => $item) {
            if (is_array($item) && self::isReward($item) && self::manualLineDiscount($item) > 0) {
                $errors["items.{$i}.line_discount_value"] = self::REWARD_WITH_LINE_DISCOUNT;
            }
        }

        return $errors;
    }

    // ================================================================== pricing

    /**
     * The order's offers for a save or a preview, judged at $at (the save time, D6 / Q11). $items: the lines as submitted
     * (validated), keyed as submitted; $couponCode / $discountValue: as submitted (the order-discount slot, D3); $removedIds:
     * the offers the staff removed (D1 / Q16); $order: the order being edited, as it is now (for a save: re-read under its
     * lock, its lines in id order), null for a new order; $recheck: "Re-check offers"; $newStatus: the status being saved.
     *
     * Returns:
     *  - result: the engine's result (OfferCalculator::calculate() with the Phase 3 options), or on the KEPT path the same
     *    shape built from the saved rows (every applied offer 'saved', no hints);
     *  - models: the offers judged, by id - today's running offers, and for a RE-CHECK the saved offers rebuilt from their
     *    terms (SnapshotOffer) where no running offer has their id; empty on the KEPT path;
     *  - kept: the KEPT path was taken;
     *  - removed: the removed offers the order keeps - this store's offers or this order's saved ones; sorted, at most 100;
     *  - fingerprint: fingerprint() of the lines and the result;
     *  - errors: the reward lines a RE-CHECK or a new order refuses (Q6), field => message; [] on the KEPT path;
     *  - saved: the order's order_offers rows in their saved order (empty for a new order).
     *
     * @return array{result: array, models: Collection, kept: bool, removed: list<int>, fingerprint: string, errors: array<string, string>, saved: EloquentCollection}
     */
    public function price(Store $store, array $items, ?string $couponCode, $discountValue, array $removedIds, CarbonInterface $at,
        ?Order $order = null, bool $recheck = false, ?string $newStatus = null): array
    {
        $lines = self::engineLines($items);
        $taken = self::orderDiscountTaken($couponCode, $discountValue);
        $submittedRemoved = self::offerIds($removedIds);
        $saved = $order ? self::savedRows($order) : new EloquentCollection();
        $removed = self::keptRemoved($store, $submittedRemoved, $saved);

        if ($order) {
            $oldLines = self::savedLines($order);
            if (self::keepsSavedOffers($order, $items, $oldLines, $taken, $submittedRemoved, $recheck, $newStatus)) {
                return self::priced(self::frozenResult($order, $lines, $oldLines, $saved), collect(), true, $removed, $lines, $taken, [], $saved);
            }
        }

        $live = $this->engine->liveOffers($store, $at);
        $options = ['at' => $at, 'live_offers' => $live, 'exclude_offer_ids' => $removed, 'order_discount_taken' => $taken,
            'reward_by_reward_line' => true];
        $models = collect();
        $dropped = [];
        if ($order) {
            [$options['saved_offers'], $snapshots, $dropped] = self::savedOffers($store, $order, $saved, $removed, $live, $newStatus);
            $models = collect($snapshots);
        }
        $result = $this->engine->calculate($store, $lines, $options);
        if ($dropped) {
            $result['saved_not_applied'] = $dropped + $result['saved_not_applied'];
        }
        foreach ($live as $offer) {
            $models->put((int) $offer->id, $offer); // today's offer over a saved copy: a newly applied offer's terms come from it
        }

        return self::priced($result, $models, false, $removed, $lines, $taken, self::rewardErrors($lines, $result), $saved);
    }

    /**
     * Q9: a fingerprint of what the offers did to the order - the lines (by position; their keys are not hashed) with what
     * each got, the order-discount and reward offers, the slot and the removed offers. 'none' when nothing applies and no
     * line is marked as a reward. The save compares it with the one the form showed and refuses on any difference.
     * $lines: engineLines(); $result: price()'s result; $removed: price()'s 'removed'.
     */
    public static function fingerprint(array $lines, array $result, bool $taken, array $removed): string
    {
        $marked = false;
        foreach ($lines as $line) {
            $marked = $marked || !empty($line['reward']);
        }
        if (!$result['item_offers'] && !$result['order_offer'] && !$result['reward'] && !$marked) {
            return self::NO_OFFERS;
        }

        $p = fn ($v) => $v === null ? null : (int) round((float) $v * 100);
        $rows = [];
        foreach ($lines as $line) { // submitted order; keys not hashed
            $out = $result['lines'][$line['key']] ?? null;
            if ($out === null) {
                continue; // a line the engine ignored
            }
            $rows[] = [(int) $line['product_id'], $line['variant_id'] ? (int) $line['variant_id'] : null, (int) $line['qty'],
                $p($line['unit_price']), $p($line['manual_discount']), (bool) $out['reward'],
                $out['offer_id'], $p($out['discount']), (int) $out['reward_units']];
        }
        $o = $result['order_offer'];
        $r = $result['reward'];

        return hash('sha256', json_encode(['v' => 1, 'taken' => $taken, 'removed' => $removed, 'lines' => $rows,
            'order' => $o ? [$o['offer_id'], $p($o['discount']), $p($o['tier_min'] ?? null)] : null,
            'reward' => $r ? [$r['offer_id'], $p($r['discount']), $p($r['tier_min'] ?? null), $p($r['special_price'] ?? null)] : null]));
    }

    /**
     * The preview's JSON (the order form's offers panel): only these fields, built from price()'s result - never a model,
     * the saved terms or any cost / stock data. Maps (lines, not_applied, ...) are objects, so an empty one is {} not [].
     * offer_names: the name of every offer the result, its hints, not_applied, saved_not_applied or removed_offers mention -
     * as applied, else today's, else as saved, else "Deleted offer". $offerNames: names the caller knows (e.g. today's names of
     * removed offers that are not running), [id => name].
     */
    public static function previewPayload(array $priced, array $offerNames): array
    {
        $result = $priced['result'];
        $names = self::offerNames($priced, $offerNames);
        $named = fn (int $id) => $names[$id] ?? self::DELETED_OFFER;
        $plain = fn (array $entry) => array_filter($entry, fn ($value) => $value === null || is_scalar($value));
        $order = $result['order_offer'];
        $reward = $result['reward'];

        $offerNamesOut = [];
        foreach (self::mentionedOfferIds($result, $priced['removed']) as $id) {
            $offerNamesOut[$id] = $named($id);
        }

        return [
            'fingerprint' => $priced['fingerprint'],
            'kept' => (bool) $priced['kept'],
            'lines' => (object) array_map(fn (array $line) => ['offer_id' => $line['offer_id'], 'discount' => $line['discount'],
                'reward' => $line['reward'], 'reward_units' => $line['reward_units']], $result['lines']),
            'item_offers' => array_map(fn (array $offer) => ['offer_id' => $offer['offer_id'], 'name' => $offer['name'], 'type' => $offer['type'],
                'discount' => $offer['discount'], 'lines' => (object) $offer['lines'], 'units' => (object) ($offer['units'] ?? []),
                'saved' => (bool) ($offer['saved'] ?? false)], array_values($result['item_offers'])),
            'order_offer' => $order ? ['offer_id' => $order['offer_id'], 'name' => $order['name'], 'type' => $order['type'],
                'discount' => $order['discount'], 'tier_min' => $order['tier_min'] ?? null, 'saved' => (bool) ($order['saved'] ?? false)] : null,
            'reward' => $reward ? ['offer_id' => $reward['offer_id'], 'name' => $reward['name'], 'type' => $reward['type'],
                'discount' => $reward['discount'], 'tier_min' => $reward['tier_min'], 'special_price' => $reward['special_price'],
                'lines' => (object) array_map(fn (array $part) => ['units' => $part['units'], 'discount' => $part['discount']], $reward['lines']),
                'saved' => (bool) ($reward['saved'] ?? false)] : null,
            'suggestions' => array_map($plain, array_values($result['suggestions'])),
            'warnings' => array_map($plain, array_values($result['warnings'])),
            'not_applied' => (object) $result['not_applied'],
            'saved_not_applied' => (object) ($result['saved_not_applied'] ?? []),
            'ignored_lines' => (object) $result['ignored_lines'],
            'offer_names' => (object) $offerNamesOut,
            'removed_offers' => array_map(fn (int $id) => ['offer_id' => $id, 'name' => $named($id)], array_values($priced['removed'])),
            'errors' => (object) $priced['errors'],
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * U1: orders.offers_provisional after a successful save. Confirmed / delivered: false (a provisional order was re-checked
     * on the way). Draft / cancelled: on the KEPT path unchanged; otherwise (a RE-CHECK, a new order) whether any offer
     * applies. Invariant: the flag is only ever true on a draft or cancelled order.
     */
    public static function provisionalAfterSave(string $newStatus, bool $kept, bool $wasProvisional, bool $hasAppliedOffers): bool
    {
        if (!in_array($newStatus, ['draft', 'cancelled'], true)) {
            return false;
        }

        return $kept ? $wasProvisional : $hasAppliedOffers;
    }

    /**
     * U1 / C1 (quickUpdate()): the names of the order's saved offers that are not running any more - their offer is
     * deleted, switched off, or outside its schedule at $at - in their saved order; [] when all are running. Plain reads:
     * the order's rows (none when already loaded), then those offers - no query for them when the order has no rows.
     */
    public function notRunningOffers(Store $store, Order $order, CarbonInterface $at): array
    {
        $rows = self::savedRows($order);
        if ($rows->isEmpty()) {
            return [];
        }
        $offers = Offer::where('store_id', $store->id)
            ->whereIn('id', $rows->map(fn (OrderOffer $row) => (int) $row->offer_id)->unique()->values()->all())
            ->get(['id', 'active', 'starts_at', 'ends_at'])
            ->keyBy('id');

        $names = [];
        foreach ($rows as $row) {
            $offer = $offers->get((int) $row->offer_id);
            if (!$offer || $offer->statusAt($at) !== 'active') {
                $names[] = $row->name;
            }
        }

        return $names;
    }

    // ================================================================== the two edit paths

    /** Q4: whether the edit keeps the saved offers as saved (the KEPT path) - see the class doc. */
    private static function keepsSavedOffers(Order $order, array $items, Collection $oldLines, bool $taken, array $removed, bool $recheck,
        ?string $newStatus): bool
    {
        if ($recheck
            || ($order->offers_check_pending && $order->status === 'draft')
            || ($order->offers_provisional && in_array($newStatus, self::CONFIRMING, true))
            || count($items) !== $oldLines->count()
            || self::orderDiscountTaken($order->coupon_code, $order->discount_value) !== $taken
            || self::offerIds(is_array($order->removed_offer_ids) ? $order->removed_offer_ids : []) !== $removed) {
            return false;
        }
        foreach (array_values($items) as $n => $line) {
            $old = $oldLines[$n];
            if (!is_array($line) || !isset($line['product_id'], $line['qty'], $line['unit_price'])
                || !OrderLineMatch::same($old, $line) || (bool) $old->is_reward !== self::isReward($line)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The KEPT path's result, in the engine's shape, from what the order saved: each line's offer (the order_offers row its
     * order_offer_id names), offer discount, reward mark and reward units; the item offers from the rows of kind item, the
     * order-discount offer from the row of kind order (its amount: orders.offer_discount_amount), the reward from the row of
     * kind reward - all 'saved'; no hints; the totals added up in paise as the engine does.
     */
    private static function frozenResult(Order $order, array $lines, Collection $oldLines, Collection $saved): array
    {
        $rows = $saved->keyBy(fn (OrderOffer $row) => (int) $row->getKey());
        $outLines = [];
        $linked = []; // order_offers.id => [line key => OrderItem]
        $gross = $manual = $item = $orderValue = 0;
        foreach (array_values($lines) as $n => $line) {
            $old = $oldLines[$n];
            $row = $old->order_offer_id === null ? null : $rows->get((int) $old->order_offer_id);
            $discount = self::paise($old->offer_discount_amount);
            $outLines[$line['key']] = ['offer_id' => $row ? (int) $row->offer_id : null, 'discount' => self::money($discount),
                'reward' => (bool) $old->is_reward, 'reward_units' => $row && $row->kind === OrderOffer::KIND_REWARD ? (int) $old->offer_units : 0];
            if ($row) {
                $linked[(int) $row->getKey()][$line['key']] = $old;
            }
            $lineGross = (int) $line['qty'] * self::paise($line['unit_price']);
            $lineManual = min(self::paise($line['manual_discount']), $lineGross);
            $gross += $lineGross;
            $manual += $lineManual;
            if (!$old->is_reward) {
                $item += $discount;
                $orderValue += $lineGross - $lineManual - $discount;
            }
        }

        $itemOffers = [];
        $orderOffer = null;
        $reward = null;
        foreach ($saved as $row) {
            $parts = $linked[(int) $row->getKey()] ?? [];
            $applied = ['offer_id' => (int) $row->offer_id, 'name' => $row->name, 'type' => $row->type];
            if ($row->kind === OrderOffer::KIND_ITEM) {
                $itemOffers[] = $applied + [
                    'discount' => self::money(self::paise($row->discount_amount)),
                    'lines' => array_map(fn (OrderItem $l) => self::money(self::paise($l->offer_discount_amount)), $parts),
                    'units' => array_map(fn (OrderItem $l) => (int) $l->offer_units, array_filter($parts, fn (OrderItem $l) => (int) $l->offer_units > 0)),
                    'saved' => true,
                ] + ($row->tier_min !== null ? ['tier_min' => (int) round((float) $row->tier_min)] : []); // P5: the quantity tier reached
            } elseif ($row->kind === OrderOffer::KIND_ORDER) {
                $orderOffer = $applied + [
                    'discount' => self::money(self::paise($order->offer_discount_amount)),
                    'tier_min' => $row->tier_min === null ? null : self::money(self::paise($row->tier_min)),
                    'saved' => true,
                ];
            } elseif ($row->kind === OrderOffer::KIND_REWARD) {
                $reward = $applied + [
                    'discount' => self::money(self::paise($row->discount_amount)),
                    'tier_min' => self::money(self::paise($row->tier_min)),
                    'special_price' => self::money(self::paise($row->special_price)),
                    'lines' => array_map(fn (OrderItem $l) => ['units' => (int) $l->offer_units, 'discount' => self::money(self::paise($l->offer_discount_amount))], $parts),
                    'saved' => true,
                ];
            }
        }
        $orderDiscount = $orderOffer ? self::paise($orderOffer['discount']) : 0;
        $rewardDiscount = $reward ? self::paise($reward['discount']) : 0;
        $offerDiscount = $item + $orderDiscount + $rewardDiscount;

        return [
            'lines' => $outLines,
            'item_offers' => $itemOffers,
            'order_offer' => $orderOffer,
            'reward' => $reward,
            'suggestions' => [],
            'not_applied' => [],
            'saved_not_applied' => [],
            'ignored_lines' => [],
            'warnings' => [],
            'totals' => [
                'gross' => self::money($gross),
                'manual_discount' => self::money($manual),
                'item_discount' => self::money($item),
                'order_value' => self::money($orderValue),
                'order_discount' => self::money($orderDiscount),
                'reward_discount' => self::money($rewardDiscount),
                'offer_discount' => self::money($offerDiscount),
                'net' => self::money($gross - $manual - $offerDiscount),
            ],
        ];
    }

    /**
     * The RE-CHECK path's saved offers: [the engine's saved_offers (in saved order, with the tier each was saved with), the
     * snapshots by offer id, the ones dropped before judging (offer id => reason)]. Removed ones are left to the engine
     * (neither applied nor reported). U1 / C1: confirming or delivering a provisional order drops a saved offer whose
     * offer is not running ('offer_not_running'). Terms of an unknown version: dropped ('unknown_terms').
     */
    private static function savedOffers(Store $store, Order $order, Collection $saved, array $removed, Collection $live, ?string $newStatus): array
    {
        $forced = $order->offers_provisional && in_array($newStatus, self::CONFIRMING, true);
        $running = array_flip($live->map(fn (Offer $offer) => (int) $offer->id)->all());
        $dropped = [];
        $judged = [];
        foreach ($saved as $row) {
            $id = (int) $row->offer_id;
            if (in_array($id, $removed, true)) {
                continue;
            }
            if ($forced && !isset($running[$id])) {
                $dropped[$id] = self::OFFER_NOT_RUNNING;
                continue;
            }
            $judged[(int) $row->getKey()] = $row;
        }

        $snapshots = OfferSnapshot::hydrateMany($store, $judged);
        $savedOffers = [];
        $models = [];
        foreach ($judged as $key => $row) {
            $offer = $snapshots[$key];
            if ($offer === null || (int) $offer->id !== (int) $row->offer_id) {
                $dropped[(int) $row->offer_id] = self::UNKNOWN_TERMS;
                continue;
            }
            $savedOffers[] = ['offer' => $offer, 'tier_min' => $row->tier_min === null ? null : (float) $row->tier_min];
            $models[(int) $offer->id] = $offer;
        }

        return [$savedOffers, $models, $dropped];
    }

    /** Q6: the submitted reward lines the engine treats as reward lines but that get no units, or fewer than their quantity. */
    private static function rewardErrors(array $lines, array $result): array
    {
        $errors = [];
        foreach ($lines as $line) {
            $out = empty($line['reward']) ? null : ($result['lines'][$line['key']] ?? null);
            if ($out === null || !$out['reward']) {
                continue; // not a reward line, ignored by the engine, or (R4) one with a line discount - refused on its own
            }
            $units = (int) $out['reward_units'];
            if ($units === 0) {
                $errors["items.{$line['key']}.reward"] = self::REWARD_NOT_EARNED;
            } elseif ($units < (int) $line['qty']) {
                $errors["items.{$line['key']}.reward"] = self::rewardUnitsLimited($units);
            }
        }

        return $errors;
    }

    // ================================================================== helpers

    private static function priced(array $result, Collection $models, bool $kept, array $removed, array $lines, bool $taken, array $errors,
        EloquentCollection $saved): array
    {
        return ['result' => $result, 'models' => $models, 'kept' => $kept, 'removed' => $removed,
            'fingerprint' => self::fingerprint($lines, $result, $taken, $removed), 'errors' => $errors, 'saved' => $saved];
    }

    /** A line marked as an offer's reward (Laravel's boolean true values, and 'true'). */
    private static function isReward(array $item): bool
    {
        return in_array($item['reward'] ?? false, [true, 1, '1', 'true'], true);
    }

    /** Offer ids as whole numbers above 0, without repeats, ascending - at most REMOVED_MAX of them; anything else is left out. */
    private static function offerIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id == $id && (int) $id > 0) {
                $out[(int) $id] = (int) $id;
            }
        }
        ksort($out);

        return array_slice(array_values($out), 0, self::REMOVED_MAX);
    }

    /** Q16 / C3: the removed offers the order keeps - this order's saved offers, or offers of this store (one plain read). */
    private static function keptRemoved(Store $store, array $ids, Collection $saved): array
    {
        if ($ids === []) {
            return [];
        }
        $known = array_flip($saved->map(fn (OrderOffer $row) => (int) $row->offer_id)->all());
        $others = array_values(array_filter($ids, fn (int $id) => !isset($known[$id])));
        if ($others) {
            foreach (Offer::where('store_id', $store->id)->whereIn('id', $others)->pluck('id') as $id) {
                $known[(int) $id] = true;
            }
        }

        return array_values(array_filter($ids, fn (int $id) => isset($known[$id])));
    }

    /** The order's order_offers rows in their saved order (by position, then id); the loaded relation when there is one. */
    private static function savedRows(Order $order): EloquentCollection
    {
        $rows = $order->relationLoaded('orderOffers') ? $order->orderOffers : $order->orderOffers()->get();

        return $rows->sortBy([['position', 'asc'], ['id', 'asc']])->values();
    }

    /** The order's lines in id order (the order update() matches them in); the loaded relation when there is one. */
    private static function savedLines(Order $order): Collection
    {
        $lines = $order->relationLoaded('items') ? $order->items : $order->items()->get();

        return $lines->sortBy('id')->values();
    }

    /** previewPayload()'s names, weakest first: as saved, the caller's, today's, as applied. */
    private static function offerNames(array $priced, array $given): array
    {
        $names = [];
        foreach ($priced['saved'] as $row) {
            $names[(int) $row->offer_id] = (string) $row->name;
        }
        foreach ($priced['models'] as $offer) {
            if ($offer instanceof SnapshotOffer) {
                $names[(int) $offer->id] = (string) $offer->name;
            }
        }
        foreach ($given as $id => $name) {
            $names[(int) $id] = (string) $name;
        }
        foreach ($priced['models'] as $offer) {
            if (!$offer instanceof SnapshotOffer) {
                $names[(int) $offer->id] = (string) $offer->name;
            }
        }
        $result = $priced['result'];
        foreach ([...$result['item_offers'], $result['order_offer'], $result['reward']] as $applied) {
            if ($applied) {
                $names[(int) $applied['offer_id']] = (string) $applied['name'];
            }
        }

        return $names;
    }

    /** Every offer id the preview mentions: the lines, the applied offers, the hints, not_applied, saved_not_applied, removed. */
    private static function mentionedOfferIds(array $result, array $removed): array
    {
        $ids = [];
        foreach ($result['lines'] as $line) {
            if ($line['offer_id'] !== null) {
                $ids[] = $line['offer_id'];
            }
        }
        foreach ([...$result['item_offers'], $result['order_offer'], $result['reward']] as $applied) {
            if ($applied) {
                $ids[] = $applied['offer_id'];
            }
        }
        foreach ($result['suggestions'] as $suggestion) {
            if (isset($suggestion['offer_id'])) {
                $ids[] = $suggestion['offer_id'];
            }
        }
        $ids = array_unique(array_map('intval', [...$ids, ...array_keys($result['not_applied']), ...array_keys($result['saved_not_applied'] ?? []), ...$removed]));
        sort($ids);

        return $ids;
    }

    private static function paise($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function money(int $paise): float
    {
        return round($paise / 100, 2);
    }
}
