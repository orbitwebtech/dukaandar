<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M5: deleting a customer was confirmed by a bare browser prompt that said nothing about their
 * orders or coupons. The customer list now sends, for each row, what a delete leaves behind - orders_count (their
 * orders in this store), open_orders_count (draft or confirmed) and active_coupons_count (issued, unused, not expired) -
 * and the list shows them in a confirmation dialog (resources/js/lib/customerDelete.js). Deleting itself is UNCHANGED
 * (a soft delete; orders, invoices, coupons and the stock ledger kept; customers.delete required) - no restore and no
 * blocking were added (those need the user's decision).
 */
class CustomerDeleteWarningTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $asha;
    private Customer $ravi;
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha', '9876543210');
        $this->ravi = $this->customer('Ravi', '9833333333');
        $this->coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Ten', 'code' => 'TEN', 'discount_type' => 'flat', 'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
    }

    /** W1 */
    public function test_each_row_carries_its_orders_open_orders_and_active_coupons(): void
    {
        $this->placeOrder($this->asha, 1, 'draft');
        $this->placeOrder($this->asha, 1, 'confirmed');
        $this->placeOrder($this->asha, 1, 'delivered');
        $cancelled = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->patch(self::A . "/orders/{$cancelled->id}/quick", ['status' => 'cancelled', 'payment_status' => 'pending', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $deleted = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->delete(self::A . "/orders/{$deleted->id}")->assertRedirect(); // soft-deleted: not counted
        Order::create(['store_id' => $this->otherStore->id, 'order_number' => 'ORD-B-1', 'customer_id' => $this->asha->id, // pre-C1 row of another store
            'order_date' => now()->toDateString(), 'subtotal' => 50, 'total' => 50, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed']);

        $this->issue($this->asha);                                        // active
        $this->issue($this->asha, ['expires_at' => now()->subDay()]);     // expired
        $this->issue($this->asha, ['used_at' => now()]);                  // used
        $other = Coupon::create(['store_id' => $this->otherStore->id, 'name' => 'B', 'code' => 'B', 'discount_type' => 'flat', 'discount_value' => 5, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $other->id, 'customer_id' => $this->asha->id, 'issued_at' => now(), 'expires_at' => now()->addDays(5)]);

        $rows = collect($this->props($this->get(self::A . '/customers'))['customers']['data'])->keyBy('name');
        $this->assertSame([4, 2, 1], $this->counts($rows['Asha']), 'orders (draft, confirmed, delivered, cancelled), open (draft + confirmed), active coupons');
        $this->assertSame([0, 0, 0], $this->counts($rows['Ravi']));
    }

    /** W2 */
    public function test_the_counts_cost_the_same_number_of_queries_for_any_page_size(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $c = $this->customer("Bulk {$i}", '96' . str_pad((string) $i, 8, '0', STR_PAD_LEFT));
            if ($i % 4 === 0) {
                $this->issue($c);
            }
        }
        $queries = function (int $perPage): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(self::A . "/customers?per_page={$perPage}")->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $queries(10); // warm-up: the first request of a test also loads things later requests reuse
        $this->assertSame($queries(5), $queries(42), 'no query per row');
        $this->assertSame($queries(42), $queries(5), 'either order');
    }

    /** W3 (option B, 2026-12-07: the customer's orders are finished - an open one would block the delete, see CustomerOpenOrdersDeleteTest) */
    public function test_deleting_is_unchanged_and_keeps_orders_coupons_and_the_stock_ledger(): void
    {
        $open = $this->placeOrder($this->asha, 2, 'confirmed');
        $this->patch(self::A . "/orders/{$open->id}/quick", ['status' => 'cancelled', 'payment_status' => 'pending', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $done = $this->placeOrder($this->asha, 1, 'delivered');
        $issuance = $this->issue($this->asha);
        $before = [Order::count(), OrderItem::count(), CouponIssuance::count(), StockMovement::count()];

        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('success', 'Customer deleted.');

        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $this->assertSame($before, [Order::count(), OrderItem::count(), CouponIssuance::count(), StockMovement::count()]);
        $this->assertNull($issuance->fresh()->used_at, 'the coupon stays unused');
        $this->assertSame(['cancelled', 'delivered'], [$open->fresh()->status, $done->fresh()->status]);
        $this->assertNotContains('Asha', array_column($this->props($this->get(self::A . '/customers'))['customers']['data'], 'name'));
    }

    /**
     * W4. Option B (2026-12-07): the app no longer deletes a customer with open orders (asserted first). A customer deleted
     * before that rule - the state set up directly here - may still have open orders: they stay open and can be finished.
     */
    public function test_an_open_order_of_a_deleted_customer_can_still_be_delivered_or_cancelled(): void
    {
        $one = $this->placeOrder($this->asha, 1, 'confirmed');
        $two = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('error');
        $this->assertNull($this->asha->fresh()->deleted_at, 'refused: the customer has open orders');
        $this->asha->delete(); // a customer deleted before the open-orders rule
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);

        $this->get(self::A . "/orders/{$one->id}")->assertOk();
        $this->patch(self::A . "/orders/{$one->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->patch(self::A . "/orders/{$two->id}/quick", ['status' => 'cancelled', 'payment_status' => 'pending', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(['delivered', 'cancelled'], [$one->fresh()->status, $two->fresh()->status]);
    }

    /** W5: ... and an active coupon can't be used on a new order (the customer can't be chosen) */
    public function test_a_deleted_customer_cannot_be_chosen_for_a_new_order(): void
    {
        $this->issue($this->asha);
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();

        $this->post(self::A . '/orders', [
            'customer_id' => $this->asha->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed', 'coupon_code' => 'TEN',
        ])->assertSessionHasErrors('customer_id');
        $this->assertSame(0, Order::count());
    }

    /** W6 */
    public function test_deleting_still_needs_customers_delete(): void
    {
        $this->actingAs($this->member('employee', null, 'emp@test.local')); // employee: create, read, update - no delete
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertForbidden();
        $this->assertNull($this->asha->fresh()->deleted_at);
    }

    // ------------------------------------------------------------------ helpers

    private function issue(Customer $customer, array $over = []): CouponIssuance
    {
        return CouponIssuance::create($over + ['coupon_id' => $this->coupon->id, 'customer_id' => $customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
    }

    private function counts(array $row): array
    {
        return [$row['orders_count'] ?? null, $row['open_orders_count'] ?? null, $row['active_coupons_count'] ?? null];
    }
}
