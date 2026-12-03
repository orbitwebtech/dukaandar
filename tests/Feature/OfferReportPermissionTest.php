<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderOffer;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Permissions;
use Carbon\Carbon;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers P6: the Offer Report, its orders page and its CSV need reports.read - nothing else, and nothing less. A member who can
 * read reports sees the offers' names and amounts only (never their settings - Q14); whether the page links to the offer
 * (offers.update) or the orders (orders.read) follows the permissions shared with every page.
 */
class OfferReportPermissionTest extends TestCase
{
    use StockLedgerFixtures;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        // the hardest moment for "this month": 30 Nov 19:00 UTC is already 1 Dec 00:30 in the shop (IST). The order is dated on
        // the shop's calendar, as the order form dates it, so the report's default period (this month, IST) always holds it
        $this->travelTo(Carbon::parse('2026-11-30 19:00:00', 'UTC'));
        $this->setUpLedgerFixtures();
        $this->offer = Offer::create(['store_id' => $this->store->id, 'name' => 'Shirt 10%', 'type' => 'percent_off', 'applies_to' => 'products',
            'discount_value' => 10, 'max_discount' => 500, 'active' => true, 'priority' => 0]);
        $order = Order::create(['store_id' => $this->store->id, 'order_number' => 'ORD-0001', 'customer_id' => $this->customer->id,
            'sales_user_id' => $this->owner->id, 'order_date' => BusinessTime::today(), 'subtotal' => 450, 'discount_amount' => 0, 'tax_total' => 0,
            'shipping_cost' => 0, 'total' => 450, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed']);
        OrderOffer::create(['order_id' => $order->id, 'offer_id' => $this->offer->id, 'kind' => 'item', 'position' => 0, 'name' => 'Shirt 10%',
            'type' => 'percent_off', 'terms' => ['v' => 1], 'discount_amount' => 50]);
    }

    private function member(string $role, ?array $permissions, string $email, ?Store $store = null): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => ($store ?? $this->store)->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    private function uris(): array
    {
        return ["{$this->s()}/reports/offers", "{$this->s()}/reports/offers/{$this->offer->id}", "{$this->s()}/reports/offers/export"];
    }

    public function test_every_offer_report_route_needs_reports_read(): void
    {
        $none = $this->member('employee', [], 'none@test.local');
        $allButReports = $this->member('manager', array_values(array_diff(Permissions::all(), ['reports.read'])), 'all-but@test.local');
        $only = $this->member('employee', ['reports.read'], 'only@test.local');

        foreach ($this->uris() as $uri) {
            $this->actingAs($none)->get($uri)->assertForbidden();
            $this->actingAs($allButReports)->get($uri)->assertForbidden();
            $this->actingAs($only)->get($uri)->assertOk();
        }
    }

    public function test_role_defaults(): void
    {
        $this->actingAs($this->owner)->get($this->uris()[0])->assertOk();
        // the role defaults (null = the role's own list, Permissions::defaultsFor): a manager and an employee read reports
        // (the sales role's defaults have no reports.read; the isolated test schema has no sales role - see the members above)
        $this->actingAs($this->member('manager', null, 'manager@test.local'))->get($this->uris()[0])->assertOk();
        $this->actingAs($this->member('employee', null, 'employee@test.local'))->get($this->uris()[0])->assertOk();
    }

    public function test_a_member_of_another_store_cannot_reach_this_stores_offer_report(): void
    {
        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Other', 'slug' => 'other', 'status' => 'active']);
        $this->actingAs($this->member('manager', Permissions::all(), 'elsewhere@test.local', $other));

        foreach ($this->uris() as $uri) {
            $this->assertContains($this->get($uri)->getStatusCode(), [403, 404], $uri);
        }
    }

    public function test_a_reports_only_member_sees_names_and_amounts_never_the_settings_nor_the_links(): void
    {
        $this->actingAs($this->member('employee', ['reports.read'], 'reader@test.local'));

        $page = json_decode(json_encode($this->get($this->uris()[0])->assertOk()->viewData('page')), true);
        $this->assertSame(['offer_id', 'name', 'type', 'status', 'orders', 'units', 'discount', 'order_value', 'avg_discount', 'tiers'], array_keys($page['props']['rows'][0]));
        $json = json_encode($page['props']['rows']);
        $this->assertStringNotContainsString('max_discount', $json);
        $this->assertStringNotContainsString('500', $json);
        // the page decides its links from the permissions every page receives: neither offers.update nor orders.read here
        $this->assertSame(['reports.read'], $page['props']['auth']['currentStore']['permissions']);

        $drill = json_decode(json_encode($this->get($this->uris()[1])->assertOk()->viewData('page')), true)['props'];
        $this->assertSame(['offer_id', 'name', 'type', 'status'], array_keys($drill['offer']));
    }
}
