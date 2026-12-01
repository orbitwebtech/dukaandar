<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Store;
use App\Support\DiscountLimits;

class CouponService
{
    public function autoIssueFor(Customer $customer): array
    {
        $issued = [];
        $coupons = Coupon::where('store_id', $customer->store_id)
            ->where('active', true)
            ->whereNotNull('auto_send_threshold')
            ->where('auto_send_threshold', '<=', $customer->total_spent)
            ->get();

        foreach ($coupons as $coupon) {
            // Auto-issue this coupon only once per customer (ever).
            // If the customer has been issued it before — used, expired, or active — skip.
            if ($this->customerHasAnyIssuance($customer, $coupon)) continue;
            $issued[] = $this->issue($coupon, $customer);
        }
        return $issued;
    }

    public function customerHasAnyIssuance(Customer $customer, Coupon $coupon): bool
    {
        return CouponIssuance::where('coupon_id', $coupon->id)
            ->where('customer_id', $customer->id)
            ->exists();
    }

    public function issue(Coupon $coupon, Customer $customer, ?int $orderId = null): CouponIssuance
    {
        $issuance = CouponIssuance::create([
            'coupon_id' => $coupon->id,
            'customer_id' => $customer->id,
            'order_id' => $orderId,
            'issued_at' => now(),
            'expires_at' => now()->addDays($coupon->valid_days),
        ]);
        $coupon->increment('times_issued');
        return $issuance;
    }

    public function customerHasActiveIssuance(Customer $customer, Coupon $coupon): bool
    {
        return CouponIssuance::where('coupon_id', $coupon->id)
            ->where('customer_id', $customer->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function findValidIssuance(Store $store, Customer $customer, string $code): ?CouponIssuance
    {
        $coupon = Coupon::where('store_id', $store->id)
            ->where('code', strtoupper($code))
            ->where('active', true)
            ->first();

        if (!$coupon) return null;

        return CouponIssuance::where('coupon_id', $coupon->id)
            ->where('customer_id', $customer->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->with('coupon')
            ->first();
    }

    /**
     * findValidIssuance() for redeeming inside an order transaction (Issue #5): the customer's unused,
     * unexpired issuances of the coupon are locked by primary key (ascending id - only those rows; the
     * table has single-column indexes only) and checked again on the locked rows, which are read as
     * committed now. So an issuance another order redeemed meanwhile is skipped, and two orders can't
     * redeem the same single-use issuance. Returns null when none is left.
     */
    public function lockValidIssuance(Store $store, Customer $customer, string $code): ?CouponIssuance
    {
        $coupon = Coupon::where('store_id', $store->id)
            ->where('code', strtoupper($code))
            ->where('active', true)
            ->first();

        if (!$coupon) return null;

        $candidateIds = CouponIssuance::where('coupon_id', $coupon->id)
            ->where('customer_id', $customer->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->orderBy('id')
            ->pluck('id');

        if ($candidateIds->isEmpty()) return null;

        $issuance = CouponIssuance::whereIn('id', $candidateIds->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->first(fn (CouponIssuance $i) => $i->used_at === null && $i->expires_at !== null && $i->expires_at->isFuture());

        return $issuance?->setRelation('coupon', $coupon);
    }

    public function redeem(CouponIssuance $issuance, int $orderId): void
    {
        $issuance->update([
            'used_at' => now(),
            'used_order_id' => $orderId,
        ]);
        $issuance->coupon->increment('times_redeemed');
    }

    /** N1: mirrored in orderTotals() of resources/js/lib/orderTotals.js (the order form's totals preview) - change both. */
    public function calculateDiscount(Coupon $coupon, float $subtotal): float
    {
        return $this->discountOnTerms($coupon->discount_type, (float) $coupon->discount_value, $subtotal);
    }

    /**
     * Orders N10: a coupon discount on the given terms - the coupon's current terms for a new redemption
     * (calculateDiscount), or the terms an order saved for the coupon it keeps (OrderController::update). A percentage of
     * the subtotal, or a flat amount capped at the subtotal; rounded to 2 decimals.
     * H1 (D4): a percentage counts at most 100 % (the coupon form refuses more; a coupon saved before that can't take more
     * than the subtotal), and the discount is never negative - nothing off a subtotal at or below 0, nothing for a negative
     * value. For a valid coupon (up to 100 %, a subtotal of 0 or more) the result is unchanged.
     * N1: mirrored in orderTotals() of resources/js/lib/orderTotals.js (the order form's totals preview) - change both.
     */
    public function discountOnTerms(string $type, float $value, float $subtotal): float
    {
        $subtotal = max(0.0, $subtotal);
        $value = max(0.0, $value);
        if ($type === 'percent') {
            return DiscountLimits::money($subtotal * (min($value, 100.0) / 100));
        }
        return DiscountLimits::money(min($value, $subtotal));
    }
}
