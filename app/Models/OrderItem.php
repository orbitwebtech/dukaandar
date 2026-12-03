<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id', 'store_id', 'product_id', 'variant_id',
        'qty', 'unit_price', 'unit_cost', 'line_discount_type', 'line_discount_value',
        'line_discount_amount', 'line_total', 'tax_rate', 'tax_amount',
        'order_offer_id', 'offer_discount_amount', 'offer_units', 'is_reward',
    ];

    // Internal cost snapshot for profit reports; kept out of page props / JSON.
    protected $hidden = ['unit_cost'];

    /**
     * Current unit cost for each line, keyed like $lines: the selected variant's
     * cost_price, else the product's cost_price (the same order reports use as
     * their fallback), or null when neither is set. Each line needs product_id and
     * optional variant_id. Two queries in total, whatever the number of lines.
     */
    public static function currentUnitCosts(array $lines): array
    {
        // withTrashed: a line of an archived product (kept on an edited order) keeps its real cost.
        $productCosts = Product::withTrashed()->whereIn('id', array_filter(array_column($lines, 'product_id')))
            ->pluck('cost_price', 'id');
        $variantCosts = ProductVariant::whereIn('id', array_filter(array_column($lines, 'variant_id')))
            ->pluck('cost_price', 'id');

        $costs = [];
        foreach ($lines as $key => $line) {
            $variantId = $line['variant_id'] ?? null;
            $costs[$key] = ($variantId ? ($variantCosts[$variantId] ?? null) : null)
                ?? ($productCosts[$line['product_id']] ?? null);
        }

        return $costs;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    protected $casts = [
        'unit_price' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'line_discount_value' => 'decimal:2',
        'line_discount_amount' => 'decimal:2',
        'line_total' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'offer_discount_amount' => 'decimal:2',
        'offer_units' => 'integer',
        'is_reward' => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Includes archived (soft-deleted) products, so past orders and invoices keep showing them. */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /** Offers Phase 3: the order's offer row (snapshot) that discounted this line, if any. */
    public function orderOffer(): BelongsTo
    {
        return $this->belongsTo(OrderOffer::class, 'order_offer_id');
    }
}
