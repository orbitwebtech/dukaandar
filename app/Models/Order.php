<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Orders audit M4: a deleted order is soft-deleted (deleted_at) - it and its lines stay in the database, hidden from the
 * app by the SoftDeletes scope (raw joins on orders must add whereNull('orders.deleted_at') themselves). No restore.
 */
class Order extends Model
{
    use SoftDeletes;
    use SerializesDateOnly;

    // Orders M11: date-only columns sent to the browser as the plain stored day (Concerns\SerializesDateOnly)
    protected array $dateOnlyAttributes = ['order_date'];

    protected $fillable = [
        'store_id', 'order_number', 'customer_id', 'sales_user_id', 'order_date',
        'subtotal', 'discount_type', 'discount_value', 'discount_amount',
        'tax_total', 'prices_include_tax', 'shipping_cost',
        'total', 'payment_method', 'payment_status', 'status',
        'notes', 'invoice_sent', 'coupon_code',
        'offer_discount_amount', 'removed_offer_ids', 'offers_check_pending', 'offers_provisional',
    ];

    protected $casts = [
        'order_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'prices_include_tax' => 'boolean',
        'shipping_cost' => 'decimal:2',
        'total' => 'decimal:2',
        'invoice_sent' => 'boolean',
        'offer_discount_amount' => 'decimal:2',
        'removed_offer_ids' => 'array',
        'offers_check_pending' => 'boolean',
        'offers_provisional' => 'boolean',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** Includes deleted (soft-deleted) customers, so past orders, invoices and reports keep showing them (C2). */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function salesPerson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** Offers Phase 3: the offers applied to this order (snapshots), in their saved order. */
    public function orderOffers(): HasMany
    {
        return $this->hasMany(OrderOffer::class)->orderBy('position')->orderBy('id');
    }

    /** M4: deleted orders count too (withTrashed), so a deleted order's number - even the newest one - is never given again. */
    public static function generateOrderNumber(int $storeId): string
    {
        $prefix = 'ORD';
        $lastOrder = static::withTrashed()->where('store_id', $storeId)->orderBy('id', 'desc')->first();
        $nextNum = $lastOrder ? (intval(substr($lastOrder->order_number, 4)) + 1) : 1;
        return $prefix . '-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
    }
}
