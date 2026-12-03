<?php

namespace App\Models;

use App\Services\OfferService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Offers Phase 3: an offer applied to an order - a snapshot of the offer as it was applied (its name, type and terms; see
 * App\Support\OfferSnapshot), the tier reached, a reward's special price and what it took off. offer_id is the original
 * offer's id with no foreign key: the row stays when the offer is edited or deleted, and the order keeps its saved terms.
 * Kinds: item (an item offer: % / ₹ off items, Buy X Get Y), order (the order-discount offer) or reward (a special-price
 * reward). The terms, tier and special price never go out with the row (page props / JSON).
 */
class OrderOffer extends Model
{
    public const KIND_ITEM = 'item';
    public const KIND_ORDER = 'order';
    public const KIND_REWARD = 'reward';
    public const TERMS_VERSION = 1;
    // P5 Quantity Tiers: an offer with quantity tiers is saved as version 2 (version 1 + tiers[].min_qty); every other offer
    // keeps version 1 exactly. Both are read back.
    public const TERMS_VERSION_QUANTITY = 2;
    public const TERMS_VERSIONS = [self::TERMS_VERSION, self::TERMS_VERSION_QUANTITY];

    protected $fillable = [
        'order_id', 'offer_id', 'kind', 'position', 'name', 'type', 'terms', 'tier_min', 'special_price', 'discount_amount',
    ];

    protected $casts = [
        'offer_id' => 'integer',
        'position' => 'integer',
        'terms' => 'array',
        'tier_min' => 'decimal:2',
        'special_price' => 'decimal:2',
        'discount_amount' => 'decimal:2',
    ];

    protected $hidden = ['terms', 'tier_min', 'special_price'];

    /** Includes a deleted (soft-deleted) order. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    /**
     * What the offer did on one of its lines: "Free cap: 1 free" / "Kurta deal: 2 at ₹99" (a reward line), "Buy 2 Get 1:
     * 1 free" / "...: 2 discounted" (Buy X Get Y's discounted units), else the offer's name.
     */
    public function lineLabel(OrderItem $item): string
    {
        $units = (int) $item->offer_units;
        if ($item->is_reward && $units > 0) {
            return self::paise($this->special_price) === 0
                ? "{$this->name}: {$units} free"
                : "{$this->name}: {$units} at " . OfferService::rupees($this->special_price);
        }
        if ($this->type === 'buy_x_get_y' && $units > 0) {
            return $units * self::paise($item->unit_price) === self::paise($item->offer_discount_amount)
                ? "{$this->name}: {$units} free"
                : "{$this->name}: {$units} discounted";
        }
        // P5 Quantity Tiers: "Kurti Bulk: 15% off (5+ items)" / "Socks Bulk: ₹100 off each (6+ items)" - the tier reached
        if ($this->kind === self::KIND_ITEM && $this->tier_min !== null && ($tier = $this->quantityTierReached()) !== null) {
            $qty = (int) round((float) $this->tier_min);

            return $this->type === 'amount_off'
                ? "{$this->name}: " . OfferService::rupees($tier['discount_value']) . " off each ({$qty}+ items)"
                : "{$this->name}: " . rtrim(rtrim(number_format((float) $tier['discount_value'], 2, '.', ''), '0'), '.') . "% off ({$qty}+ items)";
        }

        return $this->name;
    }

    /** P5 Quantity Tiers: the saved quantity tier this row reached (its terms' tier with min_qty = tier_min), or null. */
    private function quantityTierReached(): ?array
    {
        $qty = (int) round((float) $this->tier_min);
        foreach ((array) ($this->terms['tiers'] ?? []) as $tier) {
            if (is_array($tier) && isset($tier['min_qty']) && (int) $tier['min_qty'] === $qty) {
                return $tier;
            }
        }

        return null;
    }

    /** The order-discount offer's row in the totals. */
    public function totalsLabel(): string
    {
        return "Offer: {$this->name}";
    }

    private static function paise(float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
