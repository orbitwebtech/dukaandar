<?php

namespace App\Models;

use App\Casts\BusinessDateTime;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Offers Phase 1: a store's promotional offer (see App\Services\OfferService for the rules of each type). Offers Phase 3:
 * orders apply the running ones when they are saved (App\Services\OrderOfferPricing) and keep a snapshot of each
 * (App\Models\OrderOffer), so an order keeps its offer after the offer is edited or deleted.
 */
class Offer extends Model
{
    public const TYPES = ['percent_off', 'amount_off', 'buy_x_get_y', 'order_reward'];

    protected $fillable = [
        'store_id', 'name', 'description', 'type', 'applies_to', 'discount_value', 'max_discount', 'min_order_value',
        'buy_qty', 'get_qty', 'get_applies_to', 'get_discount_percent', 'max_uses_per_order',
        'starts_at', 'ends_at', 'active', 'priority',
    ];

    protected $casts = [
        'discount_value' => 'decimal:2',
        'max_discount' => 'decimal:2',
        'min_order_value' => 'decimal:2',
        'get_discount_percent' => 'decimal:2',
        'buy_qty' => 'integer',
        'get_qty' => 'integer',
        'max_uses_per_order' => 'integer',
        // Orders M11: the shop's wall-clock time, stored as typed and read in the business time zone (IST)
        'starts_at' => BusinessDateTime::class,
        'ends_at' => BusinessDateTime::class,
        'active' => 'boolean',
        'priority' => 'integer',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** Order-value tiers, lowest minimum first. */
    public function tiers(): HasMany
    {
        return $this->hasMany(OfferTier::class)->orderBy('position')->orderBy('id');
    }

    /** Every product / category row of the offer (both roles). */
    public function items(): HasMany
    {
        return $this->hasMany(OfferItem::class);
    }

    /** The products / categories the offer covers (Buy X Get Y: the items to buy). */
    public function targets(): HasMany
    {
        return $this->hasMany(OfferItem::class)->where('role', OfferItem::TARGET)->orderBy('id');
    }

    /** Buy X Get Y: the items given at a discount, when they are not the bought items themselves. */
    public function getTargets(): HasMany
    {
        return $this->hasMany(OfferItem::class)->where('role', OfferItem::GET)->orderBy('id');
    }

    /**
     * Where the offer stands at $now: inactive (switched off), scheduled (starts later), expired (its end has passed) or
     * active. The schedule is compared in the app's time zone, the way it was entered.
     */
    public function statusAt(CarbonInterface $now): string
    {
        if (!$this->active) {
            return 'inactive';
        }
        if ($this->starts_at && $this->starts_at->gt($now)) {
            return 'scheduled';
        }
        if ($this->ends_at && $this->ends_at->lte($now)) {
            return 'expired';
        }

        return 'active';
    }
}
