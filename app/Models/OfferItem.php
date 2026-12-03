<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Offers Phase 1: a product or a category an offer covers. Role "target": the items the offer applies to (Buy X Get Y:
 * the items to buy); role "get": Buy X Get Y's discounted items, when they are not the bought items themselves.
 * A row names either a product or a category. Deleting the product or category removes the row (cascade).
 */
class OfferItem extends Model
{
    public const TARGET = 'target';
    public const GET = 'get';

    protected $fillable = ['offer_id', 'role', 'product_id', 'category_id'];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /** Includes archived products, so the offer still shows (and flags) them. */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
