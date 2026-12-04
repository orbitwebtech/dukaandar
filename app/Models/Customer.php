<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Deleted customers are soft-deleted (Orders audit C2): they leave every customer list and can't be picked for a
 * new order, while their orders, invoices and coupon history stay intact. Order history reaches them through
 * Order::customer(), which includes deleted customers.
 */
class Customer extends Model
{
    use SoftDeletes;
    use SerializesDateOnly;

    // Orders M11: date-only columns sent to the browser as the plain stored day (Concerns\SerializesDateOnly)
    protected array $dateOnlyAttributes = ['birthdate', 'anniversary', 'last_order_date'];

    protected $fillable = [
        'store_id', 'name', 'whatsapp', 'city', 'address', 'birthdate', 'anniversary', 'size_pref',
        'type', 'notes', 'total_orders', 'total_spent',
        'last_order_date', 'review_prompt_counter', 'reviewed_at',
    ];

    protected $casts = [
        'size_pref' => 'array',
        'total_spent' => 'decimal:2',
        'birthdate' => 'date',
        'anniversary' => 'date',
        'last_order_date' => 'date',
        'reviewed_at' => 'datetime',
    ];

    // MariaDB only (migration 000040): customers.active_flag exists just for the active-customer WhatsApp unique
    // index - it is never written by the app and is not page data
    protected $hidden = ['active_flag'];

    /**
     * Canonicalise a WhatsApp number to "+<countrycode><national>" (digits only).
     * Bare 10-digit numbers are assumed to be Indian (+91). Shared by the customer
     * controllers and the backfill migration so stored values stay consistent.
     */
    public static function normalizeWhatsapp(?string $value): string
    {
        $raw = trim((string) $value);
        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '') {
            return '';
        }
        if ($hasPlus) {
            return '+' . $digits;
        }
        if (strlen($digits) === 10) {
            return '+91' . $digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return '+91' . substr($digits, 1);
        }
        return '+' . $digits;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function updateStats(): void
    {
        // Orders audit C1: only orders of the customer's OWN store count, so an order of another store (one saved
        // before C1 could point at this customer) never inflates their stats or type.
        $this->total_orders = $this->orders()->where('store_id', $this->store_id)->whereIn('status', ['confirmed', 'delivered'])->count();
        $this->total_spent = $this->orders()->where('store_id', $this->store_id)->whereIn('status', ['confirmed', 'delivered'])->sum('total');
        $this->last_order_date = $this->orders()->where('store_id', $this->store_id)->whereIn('status', ['confirmed', 'delivered'])->max('order_date');

        if ($this->total_orders >= 5) {
            $this->type = 'vip';
        } elseif ($this->total_orders >= 2) {
            $this->type = 'regular';
        }

        $this->save();
    }
}
