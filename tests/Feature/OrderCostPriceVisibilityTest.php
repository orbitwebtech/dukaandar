<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M9: product and variant cost prices reach the browser only for users who may read purchases
 * (purchases.read, decision D-M9-1) - decided on the server, never only hidden in the page. The product create / edit
 * form keeps cost entry for users who may create / edit products (D-M9-2); the product CSV export leaves its cost cells
 * empty without purchases.read (D-M9-3); purchase pages and the profit / margin reports keep working as before (D-M9-4).
 * The show_cost_price setting is not an access control (D-M9-5).
 *
 * Fixture costs: simple products 40.25, variants 150.25 (StockLedgerFixtures). Selling prices are 99.50 / 300.50.
 */
class OrderCostPriceVisibilityTest extends TestCase
{
    use StockLedgerFixtures;

    private const PRODUCT_COST = '40.25';
    private const VARIANT_COST = '150.25';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->order = $this->createOrder([$this->line($this->shirt, 1), $this->line($this->saree, 1, $this->red)], ['status' => 'confirmed']);
    }

    private function member(?array $permissions, string $email, string $role = 'employee'): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Member ' . $email, 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    private function sales(): User
    {
        return $this->member(Permissions::defaultsFor('sales'), 'sales@test.local');
    }

    /** Every "cost_price" key anywhere in the page props, as "path => value". */
    private function costKeys(array $props, string $path = ''): array
    {
        $found = [];
        foreach ($props as $key => $value) {
            $here = $path === '' ? (string) $key : "{$path}.{$key}";
            if ($key === 'cost_price') {
                $found[$here] = $value;
            }
            if (is_array($value)) {
                $found += $this->costKeys($value, $here);
            }
        }

        return $found;
    }

    private function inertiaHeaders(): array
    {
        $current = auth()->user();
        $this->actingAs($this->owner);
        $version = (string) ($this->get($this->s() . '/dashboard')->viewData('page')['version'] ?? '');
        $this->actingAs($current);

        return ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest'];
    }

    private function assertNoCost($response, string $label): void
    {
        $raw = (string) $response->getContent();
        $this->assertStringNotContainsString(self::PRODUCT_COST, $raw, "{$label}: no product cost in the raw response");
        $this->assertStringNotContainsString(self::VARIANT_COST, $raw, "{$label}: no variant cost in the raw response");
        $this->assertStringNotContainsString('cost_price', $raw, "{$label}: no cost_price key at all");
    }

    // ---------------------------------------------------------------- order pages: never any cost

    public function test_the_order_create_edit_and_detail_pages_send_no_cost_prices_to_sales_staff(): void
    {
        $this->actingAs($this->sales());
        $s = $this->s();
        foreach (["{$s}/orders/create", "{$s}/orders/{$this->order->id}/edit", "{$s}/orders/{$this->order->id}"] as $uri) {
            $page = $this->get($uri)->assertOk();
            $this->assertSame([], $this->costKeys($page->viewData('page')['props']), "{$uri}: no cost_price in the page props");
            $this->assertNoCost($page, "{$uri} (HTML)");
        }
    }

    public function test_the_order_pages_send_no_cost_prices_in_inertia_responses_either(): void
    {
        $this->actingAs($this->sales());
        $headers = $this->inertiaHeaders();
        $s = $this->s();
        foreach (["{$s}/orders/create", "{$s}/orders/{$this->order->id}/edit", "{$s}/orders/{$this->order->id}"] as $uri) {
            $r = $this->withHeaders($headers)->get($uri)->assertOk();
            $this->assertSame([], $this->costKeys($r->json('props')), "{$uri}: no cost_price in the Inertia JSON");
            $this->assertNoCost($r, "{$uri} (Inertia JSON)");
        }
    }

    public function test_order_pages_send_no_cost_even_to_users_who_may_read_purchases(): void
    {
        // the order pages never use cost prices, so nobody receives them there (owner included)
        $s = $this->s();
        foreach ([$this->owner, $this->member(null, 'manager@test.local', 'manager')] as $user) {
            $this->actingAs($user);
            foreach (["{$s}/orders/create", "{$s}/orders/{$this->order->id}/edit", "{$s}/orders/{$this->order->id}"] as $uri) {
                $this->assertSame([], $this->costKeys($this->get($uri)->assertOk()->viewData('page')['props']), "{$uri}");
            }
        }
    }

    public function test_the_order_form_still_has_everything_it_uses(): void
    {
        $this->actingAs($this->sales());
        $props = $this->get("{$this->s()}/orders/create")->assertOk()->viewData('page')['props'];
        $shirt = collect($props['products'])->firstWhere('sku', 'SHIRT');
        $saree = collect($props['products'])->firstWhere('sku', 'SAREE');
        foreach (['id', 'name', 'sku', 'type', 'status', 'selling_price', 'stock_qty', 'tax_rate', 'variants'] as $key) {
            $this->assertArrayHasKey($key, $shirt, "product.{$key}");
        }
        foreach (['id', 'sku', 'price', 'stock_qty', 'attributes'] as $key) {
            $this->assertArrayHasKey($key, $saree['variants'][0], "variant.{$key}");
        }
        $this->assertSame('99.50', (string) $shirt['selling_price']);
    }

    // ---------------------------------------------------------------- product pages

    public function test_the_product_list_sends_no_cost_prices(): void
    {
        foreach (['products.read only' => ['products.read'], 'sales defaults' => Permissions::defaultsFor('sales')] as $label => $perms) {
            $this->actingAs($this->member($perms, md5($label) . '@test.local'));
            $page = $this->get("{$this->s()}/products")->assertOk();
            $this->assertSame([], $this->costKeys($page->viewData('page')['props']), $label);
            $this->assertNoCost($page, $label);
        }
    }

    public function test_the_product_page_sends_cost_prices_only_with_purchases_read(): void
    {
        $s = $this->s();
        foreach (['products.read only' => ['products.read'], 'sales defaults' => Permissions::defaultsFor('sales'),
            'everything but purchases.read' => array_values(array_diff(Permissions::all(), ['purchases.read']))] as $label => $perms) {
            $this->actingAs($this->member($perms, md5($label) . '@test.local'));
            foreach ([$this->shirt, $this->saree] as $product) {
                $page = $this->get("{$s}/products/{$product->id}")->assertOk();
                $this->assertSame([], $this->costKeys($page->viewData('page')['props']), "{$label}: {$product->sku}");
                $this->assertNoCost($page, "{$label}: {$product->sku}");
            }
        }

        $this->actingAs($this->member(['products.read', 'purchases.read'], 'purchases-reader@test.local'));
        $shirt = $this->get("{$s}/products/{$this->shirt->id}")->assertOk()->viewData('page')['props']['product'];
        $saree = $this->get("{$s}/products/{$this->saree->id}")->assertOk()->viewData('page')['props']['product'];
        $this->assertSame(self::PRODUCT_COST, (string) $shirt['cost_price']);
        $this->assertSame(self::VARIANT_COST, (string) $saree['variants'][0]['cost_price']);
    }

    public function test_the_owner_and_default_roles_with_purchases_read_still_see_the_product_cost(): void
    {
        foreach (['owner' => $this->owner, 'manager' => $this->member(null, 'mgr@test.local', 'manager'), 'employee' => $this->member(null, 'emp@test.local')] as $who => $user) {
            $this->actingAs($user);
            $product = $this->get("{$this->s()}/products/{$this->shirt->id}")->assertOk()->viewData('page')['props']['product'];
            $this->assertSame(self::PRODUCT_COST, (string) $product['cost_price'], $who);
        }
    }

    public function test_an_archived_product_page_follows_the_same_rule(): void
    {
        $this->delete("{$this->s()}/products/{$this->cap->id}")->assertRedirect(); // archive (owner)
        $this->actingAs($this->member(['products.read'], 'archived-reader@test.local'));
        $page = $this->get("{$this->s()}/products/{$this->cap->id}")->assertOk();
        $this->assertTrue($page->viewData('page')['props']['archived']);
        $this->assertSame([], $this->costKeys($page->viewData('page')['props']));
    }

    public function test_the_product_edit_form_keeps_cost_entry_for_users_who_may_edit_products(): void
    {
        $this->actingAs($this->member(['products.read', 'products.update'], 'editor@test.local')); // no purchases.read
        $s = $this->s();
        $shirt = $this->get("{$s}/products/{$this->shirt->id}/edit")->assertOk()->viewData('page')['props']['product'];
        $saree = $this->get("{$s}/products/{$this->saree->id}/edit")->assertOk()->viewData('page')['props']['product'];
        $this->assertSame(self::PRODUCT_COST, (string) $shirt['cost_price'], 'the form shows the saved cost');
        $this->assertSame(self::VARIANT_COST, (string) $saree['variants'][0]['cost_price']);

        // and saving the form still saves the cost
        $this->put("{$s}/products/{$this->shirt->id}", $this->productForm($this->shirt, ['cost_price' => 41.75]))->assertSessionHasNoErrors();
        $this->assertSame('41.75', (string) $this->shirt->fresh()->cost_price);
    }

    // ---------------------------------------------------------------- product CSV export

    private function exportRows(): array
    {
        $csv = $this->get("{$this->s()}/products/export")->assertOk()->streamedContent();
        $lines = array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF")), fn ($l) => $l !== ''));
        $header = str_getcsv($lines[0]);
        $rows = array_map(fn ($l) => array_combine($header, str_getcsv($l)), array_slice($lines, 1));

        return [$header, $rows];
    }

    public function test_the_product_csv_export_leaves_cost_cells_empty_without_purchases_read(): void
    {
        $this->actingAs($this->member(['products.read', 'products.create'], 'exporter@test.local'));
        [$header, $rows] = $this->exportRows();
        $this->assertSame(\App\Support\ProductCsvExport::HEADER, $header, 'the header (the import template) is unchanged');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame('', $row['cost_price'], "{$row['sku']}: cost_price empty");
            $this->assertSame('', $row['variant_cost'], "{$row['sku']} {$row['variant_sku']}: variant_cost empty");
        }
        $this->assertSame('99.50', collect($rows)->firstWhere('sku', 'SHIRT')['selling_price'], 'other columns unchanged');
    }

    public function test_the_product_csv_export_keeps_cost_values_with_purchases_read(): void
    {
        $this->actingAs($this->member(['products.read', 'products.create', 'purchases.read'], 'exporter2@test.local'));
        [, $rows] = $this->exportRows();
        $this->assertSame(self::PRODUCT_COST, collect($rows)->firstWhere('sku', 'SHIRT')['cost_price']);
        $this->assertSame(self::VARIANT_COST, collect($rows)->firstWhere('variant_sku', 'SAREE-RED')['variant_cost']);
    }

    // ---------------------------------------------------------------- unchanged: purchases, reports, lookup, setting

    public function test_purchase_pages_and_the_product_picker_keep_cost_prices(): void
    {
        $this->actingAs($this->member(['purchases.read', 'purchases.create', 'purchases.update'], 'buyer@test.local'));
        $picker = $this->getJson("{$this->s()}/purchases/product-search?q=SHIRT")->assertOk()->json('products');
        $this->assertEquals(40.25, collect($picker)->firstWhere('sku', 'SHIRT')['cost_price']);
        $saree = collect($this->getJson("{$this->s()}/purchases/product-search?q=SAREE")->json('products'))->firstWhere('sku', 'SAREE');
        $this->assertEquals(150.25, $saree['variants'][0]['cost_price']);

        // a saved bill's page and edit form still carry the product's cost on its cards
        $this->actingAs($this->owner);
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->cap, 2, 40.25)]);
        $this->actingAs($this->member(['purchases.read', 'purchases.update'], 'bill-reader@test.local'));
        foreach (["{$this->s()}/purchases/{$purchase->id}", "{$this->s()}/purchases/{$purchase->id}/edit"] as $uri) {
            $cards = $this->get($uri)->assertOk()->viewData('page')['props']['cards'];
            $this->assertStringContainsString('"cost_price":40.25', json_encode($cards), "{$uri}: card product cost");
        }
    }

    public function test_the_profit_and_margin_report_still_uses_cost_prices(): void
    {
        $this->quick($this->order, 'delivered')->assertSessionHasNoErrors();
        $this->actingAs($this->member(['reports.read'], 'reporter@test.local'));
        $margin = $this->get("{$this->s()}/reports/profit-loss")->assertOk()->viewData('page')['props']['margin']['totals'];
        $this->assertEquals(round(40.25 + 150.25, 2), $margin['cogs'], 'cost of goods from the order lines (snapshot / cost price)');
    }

    public function test_the_barcode_lookup_never_sent_and_still_does_not_send_cost(): void
    {
        $this->actingAs($this->sales());
        $json = $this->getJson("{$this->s()}/products/lookup?code=SHIRT")->assertOk()->json();
        $this->assertTrue($json['found']);
        $this->assertArrayNotHasKey('cost_price', $json);
    }

    public function test_the_show_cost_price_setting_is_not_an_access_control(): void
    {
        $this->store->setSetting('show_cost_price', '1');
        $this->actingAs($this->sales());
        $this->assertSame([], $this->costKeys($this->get("{$this->s()}/orders/create")->viewData('page')['props']));
        $this->assertSame([], $this->costKeys($this->get("{$this->s()}/products/{$this->shirt->id}")->viewData('page')['props']));
    }

    public function test_models_hide_cost_by_default(): void
    {
        $this->assertArrayNotHasKey('cost_price', Product::find($this->shirt->id)->toArray());
        $this->assertArrayNotHasKey('cost_price', $this->red->fresh()->toArray());
        $this->assertSame('40.25', (string) Product::find($this->shirt->id)->cost_price, 'still readable on the server');
    }
}
