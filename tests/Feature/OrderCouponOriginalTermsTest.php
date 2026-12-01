<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders N10: an order keeps the coupon it was placed with on the terms it was redeemed on.
 *
 * When an edit still names the order's own coupon (same code, ignoring case and surrounding spaces) for the same customer,
 * the server keeps that coupon: its discount comes from the order's saved discount_type / discount_value (on the edited
 * subtotal, rounded like a redemption), whatever has happened to the coupon since - a new value or type, a new code,
 * deactivated, deleted, a higher minimum, an expired issuance - and its issuance is neither released nor redeemed again
 * (the coupon's counter, the issuance's used_at and the customer's other issuances stay as they are). Replacing or
 * removing the coupon, a new order, and a legacy order without saved terms behave as before.
 * Edit payloads are what the order form sends while the coupon is kept: its locked discount fields and its code.
 * The shirt: 99.50 at 0 % GST, so 2 shirts = 199.00.
 */
class OrderCouponOriginalTermsTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function coupon(string $code, string $type, float $value, array $over = []): Coupon
    {
        return Coupon::create($over + ['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type,
            'discount_value' => $value, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
    }

    private function issue(Coupon $coupon, $expiresAt = null, $customer = null): CouponIssuance
    {
        $issuance = CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => ($customer ?? $this->customer)->id,
            'issued_at' => now(), 'expires_at' => $expiresAt ?? now()->addDays(30)]);
        $coupon->increment('times_issued');

        return $issuance;
    }

    private function orderWith(string $code, int $qty = 2): Order
    {
        return $this->createOrder([$this->line($this->shirt, $qty)], ['status' => 'confirmed', 'coupon_code' => $code]);
    }

    /** The form while the coupon is kept: its locked (saved) discount fields and its code; optionally other changes. */
    private function edit(Order $order, array $over = [], ?int $qty = null)
    {
        $o = $order->fresh('items');
        $lines = $o->items->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id, 'qty' => $qty ?? $i->qty,
            'unit_price' => (float) $i->unit_price, 'line_discount_type' => null, 'line_discount_value' => 0])->all();
        $value = (float) $o->discount_value;

        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($lines, $over + [
            'status' => $o->status, 'notes' => 'a note-only edit',
            'discount_type' => $value > 0 ? ($o->discount_type ?: 'flat') : null, 'discount_value' => $value, 'coupon_code' => $o->coupon_code,
        ]));
    }

    /** [coupon_code, discount_type, discount_value, discount_amount, total] */
    private function money(Order $order): array
    {
        $o = $order->fresh();

        return [$o->coupon_code, $o->discount_type, (float) $o->discount_value, (float) $o->discount_amount, (float) $o->total];
    }

    /** [used_at (Y-m-d H:i:s or null), used_order_id] */
    private function redemption(CouponIssuance $issuance): array
    {
        $i = $issuance->fresh();

        return [$i->used_at?->format('Y-m-d H:i:s'), $i->used_order_id];
    }

    // 1
    public function test_a_coupon_changed_from_10_to_15_percent_keeps_10_percent_on_a_note_only_edit(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $this->issue($coupon);
        $order = $this->orderWith('PCT10');
        $coupon->update(['discount_value' => 15]);

        $this->edit($order)->assertSessionHasNoErrors();
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($order));
        $this->assertSame('a note-only edit', $order->fresh()->notes);
    }

    // 2
    public function test_a_percentage_coupon_changed_to_flat_keeps_its_percentage_on_the_order(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $this->issue($coupon);
        $order = $this->orderWith('PCT10');
        $coupon->update(['discount_type' => 'flat', 'discount_value' => 10]);

        $this->edit($order)->assertSessionHasNoErrors();
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($order));
    }

    // 3
    public function test_a_flat_coupon_changed_to_percentage_keeps_its_flat_discount_on_the_order(): void
    {
        $coupon = $this->coupon('FLAT50', 'flat', 50); $this->issue($coupon);
        $order = $this->orderWith('FLAT50');
        $coupon->update(['discount_type' => 'percent', 'discount_value' => 5]);

        $this->edit($order)->assertSessionHasNoErrors();
        $this->assertSame(['FLAT50', 'flat', 50.0, 50.0, 149.0], $this->money($order));
    }

    // 4, 5, 6, 7, 8
    public function test_an_order_stays_editable_with_its_coupon_after_the_coupon_is_renamed_deactivated_deleted_given_a_higher_minimum_or_its_issuance_expired(): void
    {
        $changes = [
            'renamed' => fn (Coupon $c, CouponIssuance $i) => $c->update(['code' => 'RENAMED' . $c->id]),
            'deactivated' => fn (Coupon $c, CouponIssuance $i) => $c->update(['active' => false]),
            'deleted' => fn (Coupon $c, CouponIssuance $i) => $c->delete(),
            'a higher minimum' => fn (Coupon $c, CouponIssuance $i) => $c->update(['min_order_value' => 5000]),
            'its issuance expired' => fn (Coupon $c, CouponIssuance $i) => $i->update(['expires_at' => now()->subDay()]),
        ];
        foreach ($changes as $what => $change) {
            $coupon = $this->coupon('C' . strtoupper(substr(md5($what), 0, 6)), 'percent', 10);
            $issuance = $this->issue($coupon);
            $code = $coupon->code; // the code the order saved (a rename changes the coupon, not the order)
            $order = $this->orderWith($code);
            $change($coupon, $issuance);

            $this->edit($order)->assertSessionHasNoErrors();
            $this->assertSame([$code, 'percent', 10.0, 19.9, 179.1], $this->money($order), "{$what}: the order keeps its saved coupon code and discount");
            if ($what !== 'deleted') {
                $this->assertSame((int) $order->id, (int) $issuance->fresh()->used_order_id, "{$what}: still redeemed by this order");
            }
        }
        $this->assertSame(0, CouponIssuance::whereNull('used_at')->count(), 'nothing was released');
    }

    // 9
    public function test_editing_an_order_whose_issuance_expired_never_consumes_the_customers_other_copy_of_the_coupon(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10);
        $first = $this->issue($coupon, now()->addDays(3));
        $order = $this->orderWith('PCT10');
        $redeemed = $this->redemption($first);
        $second = $this->issue($coupon, now()->addDays(60));

        Carbon::setTestNow(now()->addDays(5));
        $this->edit($order)->assertSessionHasNoErrors();

        $this->assertSame($redeemed, $this->redemption($first), 'the order keeps its own (now expired) issuance');
        $this->assertSame([null, null], $this->redemption($second), 'the other copy stays unused');
        $this->assertSame(1, (int) $coupon->fresh()->times_redeemed);
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($order));
    }

    // 10
    public function test_keeping_the_coupon_leaves_the_redemption_count_and_the_used_timestamp_alone(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $issuance = $this->issue($coupon);
        Carbon::setTestNow('2026-11-01 10:00:00');
        $order = $this->orderWith('PCT10');
        Carbon::setTestNow('2026-11-20 15:30:00');

        $this->edit($order)->assertSessionHasNoErrors();
        $this->assertSame(['2026-11-01 10:00:00', $order->id], $this->redemption($issuance), 'used_at is the original redemption time');
        $this->assertSame(1, (int) $coupon->fresh()->times_redeemed);
    }

    // 11
    public function test_a_quantity_change_applies_the_original_terms_to_the_new_subtotal(): void
    {
        $pct = $this->coupon('PCT10', 'percent', 10); $this->issue($pct);
        $order = $this->orderWith('PCT10');
        $pct->update(['discount_value' => 15]);
        $this->edit($order, [], 3)->assertSessionHasNoErrors(); // 3 shirts = 298.50
        $this->assertSame(['PCT10', 'percent', 10.0, 29.85, 268.65], $this->money($order), '10 % of 298.50');

        $flat = $this->coupon('FLAT150', 'flat', 150); $this->issue($flat);
        $flatOrder = $this->orderWith('FLAT150');
        $flat->update(['discount_value' => 300]);
        $this->edit($flatOrder, [], 1)->assertSessionHasNoErrors(); // 1 shirt = 99.50
        $this->assertSame(['FLAT150', 'flat', 150.0, 99.5, 0.0], $this->money($flatOrder), 'the original 150, capped at the new subtotal');
    }

    // 12
    public function test_replacing_the_coupon_releases_it_and_redeems_the_new_one_on_its_current_terms(): void
    {
        $old = $this->coupon('PCT10', 'percent', 10); $oldIssuance = $this->issue($old);
        $new = $this->coupon('FLAT50', 'flat', 50); $newIssuance = $this->issue($new);
        $order = $this->orderWith('PCT10');
        $new->update(['discount_value' => 60]);

        $this->edit($order, ['coupon_code' => 'FLAT50', 'discount_type' => 'flat', 'discount_value' => 60])->assertSessionHasNoErrors();
        $this->assertSame(['FLAT50', 'flat', 60.0, 60.0, 139.0], $this->money($order));
        $this->assertSame([null, null], $this->redemption($oldIssuance));
        $this->assertSame((int) $order->id, (int) $newIssuance->fresh()->used_order_id);
        $this->assertSame([0, 1], [(int) $old->fresh()->times_redeemed, (int) $new->fresh()->times_redeemed]);
    }

    // 13
    public function test_removing_the_coupon_releases_it_and_removes_its_discount(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $issuance = $this->issue($coupon);
        $order = $this->orderWith('PCT10');
        $coupon->update(['discount_value' => 15]);

        $this->edit($order, ['coupon_code' => null, 'discount_type' => null, 'discount_value' => 0])->assertSessionHasNoErrors();
        $this->assertSame([null, null, 0.0, 0.0, 199.0], $this->money($order));
        $this->assertSame([null, null], $this->redemption($issuance));
        $this->assertSame(0, (int) $coupon->fresh()->times_redeemed);
    }

    // 14
    public function test_a_new_order_uses_the_coupons_current_terms(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $this->issue($coupon); $this->issue($coupon);
        $old = $this->orderWith('PCT10');
        $coupon->update(['discount_value' => 15]);

        $new = $this->orderWith('PCT10');
        $this->assertSame(['PCT10', 'percent', 15.0, 29.85, 169.15], $this->money($new));
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($old), 'the old order is untouched');
    }

    // 15
    public function test_changing_the_customer_while_keeping_the_coupon_is_still_refused(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $issuance = $this->issue($coupon);
        $order = $this->orderWith('PCT10');

        $this->edit($order, ['customer_id' => $this->customer2->id])->assertSessionHasErrors('coupon_code');
        $this->assertSame((int) $this->customer->id, (int) $order->fresh()->customer_id);
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($order));
        $this->assertSame((int) $order->id, (int) $issuance->fresh()->used_order_id);
    }

    // 16
    public function test_a_legacy_order_without_saved_coupon_terms_keeps_todays_behaviour(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $issuance = $this->issue($coupon);
        Carbon::setTestNow('2026-11-01 10:00:00');
        $order = $this->orderWith('PCT10');
        DB::table('orders')->where('id', $order->id)->update(['discount_type' => null]); // as a legacy row would be
        $coupon->update(['discount_value' => 15]);
        Carbon::setTestNow('2026-11-20 15:30:00');

        $this->edit($order)->assertSessionHasNoErrors();
        $this->assertSame(['PCT10', 'percent', 15.0, 29.85, 169.15], $this->money($order), 'released and redeemed again on the current terms, as before');
        $this->assertSame(['2026-11-20 15:30:00', $order->id], $this->redemption($issuance));
    }

    public function test_the_edit_page_still_sends_the_saved_terms_the_form_previews_and_keeps(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10); $this->issue($coupon);
        $order = $this->orderWith('PCT10');
        $coupon->update(['discount_value' => 15, 'code' => 'NEWCODE']);

        $props = $this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk()->viewData('page')['props']['order'];
        $this->assertSame(['PCT10', 'percent', '10.00'], [$props['coupon_code'], $props['discount_type'], (string) $props['discount_value']]);
    }
}
