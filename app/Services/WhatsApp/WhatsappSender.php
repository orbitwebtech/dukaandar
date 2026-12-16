<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsappMessage;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ReviewDraft;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTemplate;
use App\Services\OfferService;
use App\Support\BusinessTime;

/**
 * WhatsApp W2: sends a message from a store's connected number. Everything that can be checked is checked here, before
 * anything is saved (SendRefused carries the reason for the user); then the message row is written ("queued") and the
 * Graph API call runs in SendWhatsappMessage - after the page's response, or on the queue (config services.meta.use_queue).
 * A web request never waits on Meta.
 */
class WhatsappSender
{
    /** A second click within this many seconds while the first is still being sent is refused (no duplicate message). */
    private const DUPLICATE_WINDOW_SECONDS = 120;

    public static function invoice(Store $store, Order $order, ?User $user): WhatsappMessage
    {
        self::account($store);
        $template = self::approvedTemplate($store, TemplateCatalog::INVOICE);
        $order->loadMissing('customer');
        $to = self::recipient($order->customer);
        self::refuseDuplicate($store, TemplateCatalog::INVOICE, ['order_id' => $order->id]);

        $message = WhatsappMessage::create([
            'store_id' => $store->id,
            'purpose' => TemplateCatalog::INVOICE,
            'customer_id' => $order->customer?->id,
            'order_id' => $order->id,
            'user_id' => $user?->id,
            'to_wa_id' => $to,
            'template_name' => $template->name,
            'language' => $template->language,
            'params' => self::invoiceParams($store, $order),
            'status' => WhatsappMessage::STATUS_QUEUED,
        ]);
        // the invoice counts as sent, as with the wa.me button (orders.send-invoice)
        $order->update(['invoice_sent' => true]);

        self::dispatch($message);

        return $message;
    }

    /**
     * WhatsApp W3: the Google review request for an order's customer. Same rules as the order page's review actions: the
     * shop's Google review link must be set, and a deleted customer is never asked (C2 - their review actions are hidden).
     * Review suggestion (2026-12-16): with $reviewText the order's draft is saved and the message is the REVIEW_TEXT template
     * - the review itself in the message ({{4}}) and its page ({{5}}, /r/{token}: copy the review, then open the Google link).
     * Without it (no suggestion, or "Remove") the REVIEW template with the Google review link, as before (user decision
     * 2026-12-16, option A: both templates). Either way the message row's purpose is 'review' (one review request per order).
     */
    public static function reviewRequest(Store $store, Order $order, ?User $user, ?string $reviewText = null): WhatsappMessage
    {
        self::account($store);
        $template = self::approvedTemplate($store, $reviewText !== null ? TemplateCatalog::REVIEW_TEXT : TemplateCatalog::REVIEW);
        if (!filled(trim((string) $store->getSetting('google_review_link')))) {
            throw new SendRefused('Add your Google review link in Settings → Review first.');
        }
        $order->loadMissing('customer');
        if ($order->customer?->trashed()) throw new SendRefused('This customer has been deleted.');
        $to = self::recipient($order->customer);
        self::refuseDuplicate($store, TemplateCatalog::REVIEW, ['order_id' => $order->id]);

        $draft = null;
        $params = self::reviewParams($store, $order);
        if ($reviewText !== null) {
            if ($refusal = ReviewDraft::refusal($store, $order)) throw new SendRefused($refusal);
            $draft = ReviewDraft::saveFor($store, $order, $reviewText, $user);
            $params = self::reviewTextParams($store, $order, $draft->text, $draft->url());
            if (mb_strlen(TemplateCatalog::preview(TemplateCatalog::REVIEW_TEXT, $params)) > TemplateCatalog::BODY_MAX_LENGTH) {
                throw new SendRefused('This message is too long for WhatsApp. Shorten the suggested review.');
            }
        }

        $message = WhatsappMessage::create([
            'store_id' => $store->id,
            'purpose' => TemplateCatalog::REVIEW,
            'customer_id' => $order->customer?->id,
            'order_id' => $order->id,
            'user_id' => $user?->id,
            'to_wa_id' => $to,
            'template_name' => $template->name,
            'language' => $template->language,
            'params' => $params,
            'status' => WhatsappMessage::STATUS_QUEUED,
        ]);
        $draft?->update(['sent_at' => now()]);

        self::dispatch($message);

        return $message;
    }

