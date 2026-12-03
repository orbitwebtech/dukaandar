<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Admin Organizations list (/admin/organizations): each organization's owner phone comes from the owner's user
 * profile (users.phone, via Organization::owner()), loaded together with the owner's name and email in the single
 * eager-loaded owner query, never one query per organization. Organizations without an owner (or with an owner
 * without a phone) send no phone; the page shows "—" for them.
 */
class AdminOrganizationOwnerPhoneTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $admin = User::create(['system_role' => 'super_admin', 'name' => 'Platform Admin', 'email' => 'admin@test.local',
            'password' => 'password', 'email_verified_at' => now()]);
        $this->actingAs($admin);
    }

    /** An organization, optionally with an owner user whose profile phone is $phone. */
    private function org(string $name, bool $withOwner = true, ?string $phone = null, ?string $storePhone = null): Organization
    {
        $org = new Organization(['name' => $name, 'status' => 'active', 'max_stores' => 1]);
        $org->created_at = Carbon::parse('2026-12-01 10:00:00')->addMinutes(++$this->seq); // newest first = creation order reversed
        $org->save();

        if ($withOwner) {
            $owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'name' => "{$name} Owner",
                'email' => "owner{$this->seq}@test.local", 'phone' => $phone, 'password' => 'password', 'email_verified_at' => now()]);
            $org->update(['owner_user_id' => $owner->id]);
        }
        if ($storePhone !== null) {
            Store::create(['organization_id' => $org->id, 'name' => "{$name} Store", 'slug' => "store-{$this->seq}",
                'phone' => $storePhone, 'status' => 'active']);
        }

        return $org;
    }

    /** [paginator prop, SQL of every query the request ran]. */
    private function list(string $query = ''): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $response = $this->get('/admin/organizations' . ($query !== '' ? '?' . $query : ''))->assertOk();
        $page = json_decode(json_encode($response->viewData('page')), true);
        $this->assertSame('Admin/Organizations/Index', $page['component']);

        return [$page['props']['organizations'], $sql];
    }

    private static function row(array $paginator, string $name): array
    {
        foreach ($paginator['data'] as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }
        self::fail("{$name} is not on the page");
    }

    public function test_the_owner_phone_comes_from_the_owner_user_profile(): void
    {
        $this->org('Shivam Enterprises', true, '+919876543210');

        [$list] = $this->list();
        $row = self::row($list, 'Shivam Enterprises');

        $this->assertSame('+919876543210', $row['owner']['phone']);
        $this->assertArrayNotHasKey('phone', $row, 'the organization record itself carries no phone');
    }

    public function test_the_owner_phone_is_used_even_when_the_store_phone_differs(): void
    {
        $this->org('Mehta Boutique', true, '+919876599999', '+910000000000');

        [$list] = $this->list();

        $this->assertSame('+919876599999', self::row($list, 'Mehta Boutique')['owner']['phone']);
        $this->assertStringNotContainsString('+910000000000', json_encode($list));
    }

    public function test_the_owner_sends_only_id_name_email_and_phone(): void
    {
        $this->org('Shivam Enterprises', true, '+919876543210');

        [$list] = $this->list();

        $this->assertSame(['id', 'name', 'email', 'phone'], array_keys(self::row($list, 'Shivam Enterprises')['owner']));
    }

    public function test_no_owner_or_an_owner_without_a_phone_sends_no_phone(): void
    {
        $this->org('No Owner Org', false);
        $this->org('Null Phone Org', true, null);
        $this->org('Empty Phone Org', true, '');

        [$list] = $this->list();

        $this->assertNull(self::row($list, 'No Owner Org')['owner']);
        $this->assertNull(self::row($list, 'Null Phone Org')['owner']['phone']);
        $this->assertSame('', self::row($list, 'Empty Phone Org')['owner']['phone']);
    }

    public function test_owner_phones_are_loaded_in_one_query_whatever_the_number_of_owners(): void
    {
        $this->org('Owner Org 01', true, '+919800000001');
        [, $oneOwner] = $this->list();

        for ($i = 2; $i <= 10; $i++) {
            $this->org(sprintf('Owner Org %02d', $i), true, sprintf('+9198000000%02d', $i));
        }
        $this->org('Ownerless Org', false);
        [$list, $tenOwners] = $this->list();

        $this->assertCount(10, $list['data']);
        $this->assertSame(count($oneOwner), count($tenOwners), 'same number of queries for 1 and 10 owners (no N+1)');
        $ownerQueries = array_values(array_filter($tenOwners, fn ($s) => preg_match('/from "users" where "users"\."id" in/', $s)));
        $this->assertCount(1, $ownerQueries, 'one owner query for the whole page');
        $this->assertStringContainsString('"phone"', $ownerQueries[0]);
        foreach ($list['data'] as $row) {
            if ($row['name'] !== 'Ownerless Org') {
                $this->assertSame(sprintf('+9198000000%s', substr($row['name'], -2)), $row['owner']['phone']);
            }
        }
    }

    public function test_pagination_search_and_filters_still_carry_the_owner_phone(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->org(sprintf('Paged Org %02d', $i), $i % 2 === 0, $i % 2 === 0 ? sprintf('+9197000000%02d', $i) : null);
        }

        [$page2] = $this->list('page=2');
        $this->assertSame([2, 12], [$page2['current_page'], $page2['total']]);
        $this->assertSame(['Paged Org 02', 'Paged Org 01'], array_column($page2['data'], 'name'));
        $this->assertSame('+919700000002', self::row($page2, 'Paged Org 02')['owner']['phone']);
        $this->assertNull(self::row($page2, 'Paged Org 01')['owner']);

        [$search] = $this->list('search=owner10%40test.local'); // search by owner email still works
        $this->assertSame(['Paged Org 10'], array_column($search['data'], 'name'));
        $this->assertSame('+919700000010', $search['data'][0]['owner']['phone']);

        [$filtered] = $this->list('status=active&per_page=5&page=3');
        $this->assertSame([3, 3, 12], [$filtered['current_page'], $filtered['last_page'], $filtered['total']]);
        $this->assertSame('+919700000002', self::row($filtered, 'Paged Org 02')['owner']['phone']);
    }
}
