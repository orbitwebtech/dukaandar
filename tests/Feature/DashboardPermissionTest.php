<?php

namespace Tests\Feature;

use App\Models\StoreUser;
use App\Models\User;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * F1 (P7 finding): every store member can open the dashboard (it is the page after login), but the server sends only
 * the data the member may see: orders and revenue with orders.read; the customer count, top customers and birthdays /
 * anniversaries with customers.read; low stock with products.read. Data that is not permitted is not computed and is
 * not in the page props at all.
 */
class DashboardPermissionTest extends TestCase
{
    use StockLedgerFixtures;

    private string $orderNumber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->orderNumber = $this->createOrder([$this->line($this->shirt, 2)])->order_number; // revenue, recent orders, a top customer
        $this->customer->update(['birthdate' => now()->addDays(5)->subYears(30)->toDateString()]); // an upcoming birthday
        $this->cap->update(['stock_qty' => 2]); // low stock (threshold 5)
    }

    private function member(?array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Dashboard Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => 'employee', 'permissions' => $permissions]);

        return $user;
    }

    /** [props, raw response body] of the dashboard for the current user. */
    private function dashboard(): array
    {
        $response = $this->get($this->s() . '/dashboard')->assertOk();
        $page = json_decode(json_encode($response->viewData('page')), true);
        $this->assertSame('Vendor/Dashboard', $page['component']);

        return [$page['props'], (string) $response->getContent()];
    }

    private const ORDER_STATS = ['totalRevenue', 'totalOrders', 'pendingPayments', 'avgOrderValue'];

    public function test_without_permissions_the_dashboard_opens_without_any_restricted_data(): void
    {
        $this->actingAs($this->member([], 'none@test.local'));

        [$props, $body] = $this->dashboard();

        $this->assertSame([], $props['stats']);
        $this->assertNull($props['recentOrders']);
        $this->assertNull($props['topCustomers']);
        $this->assertNull($props['upcomingCelebrations']);
        $this->assertNull($props['lowStockProducts']);
        foreach ([$this->orderNumber, 'Asha', '919999999991', 'Cap'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "{$secret} is not sent");
        }
    }

    public function test_orders_read_only_sends_the_orders_and_revenue_widgets(): void
    {
        $this->actingAs($this->member(['orders.read'], 'orders@test.local'));

        [$props] = $this->dashboard();

        $this->assertEqualsCanonicalizing(self::ORDER_STATS, array_keys($props['stats']));
        $this->assertGreaterThan(0, $props['stats']['totalRevenue']);
        $this->assertSame(1, $props['stats']['totalOrders']);
        $this->assertSame([$this->orderNumber], array_column($props['recentOrders'], 'order_number'));
        $this->assertNull($props['topCustomers']);
        $this->assertNull($props['upcomingCelebrations']);
        $this->assertNull($props['lowStockProducts']);
    }

    public function test_customers_read_only_sends_the_customer_widgets(): void
    {
        $this->actingAs($this->member(['customers.read'], 'customers@test.local'));

        [$props, $body] = $this->dashboard();

        $this->assertSame(['totalCustomers'], array_keys($props['stats']));
        $this->assertSame(2, $props['stats']['totalCustomers']);
        $this->assertSame(['Asha'], array_column($props['topCustomers'], 'name'));
        $this->assertSame(['Asha'], array_column($props['upcomingCelebrations'], 'name'));
        $this->assertNull($props['recentOrders']);
        $this->assertNull($props['lowStockProducts']);
        $this->assertStringNotContainsString($this->orderNumber, $body, 'no order data');
    }

    public function test_products_read_only_sends_the_low_stock_widget(): void
    {
        $this->actingAs($this->member(['products.read'], 'products@test.local'));

        [$props, $body] = $this->dashboard();

        $this->assertSame([], $props['stats']);
        $this->assertSame(['Cap'], array_column($props['lowStockProducts'], 'name'));
        $this->assertNull($props['recentOrders']);
        $this->assertNull($props['topCustomers']);
        $this->assertNull($props['upcomingCelebrations']);
        foreach ([$this->orderNumber, 'Asha', '919999999991'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "{$secret} is not sent");
        }
    }

    public function test_the_owner_and_the_default_roles_see_every_widget(): void
    {
        foreach (['owner' => null, 'employee (defaults)' => $this->member(null, 'employee@test.local')] as $who => $user) {
            $this->actingAs($user ?? $this->owner);

            [$props] = $this->dashboard();

            $this->assertEqualsCanonicalizing([...self::ORDER_STATS, 'totalCustomers'], array_keys($props['stats']), $who);
            $this->assertSame([$this->orderNumber], array_column($props['recentOrders'], 'order_number'), $who);
            $this->assertSame(['Asha'], array_column($props['topCustomers'], 'name'), $who);
            $this->assertSame(['Asha'], array_column($props['upcomingCelebrations'], 'name'), $who);
            $this->assertSame(['Cap'], array_column($props['lowStockProducts'], 'name'), $who);
        }
    }
}
