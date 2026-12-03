<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Admin Organizations list (/admin/organizations), the edge cases found when the pagination work was reviewed:
 * - a stable order: organizations created in the same second are ordered by id (newest first), so no row repeats or
 *   vanishes between pages;
 * - every filter takes a plain text value only: an array (search[]=a, status[]=trial ...) is ignored instead of an HTTP 500,
 *   and is not echoed back as an active filter;
 * - searching for "0" searches (it is not treated as "no search");
 * - a page past the end of a list that fits on one page still sends what the page needs to lead back (the Previous link).
 * Data: 2 older organizations + 22 "Pagination Test Organization NN" one minute apart (as AdminOrganizationPaginationTest).
 */
class AdminOrganizationListEdgeCasesTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private Carbon $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $this->base = Carbon::parse('2026-12-02 04:50:00');
        $this->org('Shivam Enterprises', 'active', $this->base->copy()->subDays(15));
        $this->org('Mehta Boutique', 'trial', $this->base->copy()->subDays(15)->addSecond());
        for ($i = 1; $i <= 22; $i++) {
            $this->org(sprintf('Pagination Test Organization %02d', $i), 'trial', $this->base->copy()->addMinutes($i - 1));
        }

        $admin = User::create(['system_role' => 'super_admin', 'name' => 'Platform Admin', 'email' => 'admin@test.local',
            'password' => 'password', 'email_verified_at' => now()]);
        $this->actingAs($admin);
    }

    private function org(string $name, string $status, Carbon $createdAt): Organization
    {
        $org = new Organization(['name' => $name, 'status' => $status, 'max_stores' => 1]);
        $org->created_at = $createdAt;
        $org->updated_at = $createdAt;
        $org->save();

        return $org;
    }

    /** The `organizations` paginator prop (plus `filters`) for GET /admin/organizations with the given raw query string. */
    private function list(string $query = ''): array
    {
        $response = $this->get('/admin/organizations' . ($query !== '' ? '?' . $query : ''))->assertOk();
        $page = json_decode(json_encode($response->viewData('page')), true);

        return $page['props']['organizations'] + ['__filters' => $page['props']['filters']];
    }

    private static function names(array $paginator): array
    {
        return array_column($paginator['data'], 'name');
    }

    // ================================================================== a stable order across pages

    public function test_organizations_created_in_the_same_second_are_ordered_newest_id_first_and_none_repeats_or_vanishes(): void
    {
        // two more organizations created in the SAME second, older than all others: they sit at positions 25 and 26, so with
        // 25 a page they straddle the boundary between page 1 and page 2
        $same = $this->base->copy()->subDays(30);
        $first = $this->org('Same Second First', 'trial', $same);
        $second = $this->org('Same Second Second', 'trial', $same);
        $this->assertGreaterThan($first->id, $second->id);

        $page1 = $this->list('per_page=25');
        $page2 = $this->list('per_page=25&page=2');

        $this->assertSame('Same Second Second', self::names($page1)[24], 'the later id comes first among equal created_at');
        $this->assertSame(['Same Second First'], self::names($page2));
        $all = array_merge(self::names($page1), self::names($page2));
        $this->assertCount(26, $all);
        $this->assertSame($all, array_values(array_unique($all)), 'no organization appears on two pages');
    }

    // ================================================================== filters take plain text only

    public static function arrayFilters(): array
    {
        return [
            'search[]=a' => ['search[]=a'],
            'search[x]=a' => ['search[x]=a'],
            'search[]= (an empty item)' => ['search[]='],
            'status[]=suspended' => ['status[]=suspended'],
            'billing_cycle[]=yearly' => ['billing_cycle[]=yearly'],
            'subscription_state[]=expired' => ['subscription_state[]=expired'],
            'all four as arrays' => ['search[]=a&status[]=suspended&billing_cycle[]=yearly&subscription_state[]=expired'],
        ];
    }

    #[DataProvider('arrayFilters')]
    public function test_an_array_filter_value_is_ignored_instead_of_an_error(string $query): void
    {
        $list = $this->list($query); // assertOk inside: no HTTP 500

        $this->assertSame(24, $list['total'], 'the list is not filtered');
        $this->assertCount(10, $list['data']);
        $this->assertSame([], $list['__filters'], 'an ignored filter is not shown as active');
    }

    public function test_a_valid_filter_next_to_an_array_one_still_applies(): void
    {
        $list = $this->list('search[]=a&status=active');

        $this->assertSame(['Shivam Enterprises'], self::names($list));
        $this->assertSame(['status' => 'active'], $list['__filters']);
    }

    // ================================================================== searching for "0"

    public function test_searching_for_zero_finds_the_organizations_whose_name_has_a_zero(): void
    {
        $list = $this->list('search=0&per_page=100');

        // "Pagination Test Organization 01".."09", "10" and "20"
        $expected = array_map(fn ($n) => sprintf('Pagination Test Organization %02d', $n), [20, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1]);
        $this->assertSame($expected, self::names($list));
        $this->assertSame(['search' => '0'], $list['__filters']);
    }

    // ================================================================== a page past the end of a one-page list

    public function test_a_page_past_the_end_of_a_one_page_list_still_sends_the_way_back(): void
    {
        $list = $this->list('per_page=100&page=2');

        $this->assertSame([[], 2, 1, 24, null, null], [$list['data'], $list['current_page'], $list['last_page'], $list['total'], $list['from'], $list['to']]);
        $this->assertNotNull($list['prev_page_url'], 'Laravel still sends the Previous link');
        parse_str((string) parse_url($list['prev_page_url'], PHP_URL_QUERY), $query);
        $this->assertSame(['per_page' => '100', 'page' => '1'], $query);
        $pageOne = array_values(array_filter($list['links'], fn ($l) => $l['label'] === '1'));
        $this->assertCount(1, $pageOne);
        $this->assertNotNull($pageOne[0]['url'], 'the link to page 1 has a URL');
    }
}
