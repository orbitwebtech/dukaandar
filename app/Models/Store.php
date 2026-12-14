<?php

namespace App\Models;

use App\Support\StoreLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    protected $fillable = ['organization_id', 'name', 'slug', 'phone', 'address', 'status'];

    protected static function booted(): void
    {
        // Store Lock A2: a new store gets its lock rows (order numbers, catalog) at once - in the store's own creation
        // transaction, never inside an order or catalog one (App\Support\StoreLock)
        static::created(fn (Store $store) => StoreLock::createRows($store));
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(StoreUser::class)
            ->withPivot(['id', 'role', 'permissions'])
            ->withTimestamps();
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    /** Offers Phase 1: also scopes the {offer} route parameter to this store (scopeBindings). */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    /** WhatsApp W1: the store's connected WhatsApp Business number, its message templates and the messages it sent. */
    public function whatsappAccount(): HasOne
    {
        return $this->hasOne(WhatsappAccount::class);
    }

    public function whatsappTemplates(): HasMany
    {
        return $this->hasMany(WhatsappTemplate::class);
    }

    public function whatsappMessages(): HasMany
    {
        return $this->hasMany(WhatsappMessage::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(StoreSetting::class);
    }

    public function getSetting(string $key, $default = null)
    {
        $setting = $this->settings()->where('key', $key)->first();
        return $setting ? $setting->value : $default;
    }

    public function setSetting(string $key, $value): void
    {
        $this->settings()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
