<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WhatsApp: one message the website sent from a store's connected number (migration 000048). The status follows Meta's
 * delivery webhooks: queued -> sent -> delivered -> read, or failed.
 */
class WhatsappMessage extends Model
{
    public const STATUS_QUEUED = 'queued';     // saved, waiting for SendWhatsappMessage
    public const STATUS_SENDING = 'sending';   // claimed by SendWhatsappMessage (never sent twice)
    public const STATUS_SENT = 'sent';         // Meta accepted it (wamid saved)
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_READ = 'read';
    public const STATUS_FAILED = 'failed';

    /** Delivery webhooks can arrive out of order: a status only ever moves forward (failed: see WhatsappWebhookController). */
    public const STATUS_RANK = [
        self::STATUS_QUEUED => 0, self::STATUS_SENDING => 1, self::STATUS_SENT => 2, self::STATUS_DELIVERED => 3, self::STATUS_READ => 4,
    ];

    protected $fillable = [
        'store_id', 'purpose', 'customer_id', 'order_id', 'coupon_issuance_id', 'user_id', 'to_wa_id', 'template_name',
        'language', 'params', 'wamid', 'status', 'attempts', 'error_code', 'error_message', 'sent_at', 'delivered_at',
        'read_at', 'failed_at',
    ];

    protected $casts = [
        'params' => 'array',
        'attempts' => 'integer',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    /** What a page shows about the message (no recipient number, no template values). */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'error' => $this->error_message,
            'created_at' => $this->created_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
        ];
    }

    /** Marks the message failed with a reason the shop owner can act on. */
    public function markFailed(?string $code, string $reason): void
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'error_code' => $code === null ? null : mb_substr($code, 0, 20),
            'error_message' => mb_substr($reason, 0, 500),
            'failed_at' => now(),
        ]);
    }
}
