<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WhatsApp W1: a store's connected WhatsApp Business number (one per store, migration 000048). Connected through Meta
 * Embedded Signup by App\Http\Controllers\Vendor\WhatsappConnectController; the row is deleted on disconnect.
 */
class WhatsappAccount extends Model
{
    public const STATUS_PENDING = 'pending';     // the token is saved, a later setup step has not finished (Retry setup)
    public const STATUS_CONNECTED = 'connected';

    protected $fillable = [
        'store_id', 'waba_id', 'phone_number_id', 'display_phone_number', 'verified_name', 'access_token', 'status',
        'is_coexistence', 'contacts_sync_requested_at', 'history_sync_requested_at', 'last_error', 'connected_at',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'is_coexistence' => 'boolean',
        'contacts_sync_requested_at' => 'datetime',
        'history_sync_requested_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    // The store's Meta token never reaches a page or a JSON response.
    protected $hidden = ['access_token'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }
}