    /**
     * WhatsApp W4: one of the customer's coupon issuances (Customers page, the order page's "Coupons issued to this
     * customer"). Only an issuance of this customer and this store (else 404); a used or expired coupon is not sent, and a
     * deleted customer is never messaged (C2).
     */
    public static function coupon(Store $store, Customer $customer, int $issuanceId, ?User $user): WhatsappMessage
    {
        self::account($store);
        $template = self::approvedTemplate($store, TemplateCatalog::COUPON);
        $issuance = CouponIssuance::with('coupon')->where('customer_id', $customer->id)
            ->whereHas('coupon', fn ($q) => $q->where('store_id', $store->id))
            ->findOrFail($issuanceId);
        if ($customer->trashed()) throw new SendRefused('This customer has been deleted.');
        if ($issuance->used_at) throw new SendRefused('This coupon has already been used.');
        if (!$issuance->expires_at?->isFuture()) throw new SendRefused('This coupon has expired.');
        $to = self::recipient($customer);
        self::refuseDuplicate($store, TemplateCatalog::COUPON, ['coupon_issuance_id' => $issuance->id]);

        $message = WhatsappMessage::create([
            'store_id' => $store->id,
            'purpose' => TemplateCatalog::COUPON,
            'customer_id' => $customer->id,
            'coupon_issuance_id' => $issuance->id,
            'user_id' => $user?->id,
            'to_wa_id' => $to,
            'template_name' => $template->name,
            'language' => $template->language,
            'params' => self::couponParams($store, $customer, $issuance),
            'status' => WhatsappMessage::STATUS_QUEUED,
        ]);

        self::dispatch($message);

        return $message;
    }

    /**
     * {{1}} customer name, {{2}} shop name, {{3}} code, {{4}} discount ("10% off", "₹100 off on orders of ₹500 or more"),
     * {{5}} the issuance's expiry date (TemplateCatalog::COUPON). Every issuance has an expiry (CouponService::issue).
     */
    public static function couponParams(Store $store, Customer $customer, CouponIssuance $issuance): array
    {
        $coupon = $issuance->coupon;
        $discount = $coupon->discount_type === 'percent'
            ? rtrim(rtrim(number_format((float) $coupon->discount_value, 2, '.', ''), '0'), '.') . '% off'
            : OfferService::rupees($coupon->discount_value) . ' off';
        if ((float) $coupon->min_order_value > 0) $discount .= ' on orders of ' . OfferService::rupees($coupon->min_order_value) . ' or more';

        return [
            self::text($customer->name, 'Customer'),
            self::text($store->getSetting('shop_name'), $store->name),
            (string) $coupon->code,
            $discount,
            // the shop's calendar day (Orders M11) - expires_at is stored in UTC
            $issuance->expires_at->copy()->setTimezone(BusinessTime::zone())->format('j M Y'),
        ];
    }

    /**
     * W4: a customer's coupons as the pages show them - the latest WhatsApp message of each issuance (any state) and the
     * message text of each issuance that can still be sent (unused, not expired). Keyed by issuance id.
     */
    private static function couponPanel(Store $store, ?Customer $customer): array
    {
        if (!$customer || $customer->trashed()) return ['previews' => (object) [], 'messages' => (object) []];

        $messages = WhatsappMessage::where('store_id', $store->id)->where('customer_id', $customer->id)
            ->where('purpose', TemplateCatalog::COUPON)->whereNotNull('coupon_issuance_id')->orderBy('id')->get()
            ->keyBy('coupon_issuance_id')->map(fn (WhatsappMessage $m) => $m->summary());

        $previews = CouponIssuance::with('coupon')->where('customer_id', $customer->id)
            ->whereHas('coupon', fn ($q) => $q->where('store_id', $store->id))
            ->whereNull('used_at')->where('expires_at', '>', now())->get()
            ->mapWithKeys(fn (CouponIssuance $i) => [$i->id => TemplateCatalog::preview(TemplateCatalog::COUPON, self::couponParams($store, $customer, $i))]);

        return ['previews' => (object) $previews->all(), 'messages' => (object) $messages->all()];
    }

    /** W4: the customer page's WhatsApp panel; null when the store has not connected WhatsApp (the page keeps wa.me). */
    public static function customerPanel(Store $store, Customer $customer): ?array
    {
        $account = self::connectedAccount($store);
        if (!$account) return null;

        return [
            'number' => $account->display_phone_number,
            'templates' => $store->whatsappTemplates()->pluck('status', 'purpose'),
            'coupons' => self::couponPanel($store, $customer),
        ];
    }

    /** {{1}} customer name, {{2}} order number, {{3}} shop name, {{4}} the shop's Google review link (TemplateCatalog::REVIEW). */
    public static function reviewParams(Store $store, Order $order): array
    {
        return [
            self::text($order->customer?->name, 'Customer'),
            (string) $order->order_number,
            self::text($store->getSetting('shop_name'), $store->name),
            self::text($store->getSetting('google_review_link'), ''),
        ];
    }

    /**
     * 2026-12-16: {{1}}-{{3}} as reviewParams, {{4}} the suggested review on one line (Meta refuses new lines in a value),
     * {{5}} the review suggestion's page (TemplateCatalog::REVIEW_TEXT).
     */
    public static function reviewTextParams(Store $store, Order $order, string $review, string $link): array
    {
        return [
            ...array_slice(self::reviewParams($store, $order), 0, 3),
            self::text($review, '', ReviewDraft::MAX_LENGTH),
            self::text($link, ''),
        ];
    }

