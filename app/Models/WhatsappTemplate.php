<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WhatsApp W1: one of the message templates (TemplateCatalog) the app creates on a store's WhatsApp Business account
 * (App\Services\WhatsApp\TemplateCatalog) and its Meta review status. Meta owns the status; FAILED is ours: the
 * template could not be submitted (the reason is in rejected_reason) and is submitted again by Refresh.
 */
class WhatsappTemplate extends Model
{
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_FAILED = 'FAILED';

    protected $fillable = [
        'store_id', 'purpose', 'name', 'language', 'category', 'status', 'meta_template_id', 'rejected_reason',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
