<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Admin Organizations list (/admin/organizations): server-side pagination (10 per page, newest first), page links that
 * keep the active search/filters, and a safe `per_page` query parameter: invalid values (negative, zero, non-numeric,
 * decimal, array) fall back to the default of 10 instead of causing an HTTP 500, and large values are capped at 100.
 *
 * Data mirrors the local test set: 2 older real organizations + 22 "Pagination Test Organization NN" (24 in total).
 */
class AdminOrganizationPaginationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $base = Carbon::parse('2026-12-02 04:50:00');
        $this->org('Shivam Enterprises', 'active', $base->copy()->subDays(15));
        $this->org('Mehta Boutique', 'trial', $base->copy()->subDays(15)->addSecond());
        for ($i = 1; $i <= 22; $i++) {
            $this->org(sprintf('Pagination Test Organization %02d', $i), 'trial', $base->copy()->addMinutes($i - 1));
        }

        $admin = User::create(['system_role' => 'super_admin', 'name' => 'Platform Admin', 'email' => 'admin@test.local',
            'password' => 'password', 'email_verified_at' => now()]);
        $this->actingAs($admin);
    }

    private function org(string $name, string $status, Carbon $createdAt): void
    {
        $org = new Organization(['name' => $name, 'status' => $status, 'max_stores' => 1]);
        $org->created_at = $createdAt;
        $org->updated_at = $createdAt;
        $org->save();
    }

    /** The `organizations` paginator prop (plus `filters`) for GET /admin/organizations with the given raw query string. */
    private function list(string $query = ''): array
    {
        $response = $this->get('/admin/organizations' . ($query !== '' ? '?' . $query : ''))->assertOk();
        $page = json_decode(json_encode($response->viewData('page')), true);
        $this->assertSame('Admin/Organizations/Index', $page['component']);

        return $page['props']['organizations'] + ['__filters' => $page['props']['filters']];
    }

    private static function names(array $paginator): array
    {
        return array_column($paginator['data'], 'name');
    }

    private static function pto(int ...$numbers): array
    {
        return array_map(fn ($n) => sprintf('Pagination Test Organization %02d', $n), $numbers);
    }

    /** Query string of a page link URL ('' when the link is disabled). */
    private static function linkQuery(?string $url): string
    {
        return $url === null ? '' : (string) parse_url($url, PHP_URL_QUERY);
    }

    public function test_pages_one_two_and_three_hold_ten_ten_and_four_records_newest_first(): void
    {
        $p1 = $this->list();
        $this->assertSame([1, 3, 10, 24, 1, 10], [$p1['current_page'], $p1['last_page'], $p1['per_page'], $p1['total'], $p1['from'], $p1['to']]);
        $this->assertSame(self::pto(22, 21, 20, 19, 18, 17, 16, 15, 14, 13), self::names($p1));

        $p2 = $this->list('page=2');
        $this->assertSame([2, 11, 20], [$p2['current_page'], $p2['from'], $p2['to']]);
        $this->assertSame(self::pto(12, 11, 10, 9, 8, 7, 6, 5, 4, 3), self::names($p2));

        $p3 = $this->list('page=3');
        $this->assertSame([3, 21, 24], [$p3['current_page'], $p3['from'], $p3['to']]);
        $this->assertSame([...self::pto(2, 1), 'Mehta Boutique', 'Shivam Enterprises'], self::names($p3));

        $all = [...self::names($p1), ...self::names($p2), ...self::names($p3)];
        $this->assertCount(24, array_unique($all), 'no record repeated or missing across pages');

        $p4 = $this->list('page=4');
        $this->assertSame([], $p4['data']);
        $this->assertSame(24, $p4['total']);
    }

    public function test_previous_and_next_links_point_to_the_neighbouring_pages_and_lead_to_their_records(): void
    {
        $p1 = $this->list();
        $links = $p1['links'];
        $this->assertSame('&laquo; Previous', $links[0]['label']);
        $this->assertNull($links[0]['url'], 'no Previous on page 1');
        $this->assertSame('Next &raquo;', end($links)['label']);
        $this->assertSame(['1', '2', '3'], array_column(array_slice($links, 1, -1), 'label'));
        $this->assertSame([true, false, false], array_column(array_slice($links, 1, -1), 'active'));

        // Follow "Next" twice, then "Previous" once, exactly as the links give them.
        $p2 = $this->list(self::linkQuery(end($p1['links'])['url']));
        $this->assertSame(2, $p2['current_page']);
        $this->assertSame(self::pto(12, 11, 10, 9, 8, 7, 6, 5, 4, 3), self::names($p2));
        $this->assertSame('page=1', self::linkQuery($p2['links'][0]['url']));

        $p3 = $this->list(self::linkQuery(end($p2['links'])['url']));
        $this->assertSame(3, $p3['current_page']);
        $this->assertNull(end($p3['links'])['url'], 'no Next on the last page');

        $back = $this->list(self::linkQuery($p3['links'][0]['url']));
        $this->assertSame(2, $back['current_page']);

        // Direct page-number link.
        $direct = $this->list(self::linkQuery($p1['links'][3]['url']));
        $this->assertSame(3, $direct['current_page']);
        $this->assertCount(4, $direct['data']);
    }

    public function test_page_links_keep_the_active_search_and_filters(): void
    {
        $trial = $this->list('status=trial');
        $this->assertSame([23, 3], [$trial['total'], $trial['last_page']]);
        $this->assertSame(['status' => 'trial'], $trial['__filters']);
        foreach (array_filter(array_column($trial['links'], 'url')) as $url) {
            $this->assertStringContainsString('status=trial', $url);
        }
        $trial3 = $this->list(self::linkQuery(end($this->list('status=trial&page=2')['links'])['url']));
        $this->assertSame(3, $trial3['current_page']);
        $this->assertSame([...self::pto(2, 1), 'Mehta Boutique'], self::names($trial3));

        $search = $this->list('search=Pagination&page=3');
        $this->assertSame([22, 3, 21, 22], [$search['total'], $search['last_page'], $search['from'], $search['to']]);
        $this->assertSame(self::pto(2, 1), self::names($search));
        $this->assertStringContainsString('search=Pagination', $search['links'][0]['url']);

        $both = $this->list('search=Organization+0&status=trial');
        $this->assertSame(9, $both['total']);
        $this->assertSame(1, $both['last_page']);
    }

    public function test_a_filter_request_without_a_page_starts_on_page_one(): void
    {
        $filtered = $this->list('status=trial');
        $this->assertSame(1, $filtered['current_page']);
        $this->assertSame(self::pto(22, 21, 20, 19, 18, 17, 16, 15, 14, 13), self::names($filtered));
    }

    public static function invalidPerPage(): array
    {
        return [
            'negative' => ['per_page=-1'],
            'large negative' => ['per_page=-100'],
            'zero' => ['per_page=0'],
            'non-numeric' => ['per_page=abc'],
            'number with text' => ['per_page=10abc'],
            'decimal' => ['per_page=1.5'],
            'exponent' => ['per_page=1e3'],
            'empty' => ['per_page='],
            'spaces' => ['per_page=%20%20'],
            'sql-ish' => ['per_page=10%3B%20DROP%20TABLE%20organizations'],
            'integer overflow' => ['per_page=99999999999999999999'],
            'array' => ['per_page[]=1'],
            'keyed array' => ['per_page[a]=5'],
            'array with page' => ['per_page[]=5&page=2'],
        ];
    }

    #[DataProvider('invalidPerPage')]
    public function test_an_invalid_per_page_falls_back_to_the_default_of_ten_instead_of_an_error(string $query): void
    {
        $list = $this->list($query);

        $this->assertSame(10, $list['per_page']);
        $this->assertSame(3, $list['last_page']);
        $this->assertCount(10, $list['data']);
        $this->assertSame(str_contains($query, 'page=2') ? 2 : 1, $list['current_page']);
        $this->assertSame(24, $list['total']);
    }

    public static function validPerPage(): array
    {
        return [
            'small' => ['per_page=5', 5, 5, 5],
            'exact total' => ['per_page=24', 24, 1, 24],
            'the maximum' => ['per_page=100', 100, 1, 24],
            'just over the maximum' => ['per_page=101', 100, 1, 24],
            'far over the maximum' => ['per_page=100000', 100, 1, 24],
        ];
    }

    #[DataProvider('validPerPage')]
    public function test_a_valid_per_page_is_used_and_capped_at_one_hundred(string $query, int $perPage, int $lastPage, int $rows): void
    {
        $list = $this->list($query);

        $this->assertSame([$perPage, $lastPage, 24], [$list['per_page'], $list['last_page'], $list['total']]);
        $this->assertCount($rows, $list['data']);
    }

    public function test_a_valid_per_page_is_kept_in_the_page_links(): void
    {
        $list = $this->list('per_page=5&status=trial');

        $this->assertSame([5, 5, 23], [$list['per_page'], $list['last_page'], $list['total']]);
        $next = self::linkQuery(end($list['links'])['url']);
        $this->assertStringContainsString('per_page=5', $next);
        $this->assertStringContainsString('status=trial', $next);
        $this->assertSame(2, $this->list($next)['current_page']);
    }

    public static function invalidPage(): array
    {
        return [
            'non-numeric' => ['page=abc'],
            'negative' => ['page=-5'],
            'zero' => ['page=0'],
            'array' => ['page[]=2'],
        ];
    }

    #[DataProvider('invalidPage')]
    public function test_an_invalid_page_number_shows_page_one(string $query): void
    {
        $list = $this->list($query);

        $this->assertSame(1, $list['current_page']);
        $this->assertSame(self::pto(22, 21, 20, 19, 18, 17, 16, 15, 14, 13), self::names($list));
    }
}
