<?php

namespace App\Services\Review;

use App\Models\Order;
use App\Models\Store;

/**
 * Review suggestion (approved 2026-12-16): writes a short Google review for an order's customer to copy. The built-in
 * PhraseReviewWriter is used (no AI service, user decision 2026-12-16); an AI writer can be bound here later
 * (AppServiceProvider) without changing the pages.
 */
interface ReviewWriter
{
    /** A new review text for the order's customer; not the same as $differentFrom (the text shown now) when avoidable. */
    public function write(Store $store, Order $order, ?string $differentFrom = null): string;
}
