<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Review suggestion (approved 2026-12-16): the review text suggested to an order's customer, shown on the public page
 * /r/{token} with a "Copy" button and the shop's Google review link. One row per order (000049); the token never changes.
 */
class ReviewDraft extends Model
{
    /**
     * 500 (was 1000, 2026-12-16): the text is also sent inside the WhatsApp message (TemplateCatalog::REVIEW_TEXT), whose
     * whole body Meta limits to 1024 characters. The writer's suggestions are about 250.
     */
    public const MAX_LENGTH = 500;

    protected $fillable = ['store_id', 'order_id', 'customer_id', 'user_id', 'token', 'text', 'sent_at', 'opened_at'];

    protected $casts = [
        'sent_at' => 'datetime',
        'opened_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** A soft-deleted order is not returned: its page is no longer available. */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** The order's draft with $text, made on first use (a second request at the same moment reuses the same row). */
    public static function saveFor(Store $store, Order $order, string $text, ?User $user): self
    {
        $draft = self::createOrFirst(['order_id' => $order->id], [
            'store_id' => $store->id, 'token' => Str::random(40), 'text' => $text,
        ]);
        $draft->update(['text' => $text, 'customer_id' => $order->customer_id, 'user_id' => $user?->id]);

        return $draft;
    }

    public function url(): string
    {
        return route('public.review', $this->token);
    }

    /**
     * The shop's Google review link for a page button: an http(s) address, or one without a scheme (https is added);
     * anything else (javascript:, mailto:, ...) is not a link the page will open - null.
     */
    public static function googleLink(Store $store): ?string
    {
        $link = trim((string) $store->getSetting('google_review_link'));
        if ($link === '') return null;
        if (preg_match('#^https?://#i', $link)) return $link;
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $link)) return null;

        return 'https://' . $link;
    }

    /** Why the order's customer can't be given a review suggestion, or null. */
    public static function refusal(Store $store, Order $order): ?string
    {
        if (!self::googleLink($store)) return 'Add your Google review link in Settings → Shop Profile first.';
        $order->loadMissing('customer');
        if (!$order->customer) return 'This order has no customer.';
        if ($order->customer->trashed()) return 'This customer has been deleted.';

        return null;
    }

    /** What the order page needs (never the store's other drafts). */
    public function summary(): array
    {
        return [
            'text' => $this->text,
            'url' => $this->url(),
            'sent_at' => $this->sent_at,
            'opened_at' => $this->opened_at,
        ];
    }
}
