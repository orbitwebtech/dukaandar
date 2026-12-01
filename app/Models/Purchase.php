<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Purchase extends Model
{
    // product_name / qty / cost / gst_percent are legacy single-item columns,
    // kept (nullable) until the deferred cleanup. Line items live in purchase_items.
    protected $fillable = [
        'store_id', 'recorded_by', 'supplier',
        'product_name', 'qty', 'cost',
        'gst_percent', 'subtotal', 'gst_amount', 'total',
        'purchase_date', 'notes',
    ];

    protected $casts = [
        'qty' => 'integer',
        'cost' => 'decimal:2',
        'gst_percent' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'purchase_date' => 'date',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class)->orderBy('group_no')->orderBy('sort_order');
    }

    /** True when any line created a product; such purchases can't be deleted yet. */
    public function hasProductItems(): bool
    {
        return $this->items()->whereIn('item_type', PurchaseItem::PRODUCT_TYPES)->exists();
    }
}
