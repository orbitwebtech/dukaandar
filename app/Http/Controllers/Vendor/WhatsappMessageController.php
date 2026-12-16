<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Services\WhatsApp\SendRefused;
use App\Services\WhatsApp\WhatsappSender;
use Illuminate\Http\Request;

/**
 * WhatsApp W2: the send buttons that use the store's connected number (Cloud API). Without a connection the pages keep
 * their wa.me buttons, which open WhatsApp on the user's device.
 */
class WhatsappMessageController extends Controller
{
    /** The order's invoice PDF with the invoice template; same permission as marking the invoice sent (orders.update). */
    public function sendInvoice(Request $request, Store $store, Order $order)
    {
        try {
            WhatsappSender::invoice($store, $order, $request->user());
        } catch (SendRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Sending the invoice on WhatsApp. Its status appears below the button.');
    }

    /**
     * W3: the Google review request; same permission as "Mark as reviewed" (customers.update). Review suggestion
     * (2026-12-16): with review_text (the box's suggested review, as the shop left it) the message links to its copy page.
     */
    public function sendReview(Request $request, Store $store, Order $order)
    {
        $reviewText = $request->has('review_text') ? ReviewDraftController::validatedText($request) : null;

        try {
            WhatsappSender::reviewRequest($store, $order, $request->user(), $reviewText);
        } catch (SendRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Sending the review request on WhatsApp.');
    }

    /** W4: one of the customer's coupons; same permissions as issuing a coupon (coupons.update + customers.read). */
    public function sendCoupon(Request $request, Store $store, Customer $customer, string $issuance)
    {
        try {
            WhatsappSender::coupon($store, $customer, (int) $issuance, $request->user());
        } catch (SendRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Sending the coupon on WhatsApp.');
    }
}
