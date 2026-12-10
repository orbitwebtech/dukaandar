<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Support\Permissions;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M6: the customer list and profile showed Add / Edit / Delete / Mark as Reviewed to everyone - an
 * employee or salesperson (no customers.delete) clicked Delete and got a 403 page. The pages now hide each button
 * without its permission, like Products, Orders and Purchases (checked on the rendered pages by the SSR harness).
 * Hiding is not the protection: this test shows every customer route still refuses a user without its permission -
 * with nothing written - and accepts a user with it, and that the pages get the permission list the buttons use.
 */
class CustomerPermissionButtonsTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private const CUSTOMER_PERMISSIONS = ['customers.create', 'customers.read', 'customers.update', 'customers.delete'];

    private Customer $asha;
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha', '9876543210', ['city' => 'Surat']);
        $this->coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Ten', 'code' => 'TEN', 'discount_type' => 'flat', 'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
    }

    /** B1 */
    public function test_every_customer_route_refuses_a_user_without_its_permission_and_writes_nothing(): void
    {
        foreach ($this->routes() as $label => [$permissions, $method, $path, $data]) {
            // NR-3: a route needing several permissions is refused without ANY one of them
            foreach ((array) $permissions as $permission) {
                $others = array_values(array_diff([...self::CUSTOMER_PERMISSIONS, 'coupons.update'], [$permission]));
                $this->actingAs($this->member('employee', $others, "without-{$label}-{$permission}@test.local"));
                $before = $this->snapshot();

                $this->call($method, self::A . $path, $data)->assertForbidden();
                $this->assertSame($before, $this->snapshot(), "{$label} without {$permission}: nothing written");
            }
        }
    }

    /** B2 */
    public function test_every_customer_route_accepts_a_user_with_its_permission(): void
    {
        foreach ($this->routes() as $label => [$permissions, $method, $path, $data]) {
            $this->actingAs($this->member('employee', (array) $permissions, "with-{$label}@test.local"));
            $status = $this->call($method, self::A . $path, $data)->baseResponse->getStatusCode(); // the export is a streamed response
            $this->assertContains($status, [200, 302], "{$label}: allowed ({$status})");
        }
        $this->assertSame('Asha P', $this->asha->fresh()->name, 'the update ran');
        $this->assertSame(1, CouponIssuance::count(), 'the coupon was issued');
    }

    /** B3 */
    public function test_the_pages_get_the_permission_list_the_buttons_use(): void
    {
        $cases = [
            'owner' => [$this->owner, Permissions::all()],
            'employee' => [$this->member('employee', null, 'emp@test.local'), ['customers.create', 'customers.read', 'customers.update']],
            'read-only' => [$this->member('employee', ['customers.read'], 'ro@test.local'), ['customers.read']],
        ];
        foreach ($cases as $who => [$user, $expected]) {
            $this->actingAs($user);
            foreach (['/customers', "/customers/{$this->asha->id}"] as $path) {
                $perms = $this->props($this->get(self::A . $path)->assertOk())['auth']['currentStore']['permissions'];
                foreach (self::CUSTOMER_PERMISSIONS as $p) {
                    $this->assertSame(in_array($p, $expected, true), in_array($p, $perms, true), "{$who} {$path}: {$p}");
                }
            }
        }
    }

    // ------------------------------------------------------------------ helpers

    /** label => [permission (or the list of permissions it needs), method, path, data] - every route of the Customers section. */
    private function routes(): array
    {
        $id = $this->asha->id;

        return [
            'index' => ['customers.read', 'GET', '/customers', []],
            'export' => ['customers.read', 'GET', '/customers-export', []],
            'show' => ['customers.read', 'GET', "/customers/{$id}", []],
            'label' => ['customers.read', 'GET', "/customers/{$id}/label", []],
            'create' => ['customers.create', 'GET', '/customers/create', []],
            'store' => ['customers.create', 'POST', '/customers', ['name' => 'New One', 'whatsapp' => '9822222222']],
            'edit' => ['customers.update', 'GET', "/customers/{$id}/edit", []],
            'update' => ['customers.update', 'PUT', "/customers/{$id}", ['name' => 'Asha P', 'whatsapp' => '9876543210']],
            'toggle-reviewed' => ['customers.update', 'POST', "/customers/{$id}/toggle-reviewed", []],
            // NR-3: issuing a coupon to a customer also needs customers.read
            'issue-coupon' => [['coupons.update', 'customers.read'], 'POST', "/customers/{$id}/issue-coupon", ['coupon_id' => $this->coupon->id]],
            'destroy' => ['customers.delete', 'DELETE', "/customers/{$id}", []],
        ];
    }

    private function snapshot(): array
    {
        return [
            Customer::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            CouponIssuance::count(),
        ];
    }
}
