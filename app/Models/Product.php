<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Deleting a product that appears in any order or purchase archives it (soft delete, deleted_at)
 * so historical orders, invoices and reports keep it; see ProductController::destroy().
 * Archived products are hidden from every normal Product query. Order history reaches them
 * through OrderItem::product(), which includes archived products.
 */
class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'store_id', 'name', 'sku', 'barcode', 'type', 'category_id',
        'description', 'cost_price', 'tax_rate', 'selling_price', 'stock_qty',
        'low_stock_threshold', 'images', 'status', 'last_restocked_at',
    ];

    // Orders audit M9: the purchase cost never goes out with a product (page props / JSON) unless a controller
    // explicitly allows it (makeVisible) for a user who may see it. Still readable on the server ($product->cost_price).
    protected $hidden = ['cost_price'];

    protected $casts = [
        'images' => 'array',
        'cost_price' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'last_restocked_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** Stock movement history of the product and its variants (see App\Services\StockService). */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * Purchase lines that bought this product (P4 Purchase History): only the four product line types - a bill that
     * created it (new_simple / new_variable, including expense lines later converted to a product) or restocked it
     * (existing_simple / existing_variable). Expense lines are never included.
     */
    public function purchaseItems(): HasMany
    {
        return $this->hasMany(PurchaseItem::class)->whereIn('purchase_items.item_type', PurchaseItem::PRODUCT_TYPES);
    }

    public function getStockStatus(): string
    {
        $qty = $this->type === 'variable'
            ? $this->variants->sum('stock_qty')
            : $this->stock_qty;

        if ($qty <= 0) return 'out_of_stock';
        if ($this->low_stock_threshold && $qty <= $this->low_stock_threshold) return 'low_stock';
        return 'in_stock';
    }

    public function getTotalStock(): int
    {
        return $this->type === 'variable'
            ? $this->variants->sum('stock_qty')
            : $this->stock_qty;
    }
}
