<?php

namespace Tests\Feature;

use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M4: the customer list's `per_page` used to go to the paginator unchecked - "-5" and "abc" ended in
 * a server error (500) and any size was accepted ("100000" loaded every customer). It now follows the Admin
 * Organizations list rule (OrganizationController::perPage): only a whole number of 1 or more is used, anything else
 * gives the default 10, and large values are capped at 100 (the largest choice of the list's "per page" menu).
 */
class CustomerListPaginationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();

        for ($i = 1; $i <= 120; $i++) {
            $this->customer(sprintf('Customer %03d', $i), '98' . str_pad((string) $i, 8, '0', STR_PAD_LEFT));
        }
    }

    /** P1 */
    public function test_invalid_page_sizes_use_the_default_instead_of_a_server_error(): void
    {
        foreach (['-5', '0', 'abc', '2.5', '1e3', '', ' ', '10abc', '0x10', '-0', '+5x'] as $value) {
            $page = $this->props($this->get(self::A . '/customers?per_page=' . urlencode($value))->assertOk())['customers'];
            $this->assertSame(10, $page['per_page'], "per_page={$value}");
            $this->assertCount(10, $page['data'], "per_page={$value}");
        }

        $page = $this->props($this->get(self::A . '/customers?per_page[]=5')->assertOk())['customers'];
        $this->assertSame(10, $page['per_page'], 'an array');
    }

    /** P2 */
    public function test_valid_page_sizes_are_used_and_large_ones_are_capped_at_100(): void
    {
        foreach ([1 => 1, 10 => 10, 25 => 25, 50 => 50, 100 => 100, 101 => 100, 100000 => 100] as $asked => $used) {
            $page = $this->props($this->get(self::A . "/customers?per_page={$asked}")->assertOk())['customers'];
            $this->assertSame($used, $page['per_page'], "per_page={$asked}");
            $this->assertCount(min($used, 120), $page['data'], "per_page={$asked}");
            $this->assertSame(120, $page['total']);
        }

        $page = $this->props($this->get(self::A . '/customers')->assertOk())['customers'];
        $this->assertSame([10, 12], [$page['per_page'], $page['last_page']], 'no per_page: 10 per page, as before');
    }

    /** P3 */
    public function test_pages_filters_and_odd_page_numbers_still_work(): void
    {
        $seen = [];
        for ($p = 1; $p <= 5; $p++) {
            $page = $this->props($this->get(self::A . "/customers?per_page=25&page={$p}")->assertOk())['customers'];
            $seen = array_merge($seen, array_column($page['data'], 'id'));
        }
        $this->assertCount(120, $seen);
        $this->assertCount(120, array_unique($seen), 'every customer exactly once across the pages');

        foreach (['abc', '-1', '0', '999'] as $p) {
            $this->get(self::A . "/customers?page={$p}&per_page=abc")->assertOk();
        }

        $page = $this->props($this->get(self::A . '/customers?search=Customer%2011&per_page=-5')->assertOk())['customers'];
        $this->assertSame(10, $page['total'], 'Customer 110-119');
        $this->assertStringContainsString('search=Customer', $page['first_page_url'], 'the search stays in the page links');
    }
}
