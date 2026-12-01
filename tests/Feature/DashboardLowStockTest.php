<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Medium #4 (Products): dashboard Low Stock Alerts include variable products, per VARIANT.
 *  - simple product: own stock_qty <= own low_stock_threshold (threshold > 0), as before;
 *  - variant: the variant's stock_qty <= the variant's threshold (threshold > 0), one row each;
 *    the variable parent's stock / threshold are never used;
 *  - simple products and variants sorted together, lowest stock first, at most 5 rows;
 *  - active, non-archived products of the current store only (unchanged rules).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class DashboardLowStockTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';

    private Organization $org;
    private User $owner;
    private Store $store;
    private Store $sibling;   // same organisation
    private Store $foreign;   // other organisation
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $this->org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $this->org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $this->org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $this->org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->sibling = Store::create(['organization_id' => $this->org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $other = Organization::create(['name' => 'Other', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $otherOwner = User::create(['organization_id' => $other->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Z', 'email' => 'z@test.local', 'password' => 'password']);
        $other->update(['owner_user_id' => $otherOwner->id]);
        $this->foreign = Store::create(['organization_id' => $other->id, 'name' => 'Store Z', 'slug' => 'store-z', 'status' => 'active']);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ helpers

    private function simple(string $name, int $stock, ?int $threshold, array $over = []): Product
    {
        $this->seq++;
        return Product::create($over + ['store_id' => $this->store->id, 'name' => $name, 'sku' => "S{$this->seq}", 'type' => 'simple',
            'selling_price' => 100, 'stock_qty' => $stock, 'low_stock_threshold' => $threshold, 'status' => 'active']);
    }

    /** @param array<int, array{0: string, 1: int, 2: ?int, 3?: ?string}> $variants [size, stock, threshold, sku] */
    private function variable(string $name, array $variants, array $over = []): Product
    {
        $this->seq++;
        $p = Product::create($over + ['store_id' => $this->store->id, 'name' => $name, 'sku' => "V{$this->seq}", 'type' => 'variable',
            'stock_qty' => 0, 'low_stock_threshold' => null, 'status' => 'active']);
        foreach ($variants as $i => $v) {
            ProductVariant::create(['product_id' => $p->id, 'store_id' => $p->store_id, 'sku' => array_key_exists(3, $v) ? $v[3] : "V{$this->seq}-{$v[0]}",
                'attributes' => ['Size' => $v[0]], 'price' => 200, 'stock_qty' => $v[1], 'low_stock_threshold' => $v[2], 'is_default' => $i === 0]);
        }
        return $p;
    }

    private function dashboard(string $store = self::S): array
    {
        return json_decode(json_encode($this->get($store . '/dashboard')->assertOk()->viewData('page')), true)['props'];
    }

    private function low(string $store = self::S): array
    {
        return $this->dashboard($store)['lowStockProducts'];
    }

    /** "Name" or "Name · Size: M" per row, in order. */
    private function labels(array $rows): array
    {
        return array_map(fn ($r) => $r['name'] . ($r['variant_label'] ? ' · ' . $r['variant_label'] : ''), $rows);
    }

    // ------------------------------------------------------------------ simple products (rules unchanged)

    public function test_simple_product_below_threshold_appears_with_the_existing_row_keys(): void
    {
        $p = $this->simple('Shirt', 2, 5);
        $this->assertSame([[
            'id' => $p->id, 'name' => 'Shirt', 'sku' => $p->sku, 'stock_qty' => 2, 'low_stock_threshold' => 5, 'variant_id' => null, 'variant_label' => null,
        ]], $this->low());
    }

    public function test_simple_product_above_threshold_does_not_appear_and_at_threshold_still_does(): void
    {
        $this->simple('Above', 6, 5);
        $this->simple('At', 5, 5);              // existing rule: stock <= threshold counts as low
        $this->assertSame(['At'], $this->labels($this->low()));
    }

    public function test_simple_product_without_threshold_never_appears(): void
    {
        $this->simple('Null threshold', 0, null);
        $this->simple('Zero threshold', 0, 0);
        $this->assertSame([], $this->low());
    }

    public function test_simple_product_out_of_stock_or_negative_still_appears(): void
    {
        $this->simple('Zero', 0, 5);
        $this->simple('Negative', -2, 5);
        $this->assertSame(['Negative', 'Zero'], $this->labels($this->low()));
    }

    public function test_draft_and_archived_simple_products_do_not_appear(): void
    {
        $this->simple('Draft', 1, 5, ['status' => 'draft']);
        $this->simple('Archived', 1, 5)->delete();   // soft delete = archive
        $this->simple('Active', 1, 5);
        $this->assertSame(['Active'], $this->labels($this->low()));
    }

    // ------------------------------------------------------------------ variable products: per variant

    public function test_variable_product_with_one_low_variant_shows_that_variant(): void
    {
        $p = $this->variable('Lehenga', [['S', 10, 3], ['M', 2, 3, 'LEH-M'], ['L', 9, 3]]);
        $m = $p->variants()->where('sku', 'LEH-M')->sole();
        $this->assertSame([[
            'id' => $p->id, 'name' => 'Lehenga', 'sku' => 'LEH-M', 'stock_qty' => 2, 'low_stock_threshold' => 3, 'variant_id' => $m->id, 'variant_label' => 'Size: M',
        ]], $this->low());
    }

    public function test_multiple_low_variants_of_one_product_are_separate_rows(): void
    {
        $p = $this->variable('Lehenga', [['S', 1, 5], ['M', 0, 5], ['L', 20, 5], ['XL', 4, 5]]);
        $rows = $this->low();
        $this->assertSame(['Lehenga · Size: M', 'Lehenga · Size: S', 'Lehenga · Size: XL'], $this->labels($rows));
        $this->assertSame([$p->id, $p->id, $p->id], array_column($rows, 'id'));
        $this->assertCount(3, array_unique(array_column($rows, 'variant_id')));
    }

    public function test_variants_above_their_own_threshold_do_not_appear_and_at_threshold_does(): void
    {
        $this->variable('Lehenga', [['S', 6, 5], ['M', 5, 5], ['L', 50, 5]]);
        $this->assertSame(['Lehenga · Size: M'], $this->labels($this->low()));
    }

    public function test_each_variant_uses_its_own_threshold(): void
    {
        $this->variable('Lehenga', [['S', 4, 3], ['M', 4, 5]]);   // same stock, different thresholds
        $this->assertSame(['Lehenga · Size: M'], $this->labels($this->low()));
    }

    public function test_variants_with_null_or_zero_threshold_do_not_appear(): void
    {
        $this->variable('Lehenga', [['S', 0, null], ['M', 0, 0], ['L', -3, null]]);
        $this->assertSame([], $this->low());
    }

    public function test_parent_threshold_and_stock_never_create_an_alert(): void
    {
        // converted product: parent keeps a threshold (7) and has stock 0; variants are healthy
        $this->variable('Converted', [['S', 30, 5], ['M', 40, 5]], ['low_stock_threshold' => 7]);
        // odd data: parent stock below its own threshold, variants healthy
        $this->variable('Odd parent', [['S', 30, 5]], ['stock_qty' => 1, 'low_stock_threshold' => 10]);
        $this->assertSame([], $this->low());
    }

    public function test_parent_threshold_does_not_hide_or_change_a_low_variant(): void
    {
        $p = $this->variable('Lehenga', [['S', 3, 5]], ['low_stock_threshold' => 1, 'stock_qty' => 50]);
        $rows = $this->low();
        $this->assertSame(['Lehenga · Size: S'], $this->labels($rows));
        $this->assertSame(3, $rows[0]['stock_qty']);
        $this->assertSame(5, $rows[0]['low_stock_threshold']);
        $this->assertNotContains(null, array_column(array_filter($rows, fn ($r) => $r['id'] === $p->id), 'variant_id'));   // never a parent row
    }

    public function test_variants_of_draft_or_archived_products_do_not_appear(): void
    {
        $this->variable('Draft', [['S', 0, 5]], ['status' => 'draft']);
        $this->variable('Archived', [['S', 0, 5]])->delete();
        $this->variable('Active', [['S', 0, 5]]);
        $this->assertSame(['Active · Size: S'], $this->labels($this->low()));
    }

    public function test_a_variant_row_left_under_a_simple_product_is_not_shown(): void
    {
        $p = $this->simple('Simple now', 50, 5);
        ProductVariant::create(['product_id' => $p->id, 'store_id' => $this->store->id, 'sku' => 'LEFTOVER', 'attributes' => ['Size' => 'M'], 'price' => 1, 'stock_qty' => 0, 'low_stock_threshold' => 5]);
        $this->assertSame([], $this->low());
    }

    public function test_variant_without_sku_shows_the_product_sku(): void
    {
        $p = $this->variable('Lehenga', [['S', 1, 5, null]]);
        $rows = $this->low();
        $this->assertSame($p->sku, $rows[0]['sku']);
        $this->assertSame('Size: S', $rows[0]['variant_label']);
    }

    public function test_variant_label_lists_all_attributes(): void
    {
        $p = Product::create(['store_id' => $this->store->id, 'name' => 'Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'status' => 'active']);
        ProductVariant::create(['product_id' => $p->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RL', 'attributes' => ['Color' => 'Red', 'Size' => 'L'], 'price' => 1, 'stock_qty' => 3, 'low_stock_threshold' => 3]);
        $this->assertSame('Color: Red, Size: L', $this->low()[0]['variant_label']);
    }

    // ------------------------------------------------------------------ sorting + limit

    public function test_simple_products_and_variants_are_sorted_together_lowest_stock_first(): void
    {
        $this->simple('Shirt', 4, 5);
        $this->variable('Lehenga', [['S', 1, 5], ['M', 3, 5]]);
        $this->simple('Kurta', -2, 5);
        $this->simple('Cap', 2, 5);
        $this->assertSame(['Kurta', 'Lehenga · Size: S', 'Cap', 'Lehenga · Size: M', 'Shirt'], $this->labels($this->low()));
        $this->assertSame([-2, 1, 2, 3, 4], array_column($this->low(), 'stock_qty'));
    }

    public function test_equal_stock_is_ordered_by_name_then_product_then_variant(): void
    {
        $this->simple('Bag', 2, 5);
        $this->variable('Anklet', [['M', 2, 5], ['L', 2, 5]]);
        $this->simple('Cap', 2, 5);
        $this->assertSame(['Anklet · Size: M', 'Anklet · Size: L', 'Bag', 'Cap'], $this->labels($this->low()));
    }

    public function test_at_most_five_rows_the_five_lowest(): void
    {
        foreach ([9, 1, 7, 3] as $i => $stock) {
            $this->simple("Simple {$stock}", $stock, 10);
        }
        $this->variable('Var', [['A', 8, 10], ['B', 2, 10], ['C', 6, 10], ['D', 0, 10]]);
        $rows = $this->low();
        $this->assertCount(5, $rows);
        $this->assertSame([0, 1, 2, 3, 6], array_column($rows, 'stock_qty'));
        $this->assertSame(['Var · Size: D', 'Simple 1', 'Var · Size: B', 'Simple 3', 'Var · Size: C'], $this->labels($rows));
    }

    public function test_variants_can_push_simple_products_out_and_the_reverse(): void
    {
        $this->simple('Simple', 4, 5);
        $this->variable('Var', [['A', 0, 5], ['B', 0, 5], ['C', 1, 5], ['D', 1, 5], ['E', 2, 5]]);
        $this->assertNotContains('Simple', $this->labels($this->low()));

        Product::query()->delete();   // archive everything, start again
        foreach (range(0, 5) as $stock) {
            $this->simple("S{$stock}", $stock, 9);
        }
        $this->variable('Var2', [['A', 7, 9]]);
        $this->assertSame(['S0', 'S1', 'S2', 'S3', 'S4'], $this->labels($this->low()));
    }

    // ------------------------------------------------------------------ store isolation

    public function test_other_stores_products_and_variants_never_appear(): void
    {
        $this->simple('Mine', 3, 5);
        $this->variable('My Var', [['S', 2, 5]]);
        $this->simple('Sibling simple', 0, 5, ['store_id' => $this->sibling->id]);
        $this->variable('Sibling var', [['S', 0, 5]], ['store_id' => $this->sibling->id]);
        $this->simple('Foreign simple', 0, 5, ['store_id' => $this->foreign->id]);
        $this->variable('Foreign var', [['S', 0, 5]], ['store_id' => $this->foreign->id]);

        $this->assertSame(['My Var · Size: S', 'Mine'], $this->labels($this->low()));
        $this->assertSame(['Sibling simple', 'Sibling var · Size: S'], $this->labels($this->low('/store/store-b')));
    }

    public function test_a_variant_whose_store_differs_from_this_store_is_not_shown(): void
    {
        $p = $this->variable('Mine', [['S', 30, 5]]);
        ProductVariant::create(['product_id' => $p->id, 'store_id' => $this->sibling->id, 'sku' => 'ODD', 'attributes' => ['Size' => 'X'], 'price' => 1, 'stock_qty' => 0, 'low_stock_threshold' => 5]);
        $this->assertSame([], $this->low());
    }

    // ------------------------------------------------------------------ rest of the dashboard unchanged

    public function test_dashboard_still_renders_its_other_sections_and_changes_no_data(): void
    {
        $this->simple('Shirt', 1, 5);
        $this->variable('Lehenga', [['S', 1, 5]]);
        Customer::create(['store_id' => $this->store->id, 'name' => 'Cust', 'whatsapp' => '919999999999']);
        $before = json_encode([Product::withTrashed()->get()->toArray(), ProductVariant::all()->toArray()]);

        $props = $this->dashboard();
        $this->assertSame('Vendor/Dashboard', $this->get(self::S . '/dashboard')->viewData('page')['component']);
        $this->assertEqualsCanonicalizing(['totalRevenue', 'totalOrders', 'totalCustomers', 'pendingPayments', 'avgOrderValue'], array_keys($props['stats']));
        $this->assertSame(1, $props['stats']['totalCustomers']);
        foreach (['recentOrders', 'lowStockProducts', 'topCustomers', 'upcomingCelebrations'] as $key) {
            $this->assertArrayHasKey($key, $props);
        }
        $this->assertSame($before, json_encode([Product::withTrashed()->get()->toArray(), ProductVariant::all()->toArray()]));
    }

    public function test_empty_list_when_nothing_is_low(): void
    {
        $this->simple('Plenty', 100, 5);
        $this->variable('Plenty var', [['S', 100, 5]]);
        $this->assertSame([], $this->low());
    }

    public function test_store_member_with_default_permissions_sees_the_same_alerts(): void
    {
        $this->simple('Shirt', 1, 5);
        $this->variable('Lehenga', [['S', 0, 5]]);
        $u = User::create(['organization_id' => $this->org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Emp', 'email' => 'emp@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $u->id, 'role' => 'employee', 'permissions' => null]);
        $this->actingAs($u);
        $this->assertSame(['Lehenga · Size: S', 'Shirt'], $this->labels($this->low()));
    }
}
