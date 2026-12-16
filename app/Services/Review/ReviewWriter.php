<?php

namespace App\Services\Review;

use App\Models\Order;
use App\Models\Store;

/**
 * Review suggestion (approved 2026-12-16): writes a short Google review for an order's customer to copy. Since 2026-12-16
 * (user decision) the writer is Google Gemini (GeminiReviewWriter, bound in AppServiceProvider); there is no fallback - when
 * it can't write, no review is suggested (ReviewSuggester disables the button for a while).
 */
interface ReviewWriter
{
    /** False when the writer has no key: the order page's "Suggest a review" stays disabled. */
    public function isConfigured(): bool;

    /**
     * A new review text for the order's customer; asked to differ from $differentFrom (the text shown now).
     *
     * @throws ReviewWriterFailed when no usable text came back (service down, too slow, limit used up, refused, bad answer)
     */
    public function write(Store $store, Order $order, ?string $differentFrom = null): string;
}
