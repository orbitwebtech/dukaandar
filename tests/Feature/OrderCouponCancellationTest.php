<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M1: coupon handling (user decisions 2026-11-27).
 *  - A cancelled order holds no coupon. Cancelling (status change or edit) releases the coupon for the customer to use
 *    again; the cancelled order keeps its coupon code and discount as a record (figures unchanged). An order saved as
 *    cancelled from the start does not use its coupon up either.
 *  - Making a cancelled order active again takes the coupon back: an unused copy of the same coupon held by the same
 *    customer (the one expiring first) - even if it has expired or the coupon was deactivated since - on the order's saved
 *    terms. Refused, with nothing changed, when no unused copy is left (used on another order, or the coupon deleted).
 *  - An order whose coupon has since expired or been deactivated stays editable (N10) - verified here for M1 too.
 *  - Draft orders keep using up their coupon, as before (user decision).
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class OrderCouponCancellationTest extends TestCase
{
    use StockLedgerFixtures;

    private const REFUSED = "This order can't be made active again with its coupon PCT10: the customer has no unused copy of it left "
        . '(it was used on another order, or the coupon was deleted). Remove the coupon from the order, or keep it cancelled.';

    private Coupon $coupon;
    private CouponIssuance $copy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Ten off', 'code' => 'PCT10', 'discount_type' => 'percent',
            'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        $this->copy = $this->issue(now()->addDays(30));
    }

    // ------------------------------------------------------------------ helpers

    private function issue($expiresAt, $customer = null): CouponIssuance
    {
        $issuance = CouponIssuance::create(['coupon_id' => $this->coupon->id, 'customer_id' => ($customer ?? $this->customer)->id,
            'issued_at' => now(), 'expires_at' => $expiresAt]);
        $this->coupon->increment('times_issued');
        return $issuance;
    }

    private function withCoupon(array $over = []): array
    {
        return $over + ['status' => 'confirmed', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10];
    }

    /** The edit form's payload for a saved order (its lines and coupon as saved), with overrides. */
    private function editPayload(Order $order, array $over = []): array
    {
        $o = $order->fresh('items');
        return $over + $this->orderPayload($o->items->sortBy('id')->values()->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id,
            'qty' => $i->qty, 'unit_price' => (float) $i->unit_price, 'line_discount_type' => $i->line_discount_type, 'line_discount_value' => (float) $i->line_discount_value])->all(), [
            'status' => $o->status, 'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value,
            'shipping_cost' => (float) $o->shipping_cost, 'coupon_code' => $o->coupon_code ?? '']);
    }

    private function edit(Order $order, array $over = []): TestResponse
    {
        return $this->put($this->s() . "/orders/{$order->id}", $this->editPayload($order, $over));
    }

    /** [used by order id or null, used_at set?, the coupon's times_redeemed] */
    private function couponState(?CouponIssuance $copy = null): array
    {
        $c = ($copy ?? $this->copy)->fresh();
        return [$c->used_order_id, $c->used_at !== null, (int) $this->coupon->fresh()->times_redeemed];
    }

    /** [status, coupon_code, discount_amount, total] as saved. */
    private function record(Order $order): array
    {
        $o = $order->fresh();
        return [$o->status, $o->coupon_code, $o->discount_amount, $o->total];
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['orders', 'order_items', 'coupons', 'coupon_issuances', 'products', 'stock_movements', 'customers'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    private function errors(): array
    {
        $bag = session('errors');
        $all = is_object($bag) ? $bag->getBag('default')->toArray() : (is_array($bag) ? ($bag['default']['messages'] ?? []) : []);
        return array_map(fn ($m) => implode(' | ', (array) $m), $all);
    }

    // ------------------------------------------------------------------ cancelling

    public function test_cancelling_by_status_change_releases_the_coupon_and_keeps_the_record(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());   // 199 less 10 % = 179.10
        $this->assertSame([$order->id, true, 1], $this->couponState());
        $before = $this->record($order);

        $this->quick($order, 'cancelled')->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([null, false, 0], $this->couponState(), 'released: the customer can use it again');
        $this->assertSame(['cancelled', 'PCT10', '19.90', '179.10'], $this->record($order), 'the cancelled order keeps the coupon and its discount as a record');
        $this->assertSame(array_slice($before, 1), array_slice($this->record($order), 1));
    }

    public function test_the_released_coupon_can_be_used_on_a_new_order(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();

        $next = $this->createOrder([$this->line($this->cap, 1)], $this->withCoupon());
        $this->assertSame([$next->id, true, 1], $this->couponState());
    }

    public function test_cancelling_by_edit_releases_the_coupon_and_keeps_the_record(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->edit($order, ['status' => 'cancelled'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([null, false, 0], $this->couponState());
        $this->assertSame(['cancelled', 'PCT10', '19.90', '179.10'], $this->record($order));
    }

    public function test_editing_an_order_that_stays_cancelled_holds_no_coupon(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $this->edit($order, ['notes' => 'customer called'])->assertSessionHasNoErrors();

        $this->assertSame([null, false, 0], $this->couponState());
        $this->assertSame(['cancelled', 'PCT10', '19.90', '179.10'], $this->record($order));
    }

    public function test_an_order_saved_as_cancelled_does_not_use_up_its_coupon(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon(['status' => 'cancelled']));
        $this->assertSame([null, false, 0], $this->couponState());
        $this->assertSame(['cancelled', 'PCT10', '19.90', '179.10'], $this->record($order), 'the coupon is shown on the order as a record');
    }

    // ------------------------------------------------------------------ making a cancelled order active again

    public function test_reactivating_by_status_change_takes_the_coupon_back(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();

        $this->quick($order, 'confirmed')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([$order->id, true, 1], $this->couponState());
        $this->assertSame(['confirmed', 'PCT10', '19.90', '179.10'], $this->record($order), 'the saved terms, the same total');
    }

    public function test_reactivating_takes_the_coupon_back_even_after_it_expired_or_was_deactivated(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $this->copy->update(['expires_at' => now()->subDay()]);
        $this->coupon->update(['active' => false]);

        // Orders audit M5: a cancelled order is reactivated to Confirmed first (Cancelled -> Delivered is refused), then delivered
        $this->quick($order, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame([$order->id, true, 1], $this->couponState());
        $this->quick($order, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame([$order->id, true, 1], $this->couponState());
        $this->assertSame(['delivered', 'PCT10', '19.90', '179.10'], $this->record($order));
    }

    public function test_reactivating_takes_the_customers_copy_that_expires_first(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());   // uses $this->copy (30 days)
        $later = $this->issue(now()->addDays(60));
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();

        $this->quick($order, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame($order->id, $this->copy->fresh()->used_order_id, 'the 30-day copy is taken');
        $this->assertNull($later->fresh()->used_at, 'the 60-day copy stays with the customer');
    }

    public function test_reactivating_is_refused_when_the_coupon_was_used_on_another_order(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $other = $this->createOrder([$this->line($this->cap, 1)], $this->withCoupon());

        $before = $this->snapshot();
        $this->quick($order, 'confirmed')->assertRedirect();
        $this->assertSame(self::REFUSED, session('error'), 'the reason in the top banner');
        $this->assertSame($before, $this->snapshot(), 'nothing changed: still cancelled, the coupon stays with the other order');
        $this->assertSame([$other->id, true, 1], $this->couponState());
    }

    public function test_reactivating_is_refused_when_the_coupon_was_deleted(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $this->coupon->delete();   // its copies go with it

        $before = $this->snapshot();
        $this->quick($order, 'confirmed')->assertRedirect();
        $this->assertSame(self::REFUSED, session('error'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_reactivating_by_edit_takes_the_coupon_back_or_is_refused(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $this->edit($order, ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->assertSame([$order->id, true, 1], $this->couponState());
        $this->assertSame(['confirmed', 'PCT10', '19.90', '179.10'], $this->record($order));

        // cancelled again, the coupon used elsewhere, then reactivated by edit: refused under the coupon field and in the banner
        $this->edit($order, ['status' => 'cancelled'])->assertSessionHasNoErrors();
        $this->createOrder([$this->line($this->cap, 1)], $this->withCoupon());
        $before = $this->snapshot();
        $this->edit($order, ['status' => 'confirmed'])->assertRedirect();
        $this->assertSame(['coupon_code' => self::REFUSED], $this->errors());
        $this->assertSame(self::REFUSED, session('error'));
        $this->assertSame($before, $this->snapshot(), 'nothing changed');
    }

    public function test_reactivating_by_edit_without_the_coupon_works(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $other = $this->createOrder([$this->line($this->cap, 1)], $this->withCoupon());

        $this->edit($order, ['status' => 'confirmed', 'coupon_code' => '', 'discount_type' => 'flat', 'discount_value' => 0])->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', null, '0.00', '199.00'], $this->record($order), 'active again, without the coupon');
        $this->assertSame([$other->id, true, 1], $this->couponState(), 'the other order keeps the coupon');
    }

    // ------------------------------------------------------------------ orders cancelled before M1, deletion, drafts

    public function test_an_order_cancelled_before_this_fix_that_still_holds_its_coupon(): void
    {
        // as such an order is in the database today: cancelled, its coupon still marked used by it
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);

        $this->quick($order, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame([$order->id, true, 1], $this->couponState(), 'it keeps the copy it holds - not taken twice');

        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);
        $this->edit($order, ['notes' => 'tidy up'])->assertSessionHasNoErrors();
        $this->assertSame([null, false, 0], $this->couponState(), 'saving it as cancelled releases the coupon');
    }

    public function test_deleting_a_cancelled_order_does_not_release_its_coupon_twice(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $this->delete($this->s() . "/orders/{$order->id}")->assertRedirect();
        $this->assertSame([null, false, 0], $this->couponState(), 'the counter is not taken below zero');
    }

    public function test_draft_orders_keep_using_up_their_coupon(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon(['status' => 'draft']));
        $this->assertSame([$order->id, true, 1], $this->couponState());
    }

    // ------------------------------------------------------------------ M1 part 2: expired or deactivated coupons don't block editing

    public function test_an_order_whose_coupon_expired_or_was_deactivated_stays_editable_and_its_status_can_change(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)], $this->withCoupon());
        $this->copy->update(['expires_at' => now()->subDay()]);
        $this->coupon->update(['active' => false]);

        $this->edit($order, ['notes' => 'address corrected'])->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', 'PCT10', '19.90', '179.10'], $this->record($order), 'saved with its coupon on the saved terms');
        $this->assertSame([$order->id, true, 1], $this->couponState());

        $this->quick($order, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame([$order->id, true, 1], $this->couponState(), 'a status change keeps it too');
    }
}
