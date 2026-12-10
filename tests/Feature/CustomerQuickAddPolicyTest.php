<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers Phase B (FA-M2, decision B - keep): the order form's quick-add customer needs only the order permission
 * (orders.create to create an order, orders.update to edit one) - not customers.create. These tests pin that decision
 * for a custom role, and that a quick-add number of an existing customer is still refused (no duplicate customer).
 */
class CustomerQuickAddPolicyTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    /** A custom role: orders only - no customers.* permission at all. */
    private const ORDERS_ONLY = ['orders.create', 'orders.read', 'orders.update'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
    }

    /** QA1 */
    public function test_a_role_with_orders_create_but_without_customers_create_can_quick_add_a_customer_on_a_new_order(): void
    {
        $this->actingAs($this->member('employee', self::ORDERS_ONLY, 'orders-only@test.local'));

        $this->post(self::A . '/orders', $this->quickAdd('Walk-in Meera', '98765 43210'))
            ->assertSessionHasNoErrors()->assertRedirect();

        $meera = Customer::where('name', 'Walk-in Meera')->firstOrFail();
        $this->assertSame(['+919876543210', $this->store->id], [$meera->whatsapp, $meera->store_id]);
        $this->assertSame($meera->id, Order::latest('id')->value('customer_id'), 'the new order belongs to the quick-added customer');
    }

    /** QA2 */
    public function test_a_role_without_orders_create_gets_403_and_no_customer_is_created(): void
    {
        // customers.create alone is not enough: the order route decides
        $this->actingAs($this->member('employee', ['orders.read', 'orders.update', 'customers.create', 'customers.read'], 'no-orders-create@test.local'));

        $this->post(self::A . '/orders', $this->quickAdd('Walk-in Meera', '98765 43210'))->assertForbidden();

        $this->assertSame(0, Customer::count());
        $this->assertSame(0, Order::count());
    }

    /** QA3 */
    public function test_a_quick_add_with_an_existing_customers_number_is_refused_without_a_duplicate(): void
    {
        $this->customer('Asha', '9876543210');
        $this->actingAs($this->member('employee', self::ORDERS_ONLY, 'orders-only@test.local'));

        foreach (['98765 43210', '+91 98765 43210', '098765 43210'] as $typed) {
            $this->post(self::A . '/orders', $this->quickAdd('Asha Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => 'This WhatsApp number already belongs to Asha. Select them from the customer list instead.']);
        }

        $this->assertSame(['Asha'], Customer::pluck('name')->all(), 'no second customer');
        $this->assertSame(0, Order::count(), 'no order either');
    }

    /** QA4 */
    public function test_editing_an_order_follows_the_same_rules(): void
    {
        $asha = $this->customer('Asha', '9876543210');
        $order = $this->placeOrder($asha, 1, 'confirmed');

        // orders.update without customers.create: the quick-add customer is created and the order moved to them
        $this->actingAs($this->member('employee', self::ORDERS_ONLY, 'orders-only@test.local'));
        $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Walk-in Ravi', '98111 11111'))
            ->assertSessionHasNoErrors()->assertRedirect();
        $ravi = Customer::where('name', 'Walk-in Ravi')->firstOrFail();
        $this->assertSame(['+919811111111', $ravi->id], [$ravi->whatsapp, $order->fresh()->customer_id]);

        // an existing customer's number: refused, nothing changed
        $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Asha Again', '98765 43210'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => 'This WhatsApp number already belongs to Asha. Select them from the customer list instead.']);
        $this->assertSame(2, Customer::count());
        $this->assertSame($ravi->id, $order->fresh()->customer_id);

        // without orders.update: 403, no customer
        $this->actingAs($this->member('employee', ['orders.create', 'orders.read', 'customers.create', 'customers.read'], 'no-orders-update@test.local'));
        $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Walk-in Lata', '98222 22222'))->assertForbidden();
        $this->assertSame(2, Customer::count());
        $this->assertSame($ravi->id, $order->fresh()->customer_id);
    }

    private function quickAdd(string $name, string $whatsapp): array
    {
        return [
            'customer_id' => null,
            'new_customer' => ['name' => $name, 'whatsapp' => $whatsapp],
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ];
    }
}