    /**
     * The order page's review box: the REVIEW_TEXT message with its page link, and "{{4}}" left where the review goes - the
     * page fills in the text as it is typed (on one line, as it is sent).
     */
    public static function reviewTextPreview(Store $store, Order $order, string $link): string
    {
        $params = self::reviewTextParams($store, $order, 'x', $link);
        $params[3] = '{{4}}';

        return TemplateCatalog::preview(TemplateCatalog::REVIEW_TEXT, $params);
    }

    /** {{1}} customer name, {{2}} shop name, {{3}} order number (TemplateCatalog::INVOICE). */
    public static function invoiceParams(Store $store, Order $order): array
    {
        return [
            self::text($order->customer?->name, 'Customer'),
            self::text($store->getSetting('shop_name'), $store->name),
            (string) $order->order_number,
        ];
    }

    /**
     * The order page's WhatsApp panel; null when the store has not connected WhatsApp (the page keeps its wa.me buttons).
     * Only what the page shows: template statuses and the latest invoice message's status - never the token.
     */
    public static function orderPanel(Store $store, Order $order): ?array
    {
        $account = self::connectedAccount($store);
        if (!$account) return null;

        $order->loadMissing('customer');
        $latest = fn (string $purpose) => WhatsappMessage::where('store_id', $store->id)->where('order_id', $order->id)
            ->where('purpose', $purpose)->latest('id')->first()?->summary();

        return [
            'number' => $account->display_phone_number,
            'templates' => $store->whatsappTemplates()->pluck('status', 'purpose'),
            'invoicePreview' => TemplateCatalog::preview(TemplateCatalog::INVOICE, self::invoiceParams($store, $order)),
            'invoice' => $latest(TemplateCatalog::INVOICE),
            // W3: shown only when the shop has a Google review link (the page's review actions need it too)
            'reviewPreview' => filled($store->getSetting('google_review_link'))
                ? TemplateCatalog::preview(TemplateCatalog::REVIEW, self::reviewParams($store, $order)) : null,
            // review suggestion (2026-12-16): the message with the suggested review (REVIEW_TEXT), once the order has a draft
            'reviewTextPreview' => ($draft = ReviewDraft::where('order_id', $order->id)->first())
                ? self::reviewTextPreview($store, $order, $draft->url()) : null,
            'review' => $latest(TemplateCatalog::REVIEW),
            // W4: the customer's coupons ("Coupons issued to this customer"); empty for a deleted customer
            'coupons' => self::couponPanel($store, $order->customer),
        ];
    }

    private static function connectedAccount(Store $store): ?WhatsappAccount
    {
        $account = CloudApi::isConfigured() ? $store->whatsappAccount : null;

        return $account?->isConnected() ? $account : null;
    }

    private static function account(Store $store): WhatsappAccount
    {
        return self::connectedAccount($store) ?? throw new SendRefused('Connect WhatsApp in Settings → WhatsApp first.');
    }

    private static function approvedTemplate(Store $store, string $purpose): WhatsappTemplate
    {
        $template = $store->whatsappTemplates()->where('purpose', $purpose)->where('language', TemplateCatalog::LANGUAGE)->first();
        if (!$template?->isApproved()) {
            throw new SendRefused('Meta has not approved the WhatsApp template for this message yet'
                . ($template ? ' (status: ' . strtolower($template->status) . ')' : '') . '. Check Settings → WhatsApp.');
        }

        return $template;
    }

    private static function recipient(?Customer $customer): string
    {
        $to = Customer::whatsappLinkDigits($customer?->whatsapp);
        if ($to === '') throw new SendRefused('This customer has no WhatsApp number.');

        return $to;
    }

    private static function refuseDuplicate(Store $store, string $purpose, array $about): void
    {
        $inFlight = WhatsappMessage::where('store_id', $store->id)->where('purpose', $purpose)->where($about)
            ->whereIn('status', [WhatsappMessage::STATUS_QUEUED, WhatsappMessage::STATUS_SENDING])
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_WINDOW_SECONDS))
            ->exists();
        if ($inFlight) throw new SendRefused('This message is already being sent. Wait a moment for its status.');
    }

    public static function dispatch(WhatsappMessage $message): void
    {
        if (config('services.meta.use_queue')) {
            SendWhatsappMessage::dispatch($message->id);
        } elseif (app()->runningInConsole()) {
            SendWhatsappMessage::dispatchSync($message->id); // no response to wait for (artisan, tests)
        } else {
            SendWhatsappMessage::dispatchAfterResponse($message->id);
        }
    }

    /** A template value: Meta refuses an empty one, new lines / tabs and more than 4 spaces in a row. */
    private static function text(?string $value, string $fallback, int $max = 200): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? $fallback : mb_substr($value, 0, $max);
    }
}
