<?php

namespace Tests\Feature;

use App\Http\Controllers\Vendor\OrderController;
use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\CouponService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Issue #5 (stock update concurrency) - behaviour on in-memory SQLite:
 *  - every order write path is ONE transaction: a refusal (stock, coupon, product) or a failure part-way rolls
 *    back everything (cases A, A2, B);
 *  - lines of the same product / variant are summed before the stock check, the message on every such line (C);
 *  - quick "Deliver" checks the stock first (D); status / edit / delete re-read the order under a lock, so a
 *    stale copy of the order can't move stock twice (E, replayed with a stale route model);
 *  - a coupon issuance redeemed meanwhile is caught by the locked re-check; order numbers; Adjust Stock.
 * SQLite ignores row locks, so lost updates between real parallel requests (case F) are proven on MySQL instead.
 */
class OrderStockConcurrencyTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';
    private const ONE = " Stock for 1 line wasn't adjusted because it has no variant.";
    private const INVALID_COUPON = 'This coupon is invalid, expired, or not issued to this customer.';

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $shirt;          // simple, stock 10
    private Product $kurta;          // simple, stock 10
    private Product $saree;          // variable, parent stock 0 (unused)
    private ProductVariant $red;     // stock 10
    private ProductVariant $blue;    // stock 10
    private Coupon $small;           // flat 5, no minimum
    private Coupon $big;             // flat 10, minimum 100000

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '919999999999']);

        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Shirt', 'sku' => 'SHIRT', 'type' => 'simple', 'selling_price' => 100, 'cost_price' => 60, 'stock_qty' => 10, 'status' => 'active']);
        $this->kurta = Product::create(['store_id' => $this->store->id, 'name' => 'Kurta', 'sku' => 'KURTA', 'type' => 'simple', 'selling_price' => 50, 'cost_price' => 30, 'stock_qty' => 10, 'status' => 'active']);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900, 'cost_price' => 500, 'stock_qty' => 10, 'is_default' => true]);
        $this->blue = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950, 'cost_price' => 550, 'stock_qty' => 10]);

        $this->small = Coupon::create(['store_id' => $this->store->id, 'name' => 'Small', 'code' => 'SMALL', 'discount_type' => 'flat', 'discount_value' => 5, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        $this->big = Coupon::create(['store_id' => $this->store->id, 'name' => 'Big', 'code' => 'BIG', 'discount_type' => 'flat', 'discount_value' => 10, 'min_order_value' => 100000, 'valid_days' => 30, 'active' => true]);
        foreach ([$this->small, $this->big] as $coupon) {
            CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        }

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<int, array{0: Product, 1: int, 2?: ?ProductVariant}> $lines */
    private function payload(array $lines, string $status = 'delivered', array $over = []): array
    {
        return $over + ['customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
            'items' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'variant_id' => ($l[2] ?? null)?->id, 'qty' => $l[1],
                'unit_price' => (float) (($l[2] ?? null)?->price ?? $l[0]->selling_price)], $lines)];
    }

    private function createOrder(array $lines, string $status = 'delivered', array $over = []): Order
    {
        $before = (int) Order::max('id');
        $this->post(self::S . '/orders', $this->payload($lines, $status, $over))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    private function quick(Order $order, string $status, string $payment = 'paid'): TestResponse
    {
        return $this->patch(self::S . "/orders/{$order->id}/quick", ['status' => $status, 'payment_status' => $payment, 'payment_method' => 'cash'])->assertRedirect();
    }

    /** An order written directly (lines the app no longer accepts, e.g. duplicates beyond stock); no stock moved. */
    private function directOrder(string $status, array $lines): Order
    {
        $order = Order::create(['store_id' => $this->store->id, 'order_number' => Order::generateOrderNumber($this->store->id), 'customer_id' => $this->customer->id,
            'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(), 'subtotal' => 100, 'total' => 100,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status]);
        foreach ($lines as $l) {
            OrderItem::create(['order_id' => $order->id, 'store_id' => $this->store->id, 'product_id' => $l[0]->id, 'variant_id' => ($l[2] ?? null)?->id,
                'qty' => $l[1], 'unit_price' => 10, 'line_total' => 10 * $l[1]]);
        }

        return $order;
    }

    /** [shirt, kurta, red, blue, saree parent] */
    private function stocks(): array
    {
        return [(int) $this->shirt->fresh()->stock_qty, (int) $this->kurta->fresh()->stock_qty, (int) $this->red->fresh()->stock_qty,
            (int) $this->blue->fresh()->stock_qty, (int) $this->saree->fresh()->stock_qty];
    }

    /** Every row the order workflows can write. */
    private function db(): string
    {
        return json_encode(array_map(fn ($t) => DB::table($t)->orderBy('id')->get(),
            ['orders', 'order_items', 'products', 'product_variants', 'customers', 'coupons', 'coupon_issuances']));
    }

    private function issuance(Coupon $coupon): CouponIssuance
    {
        return CouponIssuance::where('coupon_id', $coupon->id)->where('customer_id', $this->customer->id)->orderBy('id')->firstOrFail();
    }

    /** Call the controller with a STALE route model, as a second request that loaded the order before the first one saved. */
    private function replay(string $method, Order $stale, array $data = [], string $verb = 'PATCH')
    {
        $request = Request::create(self::S . "/orders/{$stale->id}", $verb, $data);
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $this->owner);
        $controller = app(OrderController::class);

        return match ($method) {
            'quickUpdate' => $controller->quickUpdate($request, $this->store, $stale, app(CouponService::class)),
            'update' => $controller->update($request, $this->store, $stale, app(CouponService::class)),
            'destroy' => $controller->destroy($this->store, $stale),
        };
    }

    // ------------------------------------------------------------------ A, A2, B: refusals roll back everything

    public function test_A_refused_invalid_coupon_on_editing_a_delivered_order_changes_nothing(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]]);
        $this->assertSame(8, $this->stocks()[0]);
        $before = $this->db();

        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'NO-SUCH']))
            ->assertSessionHasErrors(['coupon_code' => self::INVALID_COUPON]);

        $this->assertSame($before, $this->db(), 'stock stays 8; the order, its lines and coupons are untouched');
    }

    public function test_A2_refused_minimum_order_coupon_keeps_the_previous_coupon_and_stock(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'SMALL']);
        $this->assertSame([8, 1, $order->id], [$this->stocks()[0], $this->small->fresh()->times_redeemed, $this->issuance($this->small)->used_order_id]);
        $before = $this->db();

        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'BIG']))
            ->assertSessionHasErrors(['coupon_code' => 'Order subtotal must be at least ₹100000.00 to use this coupon.']);

        $this->assertSame($before, $this->db(), 'stock 8, SMALL still redeemed by this order, discount unchanged');
        $this->assertSame(['SMALL', '5.00'], [$order->fresh()->coupon_code, (string) $order->fresh()->discount_amount]);
    }

    public function test_B_refused_new_order_leaves_no_new_customer_behind(): void
    {
        $before = $this->db();
        $this->post(self::S . '/orders', ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in', 'whatsapp' => '918888888888']]
            + $this->payload([[$this->shirt, 1]], 'delivered', ['coupon_code' => 'NO-SUCH']))
            ->assertSessionHasErrors(['coupon_code' => self::INVALID_COUPON]);
        $this->assertSame($before, $this->db());
    }

    public function test_B_refused_edit_leaves_no_new_customer_behind(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]]);
        $before = $this->db();
        // update() creates an on-the-fly customer BEFORE its stock check: the refusal must roll it back
        $this->put(self::S . "/orders/{$order->id}", ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in', 'whatsapp' => '918888888888']]
            + $this->payload([[$this->shirt, 11]]))
            ->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Shirt']);
        $this->assertSame($before, $this->db());
    }

    // ------------------------------------------------------------------ C: duplicate lines are summed

    public function test_C_duplicate_lines_over_stock_are_refused_with_the_message_on_every_line(): void
    {
        $before = $this->db();
        $r = $this->post(self::S . '/orders', $this->payload([[$this->shirt, 6], [$this->shirt, 6]]));
        $r->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Shirt', 'items.1.qty' => 'Only 10 in stock for Shirt']);
        $this->assertSame($before, $this->db(), 'no order, stock 10');
    }

    public function test_C_duplicate_lines_within_stock_are_accepted(): void
    {
        $this->createOrder([[$this->shirt, 5], [$this->shirt, 5]]);
        $this->assertSame(0, $this->stocks()[0]);
    }

    public function test_C_duplicate_variant_lines_are_summed_per_variant(): void
    {
        $this->post(self::S . '/orders', $this->payload([[$this->saree, 6, $this->red], [$this->saree, 6, $this->red]]))
            ->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Silk Saree (Color: Red)', 'items.1.qty' => 'Only 10 in stock for Silk Saree (Color: Red)']);
        $this->assertSame(0, Order::count());

        $this->createOrder([[$this->saree, 6, $this->red], [$this->saree, 6, $this->blue]]);
        $this->assertSame([4, 4], [$this->stocks()[2], $this->stocks()[3]]);
    }

    public function test_C_only_the_over_requested_items_lines_get_the_message(): void
    {
        $r = $this->post(self::S . '/orders', $this->payload([[$this->shirt, 6], [$this->saree, 2, $this->red], [$this->shirt, 6]]));
        $r->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Shirt', 'items.2.qty' => 'Only 10 in stock for Shirt']);
        $r->assertSessionDoesntHaveErrors(['items.1.qty']);
    }

    public function test_C_editing_a_delivered_order_counts_what_it_already_took(): void
    {
        $order = $this->createOrder([[$this->shirt, 4]]);                                  // stock 6
        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 5], [$this->shirt, 5]]))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->stocks()[0], 'available was 6 + 4 = 10');

        $before = $this->db();
        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 6], [$this->shirt, 5]]))
            ->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Shirt', 'items.1.qty' => 'Only 10 in stock for Shirt']);
        $this->assertSame($before, $this->db(), 'stock stays 0, the order keeps 5 + 5');
    }

    public function test_C_the_summed_check_also_applies_to_confirmed_orders_but_not_cancelled_ones(): void
    {
        $this->post(self::S . '/orders', $this->payload([[$this->shirt, 6], [$this->shirt, 6]], 'confirmed'))
            ->assertSessionHasErrors(['items.0.qty', 'items.1.qty']);

        $this->createOrder([[$this->shirt, 6], [$this->shirt, 6]], 'cancelled');
        $this->assertSame(10, $this->stocks()[0], 'cancelled orders reserve nothing and move nothing');
    }

    public function test_single_line_stock_messages_are_unchanged(): void
    {
        $this->post(self::S . '/orders', $this->payload([[$this->shirt, 11]]))->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Shirt']);
        $this->shirt->update(['stock_qty' => 0]);
        $this->post(self::S . '/orders', $this->payload([[$this->shirt, 1]]))->assertSessionHasErrors(['items.0.qty' => 'Out of stock: Shirt']);
        $this->red->update(['stock_qty' => 0]);
        $this->post(self::S . '/orders', $this->payload([[$this->saree, 1, $this->red]]))->assertSessionHasErrors(['items.0.qty' => 'Out of stock: Silk Saree (Color: Red)']);
    }

    // ------------------------------------------------------------------ D: quick Deliver checks the stock

    public function test_D_quick_deliver_is_refused_when_stock_is_short_and_nothing_changes(): void
    {
        $order = $this->createOrder([[$this->shirt, 3], [$this->saree, 2, $this->red]], 'confirmed');
        $this->shirt->update(['stock_qty' => 2]);
        $this->red->update(['stock_qty' => 0]);
        $before = $this->db();

        $this->quick($order, 'delivered')
            ->assertSessionHas('error', "Can't mark this order as delivered — not enough stock: Only 2 in stock for Shirt; Out of stock: Silk Saree (Color: Red).")
            ->assertSessionMissing('success');

        $this->assertSame($before, $this->db(), 'still confirmed; stock 2 / 0 (no clamp to 0, nothing to undo)');
    }

    public function test_D_quick_deliver_sums_duplicate_lines(): void
    {
        $order = $this->directOrder('confirmed', [[$this->shirt, 6], [$this->shirt, 6]]);
        $this->quick($order, 'delivered')->assertSessionHas('error', "Can't mark this order as delivered — not enough stock: Only 10 in stock for Shirt.");
        $this->assertSame(['confirmed', 10], [$order->fresh()->status, $this->stocks()[0]]);
    }

    public function test_D_quick_deliver_with_enough_stock_and_undo_work_as_before(): void
    {
        $order = $this->createOrder([[$this->shirt, 3], [$this->saree, 2, $this->red]], 'confirmed');
        $this->quick($order, 'delivered')->assertSessionHas('success', 'Order updated.');
        $this->assertSame([7, 10, 8, 10, 0], $this->stocks());
        $this->quick($order, 'confirmed')->assertSessionHas('success', 'Order updated.');
        $this->assertSame([10, 10, 10, 10, 0], $this->stocks());
    }

    public function test_D_old_variant_less_lines_are_still_skipped_with_the_note(): void
    {
        $order = $this->directOrder('confirmed', [[$this->saree, 2], [$this->shirt, 1]]);
        $this->quick($order, 'delivered')->assertSessionHas('success', 'Order updated.' . self::ONE);
        $this->assertSame([9, 10, 10, 10, 0], $this->stocks(), 'shirt -1; the variable parent untouched');
    }

    public function test_D_payment_only_change_on_a_delivered_order_runs_no_stock_check(): void
    {
        $order = $this->createOrder([[$this->shirt, 10]]);
        $this->quick($order, 'delivered', 'pending')->assertSessionHas('success', 'Order updated.');
        $this->assertSame(['pending', 0], [$order->fresh()->payment_status, $this->stocks()[0]]);
    }

    // ------------------------------------------------------------------ E: a stale copy of the order can't move stock twice

    public function test_E_two_simultaneous_deliver_clicks_move_stock_once(): void
    {
        $order = $this->createOrder([[$this->shirt, 3]], 'confirmed');
        $stale = Order::find($order->id);                      // request B loaded the order (confirmed) ...
        $this->quick($order, 'delivered');                     // ... before request A delivered it
        $this->replay('quickUpdate', $stale, ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash']);
        $this->assertSame([7, 'delivered'], [$this->stocks()[0], $order->fresh()->status]);
    }

    public function test_E_two_simultaneous_undo_clicks_return_stock_once(): void
    {
        $order = $this->createOrder([[$this->shirt, 3]]);
        $stale = Order::find($order->id);
        $this->quick($order, 'confirmed');
        $this->replay('quickUpdate', $stale, ['status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'cash']);
        $this->assertSame([10, 'confirmed'], [$this->stocks()[0], $order->fresh()->status]);
    }

    public function test_E_deliver_racing_undo_leaves_stock_matching_the_final_status(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]]);       // delivered, stock 8
        $stale = Order::find($order->id);                      // request B still sees "delivered"
        $this->quick($order, 'confirmed');                     // request A undoes it: stock 10
        $this->replay('quickUpdate', $stale, ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash']);
        $this->assertSame([8, 'delivered'], [$this->stocks()[0], $order->fresh()->status], 'B re-delivers from the real status');
    }

    public function test_E_concurrent_second_delete_answers_order_deleted_and_changes_nothing(): void
    {
        $order = $this->createOrder([[$this->shirt, 3]], 'delivered', ['coupon_code' => 'SMALL']);
        $stale = Order::find($order->id);
        $this->delete(self::S . "/orders/{$order->id}")->assertRedirect()->assertSessionHas('success', 'Order deleted.');
        $this->assertSame([10, 0], [$this->stocks()[0], $this->small->fresh()->times_redeemed]);
        $after = $this->db();

        $response = $this->replay('destroy', $stale, [], 'DELETE');
        $this->assertTrue($response->isRedirect());
        $this->assertStringEndsWith(self::S . '/orders', $response->getTargetUrl());
        $this->assertSame('Order deleted.', app('session.store')->get('success'));
        $this->assertSame($after, $this->db(), 'stock returned once, coupon released once');
    }

    public function test_E_two_simultaneous_edits_leave_stock_matching_the_final_order(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]]);       // stock 8
        $stale = Order::find($order->id);
        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 5]]))->assertSessionHasNoErrors();   // A: stock 5
        $this->replay('update', $stale, $this->payload([[$this->shirt, 1]]), 'PUT');                                          // B, from the same form
        $this->assertSame([9, 1], [$this->stocks()[0], (int) $order->items()->sum('qty')], 'start 10 - final qty 1');
    }

    // ------------------------------------------------------------------ products changed meanwhile, archived lines

    public function test_a_product_archived_after_the_quick_check_is_caught_under_the_locks(): void
    {
        $hooked = false;
        DB::listen(function ($query) use (&$hooked) {
            // right after the store's order-number lock (first statement of the transaction; Store Lock A2): the product is archived meanwhile
            if (!$hooked && preg_match('/^select \* from "store_locks" where "store_id" = \? and "name" = \?/', $query->sql)) {
                $hooked = true;
                DB::table('products')->where('id', $this->shirt->id)->update(['deleted_at' => now()]);
            }
        });

        $this->post(self::S . '/orders', $this->payload([[$this->shirt, 1]]))
            ->assertSessionHasErrors(['items.0.product_id' => "Shirt has been archived and can't be added to an order."])
            ->assertSessionHas('error', "Shirt has been archived and can't be added to an order.");
        $this->assertTrue($hooked);
        $this->assertSame([0, 10], [Order::count(), $this->stocks()[0]]);
    }

    public function test_an_archived_product_on_an_edited_order_is_still_checked_and_moved(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]]);                       // stock 8
        $this->delete(self::S . "/products/{$this->shirt->id}")->assertRedirect();   // has order lines: archived
        $this->assertTrue($this->shirt->fresh()->trashed());

        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 3]]))->assertSessionHasNoErrors();
        $this->assertSame(7, (int) Product::withTrashed()->find($this->shirt->id)->stock_qty);
        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 11]]))->assertSessionHasErrors(['items.0.qty' => 'Only 10 in stock for Shirt']);
    }

    // ------------------------------------------------------------------ coupons

    public function test_lock_valid_issuance_picks_the_first_unused_issuance_and_skips_used_ones(): void
    {
        $first = $this->issuance($this->small);
        $second = CouponIssuance::create(['coupon_id' => $this->small->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $service = app(CouponService::class);

        $this->assertSame($first->id, $service->lockValidIssuance($this->store, $this->customer, 'small')->id);
        $first->update(['used_at' => now()]);
        $found = $service->lockValidIssuance($this->store, $this->customer, 'SMALL');
        $this->assertSame([$second->id, 'SMALL'], [$found->id, $found->coupon->code]);
        $second->update(['expires_at' => now()->subDay()]);
        $this->assertNull($service->lockValidIssuance($this->store, $this->customer, 'SMALL'));
        $this->assertNull($service->lockValidIssuance($this->store, $this->customer, 'NOPE'));
    }

    public function test_an_issuance_redeemed_meanwhile_is_refused_by_the_locked_recheck(): void
    {
        $issuance = $this->issuance($this->small);
        $hooked = false;
        DB::listen(function ($query) use (&$hooked, $issuance) {
            // another order redeems the issuance right after this order read the candidate ids
            if (!$hooked && str_starts_with($query->sql, 'select "id" from "coupon_issuances"')) {
                $hooked = true;
                DB::table('coupon_issuances')->where('id', $issuance->id)->update(['used_at' => now()]);
            }
        });

        $this->post(self::S . '/orders', $this->payload([[$this->shirt, 1]], 'delivered', ['coupon_code' => 'SMALL']))
            ->assertSessionHasErrors(['coupon_code' => self::INVALID_COUPON]);
        $this->assertTrue($hooked);
        $this->assertSame([0, 10, 0], [Order::count(), $this->stocks()[0], $this->small->fresh()->times_redeemed]);
    }

    public function test_coupon_redeem_and_release_on_edit_and_delete_are_unchanged(): void
    {
        $order = $this->createOrder([[$this->shirt, 1]], 'delivered', ['coupon_code' => 'SMALL']);
        $this->assertSame([1, $order->id], [$this->small->fresh()->times_redeemed, $this->issuance($this->small)->used_order_id]);

        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'SMALL']))->assertSessionHasNoErrors();
        $this->assertSame([1, $order->id], [$this->small->fresh()->times_redeemed, $this->issuance($this->small)->used_order_id], 'kept its own coupon');

        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 2]]))->assertSessionHasNoErrors();
        $this->assertSame([0, null], [$this->small->fresh()->times_redeemed, $this->issuance($this->small)->used_order_id], 'coupon removed: released');

        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'SMALL']))->assertSessionHasNoErrors();
        $this->delete(self::S . "/orders/{$order->id}");
        $this->assertSame([0, null], [$this->small->fresh()->times_redeemed, $this->issuance($this->small)->used_order_id]);
    }

    // ------------------------------------------------------------------ order numbers

    public function test_order_numbers_are_generated_as_before_including_duplicates(): void
    {
        $a = $this->createOrder([[$this->shirt, 1]]);
        $b = $this->createOrder([[$this->kurta, 1]]);
        $this->post(self::S . "/orders/{$a->id}/duplicate")->assertRedirect();
        $copy = Order::latest('id')->first();
        $this->assertSame(['ORD-0001', 'ORD-0002', 'ORD-0003', 'draft'], [$a->order_number, $b->order_number, $copy->order_number, $copy->status]);
        $this->assertSame([9, 9], [$this->stocks()[0], $this->stocks()[1]], 'a duplicate (draft) moves no stock');
    }

    // ------------------------------------------------------------------ Adjust Stock

    public function test_adjust_stock_for_a_simple_product_keeps_its_rules(): void
    {
        // the product page's Adjust buttons always send variant_id (null for a simple product)
        $this->post(self::S . "/products/{$this->shirt->id}/adjust-stock", ['variant_id' => null, 'direction' => 'increase', 'quantity' => 5, 'reason' => 'found_in_count'])->assertSessionHas('success', 'Stock adjusted.');
        $this->assertSame(15, $this->stocks()[0]);
        $this->assertNotNull($this->shirt->fresh()->last_restocked_at);
        $this->post(self::S . "/products/{$this->shirt->id}/adjust-stock", ['variant_id' => null, 'direction' => 'decrease', 'quantity' => 3, 'reason' => 'damaged']);
        $this->assertSame(12, $this->stocks()[0]);
        $this->post(self::S . "/products/{$this->shirt->id}/adjust-stock", ['variant_id' => null, 'direction' => 'decrease', 'quantity' => 100, 'reason' => 'damaged'])
            ->assertSessionHasErrors('quantity');
        $this->assertSame(12, $this->stocks()[0], 'a decrease larger than the stock is refused, never clamped (D6)');
    }

    public function test_adjust_stock_for_a_variant_keeps_its_rules(): void
    {
        $this->assertNull($this->saree->fresh()->last_restocked_at);
        $this->post(self::S . "/products/{$this->saree->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 2, 'reason' => 'found_in_count'])->assertSessionHas('success', 'Stock adjusted.');
        $this->assertSame([12, 0], [$this->stocks()[2], $this->stocks()[4]]);
        $this->assertNotNull($this->saree->fresh()->last_restocked_at, 'a variant restock is recorded on the product');
        $this->post(self::S . "/products/{$this->saree->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'decrease', 'quantity' => 1, 'reason' => 'damaged']);
        $this->assertSame(11, $this->stocks()[2]);
    }

    public function test_adjust_stock_with_another_products_variant_is_404_and_changes_nothing(): void
    {
        $before = $this->db();
        $this->post(self::S . "/products/{$this->shirt->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 4, 'reason' => 'found_in_count'])->assertNotFound();
        $this->assertSame($before, $this->db());
    }

    // ------------------------------------------------------------------ a failure part-way rolls everything back

    public function test_a_failure_while_saving_a_new_orders_lines_rolls_back_everything(): void
    {
        $before = $this->db();
        $cases = [
            'with a coupon (redeemed before the lines are saved)' => $this->payload([[$this->shirt, 2], [$this->saree, 1, $this->red]], 'delivered', ['coupon_code' => 'SMALL']),
            'with a new customer' => ['customer_id' => null, 'new_customer' => ['name' => 'Walk-in', 'whatsapp' => '918888888888']]
                + $this->payload([[$this->shirt, 2], [$this->saree, 1, $this->red]]),
        ];
        foreach ($cases as $case => $payload) {
            $n = 0;
            OrderItem::creating(function () use (&$n) { if (++$n === 2) throw new RuntimeException('boom'); });   // the 2nd line fails
            try {
                $this->post(self::S . '/orders', $payload)->assertStatus(500);
            } finally {
                OrderItem::flushEventListeners();
            }
            $this->assertSame(2, $n, $case);
            $this->assertSame($before, $this->db(), "{$case}: no order, no line, no customer, coupon unused, stock unchanged");
        }
    }

    public function test_a_failure_while_editing_rolls_back_everything(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'SMALL']);
        $before = $this->db();
        OrderItem::creating(function () { throw new RuntimeException('boom'); });
        try {
            $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 4]]))->assertStatus(500);
        } finally {
            OrderItem::flushEventListeners();
        }
        $this->assertSame($before, $this->db(), 'old lines, header, stock 8 and the redeemed coupon all kept');
    }

    public function test_a_failure_during_quick_deliver_rolls_back_everything(): void
    {
        $order = $this->createOrder([[$this->shirt, 2], [$this->saree, 1, $this->red]], 'confirmed');
        $before = $this->db();
        ProductVariant::saving(function () { throw new RuntimeException('boom'); });
        try {
            $this->patch(self::S . "/orders/{$order->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertStatus(500);
        } finally {
            ProductVariant::flushEventListeners();
        }
        $this->assertSame($before, $this->db(), 'still confirmed; shirt stock not taken either');
    }

    public function test_a_failure_while_deleting_rolls_back_everything(): void
    {
        $order = $this->createOrder([[$this->shirt, 2]], 'delivered', ['coupon_code' => 'SMALL']);
        $before = $this->db();
        Order::deleting(function () { throw new RuntimeException('boom'); });
        try {
            $this->delete(self::S . "/orders/{$order->id}")->assertStatus(500);
        } finally {
            Order::flushEventListeners();
        }
        $this->assertSame($before, $this->db(), 'order kept, stock not returned, coupon still redeemed');
    }

    public function test_a_failure_during_adjust_stock_rolls_back_everything(): void
    {
        $before = $this->db();
        Product::saving(function () { throw new RuntimeException('boom'); });   // the restock date, saved after the variant
        try {
            $this->post(self::S . "/products/{$this->saree->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 3, 'reason' => 'found_in_count'])->assertStatus(500);
        } finally {
            Product::flushEventListeners();
        }
        $this->assertSame($before, $this->db(), 'variant stock unchanged');
    }

    // ------------------------------------------------------------------ sequential results unchanged

    public function test_stock_moves_exactly_as_before_through_every_operation(): void
    {
        $order = $this->createOrder([[$this->shirt, 2], [$this->saree, 2, $this->red], [$this->kurta, 1]]);
        $this->assertSame([8, 9, 8, 10, 0], $this->stocks(), 'create as delivered');
        $this->quick($order, 'confirmed');
        $this->assertSame([10, 10, 10, 10, 0], $this->stocks(), 'undo');
        $this->quick($order, 'delivered');
        $this->assertSame([8, 9, 8, 10, 0], $this->stocks(), 'deliver');
        $this->put(self::S . "/orders/{$order->id}", $this->payload([[$this->shirt, 3], [$this->saree, 1, $this->red], [$this->saree, 4, $this->blue]]))->assertSessionHasNoErrors();
        $this->assertSame([7, 10, 9, 6, 0], $this->stocks(), 'edit a delivered order');
        $this->delete(self::S . "/orders/{$order->id}")->assertSessionHas('success', 'Order deleted.');
        $this->assertSame([10, 10, 10, 10, 0], $this->stocks(), 'delete a delivered order');
    }
}
