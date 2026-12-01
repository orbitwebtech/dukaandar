<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Medium #1 (Products): the product list and product page require products.read (route middleware
 * store.can:products.read), like every other protected route. Other product permissions are unchanged.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 *
 * Note: the isolated schema skips the migration that adds 'sales' to the store_user.role ENUM, so the
 * sales role's defaults are tested as an explicit permission list equal to Permissions::defaultsFor('sales').
 */
class ProductReadPermissionTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private Organization $org;
    private User $owner;
    private Store $store;
    private Store $otherStore;
    private Product $shirt;
    private Product $otherShirt;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $this->org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = $this->user('owner');
        $this->org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $this->org->id, 'name' => 'Test Store', 'slug' => 'test-store', 'status' => 'active']);
        $this->otherStore = Store::create(['organization_id' => $this->org->id, 'name' => 'Other Store', 'slug' => 'other-store', 'status' => 'active']);

        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT', 'barcode' => '8909999000001', 'type' => 'simple',
            'selling_price' => 250.5, 'cost_price' => 100.25, 'stock_qty' => 10, 'status' => 'active']);
        $this->otherShirt = Product::create(['store_id' => $this->otherStore->id, 'name' => 'Other Shirt', 'sku' => 'OTHER', 'type' => 'simple',
            'selling_price' => 99.5, 'stock_qty' => 3, 'status' => 'active']);
    }

    private function user(string $name): User
    {
        $this->n++;
        return User::create(['organization_id' => $this->org->id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => $name, 'email' => "{$name}{$this->n}@test.local", 'password' => 'password']);
    }

    /** A store member; $permissions null = the role's defaults apply. */
    private function member(string $role, ?array $permissions = null, ?Store $store = null): User
    {
        $u = $this->user($role);
        StoreUser::create(['store_id' => ($store ?? $this->store)->id, 'user_id' => $u->id, 'role' => $role, 'permissions' => $permissions]);
        return $u;
    }

    private function assertCanRead(User $u): void
    {
        $this->actingAs($u)->get(self::S . '/products')->assertOk();
        $this->actingAs($u)->get(self::S . "/products/{$this->shirt->id}")->assertOk();
    }

    private function assertCannotRead(User $u): void
    {
        $this->actingAs($u)->get(self::S . '/products')->assertForbidden();
        $this->actingAs($u)->get(self::S . "/products/{$this->shirt->id}")->assertForbidden();
    }

    // ------------------------------------------------------------------ who can read

    public function test_owner_can_open_the_product_list_and_a_product_page(): void
    {
        $this->assertCanRead($this->owner);
    }

    public function test_manager_with_default_permissions_can_read_products(): void
    {
        $this->assertCanRead($this->member('manager'));
    }

    public function test_employee_with_default_permissions_can_read_products(): void
    {
        $this->assertCanRead($this->member('employee'));
    }

    public function test_sales_default_permissions_can_read_products(): void
    {
        $this->assertCanRead($this->member('employee', Permissions::defaultsFor('sales')));
    }

    public function test_member_with_custom_permissions_including_products_read_can_read(): void
    {
        $this->assertCanRead($this->member('employee', ['products.read']));
    }

    // ------------------------------------------------------------------ who cannot

    public function test_member_without_products_read_gets_403_on_list_and_product_page(): void
    {
        $this->assertCannotRead($this->member('employee', ['orders.create', 'orders.read', 'customers.read']));
    }

    public function test_member_without_products_read_gets_403_with_search_and_filters(): void
    {
        $u = $this->member('employee', ['orders.read']);
        $this->actingAs($u)->get(self::S . '/products?search=Shirt&status=active&per_page=50')->assertForbidden();
    }

    public function test_member_with_empty_custom_permission_list_gets_403(): void
    {
        $this->assertCannotRead($this->member('employee', []));
    }

    public function test_403_response_does_not_leak_product_data(): void
    {
        $u = $this->member('employee', ['orders.read']);
        $r = $this->actingAs($u)->get(self::S . "/products/{$this->shirt->id}");
        $r->assertForbidden();
        $this->assertStringNotContainsString('Linen Shirt', $r->getContent());
        $this->assertStringNotContainsString('100.25', $r->getContent());
    }

    // ------------------------------------------------------------------ unchanged behaviour

    public function test_user_who_is_not_a_store_member_still_gets_403(): void
    {
        $u = $this->member('manager', null, $this->otherStore);   // member of a different store only
        $this->assertCannotRead($u);
    }

    public function test_product_of_another_store_is_still_404_for_an_authorised_member(): void
    {
        $this->actingAs($this->member('manager'))->get(self::S . "/products/{$this->otherShirt->id}")->assertNotFound();
        $this->actingAs($this->owner)->get(self::S . "/products/{$this->otherShirt->id}")->assertNotFound();
    }

    public function test_barcode_lookup_still_only_needs_orders_create(): void
    {
        $u = $this->member('employee', ['orders.create']);
        $this->actingAs($u)->getJson(self::S . '/products/lookup?code=8909999000001')->assertOk()->assertJson(['found' => true]);

        $none = $this->member('employee', ['products.read']);
        $this->actingAs($none)->getJson(self::S . '/products/lookup?code=8909999000001')->assertForbidden();
    }

    public function test_products_read_alone_does_not_grant_any_write_route(): void
    {
        $u = $this->member('employee', ['products.read']);
        $p = $this->shirt->id;
        $this->actingAs($u)->get(self::S . '/products/create')->assertForbidden();
        $this->actingAs($u)->post(self::S . '/products', ['name' => 'X', 'type' => 'simple', 'status' => 'active'])->assertForbidden();
        $this->actingAs($u)->get(self::S . "/products/{$p}/edit")->assertForbidden();
        $this->actingAs($u)->put(self::S . "/products/{$p}", ['name' => 'X', 'type' => 'simple', 'status' => 'active'])->assertForbidden();
        $this->actingAs($u)->post(self::S . "/products/{$p}/duplicate")->assertForbidden();
        $this->actingAs($u)->post(self::S . "/products/{$p}/adjust-stock", ['qty' => 1, 'type' => 'add'])->assertForbidden();
        $this->actingAs($u)->delete(self::S . "/products/{$p}")->assertForbidden();
        $this->actingAs($u)->get(self::S . '/products/import')->assertForbidden();
        $this->actingAs($u)->get(self::S . '/products/sample-csv')->assertForbidden();

        $this->assertSame('Linen Shirt', $this->shirt->fresh()->name);
        $this->assertSame(10, $this->shirt->fresh()->stock_qty);
        $this->assertSame(2, Product::count());
    }

    public function test_write_permissions_still_work_for_members_who_have_them(): void
    {
        $u = $this->member('manager');   // full product CRUD by default
        $p = $this->shirt->id;
        $this->actingAs($u)->get(self::S . '/products/create')->assertOk();
        $this->actingAs($u)->get(self::S . "/products/{$p}/edit")->assertOk();
        $this->actingAs($u)->get(self::S . '/products/import')->assertOk();
    }

    public function test_route_middleware_is_registered_on_exactly_the_two_read_routes(): void
    {
        $mw = fn (string $name) => app('router')->getRoutes()->getByName($name)->gatherMiddleware();
        $this->assertContains('store.can:products.read', $mw('products.index'));
        $this->assertContains('store.can:products.read', $mw('products.show'));
        $this->assertContains('store.can:orders.create', $mw('products.lookup'));
        $this->assertNotContains('store.can:products.read', $mw('products.lookup'));
    }
}
