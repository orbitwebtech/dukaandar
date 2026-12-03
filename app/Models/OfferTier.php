<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Offers Phase 1: one order-value tier of an offer - "₹500 off on orders of ₹3,999 or more" (amount_off), or "a Cap for
 * ₹99 on orders of ₹4,999 or more" (order_reward; reward price 0 = free). The reward item may be deleted later: the tier
 * stays without it (reward_product_id / reward_variant_id NULL) and the offer list flags it.
 * P5 Quantity Tiers: or a quantity tier of a percentage / fixed-amount offer on chosen items - "from 3 items: 10 % off" /
 * "from 6 items: ₹100 off each" (min_qty set, min_order_value empty; migration 000047).
 */
class OfferTier extends Model
{
    protected $fillable = [
        'offer_id', 'position', 'min_order_value', 'min_qty', 'discount_value',
        'reward_product_id', 'reward_variant_id', 'reward_price', 'reward_qty',
    ];

    protected $casts = [
        'position' => 'integer',
        'min_order_value' => 'decimal:2',
        'min_qty' => 'integer',
        'discount_value' => 'decimal:2',
        'reward_price' => 'decimal:2',
        'reward_qty' => 'integer',
    ];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /** Includes archived products, so the offer still shows (and flags) the reward it was saved with. */
    public function rewardProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'reward_product_id')->withTrashed();
    }

    public function rewardVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'reward_variant_id');
    }
}
