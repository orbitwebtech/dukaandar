<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\OrderAmountLimits;
use Brick\Math\BigInteger;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Offers Phase 2: the offer calculation engine. Given a store and an order's lines, works out which of the store's offers
 * apply and what they take off. Read-only (it writes nothing); orders use it from Phase 3 (App\Services\OrderOfferPricing).
 *
 * Input lines: ['key' => any id, 'product_id', 'variant_id' (or null), 'qty' (whole, 1-10,000), 'unit_price' (the price typed
 * on the line, D4), 'manual_discount' (the manual line discount amount, default 0), 'reward' (true for a line added as an
 * offer's reward - Phase 3's Add button; default false)]. Invalid lines are ignored and listed with a reason.
 * Options: 'at' (the time offers are judged at - the save time, D6; default now), 'exclude_offer_ids' (offers the staff
 * removed from this order, D1), 'order_discount_taken' (the order already has a coupon or a manual order discount - the
 * order-discount slot is used, D3).
 * Phase 3 options (with any of them the result also has 'saved_not_applied', and 'units' / 'saved' on the applied offers):
 *  - 'live_offers': the store's running offers (liveOffers()) to use instead of querying them; exclude_offer_ids still applies.
 *  - 'saved_offers': the order's saved offers, [['offer' => SnapshotOffer, 'tier_min' => the tier it was saved with or null]]
 *    in their saved order. They are judged on their saved terms - not on their schedule or switch - and FIRST in each phase:
 *    the item offers among themselves (the biggest saving, ties to the one saved first), then the live ones on the lines
 *    left; the order-discount offer, then the reward offer, hold their slot when they still qualify (a live one that would
 *    have done better: 'kept_saved_offer'). A saved reward tier stays usable when its item was archived since. One that no
 *    longer applies is listed in 'saved_not_applied' (the usual reason codes) with its hints flagged 'saved'.
 *    U2: a live offer that is also a saved offer may compete only in a phase in which, or after which, its saved version was
 *    judged and dropped; while its saved version applies it is left out.
 *  - 'reward_by_reward_line': the reward tier is the highest reached whose item is on a reward line (else, as without it,
 *    the highest sellable tier reached - suggested). Default false: the highest sellable tier reached.
 *
 * Rules (D1-D14 + the user's 2026-12-01 decisions R1-R4):
 *  - Only offers that are switched on and inside their schedule at 'at' count (Offer::statusAt).
 *  - Item offers (% or ₹ off chosen products / categories, Buy X Get Y) come first. Each line gets at most one item offer
 *    (D2); where offers compete for lines, the one with the biggest total saving wins, ties going to the higher priority,
 *    then the older offer; the next best is worked out on the lines that are left, and so on.
 *  - A line with a manual line discount gets no item offer and can't be a reward line, but counts towards the order value
 *    (R4). Reward lines get no item offer and do NOT count towards the order value (R1).
 *  - An item offer's minimum order value is compared with the order value before any offers, reward lines excluded (R3).
 *  - The order value (D5) = the lines (reward lines excluded) after their manual and item-offer discounts, before GST and
 *    shipping. Order-discount offers (% or ₹ off the whole order) and special-price rewards are both judged on it.
 *  - At most one order-discount offer: the biggest saving (ties: priority, then the older offer); none when the order already
 *    has a coupon or manual order discount (D3). Fixed-amount tiers: only the highest tier reached applies; never more than
 *    the order value.
 *  - At most one special-price reward offer (R2, alongside an order-discount offer): its highest tier reached whose reward
 *    item can be sold (Active, not archived, the variant for a variable product). The special price applies to up to the
 *    tier's quantity on lines added as rewards for that item; when none is in the order the customer qualifies and the
 *    result suggests adding it (D1 - never added silently).
 *  - Buy X Get Y: the cheapest qualifying units get the discount (free or a %), across all lines (D14 / the user's rule);
 *    every X bought units earn Y discounted units, up to the repeat limit; the discounted units must already be in the
 *    order (a short group discounts the units there and suggests adding the rest).
 *  - Money is worked in whole paise; each discount is rounded half up once; a maximum discount is shared across the lines in
 *    proportion to their amounts (largest remainder), so the parts add up exactly.
 */
class OfferCalculator
{
    private const ITEM_SCOPES = ['products', 'categories'];

    // The phases offers are judged in (U2 compares a saved offer's phase with its live version's)
    private const PHASE_NONE = 0;
    private const PHASE_ITEMS = 1;
    private const PHASE_ORDER = 2;
    private const PHASE_REWARD = 3;

    /** @return array the breakdown described in calculate()'s class doc; money as floats with 2 decimals */
    public function calculate(Store $store, array $lines, array $options = []): array
    {
        $at = $options['at'] ?? now();
        $excluded = array_map('intval', $options['exclude_offer_ids'] ?? []);
        $orderDiscountTaken = (bool) ($options['order_discount_taken'] ?? false);
        $byRewardLine = (bool) ($options['reward_by_reward_line'] ?? false);
        $extended = array_key_exists('live_offers', $options) || array_key_exists('saved_offers', $options)
            || array_key_exists('reward_by_reward_line', $options);

        $warnings = [];
        [$lines, $ignored] = $this->prepareLines($store, $lines, $warnings);
        $offers = array_key_exists('live_offers', $options)
            ? collect($options['live_offers'])->filter(fn (Offer $offer) => !in_array($offer->id, $excluded, true))->values()
            : $this->activeOffers($store, $at, $excluded);
        $saved = $this->savedOffers($options['saved_offers'] ?? [], $excluded);

        $notApplied = [];
        $savedNotApplied = [];
        $suggestions = [];
        $lineOffer = array_fill_keys(array_keys($lines), null);
        $lineDiscount = array_fill_keys(array_keys($lines), 0);
        $rewardUnits = array_fill_keys(array_keys($lines), 0);

        // U2: a live offer that is also a saved offer competes in a phase only once its saved version was judged (in that
        // phase or an earlier one) and dropped; a saved offer that applied keeps its live version out.
        $savedPhase = [];
        $savedApplied = [];
        foreach ($saved as $s) {
            $savedPhase[$s['offer']->id] = $s['phase'];
            $savedApplied[$s['offer']->id] = false;
            if ($s['phase'] === self::PHASE_NONE) {
                $savedNotApplied[$s['offer']->id] = 'invalid_settings';
            }
        }
        $mayCompete = function (Offer $offer, int $phase) use (&$savedPhase, &$savedApplied): bool {
            return !isset($savedPhase[$offer->id]) || ($savedPhase[$offer->id] <= $phase && !$savedApplied[$offer->id]);
        };

        // ------------------------------------------------------------ 1. item offers
        $beforeOffers = 0; // R3: the order value before any offers, reward lines excluded
        foreach ($lines as $line) {
            if (!$line['reward']) {
                $beforeOffers += $line['amount'];
            }
        }
        $unclaimed = array_keys(array_filter($lines, fn ($l) => $l['eligible']));
        $itemOffers = [];
        $takeLines = function (Offer $offer, array $result, bool $isSaved) use (&$lineOffer, &$lineDiscount, &$unclaimed, &$itemOffers, &$suggestions, $lines, $extended) {
            foreach ($result['claimed'] as $key) {
                $lineOffer[$key] = $offer->id;
                $lineDiscount[$key] = $result['lines'][$key] ?? 0;
            }
            $summary = $this->offerSummary($offer, $result['discount'], ['lines' => $this->keyed($lines, $this->moneyMap($result['lines']))]
                + (isset($result['tier_min']) ? ['tier_min' => $result['tier_min']] : [])); // P5: the quantity tier reached
            $itemOffers[] = $extended ? $summary + ['units' => $this->keyed($lines, $result['units'] ?? []), 'saved' => $isSaved] : $summary;
            if ($result['suggestion']) {
                $suggestions[] = $isSaved ? $this->savedHint($result['suggestion']) : $result['suggestion'];
            }
            $unclaimed = array_values(array_diff($unclaimed, $result['claimed']));
        };

        // 1a. the order's saved item offers, among themselves: the biggest saving, ties going to the one saved first
        $beforeSaved = $unclaimed;
        $savedItems = [];
        foreach ($saved as $s) {
            $offer = $s['offer'];
            if ($s['phase'] !== self::PHASE_ITEMS) {
                continue;
            }
            if (!$this->hasValidSettings($offer)) {
                $savedNotApplied[$offer->id] = 'invalid_settings';
                continue;
            }
            $minimum = $offer->min_order_value === null ? 0 : self::paise($offer->min_order_value);
            if ($beforeOffers < $minimum) {
                $savedNotApplied[$offer->id] = 'minimum_not_reached';
                $suggestions[] = $this->savedHint($this->suggestion('reach_minimum', $offer, ['missing' => self::money($minimum - $beforeOffers)],
                    'Add ' . OfferService::rupees(self::money($minimum - $beforeOffers)) . " more to the order for \"{$offer->name}\"."));
                continue;
            }
            $savedItems[$offer->id] = $offer;
        }
        $savedInitial = [];
        foreach ($savedItems as $id => $offer) {
            $savedInitial[$id] = $this->evaluateItemOffer($offer, $lines, $unclaimed)['discount'];
        }
        while ($savedItems) {
            $best = null;
            foreach ($savedItems as $offer) {
                $result = $this->evaluateItemOffer($offer, $lines, $unclaimed);
                if ($result['discount'] > 0 && ($best === null || $result['discount'] > $best['result']['discount'])) {
                    $best = ['offer' => $offer, 'result' => $result];
                }
            }
            if ($best === null) {
                break;
            }
            $takeLines($best['offer'], $best['result'], true);
            $savedApplied[$best['offer']->id] = true;
            unset($savedItems[$best['offer']->id]);
        }
        foreach ($savedItems as $offer) { // saved, not applied
            $result = $this->evaluateItemOffer($offer, $lines, $unclaimed);
            $savedNotApplied[$offer->id] = ($savedInitial[$offer->id] ?? 0) > 0 ? 'better_offer' : ($result['suggestion'] ? 'not_enough_items' : 'no_matching_items');
            if ($result['suggestion']) {
                $suggestions[] = $this->savedHint($result['suggestion']);
            }
        }
        $savedLines = array_values(array_diff($beforeSaved, $unclaimed)); // the lines the saved item offers took

        // 1b. the live item offers on the lines left
        $candidates = [];
        foreach ($offers as $offer) {
            if (!$this->isItemOffer($offer) || !$mayCompete($offer, self::PHASE_ITEMS)) {
                continue;
            }
            if (!$this->hasValidSettings($offer)) {
                $notApplied[$offer->id] = 'invalid_settings';
                continue;
            }
            $minimum = $offer->min_order_value === null ? 0 : self::paise($offer->min_order_value);
            if ($beforeOffers < $minimum) {
                $notApplied[$offer->id] = 'minimum_not_reached';
                $suggestions[] = $this->suggestion('reach_minimum', $offer, ['missing' => self::money($minimum - $beforeOffers)],
                    'Add ' . OfferService::rupees(self::money($minimum - $beforeOffers)) . " more to the order for \"{$offer->name}\".");
                continue;
            }
            $candidates[$offer->id] = $offer;
        }

        $initial = [];
        foreach ($candidates as $id => $offer) {
            $initial[$id] = $this->evaluateItemOffer($offer, $lines, $unclaimed)['discount'];
        }
        while ($candidates) {
            $best = null;
            foreach ($candidates as $offer) {
                $result = $this->evaluateItemOffer($offer, $lines, $unclaimed);
                if ($result['discount'] > 0 && ($best === null || $this->beats($offer, $result['discount'], $best['offer'], $best['result']['discount']))) {
                    $best = ['offer' => $offer, 'result' => $result];
                }
            }
            if ($best === null) {
                break;
            }
            $takeLines($best['offer'], $best['result'], false);
            unset($candidates[$best['offer']->id]);
        }
        foreach ($candidates as $offer) { // not applied
            $result = $this->evaluateItemOffer($offer, $lines, $unclaimed);
            $reason = ($initial[$offer->id] ?? 0) > 0 ? 'better_offer' : ($result['suggestion'] ? 'not_enough_items' : 'no_matching_items');
            if ($reason !== 'better_offer' && $savedLines) {
                // it only had lines the saved offers kept: would it have done better there?
                $there = $this->evaluateItemOffer($offer, $lines, $beforeSaved);
                if ($there['discount'] > 0) {
                    $savedThere = 0;
                    foreach (array_intersect($there['claimed'], $savedLines) as $key) {
                        $savedThere += $lineDiscount[$key];
                    }
                    $reason = $there['discount'] > $savedThere ? 'kept_saved_offer' : 'better_offer';
                }
            }
            $notApplied[$offer->id] = $reason;
            if ($result['suggestion']) {
                $suggestions[] = $result['suggestion'];
            }
        }

        // ------------------------------------------------------------ 2. the order value (D5, R1)
        $orderValue = 0;
        foreach ($lines as $key => $line) {
            if (!$line['reward']) {
                $orderValue += $line['amount'] - $lineDiscount[$key];
            }
        }

        // ------------------------------------------------------------ 3. one order-discount offer
        $orderOffer = null;
        $orderBest = null;
        foreach ($saved as $s) { // the saved one first: it holds the slot while it still qualifies
            $offer = $s['offer'];
            if ($s['phase'] !== self::PHASE_ORDER) {
                continue;
            }
            if (!$this->hasValidSettings($offer)) {
                $savedNotApplied[$offer->id] = 'invalid_settings';
                continue;
            }
            if ($orderDiscountTaken) {
                $savedNotApplied[$offer->id] = 'order_discount_taken';
                continue;
            }
            $result = $this->evaluateOrderDiscount($offer, $orderValue);
            if ($result['suggestion']) {
                $suggestions[] = $this->savedHint($result['suggestion']);
            }
            if ($result['discount'] <= 0) {
                $savedNotApplied[$offer->id] = $result['reason'];
                continue;
            }
            if ($orderBest === null || $result['discount'] > $orderBest['result']['discount']) {
                if ($orderBest) {
                    $savedNotApplied[$orderBest['offer']->id] = 'better_offer';
                }
                $orderBest = ['offer' => $offer, 'result' => $result];
            } else {
                $savedNotApplied[$offer->id] = 'better_offer';
            }
        }
        $orderSaved = $orderBest !== null;
        if ($orderSaved) {
            $savedApplied[$orderBest['offer']->id] = true;
        }
        foreach ($offers as $offer) {
            if (!$this->isOrderDiscountOffer($offer) || !$mayCompete($offer, self::PHASE_ORDER)) {
                continue;
            }
            if (!$this->hasValidSettings($offer)) {
                $notApplied[$offer->id] = 'invalid_settings';
                continue;
            }
            if ($orderDiscountTaken) {
                $notApplied[$offer->id] = 'order_discount_taken';
                continue;
            }
            $result = $this->evaluateOrderDiscount($offer, $orderValue);
            if ($result['suggestion']) {
                $suggestions[] = $result['suggestion'];
            }
            if ($result['discount'] <= 0) {
                $notApplied[$offer->id] = $result['reason'];
                continue;
            }
            if ($orderSaved) {
                $notApplied[$offer->id] = $this->beats($offer, $result['discount'], $orderBest['offer'], $orderBest['result']['discount']) ? 'kept_saved_offer' : 'better_offer';
                continue;
            }
            if ($orderBest === null || $this->beats($offer, $result['discount'], $orderBest['offer'], $orderBest['result']['discount'])) {
                if ($orderBest) {
                    $notApplied[$orderBest['offer']->id] = 'better_offer';
                }
                $orderBest = ['offer' => $offer, 'result' => $result];
            } else {
                $notApplied[$offer->id] = 'better_offer';
            }
        }
        if ($orderBest) {
            $orderOffer = $this->offerSummary($orderBest['offer'], $orderBest['result']['discount'], ['tier_min' => $orderBest['result']['tier_min']]);
            if ($extended) {
                $orderOffer['saved'] = $orderSaved;
            }
        }
        $orderDiscount = $orderBest['result']['discount'] ?? 0;

        // ------------------------------------------------------------ 4. one special-price reward offer (R1, R2)
        $reward = null;
        $rewardBest = null;
        $rewardSuggestions = [];
        foreach ($saved as $s) { // the saved one first: it holds the slot while it still applies
            $offer = $s['offer'];
            if ($s['phase'] !== self::PHASE_REWARD) {
                continue;
            }
            if (!$this->hasValidSettings($offer)) {
                $savedNotApplied[$offer->id] = 'invalid_settings';
                continue;
            }
            $result = $this->evaluateReward($offer, $lines, $orderValue, $byRewardLine, $s['tier_min']);
            if ($result['next']) {
                $rewardSuggestions[] = ['matched' => $result['matched'], 'offer' => $offer->id, 'saved' => true, 'suggestion' => $this->savedHint($result['next'])];
            }
            if (!$result['matched']) {
                $savedNotApplied[$offer->id] = $result['reason'];
                if ($result['add']) {
                    $rewardSuggestions[] = ['matched' => false, 'offer' => $offer->id, 'saved' => true, 'suggestion' => $this->savedHint($result['add']), 'add' => true];
                }
                continue;
            }
            if ($rewardBest === null || $result['discount'] > $rewardBest['result']['discount']) {
                if ($rewardBest) {
                    $savedNotApplied[$rewardBest['offer']->id] = 'better_offer';
                }
                $rewardBest = ['offer' => $offer, 'result' => $result];
            } else {
                $savedNotApplied[$offer->id] = 'better_offer';
            }
        }
        $rewardSaved = $rewardBest !== null;
        if ($rewardSaved) {
            $savedApplied[$rewardBest['offer']->id] = true;
        }
        foreach ($offers as $offer) {
            if ($offer->type !== 'order_reward' || !$mayCompete($offer, self::PHASE_REWARD)) {
                continue;
            }
            if (!$this->hasValidSettings($offer)) {
                $notApplied[$offer->id] = 'invalid_settings';
                continue;
            }
            $result = $this->evaluateReward($offer, $lines, $orderValue, $byRewardLine);
            if ($result['next']) {
                $rewardSuggestions[] = ['matched' => $result['matched'], 'offer' => $offer->id, 'saved' => false, 'suggestion' => $result['next']];
            }
            if (!$result['matched']) {
                $notApplied[$offer->id] = $result['reason'];
                if ($result['add']) {
                    $rewardSuggestions[] = ['matched' => false, 'offer' => $offer->id, 'saved' => false, 'suggestion' => $result['add'], 'add' => true];
                }
                continue;
            }
            if ($rewardSaved) {
                $notApplied[$offer->id] = $this->beats($offer, $result['discount'], $rewardBest['offer'], $rewardBest['result']['discount']) ? 'kept_saved_offer' : 'better_offer';
                continue;
            }
            if ($rewardBest === null || $this->beats($offer, $result['discount'], $rewardBest['offer'], $rewardBest['result']['discount'])) {
                if ($rewardBest) {
                    $notApplied[$rewardBest['offer']->id] = 'better_offer';
                }
                $rewardBest = ['offer' => $offer, 'result' => $result];
            } else {
                $notApplied[$offer->id] = 'better_offer';
            }
        }
        foreach ($rewardSuggestions as $s) {
            // One reward offer per order (R2): while none applies, every reward offer's hints show (add the reward the order
            // qualifies for / reach a tier); once one applies, only its "reach the next tier" hint
            if ($rewardBest === null || (!($s['add'] ?? false) && $s['offer'] === $rewardBest['offer']->id && $s['saved'] === $rewardSaved)) {
                $suggestions[] = $s['suggestion'];
            }
        }
        $rewardDiscount = 0;
        if ($rewardBest) {
            $r = $rewardBest['result'];
            foreach ($r['lines'] as $key => $part) {
                $lineOffer[$key] = $rewardBest['offer']->id;
                $lineDiscount[$key] = $part['discount'];
                $rewardUnits[$key] = $part['units'];
                if ($part['units'] < $lines[$key]['qty']) {
                    $warnings[] = ['line' => $lines[$key]['key'], 'code' => 'reward_units_limited',
                        'message' => "Only {$part['units']} of the {$lines[$key]['qty']} units get the special price of \"{$rewardBest['offer']->name}\"."];
                }
            }
            $rewardDiscount = $r['discount'];
            $reward = $this->offerSummary($rewardBest['offer'], $r['discount'], [
                'tier_min' => self::money($r['tier_min']),
                'special_price' => self::money($r['special']),
                'lines' => array_map(fn ($p) => ['units' => $p['units'], 'discount' => self::money($p['discount'])], $this->keyed($lines, $r['lines'])),
            ]);
            if ($extended) {
                $reward['saved'] = $rewardSaved;
            }
        }
        foreach ($lines as $key => $line) {
            if ($line['reward'] && $rewardUnits[$key] === 0) {
                $warnings[] = ['line' => $line['key'], 'code' => 'reward_line_unused',
                    'message' => 'This line was added as a reward, but the order does not qualify for it: no special price applies.'];
            }
        }

        // ------------------------------------------------------------ result
        $gross = $manual = $item = 0;
        $outLines = [];
        foreach ($lines as $key => $line) {
            $gross += $line['gross'];
            $manual += $line['manual'];
            if (!$line['reward'] && $lineOffer[$key] !== null) {
                $item += $lineDiscount[$key];
            }
            $outLines[$line['key']] = ['offer_id' => $lineOffer[$key], 'discount' => self::money($lineDiscount[$key]), 'reward' => $line['reward'],
                'reward_units' => $rewardUnits[$key]];
        }
        $offerDiscount = $item + $orderDiscount + $rewardDiscount;

        return [
            'lines' => $outLines,
            'item_offers' => $itemOffers,
            'order_offer' => $orderOffer,
            'reward' => $reward,
            'suggestions' => $suggestions,
            'not_applied' => $notApplied,
        ] + ($extended ? ['saved_not_applied' => $savedNotApplied] : []) + [
            'ignored_lines' => $ignored,
            'warnings' => $warnings,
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

    // ================================================================== input

    /**
     * The usable lines (keyed by position, with the caller's key kept) as paise, plus the ignored ones with a reason. A
     * line is ignored when its quantity is not a whole number from 1 to 10,000, its price or manual discount is not a
     * number from 0 up to the order limits, or its product / variant is not this store's.
     */
    private function prepareLines(Store $store, array $input, array &$warnings): array
    {
        $productIds = array_filter(array_map(fn ($l) => is_array($l) && is_numeric($l['product_id'] ?? null) ? (int) $l['product_id'] : null, $input));
        $products = $productIds ? Product::withTrashed()->where('store_id', $store->id)->whereIn('id', $productIds)->get(['id', 'category_id', 'type'])->keyBy('id') : collect();
        $variantIds = array_filter(array_map(fn ($l) => is_array($l) && is_numeric($l['variant_id'] ?? null) ? (int) $l['variant_id'] : null, $input));
        $variants = $variantIds ? ProductVariant::whereIn('id', $variantIds)->get(['id', 'product_id'])->keyBy('id') : collect();

        $lines = [];
        $ignored = [];
        foreach (array_values($input) as $index => $raw) {
            $key = is_array($raw) && array_key_exists('key', $raw) ? $raw['key'] : $index;
            $reason = $this->invalidLine($raw, $products, $variants);
            if ($reason) {
                $ignored[$key] = $reason;
                continue;
            }
            $qty = (int) $raw['qty'];
            $unit = self::paise($raw['unit_price']);
            $gross = $qty * $unit;
            $manual = min(self::paise($raw['manual_discount'] ?? 0), $gross);
            $reward = (bool) ($raw['reward'] ?? false);
            if ($reward && $manual > 0) {
                $reward = false; // R4: a line with a manual discount can't be a reward line
                $warnings[] = ['line' => $key, 'code' => 'reward_with_manual_discount',
                    'message' => 'A line with a manual discount is not treated as a reward; it counts as a normal line.'];
            }
            $lines[$index] = [
                'key' => $key,
                'product_id' => (int) $raw['product_id'],
                'variant_id' => !empty($raw['variant_id']) ? (int) $raw['variant_id'] : null,
                'category_id' => $products->get((int) $raw['product_id'])->category_id,
                'qty' => $qty,
                'unit' => $unit,
                'gross' => $gross,
                'manual' => $manual,
                'amount' => $gross - $manual,
                'reward' => $reward,
                'eligible' => !$reward && $manual === 0 && $gross > 0, // can take an item offer
                'order' => $index,
            ];
        }

        return [$lines, $ignored];
    }

    private function invalidLine($raw, Collection $products, Collection $variants): ?string
    {
        if (!is_array($raw)) {
            return 'invalid_line';
        }
        $qty = $raw['qty'] ?? null;
        if (!is_numeric($qty) || (float) $qty != (int) $qty || (int) $qty < 1 || (int) $qty > OrderAmountLimits::QTY_MAX) {
            return 'invalid_quantity';
        }
        foreach (['unit_price' => OrderAmountLimits::UNIT_PRICE_MAX, 'manual_discount' => null] as $field => $max) {
            $value = $raw[$field] ?? ($field === 'manual_discount' ? 0 : null);
            if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || ($max !== null && (float) $value > $max)
                || ($max === null && (float) $value > OrderAmountLimits::DECIMAL_12_2_MAX)) {
                return $field === 'unit_price' ? 'invalid_price' : 'invalid_manual_discount';
            }
        }
        $product = is_numeric($raw['product_id'] ?? null) ? $products->get((int) $raw['product_id']) : null;
        if (!$product) {
            return 'unknown_product';
        }
        if (!empty($raw['variant_id'])) {
            $variant = is_numeric($raw['variant_id']) ? $variants->get((int) $raw['variant_id']) : null;
            if (!$variant || (int) $variant->product_id !== (int) $product->id) {
                return 'unknown_variant';
            }
        }

        return null;
    }

    /**
     * The store's offers that count at $at (switched on, inside their schedule), with everything the engine reads loaded;
     * priority first, then the older offer. The 'live_offers' option takes this list.
     */
    public function liveOffers(Store $store, CarbonInterface $at): Collection
    {
        return Offer::where('store_id', $store->id)
            ->where('active', true)
            ->with(['targets', 'getTargets', 'tiers.rewardProduct', 'tiers.rewardVariant'])
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get()
            ->filter(fn (Offer $offer) => $offer->statusAt($at) === 'active')
            ->values();
    }

    /** liveOffers() minus the excluded ones. */
    private function activeOffers(Store $store, CarbonInterface $at, array $excluded): Collection
    {
        return $this->liveOffers($store, $at)
            ->filter(fn (Offer $offer) => !in_array($offer->id, $excluded, true))
            ->values();
    }

    /**
     * The saved offers to judge first, in their saved order: ['offer', 'tier_min' (paise, or null), 'phase'] - the removed
     * (excluded) ones and repeats left out.
     */
    private function savedOffers(iterable $entries, array $excluded): array
    {
        $saved = [];
        foreach ($entries as $entry) {
            $offer = is_array($entry) ? ($entry['offer'] ?? null) : null;
            if (!$offer instanceof Offer || isset($saved[$offer->id]) || in_array($offer->id, $excluded, true)) {
                continue;
            }
            $tierMin = $entry['tier_min'] ?? null;
            $saved[$offer->id] = ['offer' => $offer, 'tier_min' => $tierMin === null ? null : self::paise($tierMin), 'phase' => $this->phaseOf($offer)];
        }

        return array_values($saved);
    }

    /** The phase an offer is judged in: item offers, then the order-discount offer, then the reward offer. */
    private function phaseOf(Offer $offer): int
    {
        return match (true) {
            $this->isItemOffer($offer) => self::PHASE_ITEMS,
            $this->isOrderDiscountOffer($offer) => self::PHASE_ORDER,
            $offer->type === 'order_reward' => self::PHASE_REWARD,
            default => self::PHASE_NONE,
        };
    }

    // ================================================================== classification

    private function isItemOffer(Offer $offer): bool
    {
        return $offer->type === 'buy_x_get_y'
            || (in_array($offer->type, ['percent_off', 'amount_off'], true) && in_array($offer->applies_to, self::ITEM_SCOPES, true));
    }

    private function isOrderDiscountOffer(Offer $offer): bool
    {
        return in_array($offer->type, ['percent_off', 'amount_off'], true) && $offer->applies_to === 'order';
    }

    /** Settings the engine can use (a saved offer may have lost its products / categories / tiers since). */
    private function hasValidSettings(Offer $offer): bool
    {
        $scoped = fn (?string $scope, Collection $items) => !in_array($scope, self::ITEM_SCOPES, true) || $items->isNotEmpty();

        // P5 Quantity Tiers: an item offer with quantity tiers carries its discounts on them (its own discount is empty)
        $discount = fn () => (float) $offer->discount_value > 0 || $this->quantityTiers($offer)->isNotEmpty();

        return match ($offer->type) {
            'percent_off' => $discount() && $scoped($offer->applies_to, $offer->targets),
            'amount_off' => $offer->applies_to === 'order' ? $offer->tiers->isNotEmpty() : $discount() && $scoped($offer->applies_to, $offer->targets),
            'buy_x_get_y' => $offer->buy_qty >= 1 && $offer->get_qty >= 1 && (float) $offer->get_discount_percent > 0
                && $scoped($offer->applies_to, $offer->targets) && ($offer->get_applies_to === 'same' || $scoped($offer->get_applies_to, $offer->getTargets)),
            'order_reward' => $offer->tiers->isNotEmpty(),
            default => false,
        };
    }

    /** Whether the lines an offer covers include $line: any product ("order"), its products, or its categories. */
    private function matcher(?string $scope, Collection $items): \Closure
    {
        if ($scope === 'order') {
            return fn (array $line) => true;
        }
        $products = array_flip($items->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all());
        $categories = array_flip($items->pluck('category_id')->filter()->map(fn ($id) => (int) $id)->all());

        return $scope === 'products'
            ? fn (array $line) => isset($products[$line['product_id']])
            : fn (array $line) => $line['category_id'] !== null && isset($categories[(int) $line['category_id']]);
    }

    // ================================================================== item offers

    /**
     * ['discount' => paise, 'lines' => [index => paise], 'claimed' => [index], 'suggestion' => ?array] on the unclaimed lines;
     * Buy X Get Y also 'units' => [index => discounted units].
     */
    private function evaluateItemOffer(Offer $offer, array $lines, array $unclaimed): array
    {
        $matches = $this->matcher($offer->applies_to, $offer->targets);
        $matched = array_values(array_filter($unclaimed, fn ($i) => $matches($lines[$i])));

        return match ($offer->type) {
            'percent_off' => $this->percentItems($offer, $lines, $matched),
            'amount_off' => $this->amountItems($offer, $lines, $matched),
            default => $this->buyXGetY($offer, $lines, $unclaimed, $matched),
        };
    }

    private function percentItems(Offer $offer, array $lines, array $matched): array
    {
        // P5 Quantity Tiers: the tier reached sets the % (below the first tier: nothing, and a hint)
        [$tier, $hint] = $this->quantityTierFor($offer, $lines, $matched);
        if ($tier === false) {
            return ['discount' => 0, 'lines' => [], 'claimed' => [], 'suggestion' => $hint];
        }
        $bp = self::basisPoints($tier ? $tier->discount_value : $offer->discount_value);
        $parts = [];
        $amounts = [];
        foreach ($matched as $i) {
            $amounts[$i] = $lines[$i]['amount'];
            $parts[$i] = self::mulDivHalfUp($lines[$i]['amount'], $bp, 10000);
        }
        $total = array_sum($parts);
        if ($offer->max_discount !== null && $total > ($cap = self::paise($offer->max_discount))) {
            $parts = self::allocate($cap, $amounts);
            $total = $cap;
        }

        return ['discount' => $total, 'lines' => $parts, 'claimed' => $total > 0 ? $matched : [], 'suggestion' => $hint]
            + ($tier ? ['tier_min' => (int) $tier->min_qty] : []);
    }

    private function amountItems(Offer $offer, array $lines, array $matched): array
    {
        // P5 Quantity Tiers: the tier reached sets the amount off each unit (below the first tier: nothing, and a hint)
        [$tier, $hint] = $this->quantityTierFor($offer, $lines, $matched);
        if ($tier === false) {
            return ['discount' => 0, 'lines' => [], 'claimed' => [], 'suggestion' => $hint];
        }
        $each = self::paise($tier ? $tier->discount_value : $offer->discount_value);
        $parts = [];
        foreach ($matched as $i) {
            $parts[$i] = min($each * $lines[$i]['qty'], $lines[$i]['amount']);
        }

        return ['discount' => array_sum($parts), 'lines' => $parts, 'claimed' => $matched, 'suggestion' => $hint]
            + ($tier ? ['tier_min' => (int) $tier->min_qty] : []);
    }

    /** P5 Quantity Tiers: the offer's quantity tiers (min_qty set), lowest quantity first; empty for every other offer. */
    private function quantityTiers(Offer $offer): Collection
    {
        return $offer->tiers->filter(fn (OfferTier $t) => $t->min_qty !== null)->sortBy(fn (OfferTier $t) => (int) $t->min_qty)->values();
    }

    /**
     * P5 Quantity Tiers: [tier, hint] for an item offer on the lines it may take ($matched). Without quantity tiers: [null,
     * null] (the offer's own discount applies, as before). Else the units counted are every unit on those lines - products and
     * variants together (lines with a manual discount, reward lines and lines another offer took are never among them); the
     * tier is the highest one reached (a higher tier may give less, Q-T11), or false below the first tier. The hint names the
     * next tier ("Add 2 more items for 15% off"); none when the offer has none of its items on the order.
     */
    private function quantityTierFor(Offer $offer, array $lines, array $matched): array
    {
        $tiers = $this->quantityTiers($offer);
        if ($tiers->isEmpty()) {
            return [null, null];
        }
        $units = array_sum(array_map(fn ($i) => (int) $lines[$i]['qty'], $matched));
        $reached = $tiers->filter(fn (OfferTier $t) => (int) $t->min_qty <= $units)->last();
        $next = $tiers->first(fn (OfferTier $t) => (int) $t->min_qty > $units);
        $hint = null;
        if ($next && $units > 0) {
            $more = (int) $next->min_qty - $units;
            $what = $offer->type === 'percent_off'
                ? rtrim(rtrim(number_format((float) $next->discount_value, 2, '.', ''), '0'), '.') . '% off'
                : OfferService::rupees($next->discount_value) . ' off each';
            $hint = $this->suggestion('reach_quantity', $offer, ['qty' => $more],
                "Add {$more} more " . ($more === 1 ? 'item' : 'items') . " for {$what} (\"{$offer->name}\").");
        }

        return [$reached ?? false, $hint];
    }

    /**
     * Buy X Get Y on the unclaimed lines. The discounted ("get") units are always the cheapest qualifying units; the bought
     * units are the cheapest of the rest. Same items: every X+Y units make a group; a short last group (more than X units)
     * discounts what is there. Other items: each group takes up to Y of the cheapest "get" units and X "buy" units.
     */
    private function buyXGetY(Offer $offer, array $lines, array $unclaimed, array $buyMatched): array
    {
        $x = (int) $offer->buy_qty;
        $y = (int) $offer->get_qty;
        $limit = $offer->max_uses_per_order;
        $bp = self::basisPoints($offer->get_discount_percent);
        $byPrice = fn (array $keys) => $this->sortedByPrice($lines, $keys);
        $remaining = [];
        foreach ($unclaimed as $i) {
            $remaining[$i] = $lines[$i]['qty'];
        }

        $discounted = [];
        $paid = [];
        $short = 0; // discounted units the customer could still add

        if ($offer->get_applies_to === 'same') {
            $pool = $byPrice($buyMatched);
            $n = array_sum(array_map(fn ($i) => $lines[$i]['qty'], $pool));
            $full = intdiv($n, $x + $y);
            $rest = $n - $full * ($x + $y);
            $extra = max(0, $rest - $x);
            $capped = false;
            if ($limit !== null && $full >= $limit) {
                [$full, $extra, $capped] = [$limit, 0, true];
            }
            $discounted = $this->take($pool, $remaining, $full * $y + $extra);
            $paid = $this->take($pool, $remaining, $full * $x + ($extra > 0 ? $x : 0));
            if (!$capped && $rest >= $x && $extra < $y) {
                $short = $y - $extra;
            }
        } else {
            $getMatches = $this->matcher($offer->get_applies_to, $offer->getTargets);
            $getPool = $byPrice(array_values(array_filter($unclaimed, fn ($i) => $getMatches($lines[$i]))));
            $buyPool = $byPrice($buyMatched);
            $groups = 0;
            $lastTaken = $y;
            while ($limit === null || $groups < $limit) {
                $trial = $remaining;
                $got = $this->take($getPool, $trial, min($y, self::available($getPool, $trial)));
                if (!$got || self::available($buyPool, $trial) < $x) {
                    break;
                }
                $remaining = $trial;
                foreach ($got as $i => $count) {
                    $discounted[$i] = ($discounted[$i] ?? 0) + $count;
                }
                foreach ($this->take($buyPool, $remaining, $x) as $i => $count) {
                    $paid[$i] = ($paid[$i] ?? 0) + $count;
                }
                $groups++;
                $lastTaken = array_sum($got);
                if ($lastTaken < $y) {
                    break;
                }
            }
            if ($limit === null || $groups < $limit) {
                if ($groups > 0 && $lastTaken < $y) {
                    $short = $y - $lastTaken;
                } elseif (self::available($getPool, $remaining) === 0 && self::available($buyPool, $remaining) >= $x) {
                    $short = $y;
                }
            }
        }

        $parts = [];
        foreach ($discounted as $i => $count) {
            $parts[$i] = $count * self::mulDivHalfUp($lines[$i]['unit'], $bp, 10000);
        }
        $claimed = array_values(array_unique(array_merge(array_keys($discounted), array_keys($paid))));
        foreach ($claimed as $i) {
            $parts[$i] ??= 0;
        }
        $total = array_sum($parts);
        $what = $bp >= 10000 ? 'free' : 'at ' . rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.') . '% off';
        $suggestion = $short > 0 ? $this->suggestion('add_get_items', $offer, ['qty' => $short],
            "Add {$short} more of the offer's items to get " . ($short === 1 ? 'it' : 'them') . " {$what} (\"{$offer->name}\").") : null;

        $units = $discounted; // the discounted units per line (the 'units' output), in line order
        ksort($units);

        return ['discount' => $total, 'lines' => $total > 0 ? $parts : [], 'claimed' => $total > 0 ? $claimed : [], 'suggestion' => $suggestion,
            'units' => $total > 0 ? $units : []];
    }

    /** Line indexes by unit price, cheapest first (ties: their order in the order). */
    private function sortedByPrice(array $lines, array $keys): array
    {
        usort($keys, fn ($a, $b) => [$lines[$a]['unit'], $lines[$a]['order']] <=> [$lines[$b]['unit'], $lines[$b]['order']]);

        return $keys;
    }

    /** Takes $count units from the pool, cheapest lines first: [index => units]; fewer if the pool runs out. */
    private function take(array $pool, array &$remaining, int $count): array
    {
        $taken = [];
        foreach ($pool as $i) {
            if ($count <= 0) {
                break;
            }
            $n = min($remaining[$i] ?? 0, $count);
            if ($n > 0) {
                $taken[$i] = $n;
                $remaining[$i] -= $n;
                $count -= $n;
            }
        }

        return $taken;
    }

    private static function available(array $pool, array $remaining): int
    {
        return array_sum(array_map(fn ($i) => $remaining[$i] ?? 0, $pool));
    }

    // ================================================================== order discount

    /** ['discount' => paise, 'tier_min' => ?float, 'reason' => string, 'suggestion' => ?array] for an order-discount offer. */
    private function evaluateOrderDiscount(Offer $offer, int $orderValue): array
    {
        if ($offer->type === 'percent_off') {
            $minimum = $offer->min_order_value === null ? 0 : self::paise($offer->min_order_value);
            if ($orderValue <= 0 || $orderValue < $minimum) {
                $missing = max(0, $minimum - $orderValue);
                return ['discount' => 0, 'tier_min' => null, 'reason' => 'minimum_not_reached', 'suggestion' => $missing > 0
                    ? $this->suggestion('reach_minimum', $offer, ['missing' => self::money($missing)],
                        'Add ' . OfferService::rupees(self::money($missing)) . " more to get \"{$offer->name}\".") : null];
            }
            $discount = self::mulDivHalfUp($orderValue, self::basisPoints($offer->discount_value), 10000);
            if ($offer->max_discount !== null) {
                $discount = min($discount, self::paise($offer->max_discount));
            }

            return ['discount' => min($discount, $orderValue), 'tier_min' => null, 'reason' => '', 'suggestion' => null];
        }

        // fixed amount: the highest tier reached; never more than the order value
        $tiers = $offer->tiers->sortBy(fn (OfferTier $t) => self::paise($t->min_order_value))->values();
        $reached = $tiers->filter(fn (OfferTier $t) => self::paise($t->min_order_value) <= $orderValue)->last();
        $next = $tiers->first(fn (OfferTier $t) => self::paise($t->min_order_value) > $orderValue);
        $suggestion = $next ? $this->suggestion($reached ? 'reach_tier' : 'reach_minimum', $offer, [
            'missing' => self::money(self::paise($next->min_order_value) - $orderValue), 'tier_min' => (float) $next->min_order_value,
            'tier_discount' => (float) $next->discount_value,
        ], 'Add ' . OfferService::rupees(self::money(self::paise($next->min_order_value) - $orderValue)) . ' more to get '
            . OfferService::rupees($next->discount_value) . " off (\"{$offer->name}\").") : null;
        if (!$reached || $orderValue <= 0) {
            return ['discount' => 0, 'tier_min' => null, 'reason' => 'no_tier_reached', 'suggestion' => $suggestion];
        }

        return ['discount' => min(self::paise($reached->discount_value), $orderValue), 'tier_min' => (float) $reached->min_order_value, 'reason' => '',
            'suggestion' => $suggestion];
    }

    // ================================================================== rewards

    /**
     * A special-price reward offer on the order value: its highest tier reached whose reward item can be sold. ['matched'
     * => whether reward lines for it are in the order, 'discount' => paise, 'lines' => [index => [units, discount]], 'tier_min',
     * 'special', 'reason', 'add' => suggestion to add the reward, 'next' => suggestion for the next tier].
     * $byRewardLine: the highest tier reached whose item is on a reward line instead (none: the highest sellable tier reached).
     * $keptTier (paise): a saved offer's tier - usable even when its item can't be sold any more (archived since).
     */
    private function evaluateReward(Offer $offer, array $lines, int $orderValue, bool $byRewardLine = false, ?int $keptTier = null): array
    {
        $usable = $offer->tiers->filter(fn (OfferTier $t) => $this->sellableReward($t))
            ->sortBy(fn (OfferTier $t) => self::paise($t->min_order_value))->values();
        $sellable = $usable;
        if ($keptTier !== null) {
            $usable = $offer->tiers->filter(fn (OfferTier $t) => $this->sellableReward($t) || (self::paise($t->min_order_value) === $keptTier && $this->keptReward($t)))
                ->sortBy(fn (OfferTier $t) => self::paise($t->min_order_value))->values();
        }
        $tier = $usable->filter(fn (OfferTier $t) => self::paise($t->min_order_value) <= $orderValue)->last();
        if ($byRewardLine) {
            $tier = $usable->filter(fn (OfferTier $t) => self::paise($t->min_order_value) <= $orderValue)->reverse()
                ->first(fn (OfferTier $t) => array_filter($lines, fn (array $line) => $this->isRewardLineFor($line, $t)) !== [])
                ?? $sellable->filter(fn (OfferTier $t) => self::paise($t->min_order_value) <= $orderValue)->last();
        }
        $nextTier = $usable->first(fn (OfferTier $t) => self::paise($t->min_order_value) > $orderValue);
        $next = $nextTier ? $this->suggestion($tier ? 'reach_tier' : 'reach_minimum', $offer, [
            'missing' => self::money(self::paise($nextTier->min_order_value) - $orderValue), 'tier_min' => (float) $nextTier->min_order_value,
        ], 'Add ' . OfferService::rupees(self::money(self::paise($nextTier->min_order_value) - $orderValue)) . ' more to get '
            . $this->rewardName($nextTier) . ' for ' . $this->priceText($nextTier) . " (\"{$offer->name}\").") : null;
        $none = ['matched' => false, 'discount' => 0, 'lines' => [], 'tier_min' => 0, 'special' => 0, 'add' => null, 'next' => $next];

        if (!$tier) {
            $anyReached = $offer->tiers->contains(fn (OfferTier $t) => self::paise($t->min_order_value) <= $orderValue);
            return ['reason' => $anyReached ? 'no_usable_reward' : 'no_tier_reached'] + $none;
        }

        $special = self::paise($tier->reward_price);
        $left = (int) $tier->reward_qty;
        $parts = [];
        foreach ($lines as $i => $line) {
            if ($left <= 0) {
                break;
            }
            if ($this->isRewardLineFor($line, $tier)) {
                $units = min($line['qty'], $left);
                $parts[$i] = ['units' => $units, 'discount' => $units * max(0, $line['unit'] - $special)];
                $left -= $units;
            }
        }
        if (!$parts) {
            return ['reason' => 'reward_not_in_cart', 'add' => $this->suggestion('add_reward', $offer, [
                'tier_min' => (float) $tier->min_order_value, 'product_id' => (int) $tier->reward_product_id,
                'variant_id' => $tier->reward_variant_id ? (int) $tier->reward_variant_id : null, 'qty' => (int) $tier->reward_qty,
                'special_price' => (float) $tier->reward_price,
            ], 'The order qualifies: add ' . ((int) $tier->reward_qty > 1 ? "{$tier->reward_qty} × " : '') . $this->rewardName($tier)
                . ' for ' . $this->priceText($tier) . " (\"{$offer->name}\").")] + $none;
        }

        return ['matched' => true, 'discount' => array_sum(array_column($parts, 'discount')), 'lines' => $parts,
            'tier_min' => self::paise($tier->min_order_value), 'special' => $special, 'reason' => '', 'add' => null, 'next' => $next];
    }

    /** The tier's reward item can be sold: an Active, not archived product; for a variable product, one of its variants. */
    private function sellableReward(OfferTier $tier): bool
    {
        $product = $tier->rewardProduct;
        if (!$product || $product->trashed() || $product->status !== 'active' || (int) $tier->reward_qty < 1) {
            return false;
        }

        return $product->type === 'variable'
            ? $tier->rewardVariant !== null && (int) $tier->rewardVariant->product_id === (int) $product->id
            : $tier->reward_variant_id === null;
    }

    /** A saved tier's reward item is still there (archived, a draft or changed since is fine) and the tier gives at least one. */
    private function keptReward(OfferTier $tier): bool
    {
        return $tier->rewardProduct !== null && (int) $tier->reward_qty >= 1;
    }

    /** $line was added as a reward for the tier's item (the same product, and the same variant or none). */
    private function isRewardLineFor(array $line, OfferTier $tier): bool
    {
        return $line['reward'] && $line['product_id'] === (int) $tier->reward_product_id
            && $line['variant_id'] === ($tier->reward_variant_id ? (int) $tier->reward_variant_id : null);
    }

    private function rewardName(OfferTier $tier): string
    {
        return $tier->rewardProduct->name . ($tier->rewardVariant ? ' (' . $tier->rewardVariant->getAttributeLabel() . ')' : '');
    }

    private function priceText(OfferTier $tier): string
    {
        return (float) $tier->reward_price > 0 ? OfferService::rupees($tier->reward_price) : 'free';
    }

    // ================================================================== helpers

    /** $a (saving $da) wins over $b (saving $db): the bigger saving, then the higher priority, then the older offer. */
    private function beats(Offer $a, int $da, Offer $b, int $db): bool
    {
        return [$da, $a->priority, -$a->id] > [$db, $b->priority, -$b->id];
    }

    private function offerSummary(Offer $offer, int $discount, array $extra = []): array
    {
        return ['offer_id' => $offer->id, 'name' => $offer->name, 'type' => $offer->type, 'discount' => self::money($discount)] + $extra;
    }

    private function suggestion(string $type, Offer $offer, array $data, string $message): array
    {
        return ['type' => $type, 'offer_id' => $offer->id] + $data + ['message' => $message];
    }

    /** A saved offer's hint, flagged as such. */
    private function savedHint(array $suggestion): array
    {
        return $suggestion + ['saved' => true];
    }

    /** [line index => paise] -> [line key => money]. */
    private function moneyMap(array $parts): array
    {
        $out = [];
        foreach ($parts as $i => $paise) {
            $out[$i] = self::money($paise);
        }

        return $out;
    }

    /** Re-keys [line index => value] by the caller's line keys. */
    private function keyed(array $lines, array $byIndex): array
    {
        $out = [];
        foreach ($byIndex as $i => $value) {
            $out[$lines[$i]['key']] = $value;
        }

        return $out;
    }

    private static function paise($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function money(int $paise): float
    {
        return round($paise / 100, 2);
    }

    /** A percentage as basis points (20.00 % -> 2000, 33.33 % -> 3333). */
    private static function basisPoints($percent): int
    {
        return (int) round((float) $percent * 100);
    }

    /** round_half_up($a × $b / $c) for whole numbers >= 0 (exact; big numbers through brick/math, which Laravel ships). */
    private static function mulDivHalfUp(int $a, int $b, int $c): int
    {
        [$q, $r] = self::mulDivRem($a, $b, $c);

        return $q + (2 * $r >= $c ? 1 : 0);
    }

    /** [floor($a × $b / $c), remainder] exactly. */
    private static function mulDivRem(int $a, int $b, int $c): array
    {
        if ($a === 0 || $b === 0) {
            return [0, 0];
        }
        if ($a <= intdiv(PHP_INT_MAX, $b)) {
            $product = $a * $b;
            return [intdiv($product, $c), $product % $c];
        }
        [$q, $r] = BigInteger::of($a)->multipliedBy($b)->quotientAndRemainder($c);

        return [$q->toInt(), $r->toInt()];
    }

    /**
     * Shares $cap paise across [key => amount] in proportion to the amounts (largest remainder): each part is
     * floor(cap × amount / total), and the paise left go one each to the largest remainders (ties: first key). Sums to $cap.
     */
    private static function allocate(int $cap, array $amounts): array
    {
        $total = array_sum($amounts);
        $parts = [];
        $remainders = [];
        foreach ($amounts as $key => $amount) {
            [$parts[$key], $remainders[$key]] = $total > 0 ? self::mulDivRem($cap, $amount, $total) : [0, 0];
        }
        $left = $cap - array_sum($parts);
        $position = array_flip(array_keys($amounts));
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => [$remainders[$b], $position[$a]] <=> [$remainders[$a], $position[$b]]);
        foreach (array_slice($order, 0, $left) as $key) {
            $parts[$key]++;
        }

        return $parts;
    }
}
