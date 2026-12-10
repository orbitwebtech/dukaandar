<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M1: the customer profile's Orders / Spent / Last Order tiles used to be added up in the browser
 * from EVERY order - drafts and cancelled orders included - with the date the order was entered (created_at), so they
 * disagreed with the customer list and the dashboard. The profile now shows the customer's saved totals
 * (total_orders, total_spent, last_order_date - Customer::updateStats: confirmed and delivered orders of this store,
 * the last order = the latest ORDER date), the very figures of the list and the dashboard; the order history still
 * lists every order, each with its order date. The page itself is checked by the SSR harness; this test checks the
 * figures it is given stay right through the order lifecycle.
 */
class CustomerProfileStatsTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha', '9876543210');
    }

    /** M1-1 */
    public function test_only_confirmed_and_delivered_orders_count_and_the_last_order_is_the_latest_order_date(): void
    {
        $this->placeOrder($this->asha, 1, 'confirmed', ['order_date' => now()->subDays(5)->toDateString()]);  // 100
        $this->placeOrder($this->asha, 2, 'delivered', ['order_date' => now()->subDays(2)->toDateString()]);  // 200
        $this->placeOrder($this->asha, 4, 'delivered', ['order_date' => now()->subDays(40)->toDateString()]); // 400, entered last, dated earliest
        $this->placeOrder($this->asha, 3, 'draft');                                                            // 300, today
        $cancelled = $this->placeOrder($this->asha, 5, 'confirmed');                                           // 500, today
        $this->cancel($cancelled);

        $this->assertFigures(3, '700.00', now()->subDays(2)->toDateString());
        $profile = $this->profile();
        $this->assertCount(5, $profile['customer']['orders'], 'the history still lists every order');
        $this->assertSame(
            [now()->toDateString(), now()->toDateString(), now()->subDays(2)->toDateString(), now()->subDays(5)->toDateString(), now()->subDays(40)->toDateString()],
            array_column($profile['customer']['orders'], 'order_date'),
            'each order with its order date (the history shows it), latest first'
        );
    }

    /** M1-2 */
    public function test_the_figures_follow_cancel_reactivate_deliver_delete_and_a_change_of_customer(): void
    {
        $ravi = $this->customer('Ravi', '9833333333');
        $a = $this->placeOrder($this->asha, 1, 'confirmed', ['order_date' => now()->subDays(3)->toDateString()]);
        $b = $this->placeOrder($this->asha, 2, 'confirmed', ['order_date' => now()->subDay()->toDateString()]);
        $this->assertFigures(2, '300.00', now()->subDay()->toDateString());

        $this->cancel($b);
        $this->assertFigures(1, '100.00', now()->subDays(3)->toDateString());

        $this->patch(self::A . "/orders/{$b->id}/quick", ['status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->patch(self::A . "/orders/{$b->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertFigures(2, '300.00', now()->subDay()->toDateString());

        $edit = $this->props($this->get(self::A . "/orders/{$a->id}/edit"));
        $this->put(self::A . "/orders/{$a->id}", [
            'customer_id' => $ravi->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->subDays(3)->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed', 'order_version' => $edit['orderVersion'] ?? null,
        ])->assertSessionHasNoErrors();
        $this->assertFigures(1, '200.00', now()->subDay()->toDateString());
        $this->assertFigures(1, '100.00', now()->subDays(3)->toDateString(), $ravi);

        $this->delete(self::A . "/orders/{$b->id}")->assertRedirect();
        $this->assertFigures(0, '0.00', null);
        $this->assertCount(0, $this->profile()['customer']['orders'], 'a deleted order leaves the history');
    }

    /** M1-3 */
    public function test_an_order_of_another_store_never_counts_or_shows(): void
    {
        $this->placeOrder($this->asha, 1, 'delivered');
        // a row saved before Orders C1 could point at this customer from another store
        Order::create(['store_id' => $this->otherStore->id, 'order_number' => 'ORD-B-1', 'customer_id' => $this->asha->id,
            'order_date' => now()->toDateString(), 'subtotal' => 9000, 'total' => 9000, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered']);
        $this->asha->updateStats();

        $this->assertFigures(1, '100.00', now()->toDateString());
        $this->assertCount(1, $this->profile()['customer']['orders']);
    }

    /** M1-4 */
    public function test_a_customer_without_counted_orders_has_zero_figures(): void
    {
        $this->assertFigures(0, '0.00', null);
        $this->placeOrder($this->asha, 2, 'draft');
        $this->assertFigures(0, '0.00', null);
        $this->assertCount(1, $this->profile()['customer']['orders'], 'the draft is listed');
    }

    // ------------------------------------------------------------------ helpers

    private function profile(?Customer $customer = null): array
    {
        return $this->props($this->get(self::A . '/customers/' . ($customer ?? $this->asha)->id)->assertOk());
    }

    private function cancel(Order $order): void
    {
        $this->patch(self::A . "/orders/{$order->id}/quick", ['status' => 'cancelled', 'payment_status' => 'pending', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
    }

    /**
     * The profile's figures equal the expected values, the customer list row, the dashboard's top-customer row and a
     * recount of the customer's confirmed + delivered orders of this store.
     */
    private function assertFigures(int $orders, string $spent, ?string $last, ?Customer $customer = null): void
    {
        $customer ??= $this->asha;
        $profile = $this->profile($customer)['customer'];
        $figures = [$profile['total_orders'], $profile['total_spent'], $profile['last_order_date']];
        $this->assertSame([$orders, $spent, $last], $figures, 'profile figures');

        $row = collect($this->props($this->get(self::A . '/customers?per_page=100'))['customers']['data'])->firstWhere('id', $customer->id);
        $this->assertSame($figures, [$row['total_orders'], $row['total_spent'], $row['last_order_date']], 'same as the customer list');

        $top = collect($this->props($this->get(self::A . '/dashboard'))['topCustomers'])->firstWhere('id', $customer->id);
        if ($orders > 0) {
            $this->assertSame([$orders, $spent], [$top['total_orders'], $top['total_spent']], 'same as the dashboard');
        } else {
            $this->assertNull($top, 'not a top customer without counted orders');
        }

        $counted = Order::where('customer_id', $customer->id)->where('store_id', $this->store->id)->whereIn('status', ['confirmed', 'delivered']);
        $this->assertSame($orders, $counted->count(), 'recount');
        $this->assertSame((float) $spent, (float) $counted->sum('total'), 'recount');
    }
}
