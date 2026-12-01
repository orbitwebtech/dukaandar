<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders N2: removing a coupon from an order removes its discount. The order form (resources/js/lib/couponDiscount.js,
 * tests/js/couponDiscount.test.mjs) now clears the coupon's discount when its code is removed and locks the discount
 * fields while a coupon is applied; the server is unchanged (decision D4). This test pins the server's side of that
 * contract: for exactly what the form now submits in each situation, the order's discount, its total, and the coupon's
 * redemption state (issuance used_at / used_order_id, coupon times_redeemed, the customer page's coupon state) come out
 * right. Edit payloads are built the way Form.jsx builds them (handleSubmit cleaning).
 */
class OrderCouponRemovalTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures(); // the shirt: 99.50, 0 % GST, so 2 shirts = 199.00
    }

    private function coupon(string $code, string $type, float $value, int $issued = 1): Coupon
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type,
            'discount_value' => $value, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        for ($i = 0; $i < $issued; $i++) {
            CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        }

        return $coupon;
    }

    /** What the form submits: its discount fields and coupon code (handleSubmit: no type when the value is 0). */
    private function fields(?string $code, ?string $type, float $value): array
    {
        return ['coupon_code' => $code ?: null, 'discount_type' => $value > 0 ? $type : null, 'discount_value' => $value];
    }

    private function create(array $fields): Order
    {
        return $this->createOrder([$this->line($this->shirt, 2)], ['status' => 'confirmed'] + $fields);
    }

    private function edit(Order $order, array $fields)
    {
        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload([$this->line($this->shirt, 2)], ['status' => 'confirmed', 'notes' => 'edited'] + $fields));
    }

    /** [coupon_code, discount_type, discount_value, discount_amount, total] */
    private function money(Order $order): array
    {
        $o = $order->fresh();

        return [$o->coupon_code, $o->discount_type, (float) $o->discount_value, (float) $o->discount_amount, (float) $o->total];
    }

    /** Per issuance of the coupon: [used, used_order_id], plus the coupon's times_redeemed. */
    private function redemption(Coupon $coupon): array
    {
        return [CouponIssuance::where('coupon_id', $coupon->id)->orderBy('id')->get()->map(fn ($i) => [$i->used_at !== null, $i->used_order_id])->all(),
            (int) $coupon->fresh()->times_redeemed];
    }

    private function customerPageStates(): array
    {
        return collect($this->get("{$this->s()}/customers/{$this->customer->id}")->assertOk()->viewData('page')['props']['issuances'])
            ->sortBy('id')->pluck('state')->values()->all();
    }

    // 1 + 8
    public function test_removing_a_percent_coupon_saves_no_discount_and_frees_the_coupon_for_exactly_one_more_use(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10);
        $order = $this->create($this->fields('PCT10', 'percent', 10));
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($order));
        $this->assertSame([[[true, $order->id]], 1], $this->redemption($coupon));
        $this->assertSame(['used'], $this->customerPageStates());

        // the form after the code is cleared: the coupon's discount went with it
        $this->edit($order, $this->fields('', 'flat', 0))->assertSessionHasNoErrors();
        $this->assertSame([null, null, 0.0, 0.0, 199.0], $this->money($order), 'no discount, full total');
        $this->assertSame([[[false, null]], 0], $this->redemption($coupon), 'released, counter back to 0');
        $this->assertSame(['active'], $this->customerPageStates());

        // the freed coupon can be redeemed on one other order - once
        $second = $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'confirmed'] + $this->fields('PCT10', 'percent', 10));
        $this->assertSame([[[true, $second->id]], 1], $this->redemption($coupon));
        $this->post("{$this->s()}/orders", $this->orderPayload([$this->line($this->shirt, 1)], ['status' => 'confirmed'] + $this->fields('PCT10', 'percent', 10)))
            ->assertSessionHasErrors('coupon_code');
        $this->assertSame([null, null, 0.0, 0.0, 199.0], $this->money($order), 'the first order still has no discount');
    }

    // 2
    public function test_removing_a_flat_coupon_saves_no_discount_and_frees_the_coupon(): void
    {
        $coupon = $this->coupon('FLAT50', 'flat', 50);
        $order = $this->create($this->fields('FLAT50', 'flat', 50));
        $this->assertSame(['FLAT50', 'flat', 50.0, 50.0, 149.0], $this->money($order));

        $this->edit($order, $this->fields('', 'flat', 0))->assertSessionHasNoErrors();
        $this->assertSame([null, null, 0.0, 0.0, 199.0], $this->money($order));
        $this->assertSame([[[false, null]], 0], $this->redemption($coupon));
    }

    // 3 + 10
    public function test_keeping_the_coupon_keeps_its_discount_total_and_redemption(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10);
        $order = $this->create($this->fields('PCT10', 'percent', 10));

        // the locked fields still hold the coupon's discount as the order stored it
        $this->edit($order, $this->fields('PCT10', 'percent', 10))->assertSessionHasNoErrors();
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($order));
        $this->assertSame([[[true, $order->id]], 1], $this->redemption($coupon));
        $this->assertSame(['used'], $this->customerPageStates());
    }

    // 4
    public function test_replacing_the_coupon_frees_the_old_one_and_redeems_the_new_one(): void
    {
        $old = $this->coupon('PCT10', 'percent', 10);
        $new = $this->coupon('FLAT50', 'flat', 50);
        $order = $this->create($this->fields('PCT10', 'percent', 10));

        // the new code applied: the fields hold the new coupon's discount
        $this->edit($order, $this->fields('FLAT50', 'flat', 50))->assertSessionHasNoErrors();
        $this->assertSame(['FLAT50', 'flat', 50.0, 50.0, 149.0], $this->money($order));
        $this->assertSame([[[false, null]], 0], $this->redemption($old));
        $this->assertSame([[[true, $order->id]], 1], $this->redemption($new));
        $this->assertSame(['active', 'used'], $this->customerPageStates());
    }

    // 5
    public function test_a_manual_percent_discount_works_without_a_coupon_on_create_and_edit(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10);
        $order = $this->create($this->fields(null, 'percent', 7.5));
        // 199 x 0.075 is the double 14.924999999999999 (just under the half paisa): stored 14.92; the total 184.075 rounds to 184.08
        $this->assertSame([null, 'percent', 7.5, 14.92, 184.08], $this->money($order));

        $this->edit($order, $this->fields(null, 'percent', 12))->assertSessionHasNoErrors();
        $this->assertSame([null, 'percent', 12.0, 23.88, 175.12], $this->money($order));
        $this->assertSame([[[false, null]], 0], $this->redemption($coupon), 'no coupon touched');
    }

    // 6
    public function test_a_manual_flat_discount_works_without_a_coupon_on_create_and_edit(): void
    {
        $order = $this->create($this->fields(null, 'flat', 20));
        $this->assertSame([null, 'flat', 20.0, 20.0, 179.0], $this->money($order));

        $this->edit($order, $this->fields(null, 'flat', 25.5))->assertSessionHasNoErrors();
        $this->assertSame([null, 'flat', 25.5, 25.5, 173.5], $this->money($order));
    }

    // 7
    public function test_after_removing_the_coupon_a_manual_discount_can_be_entered(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10);
        $order = $this->create($this->fields('PCT10', 'percent', 10));

        // code cleared (discount reset), then the user entered a manual 10 % on purpose
        $this->edit($order, $this->fields('', 'percent', 10))->assertSessionHasNoErrors();
        $this->assertSame([null, 'percent', 10.0, 19.9, 179.1], $this->money($order), 'saved as a manual discount');
        $this->assertSame([[[false, null]], 0], $this->redemption($coupon));
    }

    // 9
    public function test_a_new_order_with_a_coupon_redeems_it_and_one_whose_coupon_was_cleared_before_saving_does_not(): void
    {
        $coupon = $this->coupon('PCT10', 'percent', 10, 2);

        $withCoupon = $this->create($this->fields('PCT10', 'percent', 10)); // Apply, then save
        $this->assertSame(['PCT10', 'percent', 10.0, 19.9, 179.1], $this->money($withCoupon));
        $this->assertSame([[[true, $withCoupon->id], [false, null]], 1], $this->redemption($coupon));

        $cleared = $this->create($this->fields('', 'flat', 0)); // Apply, then the code cleared before saving
        $this->assertSame([null, null, 0.0, 0.0, 199.0], $this->money($cleared));
        $this->assertSame([[[true, $withCoupon->id], [false, null]], 1], $this->redemption($coupon), 'the second issuance is untouched');
    }

    // 10 (manual) + the data the form starts from
    public function test_an_edit_that_leaves_the_discount_alone_changes_nothing_and_the_edit_page_sends_what_the_form_starts_from(): void
    {
        $manual = $this->create($this->fields(null, 'percent', 7.5));
        $before = $this->money($manual);
        $this->edit($manual, $this->fields(null, 'percent', 7.5))->assertSessionHasNoErrors();
        $this->assertSame($before, $this->money($manual));

        $this->coupon('PCT10', 'percent', 10);
        $withCoupon = $this->create($this->fields('PCT10', 'percent', 10));
        $order = $this->get("{$this->s()}/orders/{$withCoupon->id}/edit")->assertOk()->viewData('page')['props']['order'];
        $this->assertSame(['PCT10', 'percent', '10.00'], [$order['coupon_code'], $order['discount_type'], (string) $order['discount_value']],
            'couponDiscount.js initialCouponDiscount() reads these');
        $this->assertNull($this->get("{$this->s()}/orders/{$manual->id}/edit")->viewData('page')['props']['order']['coupon_code']);
    }
}
