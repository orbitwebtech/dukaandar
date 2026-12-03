<?php

namespace App\Support;

use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SnapshotOffer;
use App\Models\Store;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Offers Phase 3: an offer's terms as an order keeps them (order_offers.terms, version 1), and the offer rebuilt from them
 * (App\Models\SnapshotOffer) so the engine can judge the order on its saved terms (Q4 / U2).
 *  - terms(): from the offer the engine EVALUATED - its relations already loaded, never read again: the offer's settings,
 *    its products / categories (targets, get_targets) and its tiers (with the reward item's name for display). Money and
 *    percentages as 2-decimal strings (as the decimal casts render them), quantities as integers, times as 'Y-m-d H:i:s'
 *    (as stored). Never cost or stock data.
 *  - hydrate() / hydrateMany(): the snapshot with EVERY relation the engine reads set (targets, getTargets, tiers and each
 *    tier's rewardProduct / rewardVariant), so judging it never loads the live offer's rows. The reward items are the
 *    CURRENT product / variant rows - this store's product (archived ones included), a variant of that product - or null
 *    when gone. Terms of an unknown version give null.
 */
final class OfferSnapshot
{
    private const OFFER_FIELDS = ['id', 'name', 'description', 'type', 'applies_to', 'discount_value', 'max_discount', 'min_order_value', 'buy_qty',
        'get_qty', 'get_applies_to', 'get_discount_percent', 'max_uses_per_order', 'priority', 'starts_at', 'ends_at'];

    /**
     * The terms of an offer the engine evaluated: version 1; P5 Quantity Tiers: version 2 for an offer with quantity tiers
     * (version 1 + each tier's min_qty). Every other offer's terms stay exactly version 1.
     */
    public static function terms(Offer $offer): array
    {
        foreach (['targets', 'getTargets', 'tiers'] as $relation) {
            if (!$offer->relationLoaded($relation)) {
                throw new LogicException("An offer's terms are taken from the offer as evaluated: its \"{$relation}\" must already be loaded.");
            }
        }
        $items = fn (Collection $rows) => $rows->map(fn (OfferItem $item) => [
            'product_id' => self::int($item->product_id),
            'category_id' => self::int($item->category_id),
        ])->values()->all();

        $quantity = $offer->tiers->contains(fn (OfferTier $tier) => $tier->min_qty !== null);

        return [
            'v' => $quantity ? OrderOffer::TERMS_VERSION_QUANTITY : OrderOffer::TERMS_VERSION,
            'offer' => [
                'id' => (int) $offer->id,
                'name' => $offer->name,
                'description' => $offer->description,
                'type' => $offer->type,
                'applies_to' => $offer->applies_to,
                'discount_value' => self::decimal($offer->discount_value),
                'max_discount' => self::decimal($offer->max_discount),
                'min_order_value' => self::decimal($offer->min_order_value),
                'buy_qty' => self::int($offer->buy_qty),
                'get_qty' => self::int($offer->get_qty),
                'get_applies_to' => $offer->get_applies_to,
                'get_discount_percent' => self::decimal($offer->get_discount_percent),
                'max_uses_per_order' => self::int($offer->max_uses_per_order),
                'priority' => (int) $offer->priority,
                'starts_at' => $offer->starts_at?->format('Y-m-d H:i:s'),
                'ends_at' => $offer->ends_at?->format('Y-m-d H:i:s'),
            ],
            'targets' => $items($offer->targets),
            'get_targets' => $items($offer->getTargets),
            'tiers' => $offer->tiers->map(fn (OfferTier $tier) => [
                'min_order_value' => self::decimal($tier->min_order_value),
                'discount_value' => self::decimal($tier->discount_value),
                'reward_product_id' => self::int($tier->reward_product_id),
                'reward_variant_id' => self::int($tier->reward_variant_id),
                'reward_price' => self::decimal($tier->reward_price),
                'reward_qty' => self::int($tier->reward_qty),
                'reward_name' => self::rewardName($tier),
            ] + ($quantity ? ['min_qty' => self::int($tier->min_qty)] : []))->values()->all(),
        ];
    }

    /** The offer rebuilt from saved terms, or null for terms of an unknown version. */
    public static function hydrate(Store $store, array $terms): ?SnapshotOffer
    {
        return self::hydrateMany($store, [$terms])[0];
    }

    /**
     * hydrate() for many saved offers - order_offers rows (OrderOffer) or terms arrays - keyed as given. The reward items of
     * all of them are loaded with one query for the products and one for the variants (none when there are none).
     *
     * @return array<array-key, ?SnapshotOffer>
     */
    public static function hydrateMany(Store $store, iterable $rows): array
    {
        $termsList = [];
        $productIds = [];
        $variantIds = [];
        foreach ($rows as $key => $row) {
            $terms = $row instanceof OrderOffer ? $row->terms : $row;
            if (!is_array($terms) || !in_array($terms['v'] ?? null, OrderOffer::TERMS_VERSIONS, true) || !is_array($terms['offer'] ?? null)) {
                $termsList[$key] = null;
                continue;
            }
            $termsList[$key] = $terms;
            foreach (self::rows($terms, 'tiers') as $tier) {
                if ($id = self::int($tier['reward_product_id'] ?? null)) {
                    $productIds[$id] = $id;
                }
                if ($id = self::int($tier['reward_variant_id'] ?? null)) {
                    $variantIds[$id] = $id;
                }
            }
        }

        $products = $productIds ? Product::withTrashed()->where('store_id', $store->id)->whereIn('id', array_values($productIds))->get()->keyBy('id') : collect();
        $variants = $variantIds ? ProductVariant::whereIn('id', array_values($variantIds))->get()->keyBy('id') : collect();

        $offers = [];
        foreach ($termsList as $key => $terms) {
            $offers[$key] = $terms === null ? null : self::build($store, $terms, $products, $variants);
        }

        return $offers;
    }

    private static function build(Store $store, array $terms, Collection $products, Collection $variants): SnapshotOffer
    {
        $offer = (new SnapshotOffer())->forceFill(array_intersect_key($terms['offer'], array_flip(self::OFFER_FIELDS)));
        $offer->forceFill(['store_id' => $store->id, 'active' => true]);
        $id = self::int($terms['offer']['id'] ?? null);

        $items = fn (string $role, string $key) => new EloquentCollection(array_map(fn (array $row) => (new OfferItem())->forceFill([
            'offer_id' => $id, 'role' => $role, 'product_id' => self::int($row['product_id'] ?? null), 'category_id' => self::int($row['category_id'] ?? null),
        ]), self::rows($terms, $key)));
        $offer->setRelation('targets', $items(OfferItem::TARGET, 'targets'));
        $offer->setRelation('getTargets', $items(OfferItem::GET, 'get_targets'));

        $tiers = [];
        foreach (self::rows($terms, 'tiers') as $position => $row) {
            $tier = (new OfferTier())->forceFill([
                'offer_id' => $id,
                'position' => $position,
                'min_order_value' => $row['min_order_value'] ?? null,
                'min_qty' => self::int($row['min_qty'] ?? null), // P5 Quantity Tiers (version 2); null in version 1
                'discount_value' => $row['discount_value'] ?? null,
                'reward_product_id' => self::int($row['reward_product_id'] ?? null),
                'reward_variant_id' => self::int($row['reward_variant_id'] ?? null),
                'reward_price' => $row['reward_price'] ?? null,
                'reward_qty' => self::int($row['reward_qty'] ?? null),
            ]);
            $product = $tier->reward_product_id ? $products->get($tier->reward_product_id) : null;
            $variant = $product && $tier->reward_variant_id ? $variants->get($tier->reward_variant_id) : null;
            $tier->setRelation('rewardProduct', $product);
            $tier->setRelation('rewardVariant', $variant && (int) $variant->product_id === (int) $product->id ? $variant : null);
            $tiers[] = $tier;
        }
        $offer->setRelation('tiers', new EloquentCollection($tiers));

        return $offer;
    }

    /** The list rows of a terms section (targets, get_targets, tiers), re-indexed from 0. */
    private static function rows(array $terms, string $key): array
    {
        return array_values(array_filter(is_array($terms[$key] ?? null) ? $terms[$key] : [], 'is_array'));
    }

    /** "Lehenga (Color: Red)" - as the engine names a reward item; null without one. */
    private static function rewardName(OfferTier $tier): ?string
    {
        if ($tier->reward_product_id === null) {
            return null;
        }
        if (!$tier->relationLoaded('rewardProduct') || ($tier->reward_variant_id !== null && !$tier->relationLoaded('rewardVariant'))) {
            throw new LogicException("An offer's terms are taken from the offer as evaluated: its tiers' reward items must already be loaded.");
        }
        $product = $tier->rewardProduct;
        $variant = $tier->reward_variant_id !== null ? $tier->rewardVariant : null;

        return $product ? $product->name . ($variant ? ' (' . $variant->getAttributeLabel() . ')' : '') : null;
    }

    private static function decimal($value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private static function int($value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
