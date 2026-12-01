<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use App\Services\CouponService;
use App\Support\DiscountLimits;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit H1 (D4): a percentage coupon never takes more than 100 %.
 *  - The coupon form refuses a percentage over 100 when a coupon is created or edited (a flat coupon has no maximum).
 *  - CouponService::discountOnTerms() counts a percentage at most at 100 % and never returns a negative discount, so a
 *    coupon saved before H1 with more (e.g. 150 %, written straight to this isolated test DB) can't take more than the
 *    subtotal: not on Apply, not on a new order, not when an order that kept it is edited (N10), not when it replaces
 *    another coupon. A flat coupon over the subtotal is still capped at the subtotal, and N10's original terms are kept.
 */
class CouponPercentLimitTest extends TestCase
{
    use StockLedgerFixtures;

    private $gst; // 18 % GST, 100.00

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->store->setSetting('prices_include_tax', '0');
        $this->gst = $this->product(['name' => 'GST Kurta', 'sku' => 'CPL-1', 'tax_rate' => 18, 'selling_price' => 100, 'stock_qty' => 100]);
    }

    private function couponForm(array $over = []): array
    {
        return $over + ['name' => 'Festive', 'code' => 'FEST', 'discount_type' => 'percent', 'discount_value' => 10, 'min_order_value' => 0,
            'valid_days' => 30, 'active' => true];
    }

    /** A coupon row written straight to the isolated test DB, as one saved before H1 could be, issued to the customer. */
    private function storedCoupon(string $code, string $type, float $value): int
    {
        $id = DB::table('coupons')->insertGetId(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type,
            'discount_value' => $value, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true, 'times_issued' => 1, 'times_redeemed' => 0,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('coupon_issuances')->insert(['coupon_id' => $id, 'customer_id' => $this->customer->id, 'issued_at' => now(),
            'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    private function lines(int $qty): array
    {
        return [['product_id' => $this->gst->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => 100]];
    }

    /** [discount_type, discount_value, discount_amount, subtotal, total] */
    private function money(Order $order): array
    {
        $o = $order->fresh();
        return [$o->discount_type, (float) $o->discount_value, (float) $o->discount_amount, (float) $o->subtotal, (float) $o->total];
    }

    // ------------------------------------------------------------------------------------------------ the coupon form

    public function test_a_percentage_coupon_over_100_is_refused_when_created(): void
    {
        foreach ([150, 100.01] as $value) {
            $this->post($this->s() . '/coupons', $this->couponForm(['discount_value' => $value]))
                ->assertSessionHasErrors(['discount_value' => DiscountLimits::COUPON_PERCENT]);
        }
        $this->assertSame(0, Coupon::count(), 'nothing created');
        $this->post($this->s() . '/coupons', $this->couponForm(['discount_value' => 100]))->assertSessionHasNoErrors();
        $this->post($this->s() . '/coupons', $this->couponForm(['code' => 'FLAT150', 'discount_type' => 'flat', 'discount_value' => 150]))->assertSessionHasNoErrors();
        $this->assertSame(['FEST' => 100.0, 'FLAT150' => 150.0], Coupon::orderBy('code')->pluck('discount_value', 'code')->map(fn ($v) => (float) $v)->all());
    }

    public function test_a_percentage_coupon_over_100_is_refused_when_edited(): void
    {
        $this->post($this->s() . '/coupons', $this->couponForm())->assertSessionHasNoErrors();
        $coupon = Coupon::sole();
        $this->put("{$this->s()}/coupons/{$coupon->id}", $this->couponForm(['discount_value' => 150]))
            ->assertSessionHasErrors(['discount_value' => DiscountLimits::COUPON_PERCENT]);
        $this->assertSame(['percent', 10.0], [$coupon->fresh()->discount_type, (float) $coupon->fresh()->discount_value], 'unchanged');
        $this->put("{$this->s()}/coupons/{$coupon->id}", $this->couponForm(['discount_type' => 'flat', 'discount_value' => 150]))->assertSessionHasNoErrors();
        $this->assertSame(['flat', 150.0], [$coupon->fresh()->discount_type, (float) $coupon->fresh()->discount_value], 'a flat coupon has no maximum');
    }

    // ------------------------------------------------------------------------------------------------ discountOnTerms()

    public function test_discount_on_terms_counts_at_most_100_percent_and_never_goes_below_zero(): void
    {
        $service = app(CouponService::class);
        $cases = [
            [['percent', 150, 200], 200.0], [['percent', 100, 200], 200.0], [['percent', 10, 199], 19.9], [['percent', 12.5, 270.5], 33.81],
            [['flat', 300, 200], 200.0], [['flat', 50, 200], 50.0], [['flat', 50, 0], 0.0],
            [['flat', 50, -10], 0.0], [['percent', 10, -10], 0.0], [['percent', 150, -0.00000000000001], 0.0],
            [['flat', -5, 100], 0.0], [['percent', -5, 100], 0.0],
        ];
        foreach ($cases as [[$type, $value, $subtotal], $expected]) {
            $got = $service->discountOnTerms($type, $value, $subtotal);
            $this->assertSame($expected, $got, "{$type} {$value} on {$subtotal}");
            $this->assertFalse(str_starts_with((string) $got, '-'), "{$type} {$value} on {$subtotal}: never negative, never -0.0");
        }
    }

    // ------------------------------------------------------------------------------------------------ a 150 % coupon saved before H1

    public function test_an_existing_150_percent_coupon_takes_at_most_the_subtotal_on_apply_and_on_a_new_order(): void
    {
        $id = $this->storedCoupon('OLD150', 'percent', 150);
        $apply = $this->postJson($this->s() . '/coupons/validate', ['code' => 'OLD150', 'customer_id' => $this->customer->id, 'subtotal' => 200])->assertOk();
        $this->assertSame([true, 200.0], [$apply->json('valid'), (float) $apply->json('discount_amount')], 'Apply: at most the subtotal');

        $order = $this->createOrder($this->lines(2), ['status' => 'confirmed', 'coupon_code' => 'OLD150', 'discount_type' => 'percent',
            'discount_value' => 150, 'shipping_cost' => 10]);
        // the order keeps the coupon's terms as redeemed (150 %), but the discount is the whole subtotal - shipping remains;
        // H2: GST is charged on the amount after the discount, and nothing is left (was 200 + 36 GST - 200 + 10 = 46)
        $this->assertSame(['percent', 150.0, 200.0, 200.0, 10.0], $this->money($order));
        $this->assertSame(1, (int) Coupon::find($id)->times_redeemed);
    }

    public function test_editing_an_order_that_kept_a_150_percent_coupon_never_takes_more_than_the_subtotal(): void
    {
        $id = $this->storedCoupon('OLD150', 'percent', 150);
        $terms = ['status' => 'confirmed', 'coupon_code' => 'OLD150', 'discount_type' => 'percent', 'discount_value' => 150];
        $order = $this->createOrder($this->lines(2), $terms);
        $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($this->lines(1), $terms + ['notes' => 'qty changed']))->assertSessionHasNoErrors();
        // H2: the whole subtotal is discounted, so no GST is left (was 100 + 18 GST - 100 = 18)
        $this->assertSame(['percent', 150.0, 100.0, 100.0, 0.0], $this->money($order), 'kept (N10): capped at the new subtotal');
        $this->assertSame(1, (int) Coupon::find($id)->times_redeemed, 'not redeemed again');
    }

    public function test_an_order_saved_before_h1_with_more_discount_than_its_subtotal_is_capped_when_edited(): void
    {
        $id = $this->storedCoupon('OLD150', 'percent', 150);
        $order = $this->createOrder($this->lines(2), ['status' => 'confirmed']);
        // as a pre-H1 save stored it: the 150 % coupon redeemed for 300 off a 200 subtotal
        DB::table('orders')->where('id', $order->id)->update(['coupon_code' => 'OLD150', 'discount_type' => 'percent', 'discount_value' => 150,
            'discount_amount' => 300, 'total' => 0]);
        DB::table('coupon_issuances')->where('coupon_id', $id)->update(['used_at' => now(), 'used_order_id' => $order->id]);
        DB::table('coupons')->where('id', $id)->update(['times_redeemed' => 1]);

        $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($this->lines(2), ['status' => 'confirmed', 'coupon_code' => 'OLD150',
            'discount_type' => 'percent', 'discount_value' => 150, 'notes' => 'resaved']))->assertSessionHasNoErrors();
        // H2: capped at the subtotal, nothing left to charge GST on (was 200 + 36 GST - 200 = 36)
        $this->assertSame(['percent', 150.0, 200.0, 200.0, 0.0], $this->money($order));
    }

    public function test_replacing_a_coupon_with_an_existing_150_percent_coupon_takes_at_most_the_subtotal(): void
    {
        $pct10 = Coupon::create(['store_id' => $this->store->id, 'name' => 'PCT10', 'code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $pct10->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $this->storedCoupon('OLD150', 'percent', 150);
        $order = $this->createOrder($this->lines(2), ['status' => 'confirmed', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]);
        $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($this->lines(3), ['status' => 'confirmed', 'coupon_code' => 'OLD150',
            'discount_type' => 'percent', 'discount_value' => 150]))->assertSessionHasNoErrors();
        // H2: capped at the subtotal, nothing left to charge GST on (was 300 + 54 GST - 300 = 54)
        $this->assertSame(['percent', 150.0, 300.0, 300.0, 0.0], $this->money($order));
    }

    // ------------------------------------------------------------------------------------------------ unchanged

    public function test_n10_original_terms_and_the_flat_coupon_cap_are_unchanged(): void
    {
        $pct = Coupon::create(['store_id' => $this->store->id, 'name' => 'PCT10', 'code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $pct->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $terms = ['status' => 'confirmed', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10];
        $order = $this->createOrder($this->lines(2), $terms);
        DB::table('coupons')->where('id', $pct->id)->update(['discount_value' => 150]); // the coupon itself changed since (straight to the DB)
        $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($this->lines(2), $terms + ['notes' => 'note only']))->assertSessionHasNoErrors();
        // H2: 200 - 20 = 180 taxable, GST 18 % = 32.40, total 212.40 (was 200 + 36 GST - 20 = 216)
        $this->assertSame(['percent', 10.0, 20.0, 200.0, 212.4], $this->money($order), 'the order keeps the 10 % it was placed with');

        $flat = $this->storedCoupon('FLAT300', 'flat', 300);
        $capped = $this->createOrder($this->lines(2), ['status' => 'confirmed', 'coupon_code' => 'FLAT300', 'discount_type' => 'flat', 'discount_value' => 300]);
        // H2: capped at the subtotal, nothing left to charge GST on (was 200 + 36 GST - 200 = 36)
        $this->assertSame(['flat', 300.0, 200.0, 200.0, 0.0], $this->money($capped), 'a flat coupon over the subtotal is capped at the subtotal, as before');
        $this->assertSame(1, (int) Coupon::find($flat)->times_redeemed);
    }
}
