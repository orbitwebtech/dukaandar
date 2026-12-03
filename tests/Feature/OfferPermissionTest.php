<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 1 (D11): the new `offers` permission (create / read / update / delete). The owner has all of it; a manager
 * gets it by default; employees and sales staff get none. Every offers route is checked on the server (store.can), not
 * only hidden in the menu. As for coupons (F1), a user who may create or edit offers but not read them is sent back to the
 * form after saving instead of to the list they may not open.
 */
class OfferPermissionTest extends TestCase
{
    use StockLedgerFixtures;

    private const OFFER_PERMISSIONS = ['offers.create', 'offers.read', 'offers.update', 'offers.delete'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    private function member(string $role, ?array $permissions, string $email, ?Store $store = null): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => ($store ?? $this->store)->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    private function offer(string $name = 'Weekend 10%'): Offer
    {
        return Offer::create(['store_id' => $this->store->id, 'name' => $name, 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 10]);
    }

    private function payload(string $name = 'Saved by member'): array
    {
        return ['name' => $name, 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 15, 'active' => true];
    }

    /** Each route: [method, uri, permission it needs, request data]. A fresh offer per call (delete removes it). */
    private function routes(): array
    {
        $s = $this->s();

        return [
            'list' => fn () => ['GET', "{$s}/offers", 'offers.read', []],
            'create form' => fn () => ['GET', "{$s}/offers/create", 'offers.create', []],
            'create' => fn () => ['POST', "{$s}/offers", 'offers.create', $this->payload()],
            'edit form' => fn () => ['GET', "{$s}/offers/{$this->offer()->id}/edit", 'offers.update', []],
            'update' => fn () => ['PUT', "{$s}/offers/{$this->offer()->id}", 'offers.update', $this->payload()],
            'activate / deactivate' => fn () => ['POST', "{$s}/offers/{$this->offer()->id}/toggle", 'offers.update', []],
            'delete' => fn () => ['DELETE', "{$s}/offers/{$this->offer()->id}", 'offers.delete', []],
        ];
    }

    public function test_the_permission_catalog_and_role_defaults(): void
    {
        foreach (self::OFFER_PERMISSIONS as $permission) {
            $this->assertContains($permission, Permissions::all());
            $this->assertContains($permission, Permissions::defaultsFor('owner'));
            $this->assertContains($permission, Permissions::defaultsFor('manager'), "manager: {$permission}");
            $this->assertNotContains($permission, Permissions::defaultsFor('employee'), "employee: {$permission}");
            $this->assertNotContains($permission, Permissions::defaultsFor('sales'), "sales: {$permission}");
        }
        $this->assertSame(self::OFFER_PERMISSIONS, Permissions::grouped()['offers'], 'shown on the Team page as its own group');
        $this->assertSame(['products', 'categories', 'customers', 'orders', 'coupons', 'offers', 'purchases', 'reports', 'settings'],
            array_keys(array_diff_key(Permissions::grouped(), ['team' => 1])), 'next to coupons');
        $this->assertCount(count(array_unique(Permissions::all())), Permissions::all(), 'no duplicates');
    }

    public function test_each_offers_route_requires_its_permission(): void
    {
        $i = 0;
        foreach ($this->routes() as $label => $route) {
            [, , $permission] = $route();
            $none = $this->member('employee', [], 'none-' . (++$i) . '@test.local');
            $unrelated = $this->member('employee', array_values(array_diff(Permissions::all(), [$permission])), 'unrelated-' . $i . '@test.local');
            $only = $this->member('employee', [$permission], 'only-' . $i . '@test.local');

            foreach (['no permissions' => $none, 'every other permission' => $unrelated] as $who => $user) {
                [$method, $uri, , $data] = $route();
                $before = [Offer::count(), Offer::orderBy('id')->get(['id', 'name', 'active'])->toArray()];
                $this->actingAs($user)->call($method, $uri, $data)->assertForbidden();
                $this->assertSame($before, [Offer::count(), Offer::orderBy('id')->get(['id', 'name', 'active'])->toArray()], "{$label}, {$who}: nothing changed");
            }

            [$method, $uri, , $data] = $route();
            $response = $this->actingAs($only)->call($method, $uri, $data);
            $this->assertContains($response->getStatusCode(), [200, 302], "{$label}: allowed with {$permission} only");
            $response->assertSessionHasNoErrors();
        }
    }

    public function test_role_defaults_on_the_offers_list_and_the_shared_permissions(): void
    {
        $cases = [
            'owner' => [$this->owner, 200, true],
            'manager (defaults)' => [$this->member('manager', null, 'manager@test.local'), 200, true],
            'employee (defaults)' => [$this->member('employee', null, 'employee@test.local'), 403, false],
            'sales (defaults)' => [$this->member('employee', Permissions::defaultsFor('sales'), 'sales@test.local'), 403, false],
        ];
        foreach ($cases as $label => [$user, $status, $menu]) {
            $this->actingAs($user);
            $this->assertSame($status, $this->get("{$this->s()}/offers")->getStatusCode(), $label);
            $permissions = $this->get("{$this->s()}/dashboard")->assertOk()->viewData('page')['props']['auth']['currentStore']['permissions'];
            $this->assertSame($menu, in_array('offers.read', $permissions, true), "{$label}: the Offers menu item (offers.read shared with the page)");
        }
    }

    public function test_saving_without_offers_read_returns_to_the_form(): void
    {
        $this->actingAs($this->member('employee', ['offers.create', 'offers.update'], 'maker@test.local'));

        $this->post("{$this->s()}/offers", $this->payload('Made'))
            ->assertRedirect("{$this->s()}/offers/create")->assertSessionHas('success', 'Offer created.');
        $offer = Offer::where('name', 'Made')->sole();

        $this->put("{$this->s()}/offers/{$offer->id}", $this->payload('Changed'))
            ->assertRedirect("{$this->s()}/offers/{$offer->id}/edit")->assertSessionHas('success', 'Offer updated.');
        $this->assertSame('Changed', $offer->fresh()->name);
    }

    public function test_a_member_of_another_store_cannot_reach_this_stores_offers(): void
    {
        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Other', 'slug' => 'other', 'status' => 'active']);
        $offer = $this->offer();
        $this->actingAs($this->member('manager', Permissions::all(), 'elsewhere@test.local', $other));

        foreach ([['GET', "{$this->s()}/offers"], ['GET', "{$this->s()}/offers/{$offer->id}/edit"], ['POST', "{$this->s()}/offers/{$offer->id}/toggle"],
            ['DELETE', "{$this->s()}/offers/{$offer->id}"]] as [$method, $uri]) {
            $this->assertContains($this->call($method, $uri)->getStatusCode(), [403, 404], "{$method} {$uri}");
        }
        $this->assertTrue($offer->fresh()->active);
    }
}
