<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * F1 (P7 finding): the customer, order and coupon read routes require their existing read permission on the server
 * (store.can), not only a hidden menu item. A user who may create but not read is sent back to the create form after a
 * successful save, instead of to a page they may not open.
 */
class StoreRoutePermissionTest extends TestCase
{
    use StockLedgerFixtures;

    private Order $order;
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->order = $this->createOrder([$this->line($this->cap, 1)]);
        $this->coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Festive', 'code' => 'FEST10', 'discount_type' => 'flat', 'discount_value' => 10]);
    }

    private function member(string $role, ?array $permissions, string $email, ?Store $store = null): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => ($store ?? $this->store)->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    /** The seven routes, each with the permission it requires and text only its data contains. */
    private function routes(): array
    {
        $s = $this->s();

        return [
            'customer list' => ["{$s}/customers", 'customers.read', 'Asha'],
            'customer CSV export' => ["{$s}/customers-export", 'customers.read', 'Asha'],
            'customer details' => ["{$s}/customers/{$this->customer->id}", 'customers.read', 'Asha'],
            'order list' => ["{$s}/orders", 'orders.read', $this->order->order_number],
            'order details' => ["{$s}/orders/{$this->order->id}", 'orders.read', $this->order->order_number],
            'invoice PDF' => ["{$s}/orders/{$this->order->id}/invoice-pdf", 'orders.read', null],
            'coupon list' => ["{$s}/coupons", 'coupons.read', 'FEST10'],
        ];
    }

    private function body($response): string
    {
        return $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
    }

    public function test_each_route_requires_its_read_permission_including_direct_requests(): void
    {
        foreach ($this->routes() as $label => [$uri, $permission, $secret]) {
            $none = $this->member('employee', [], "none-{$permission}-" . md5($label) . '@test.local');
            $unrelated = $this->member('employee', array_values(array_diff(Permissions::all(), [$permission])), "unrelated-" . md5($label) . '@test.local');
            $only = $this->member('employee', [$permission], "only-" . md5($label) . '@test.local');

            foreach (['no permissions' => $none, 'every other permission' => $unrelated] as $who => $user) {
                $this->actingAs($user);
                $response = $this->get($uri);
                $this->assertSame(403, $response->getStatusCode(), "{$label}, {$who}");
                if ($secret !== null) {
                    $this->assertStringNotContainsString($secret, $this->body($response), "{$label}, {$who}: none of its data");
                }
                $this->assertStringNotContainsString('text/csv', (string) $response->headers->get('Content-Type'), "{$label}, {$who}: no CSV");
                $this->assertStringNotContainsString('application/pdf', (string) $response->headers->get('Content-Type'), "{$label}, {$who}: no PDF");
            }

            $this->actingAs($only);
            $response = $this->get($uri);
            $this->assertSame(200, $response->getStatusCode(), "{$label}, only {$permission}");
            if ($secret !== null) {
                $this->assertStringContainsString($secret, $this->body($response), "{$label}: its data for {$permission}");
            }
        }
    }

    public function test_owner_manager_and_the_default_roles(): void
    {
        $cases = [
            'owner' => [null, ['customers.read' => 200, 'orders.read' => 200, 'coupons.read' => 200]],
            'manager (defaults)' => [$this->member('manager', null, 'manager@test.local'), ['customers.read' => 200, 'orders.read' => 200, 'coupons.read' => 200]],
            'employee (defaults)' => [$this->member('employee', null, 'employee@test.local'), ['customers.read' => 200, 'orders.read' => 200, 'coupons.read' => 403]],
            'sales (defaults)' => [$this->member('employee', Permissions::defaultsFor('sales'), 'sales@test.local'), ['customers.read' => 200, 'orders.read' => 200, 'coupons.read' => 403]],
        ];
        foreach ($cases as $who => [$user, $expected]) {
            $this->actingAs($user ?? $this->owner);
            foreach ($this->routes() as $label => [$uri, $permission]) {
                $this->assertSame($expected[$permission], $this->get($uri)->getStatusCode(), "{$who}: {$label}");
            }
        }
    }

    public function test_other_stores_non_members_and_guests(): void
    {
        // another store of the same organisation, with its own customer and order
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling-store', 'status' => 'active']);
        $theirs = $this->product(['name' => 'Their Shirt', 'sku' => 'THEIR-1', 'stock_qty' => 5], $sibling);
        $theirCustomer = Customer::create(['store_id' => $sibling->id, 'name' => 'Their Customer', 'whatsapp' => '919999999995']);
        $before = (int) Order::max('id');
        $this->post('/store/sibling-store/orders', ['customer_id' => $theirCustomer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $theirs->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 99.5]], 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered'])
            ->assertSessionHasNoErrors();
        $theirOrder = Order::where('id', '>', $before)->sole();
        $s = $this->s();

        // the owner, through THIS store's URL, cannot reach the other store's records
        foreach (["{$s}/customers/{$theirCustomer->id}", "{$s}/orders/{$theirOrder->id}", "{$s}/orders/{$theirOrder->id}/invoice-pdf"] as $uri) {
            $this->get($uri)->assertNotFound();
        }

        // a member of this store only, with every permission, is refused the other store's routes
        $this->actingAs($this->member('manager', Permissions::all(), 'only-here@test.local'));
        foreach (['/store/sibling-store/customers', '/store/sibling-store/customers-export', "/store/sibling-store/customers/{$theirCustomer->id}",
            '/store/sibling-store/orders', "/store/sibling-store/orders/{$theirOrder->id}", "/store/sibling-store/orders/{$theirOrder->id}/invoice-pdf", '/store/sibling-store/coupons'] as $uri) {
            $this->get($uri)->assertForbidden();
        }

        // a store of another organisation
        $otherOrg = Organization::create(['name' => 'Other Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        Store::create(['organization_id' => $otherOrg->id, 'name' => 'Foreign', 'slug' => 'foreign-store', 'status' => 'active']);
        $this->actingAs($this->owner);
        $this->get('/store/foreign-store/customers')->assertForbidden();
        $this->get('/store/foreign-store/orders')->assertForbidden();

        Auth::logout();
        foreach ($this->routes() as $label => [$uri]) {
            $this->get($uri)->assertRedirect('/login');
        }
    }

    public function test_creating_an_order_without_orders_read_returns_to_a_new_order_form_with_its_number(): void
    {
        $this->actingAs($this->member('employee', ['orders.create'], 'order-maker@test.local'));
        $before = (int) Order::max('id');

        $response = $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->shirt, 2)]));

        $order = Order::where('id', '>', $before)->sole();
        $response->assertRedirect($this->s() . '/orders/create');
        $response->assertSessionHas('success', "Order {$order->order_number} created successfully.");
        $this->assertSame(48, (int) $this->shirt->fresh()->stock_qty, 'the order was saved and delivered');
        $page = $this->get($response->headers->get('Location'))->assertOk();
        $this->assertSame('Vendor/Orders/Form', $page->viewData('page')['component']);
        $this->get($this->s() . "/orders/{$order->id}")->assertForbidden();
    }

    public function test_creating_an_order_with_orders_read_still_opens_the_order(): void
    {
        $this->actingAs($this->member('employee', ['orders.create', 'orders.read'], 'order-reader@test.local'));
        $before = (int) Order::max('id');

        $response = $this->post($this->s() . '/orders', $this->orderPayload([$this->line($this->shirt, 1)]));

        $order = Order::where('id', '>', $before)->sole();
        $response->assertRedirect($this->s() . "/orders/{$order->id}");
        $response->assertSessionHas('success', 'Order created successfully.');
    }

    public function test_creating_a_customer_without_customers_read_returns_to_a_new_customer_form(): void
    {
        $this->actingAs($this->member('employee', ['customers.create'], 'customer-maker@test.local'));

        $response = $this->post($this->s() . '/customers', ['name' => 'Meera', 'whatsapp' => '919999999977']);

        $this->assertNotNull(Customer::where('store_id', $this->store->id)->where('name', 'Meera')->first(), 'saved');
        $response->assertRedirect($this->s() . '/customers/create');
        $response->assertSessionHas('success', 'Customer added successfully.');
        $page = $this->get($response->headers->get('Location'))->assertOk();
        $this->assertSame('Vendor/Customers/Form', $page->viewData('page')['component']);
        $this->assertStringNotContainsString('Asha', (string) $page->getContent(), 'no other customer on the form');

        $this->actingAs($this->member('employee', ['customers.create', 'customers.read'], 'customer-reader@test.local'));
        $this->post($this->s() . '/customers', ['name' => 'Neha', 'whatsapp' => '919999999978'])
            ->assertRedirect($this->s() . '/customers')->assertSessionHas('success', 'Customer added successfully.');
    }

    public function test_creating_a_coupon_without_coupons_read_returns_to_a_new_coupon_form(): void
    {
        $this->actingAs($this->member('employee', ['coupons.create'], 'coupon-maker@test.local'));
        $data = ['name' => 'Summer', 'code' => 'SUMMER5', 'discount_type' => 'percent', 'discount_value' => 5, 'valid_days' => 30, 'active' => true];

        $response = $this->post($this->s() . '/coupons', $data);

        $this->assertNotNull(Coupon::where('store_id', $this->store->id)->where('code', 'SUMMER5')->first(), 'saved');
        $response->assertRedirect($this->s() . '/coupons/create');
        $response->assertSessionHas('success', 'Coupon created.');
        $page = $this->get($response->headers->get('Location'))->assertOk();
        $this->assertSame('Vendor/Coupons/Form', $page->viewData('page')['component']);
        $this->assertStringNotContainsString('FEST10', (string) $page->getContent(), 'no other coupon on the form');

        $this->actingAs($this->member('employee', ['coupons.create', 'coupons.read'], 'coupon-reader@test.local'));
        $this->post($this->s() . '/coupons', ['code' => 'WINTER5'] + $data)
            ->assertRedirect($this->s() . '/coupons')->assertSessionHas('success', 'Coupon created.');
    }
}
