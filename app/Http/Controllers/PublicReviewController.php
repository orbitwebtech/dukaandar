<?php

namespace App\Http\Controllers;

use App\Models\ReviewDraft;

/**
 * Review suggestion (approved 2026-12-16): the page the review request links to - the suggested review with "Copy review"
 * and "Copy & open Google Reviews" (the shop's Google review link). Public (the customer is not logged in): the long random
 * token is the only key; only the shop's name and the review text are shown, never the customer or the order.
 * A deleted order or customer, or a shop without a usable Google review link: "no longer available" (410).
 */
class PublicReviewController extends Controller
{
    public function show(string $token)
    {
        $draft = ReviewDraft::with(['store', 'order', 'customer'])->where('token', $token)->firstOrFail();
        $store = $draft->store;
        $googleLink = ReviewDraft::googleLink($store);

        if (!$draft->order || !$draft->customer || $draft->customer->trashed() || !$googleLink) {
            return response()->view('review.show', ['available' => false], 410);
        }

        if (!$draft->opened_at) $draft->forceFill(['opened_at' => now()])->saveQuietly();

        return view('review.show', [
            'available' => true,
            'shop' => trim((string) $store->getSetting('shop_name')) ?: $store->name,
            'text' => $draft->text,
            'googleLink' => $googleLink,
        ]);
    }
}
