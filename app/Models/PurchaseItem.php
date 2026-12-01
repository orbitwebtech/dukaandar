<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends Model
{
    public const TYPE_EXPENSE = 'expense';
    public const TYPE_NEW_SIMPLE = 'new_simple';
    public const TYPE_NEW_VARIABLE = 'new_variable';
    public const TYPE_EXISTING_SIMPLE = 'existing_simple';     // stock added to a product that already existed
    public const TYPE_EXISTING_VARIABLE = 'existing_variable'; // stock added to an existing variant (one line per variant)

    public const PRODUCT_TYPES = [self::TYPE_NEW_SIMPLE, self::TYPE_NEW_VARIABLE, self::TYPE_EXISTING_SIMPLE, self::TYPE_EXISTING_VARIABLE];

    /** Line types whose stock lives on a variant (one line per variant). */
    public const VARIANT_TYPES = [self::TYPE_NEW_VARIABLE, self::TYPE_EXISTING_VARIABLE];

    public function isVariantLine(): bool
    {
        return in_array($this->item_type, self::VARIANT_TYPES, true);
    }

    protected $fillable = [
        'purchase_id', 'store_id', 'group_no', 'sort_order', 'item_type',
        'product_id', 'variant_id', 'item_name', 'variant_label',
        'qty', 'cost', 'gst_percent', 'subtotal', 'gst_amount', 'total',
        'stock_applied',
        'previous_cost_price', 'cost_price_updated', 'previous_selling_price', 'new_selling_price',
    ];

    protected $casts = [
        'group_no' => 'integer',
        'sort_order' => 'integer',
        'qty' => 'integer',
        'cost' => 'decimal:2',
        'gst_percent' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'stock_applied' => 'integer',
        'previous_cost_price' => 'decimal:2',
        'cost_price_updated' => 'boolean',
        'previous_selling_price' => 'decimal:2',
        'new_selling_price' => 'decimal:2',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function isProduct(): bool
    {
        return in_array($this->item_type, self::PRODUCT_TYPES, true);
    }
}
