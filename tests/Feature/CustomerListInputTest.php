<?php

namespace Tests\Feature;

use App\Models\Customer;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers Phase A (FA-L1): the customer list's search, type and city filters. Only text is a search / city and only
 * new, regular or vip is a type; anything else (an array, a nested array, another value) is ignored - the list opens
 * as if it was not given (an array search used to be a server error) and it is not sent back to the page.
 */
class CustomerListInputTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->customer('Asha Patel', '9876543210', ['city' => 'Surat', 'type' => 'vip']);
        $this->customer('Ravi Shah', '9833333333', ['city' => 'Pune', 'type' => 'regular']);
        $this->customer('Meera Joshi', '9822222222', ['city' => 'Surat', 'type' => 'new']);
    }

    public function test_valid_filters_still_filter(): void
    {
        $this->assertSame(['Asha Patel'], $this->names('?search=Asha'));
        $this->assertSame(['Ravi Shah'], $this->names('?search=98333'));
        $this->assertSame(['Asha Patel', 'Meera Joshi'], $this->names('?city=Surat'));
        $this->assertSame(['Ravi Shah'], $this->names('?type=regular'));
        $this->assertSame(['Meera Joshi'], $this->names('?type=new&city=Surat'));
        $this->assertSame(['Asha Patel'], $this->names('?search=Patel&type=vip&city=Surat'));

        $props = $this->props($this->get(self::A . '/customers?search=Asha&type=vip&city=Surat')->assertOk());
        $this->assertSame(['search' => 'Asha', 'type' => 'vip', 'city' => 'Surat'], $props['filters']);
    }

    public function test_array_and_nested_array_filters_are_ignored_not_a_server_error(): void
    {
        foreach ([
            '?search[]=Asha', '?search[a]=Asha', '?search[][]=x', '?city[]=Surat', '?city[x][y]=Surat', '?type[]=vip',
            '?type[a][]=vip', '?search[]=Asha&type[]=vip&city[]=Surat',
        ] as $query) {
            $response = $this->get(self::A . '/customers' . $query)->assertOk();
            $props = $this->props($response);
            $this->assertCount(3, $props['customers']['data'], "{$query}: no filter applied");
            $this->assertSame([], $props['filters'], "{$query}: not sent back");
        }
    }

    public function test_an_unsupported_type_is_ignored(): void
    {
        foreach (['gold', 'VIP', 'Vip', '1', 'new,vip', "vip' OR 1=1 --"] as $type) {
            $props = $this->props($this->get(self::A . '/customers?type=' . urlencode($type))->assertOk());
            $this->assertCount(3, $props['customers']['data'], $type);
            $this->assertArrayNotHasKey('type', $props['filters'], $type);
        }
    }

    public function test_a_valid_filter_still_applies_next_to_an_ignored_one(): void
    {
        $props = $this->props($this->get(self::A . '/customers?search[]=x&type=regular&city[]=Pune')->assertOk());
        $this->assertSame(['Ravi Shah'], array_column($props['customers']['data'], 'name'));
        $this->assertSame(['type' => 'regular'], $props['filters']);

        // the sort is still sent back with them (CU-M2)
        $props = $this->props($this->get(self::A . '/customers?city=Surat&sort=name&direction=desc')->assertOk());
        $this->assertSame(['Meera Joshi', 'Asha Patel'], array_column($props['customers']['data'], 'name'));
        $this->assertSame(['city' => 'Surat', 'sort' => 'name', 'direction' => 'desc'], $props['filters']);
    }

    public function test_empty_filters_show_everyone(): void
    {
        $props = $this->props($this->get(self::A . '/customers?search=&type=&city=')->assertOk());
        $this->assertCount(3, $props['customers']['data']);
        $this->assertSame([], $props['filters']);
        $this->assertSame(3, Customer::count());
    }

    /** The names on the list for a query, in the list's order (newest first, so sorted here by name). */
    private function names(string $query): array
    {
        $names = array_column($this->props($this->get(self::A . '/customers' . $query)->assertOk())['customers']['data'], 'name');
        sort($names);

        return $names;
    }
}
