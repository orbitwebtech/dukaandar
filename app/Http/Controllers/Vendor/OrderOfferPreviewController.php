<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Models\Order;
use App\Models\SnapshotOffer;
use App\Models\Store;
use App\Services\OrderOfferPricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Offers Phase 3: the order form's offers preview (JSON) - what the offers do to the order as it is being typed, worked out by
 * the same App\Services\OrderOfferPricing::price() the save uses, so the fingerprint it gives is the one the save then
 * accepts (Q9). A new order: POST /orders/offers-preview (orders.create); an edit: POST /orders/{order}/offers-preview
 * (orders.update) - judged on the order as it is now (its saved offers kept or re-checked, as the save will). Staff without
 * the offers permission get it too (Q14): it carries names, savings, hints and reasons only (previewPayload()'s whitelist -
 * never the saved terms, costs or stock).
 * Read-only: no transaction, no lock, no write to a business table. It keeps the session's flash message for the page the
 * form came from (a preview landing between a save's redirect and its page must not use it up) - as its first statement, so
 * a request its validation refuses (422) keeps it too (a 403 / 404 stops before the action runs). Lenient: a half-typed line
 * is no error (the engine leaves it out, listed in ignored_lines); a refused request (403 / 404 / 422) answers in JSON.
 */
class OrderOfferPreviewController extends Controller
{
    public function __construct(private OrderOfferPricing $offerPricing)
    {
    }

    public function forNewOrder(Request $request, Store $store): JsonResponse
    {
        $request->session()->reflash();
        $validated = $this->validated($request);

        $priced = $this->offerPricing->price($store, $validated['items'], $validated['coupon_code'] ?? null,
            $validated['discount_value'] ?? null, $validated['removed_offer_ids'] ?? [], now());

        return $this->payload($store, $validated['items'], $priced);
    }

    public function forOrder(Request $request, Store $store, Order $order): JsonResponse
    {
        $request->session()->reflash();
        $validated = $this->validated($request);

        // the order as it is now: its lines in id order (the order update() matches them in) and its saved offers
        $order->load(['items' => fn ($query) => $query->orderBy('id'), 'orderOffers']);
        $priced = $this->offerPricing->price($store, $validated['items'], $validated['coupon_code'] ?? null,
            $validated['discount_value'] ?? null, $validated['removed_offer_ids'] ?? [], now(), $order,
            (bool) ($validated['recheck_offers'] ?? false), $validated['status'] ?? null);

        return $this->payload($store, $validated['items'], $priced);
    }

    /**
     * The request as the save reads it, leniently: the lines' fields the pricing reads (any value - the engine ignores a line
     * it can't use) plus the form's own row key, the coupon, the manual order discount, the removed offers, "Re-check offers"
     * and the status being saved. The same keys the save's validation gives price() (only fields with a rule are kept).
     */
    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'items' => 'present|array|max:1000', // Q22a: as the save
            'items.*' => 'array',
            'items.*.key' => 'nullable|string|max:64',
            'items.*.product_id' => 'nullable',
            'items.*.variant_id' => 'nullable',
            'items.*.qty' => 'nullable',
            'items.*.unit_price' => 'nullable',
            'items.*.line_discount_type' => 'nullable',
            'items.*.line_discount_value' => 'nullable',
            'items.*.reward' => 'nullable',
            'coupon_code' => 'nullable|string',
            'discount_type' => 'nullable|in:flat,percent',
            'discount_value' => 'nullable',
            'removed_offer_ids' => 'nullable|array|max:' . OrderOfferPricing::REMOVED_MAX,
            'removed_offer_ids.*' => 'integer',
            'recheck_offers' => 'nullable|boolean',
            'status' => 'nullable|in:draft,confirmed,delivered,cancelled',
        ]);
        $validated['items'] ??= [];
        // Positions are what count (the fingerprint, the KEPT match and the engine read the lines in order). Laravel builds the
        // validated rows in the order its first wildcard rule finds a value - here the optional `key`, so rows without one would
        // move behind rows with one - while the save's first item rule is the required product_id (the submitted order). Put
        // the rows back in the order they were sent.
        $submitted = $request->input('items');
        if (is_array($submitted)) {
            $validated['items'] = array_replace(array_intersect_key($submitted, $validated['items']), $validated['items']);
        }

        return $validated;
    }

    /**
     * previewPayload() of the pricing, with the save's R4 refusals among its errors (a reward line with a line discount), and
     * today's names of the removed offers that are not running (one read of this store's offers; a running one is named by
     * its own offer, a deleted one by the name the order saved it with, else "Deleted offer").
     */
    private function payload(Store $store, array $items, array $priced): JsonResponse
    {
        $priced['errors'] = OrderOfferPricing::rewardManualDiscountErrors($items) + $priced['errors'];

        $notRunning = array_values(array_filter($priced['removed'], function (int $id) use ($priced) {
            $offer = $priced['models']->get($id);

            return !$offer instanceof Offer || $offer instanceof SnapshotOffer;
        }));
        $names = $notRunning ? $store->offers()->whereIn('id', $notRunning)->pluck('name', 'id')->all() : [];

        return response()->json(OrderOfferPricing::previewPayload($priced, $names));
    }
}
