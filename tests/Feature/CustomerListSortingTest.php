<?php

namespace Tests\Feature;

use App\Models\Customer;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M2: clicking a column header of the customer list used to re-order only the 10 rows on screen
 * (the table sorted in the browser) while the server always sent the newest customers first - "Total Spent" did not
 * show the top customers. The list is now sorted by the server across every customer (`sort` + `direction`), together
 * with the search, the filters and the pages:
 *  - only the table's columns can be sorted on; anything else gives the usual order (newest first);
 *  - ties are broken by id in the same direction, so every customer appears exactly once across the pages;
 *  - customers with no value (no city, no order yet) come last in both directions.
 */
class CustomerListSortingTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private const SORTABLE = ['name', 'whatsapp', 'city', 'type', 'total_orders', 'total_spent', 'last_order_date'];
    private const NULLABLE = ['city', 'last_order_date'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();

        $names = ['Mira', 'Arjun', 'Zoya', 'Kabir', 'Esha', 'Rohan', 'Tara', 'Dev', 'Nisha', 'Imran', 'Pooja', 'Yash', 'Gita',
            'Bhavna', 'Uday', 'Farah', 'Omkar', 'Leela', 'Charu', 'Vikram', 'Hema', 'Jatin', 'Sana', 'Qadir', 'Waman'];
        $cities = ['Surat', null, 'Ahmedabad', 'Mumbai', null, 'Pune', 'Surat', 'Delhi', null, 'Jaipur'];
        $types = ['new', 'regular', 'vip'];

        foreach ($names as $i => $name) {
            $this->travel(1)->minutes(); // distinct created_at, oldest first
            $orders = [0, 1, 2, 5, 2][$i % 5];
            $this->customer($name, '97' . str_pad((string) (($i * 7919) % 100000000), 8, '0', STR_PAD_LEFT))->forceFill([
                'city' => $cities[$i % count($cities)],
                'type' => $types[$i % 3],
                'total_orders' => $orders,
                'total_spent' => [0, 250.5, 1200, 1200, 99.99][$i % 5],   // ties on purpose
                'last_order_date' => $orders ? now()->subDays(($i * 3) % 11)->toDateString() : null,
            ])->save();
        }
        // two customers created in the same second (ties on created_at for the default order)
        $this->travel(1)->minutes();
        $this->customer('Same Second One', '9600000001');
        $this->customer('Same Second Two', '9600000002');
    }

    /** S1 */
    public function test_every_column_sorts_all_customers_across_the_pages_in_both_directions(): void
    {
        foreach (self::SORTABLE as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $this->assertSame($this->expected($column, $direction), $this->allPages("sort={$column}&direction={$direction}"), "{$column} {$direction}");
            }
        }
    }

    /** S2 */
    public function test_total_spent_descending_shows_the_top_customers_on_the_first_page(): void
    {
        $first = $this->props($this->get(self::A . '/customers?sort=total_spent&direction=desc')->assertOk())['customers']['data'];
        $this->assertSame(array_fill(0, 10, '1200.00'), array_column($first, 'total_spent'), 'the 10 biggest spenders, from all 27 customers');
        $this->assertSame(Customer::where('total_spent', 1200)->orderByDesc('id')->limit(10)->pluck('id')->all(), array_column($first, 'id'), 'ties: highest id first');
    }

    /** S3 */
    public function test_without_a_sort_the_newest_customers_come_first_as_before(): void
    {
        $ids = $this->allPages('');
        $this->assertSame($this->expected('created_at', 'desc'), $ids);
        $this->assertSame('Same Second Two', Customer::find($ids[0])->name, 'same created_at: the later one (higher id) first');
    }

    /** S4 */
    public function test_unknown_columns_and_directions_fall_back_safely(): void
    {
        $default = $this->expected('created_at', 'desc');
        foreach (['notes', 'store_id', 'deleted_at', 'id;drop table customers', 'name desc', 'actions', ''] as $column) {
            $this->assertSame($default, $this->allPages('sort=' . urlencode($column) . '&direction=asc'), "sort={$column}");
        }
        $this->assertSame($this->expected('name', 'asc'), $this->allPages('sort=name&direction=sideways'), 'an unknown direction is ascending');
        $this->assertSame($this->expected('name', 'asc'), $this->allPages('sort=name'), 'no direction is ascending');
        $this->get(self::A . '/customers?sort[]=name&direction[]=desc')->assertOk();
        $this->assertSame(27, Customer::count(), 'nothing was dropped');
    }

    /** S5 */
    public function test_sorting_combines_with_search_filters_and_page_size(): void
    {
        $vip = $this->allPages('type=vip&sort=total_spent&direction=desc', 4);
        $this->assertSame($this->expected('total_spent', 'desc', fn ($c) => $c->type === 'vip'), $vip);

        $surat = $this->allPages('city=Surat&sort=name&direction=asc');
        $this->assertSame($this->expected('name', 'asc', fn ($c) => $c->city === 'Surat'), $surat);

        $search = $this->allPages('search=a&sort=last_order_date&direction=desc', 5);
        $this->assertSame($this->expected('last_order_date', 'desc', fn ($c) => stripos($c->name, 'a') !== false || stripos((string) $c->city, 'a') !== false || str_contains($c->whatsapp, 'a')), $search);
    }

    /** S6 */
    public function test_the_sort_is_kept_in_the_page_links_and_sent_back_as_a_filter(): void
    {
        $props = $this->props($this->get(self::A . '/customers?sort=total_spent&direction=desc&type=vip&per_page=2')->assertOk());
        $this->assertSame(['type' => 'vip', 'sort' => 'total_spent', 'direction' => 'desc'], $props['filters']);
        foreach (['sort=total_spent', 'direction=desc', 'type=vip', 'per_page=2'] as $part) {
            $this->assertStringContainsString($part, $props['customers']['next_page_url']);
        }

        $props = $this->props($this->get(self::A . '/customers?sort=notes&direction=desc')->assertOk());
        $this->assertSame([], $props['filters'], 'an unknown sort is not echoed back');

        $props = $this->props($this->get(self::A . '/customers?sort=city&direction=sideways')->assertOk());
        $this->assertSame(['sort' => 'city', 'direction' => 'asc'], $props['filters']);
    }

    /** S7 */
    public function test_customers_without_a_city_or_an_order_come_last_in_both_directions(): void
    {
        foreach (self::NULLABLE as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $ids = $this->allPages("sort={$column}&direction={$direction}");
                $values = array_map(fn ($id) => Customer::find($id)->getRawOriginal($column), $ids);
                $firstNull = array_search(null, $values, true);
                $this->assertNotFalse($firstNull);
                $this->assertSame([], array_filter(array_slice($values, $firstNull), fn ($v) => $v !== null), "{$column} {$direction}: blanks last");
            }
        }
    }

    // ------------------------------------------------------------------ helpers

    /** The customer ids of every page, in order. */
    private function allPages(string $query, int $perPage = 10): array
    {
        $ids = [];
        for ($page = 1; ; $page++) {
            $data = $this->props($this->get(self::A . "/customers?{$query}&per_page={$perPage}&page={$page}")->assertOk())['customers'];
            $ids = array_merge($ids, array_column($data['data'], 'id'));
            if ($page >= $data['last_page']) {
                break;
            }
        }
        $this->assertSame(count($ids), count(array_unique($ids)), "no customer twice ({$query})");

        return $ids;
    }

    /** The expected order, worked out here: the column, blanks last, then id - all in the same direction. */
    private function expected(string $column, string $direction, ?\Closure $filter = null): array
    {
        $sign = $direction === 'desc' ? -1 : 1;

        return Customer::all()->filter($filter ?? fn () => true)->sort(function (Customer $a, Customer $b) use ($column, $sign) {
            $x = $a->getRawOriginal($column);
            $y = $b->getRawOriginal($column);
            if (($x === null) !== ($y === null)) {
                return $x === null ? 1 : -1;
            }
            $cmp = in_array($column, ['total_orders', 'total_spent'], true) ? ((float) $x <=> (float) $y) : strcmp((string) $x, (string) $y);

            return $cmp !== 0 ? $sign * $cmp : $sign * ($a->id <=> $b->id);
        })->pluck('id')->values()->all();
    }
}
