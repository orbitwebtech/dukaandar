<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductVariant extends Model
{
    protected $fillable = [
        'product_id', 'store_id', 'sku', 'barcode', 'attributes',
        'price', 'cost_price', 'stock_qty', 'low_stock_threshold', 'is_default',
    ];

    // Orders audit M9: as Product - the purchase cost only goes out where a controller explicitly allows it.
    protected $hidden = ['cost_price'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    protected $casts = [
        'attributes' => 'array',
        'price' => 'decimal:2',
        'cost_price' => 'decimal:2',
        'is_default' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Stock movement history of this variant (see App\Services\StockService). */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'variant_id');
    }

    /**
     * "Size: S, Color: Red". Reads the JSON `attributes` COLUMN explicitly: inside the model,
     * $this->attributes is Eloquent's array of ALL raw columns (id, price, cost_price, ...), not the column.
     */
    public function getAttributeLabel(): string
    {
        $attrs = $this->getAttributeValue('attributes');

        if (empty($attrs) || !is_array($attrs)) {
            return '';
        }

        // A nested value (never written by the app) is shown as JSON instead of failing on "Array to string".
        return collect($attrs)
            ->map(fn ($v, $k) => "$k: " . (is_array($v) || is_object($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v))
            ->implode(', ');
    }
}
