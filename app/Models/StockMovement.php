<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One actual, non-zero change of a stock row (a simple product's stock or a variant's stock), written by
 * App\Services\StockService inside the transaction that made the change. A permanent record: rows are only
 * inserted (never updated by the app). variant_label, reference_label and user_name are snapshots, so a row keeps
 * its meaning after the variant, order, purchase or user is gone (their ids are then NULL / no longer resolvable).
 */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id', 'product_id', 'variant_id', 'variant_label', 'type', 'quantity_change', 'balance_after',
        'reason', 'note', 'order_id', 'purchase_id', 'reference_label', 'user_id', 'user_name',
    ];

    protected $casts = [
        'quantity_change' => 'integer',
        'balance_after' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Stock movements are a permanent record and cannot be changed.');
        });
    }

    /** Includes archived products: their history stays readable. */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }
}
