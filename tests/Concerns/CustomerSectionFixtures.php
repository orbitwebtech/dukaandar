<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;

/**
 * Customers audit Phase 2 (CU-M1..M6): the shared setup of the Customers section tests - store A (the acting store,
 * its owner) and store B (another organization), a simple product with stock, and helpers for members, customers and
 * orders. Use with BuildsIsolatedSqliteSchema (a fresh in-memory SQLite database per test).
 */
trait CustomerSectionFixtures
{
    protected const A = '/store/store-a';

    protected User $owner;
    protected Store $store;
    protected Store $otherStore;
    protected Product $shirt;

    protected function setUpCustomerSection(): void
    {
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $orgA = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $orgA->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'password']);
        $orgA->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $orgA->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);

        $orgB = Organization::create(['name' => 'Org B', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->otherStore = Store::create(['organization_id' => $orgB->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $this->shirt = Product::create([
            'store_id' => $this->store->id, 'name' => 'Linen Shirt', 'type' => 'simple', 'sku' => 'SKU-SHIRT',
            'selling_price' => 100, 'tax_rate' => 0, 'stock_qty' => 1000, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);

        $this->actingAs($this->owner);
    }

    /** A member of store A with a role and (null = the role's defaults) an explicit permission list. */
    protected function member(string $role, ?array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    /** A customer of store A (or $store); $number is the national part of a +91 number. */
    protected function customer(string $name, string $number, array $attributes = [], ?Store $store = null): Customer
    {
        return Customer::create(['store_id' => ($store ?? $this->store)->id, 'name' => $name, 'whatsapp' => '+91' . $number] + $attributes);
    }

    /** An order created through the app (POST /orders), so stock, stats and coupons are handled as in real use. */
    protected function placeOrder(Customer $customer, int $qty, string $status, array $over = []): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::A . '/orders', array_merge([
            'customer_id' => $customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => 100]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
        ], $over))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    /** The props of an Inertia page response. */
    protected function props($response): array
    {
        return json_decode(json_encode($response->viewData('page')['props']), true);
    }
}
