<?php

namespace App\Services\WhatsApp;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Models\WhatsappMessage;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp W5: the automatic messages, each behind its own Settings -> WhatsApp switch (store settings, all OFF until the
 * shop turns them on):
 *  - the invoice, when an order is CREATED as Confirmed or Delivered;
 *  - the Google review request, when an order becomes Delivered (created as Delivered, edited, or the status dropdown) -
 *    once per order, and never to a customer already marked as reviewed;
 *  - a coupon, when it is issued to a customer (Issue Coupon, or the automatic coupons after a delivered order).
 *
 * May be called inside the order / coupon transaction: the send runs only AFTER it commits (DB::afterCommit; a rolled-back
 * or retried attempt sends nothing) and never throws - a refusal (not connected, template not approved, no number, ...)
 * or any error is logged and the save goes on exactly as without WhatsApp. The message itself goes out after the response
 * (WhatsappSender::dispatch), so an order never waits on Meta.
 */
class AutoSend
{
    /** Store setting key of each switch ('1' = on). */
    public const SETTINGS = [
        TemplateCatalog::INVOICE => 'whatsapp_auto_invoice',
        TemplateCatalog::REVIEW => 'whatsapp_auto_review',
        TemplateCatalog::COUPON => 'whatsapp_auto_coupon',
    ];

    public static function enabled(Store $store, string $purpose): bool
    {
        return $store->getSetting(self::SETTINGS[$purpose]) === '1';
    }

    /** The three switches, as Settings shows them. */
    public static function switches(Store $store): array
    {
        $values = $store->settings()->whereIn('key', self::SETTINGS)->pluck('value', 'key');

        return array_map(fn (string $key) => ($values[$key] ?? null) === '1', self::SETTINGS);
    }

    /** A new order: the invoice when it is Confirmed or Delivered, and the review request when it is Delivered. */
    public static function orderCreated(Store $store, Order $order): void
    {
        if (in_array($order->status, ['confirmed', 'delivered'], true)) {
            self::afterCommit($store, TemplateCatalog::INVOICE, fn () => WhatsappSender::invoice($store, $order, auth()->user()));
        }
        if ($order->status === 'delivered') self::orderDelivered($store, $order);
    }

    /** An order that has just become Delivered. */
    public static function orderDelivered(Store $store, Order $order): void
    {
        self::afterCommit($store, TemplateCatalog::REVIEW, function () use ($store, $order) {
            $order->load('customer');
            if ($order->customer?->reviewed_at) return; // the order page stops asking once they reviewed, too
            // once per order: undoing and redoing the delivery does not ask again (the review card can still send it)
            if (WhatsappMessage::where('store_id', $store->id)->where('order_id', $order->id)->where('purpose', TemplateCatalog::REVIEW)->exists()) return;
            WhatsappSender::reviewRequest($store, $order, auth()->user());
        });
    }

    /** Coupons just issued to the customer. */
    public static function couponsIssued(Store $store, Customer $customer, iterable $issuances): void
    {
        foreach ($issuances as $issuance) {
            self::afterCommit($store, TemplateCatalog::COUPON, fn () => WhatsappSender::coupon($store, $customer, $issuance->id, auth()->user()));
        }
    }

    private static function afterCommit(Store $store, string $purpose, Closure $send): void
    {
        DB::afterCommit(function () use ($store, $purpose, $send) {
            try {
                if (!CloudApi::isConfigured() || !self::enabled($store, $purpose)) return;
                $send();
            } catch (SendRefused $e) {
                Log::info('WhatsApp automatic message not sent', ['store_id' => $store->id, 'purpose' => $purpose, 'reason' => $e->getMessage()]);
            } catch (Throwable $e) {
                Log::warning('WhatsApp automatic message failed', ['store_id' => $store->id, 'purpose' => $purpose,
                    'error' => CloudApi::errorMessage($e)]);
            }
        });
    }
}
