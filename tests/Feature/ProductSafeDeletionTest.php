<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Critical bug 1: deleting a product must never change historical orders, invoices or reports.
 * Delete always archives (soft delete), with or without order / purchase history (D4, P3); removing a
 * product for good is a separate action for archived products only (see ProductPermanentDeleteTest).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class ProductSafeDeletionTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $unused;      // never ordered or purchased
    private Product $sold;        // simple, GST 18%, used in an order
    private Product $variable;    // variable, one variant used in an order
    private ProductVariant $red;
    private ProductVariant $blue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create([
            'organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Test Owner', 'email' => 'owner@test.local', 'password' => 'password',
        ]);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Test Store', 'slug' => 'test-store', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Test Customer', 'whatsapp' => '919999999999']);

        $this->unused = $this->product(['name' => 'Unused Cap', 'sku' => 'CAP-1', 'cost_price' => 10, 'selling_price' => 20.5]);
        $this->sold = $this->product(['name' => 'Sold Kurta', 'sku' => 'KURTA-1', 'cost_price' => 100.25, 'selling_price' => 250.75, 'tax_rate' => 18, 'stock_qty' => 3, 'low_stock_threshold' => 5]);
        $this->variable = $this->product(['name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'cost_price' => 50, 'selling_price' => null, 'stock_qty' => 0]);
        $this->red = $this->variant('SAREE-RED', ['Color' => 'Red'], 300.5, 600.25);
        $this->blue = $this->variant('SAREE-BLUE', ['Color' => 'Blue'], 350.5, 700.25);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------ delete vs archive

    // D4 (P3): these two used to expect a permanent delete; their original assertions moved to ProductPermanentDeleteTest.
    public function test_a_product_never_used_in_an_order_or_purchase_is_archived_too(): void
    {
        $this->delete(self::S . "/products/{$this->unused->id}")
            ->assertRedirect()->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Product archived.'));

        $archived = Product::withTrashed()->find($this->unused->id);
        $this->assertNotNull($archived, 'row kept, not removed');
        $this->assertTrue($archived->trashed(), 'archived (deleted_at set)');
    }

    public function test_an_unused_variable_product_is_archived_and_keeps_its_variants(): void
    {
        $this->delete(self::S . "/products/{$this->variable->id}")->assertRedirect();

        $this->assertTrue(Product::withTrashed()->find($this->variable->id)->trashed());
        $this->assertSame(2, ProductVariant::where('product_id', $this->variable->id)->count(), 'both variants kept');
    }

    public function test_a_product_with_orders_is_archived_and_the_order_stays_exactly_the_same(): void
    {
        $order = $this->createOrder([$this->line($this->sold, 2), $this->line($this->unused, 1)]);
        $before = $this->snapshot($order);

        $this->delete(self::S . "/products/{$this->sold->id}")
            ->assertRedirect()->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Product archived.'));

        $archived = Product::withTrashed()->find($this->sold->id);
        $this->assertNotNull($archived, 'row kept');
        $this->assertTrue($archived->trashed(), 'archived (deleted_at set)');
        $this->assertNull(Product::find($this->sold->id), 'hidden from normal queries');
        $this->assertSame($before, $this->snapshot($order->fresh()), 'order header and every line unchanged');
    }

    public function test_a_variable_product_with_orders_is_archived_and_keeps_its_variants_and_order_links(): void
    {
        $order = $this->createOrder([$this->line($this->variable, 1, $this->red)]);
        $before = $this->snapshot($order);

        $this->delete(self::S . "/products/{$this->variable->id}")->assertRedirect();

        $this->assertTrue(Product::withTrashed()->find($this->variable->id)->trashed());
        $this->assertSame(2, ProductVariant::where('product_id', $this->variable->id)->count(), 'variants kept');
        $this->assertSame($before, $this->snapshot($order->fresh()));
        $this->assertSame($this->red->id, $order->fresh()->items[0]->variant_id, 'variant link kept');
    }

    public function test_cancelled_and_draft_orders_also_count_as_history(): void
    {
        $cancelled = $this->createOrder([$this->line($this->sold, 1)], ['status' => 'cancelled']);
        $draft = $this->createOrder([$this->line($this->unused, 1)], ['status' => 'draft']);

        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();
        $this->delete(self::S . "/products/{$this->unused->id}")->assertRedirect();

        $this->assertTrue(Product::withTrashed()->find($this->sold->id)->trashed());
        $this->assertTrue(Product::withTrashed()->find($this->unused->id)->trashed());
        $this->assertSame(1, $cancelled->items()->count());
        $this->assertSame(1, $draft->items()->count());
    }

    public function test_a_product_bought_on_a_purchase_bill_is_archived_and_the_bill_keeps_its_product_link(): void
    {
        $this->post(self::S . '/purchases', [
            'supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(),
            'items' => [['mode' => 'existing_simple', 'product_id' => $this->unused->id, 'qty' => 4, 'cost' => 9.5, 'gst_percent' => 0, 'update_cost_price' => false]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $line = PurchaseItem::where('product_id', $this->unused->id)->firstOrFail();

        $this->delete(self::S . "/products/{$this->unused->id}")->assertRedirect();

        $this->assertTrue(Product::withTrashed()->find($this->unused->id)->trashed(), 'archived, not deleted');
        $this->assertSame($this->unused->id, $line->fresh()->product_id, 'purchase line still linked (a hard delete would null it)');
        $this->get(self::S . "/purchases/{$line->purchase_id}")->assertOk();
    }

    // ------------------------------------------------- orders, invoices and reports

    public function test_order_page_and_invoice_still_show_the_archived_product(): void
    {
        $order = $this->createOrder([$this->line($this->sold, 2), $this->line($this->variable, 1, $this->red)]);
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();
        $this->delete(self::S . "/products/{$this->variable->id}")->assertRedirect();

        $items = $this->props($this->get(self::S . "/orders/{$order->id}")->assertOk())['order']['items'];
        $this->assertSame(['Sold Kurta', 'Silk Saree'], array_column(array_column($items, 'product'), 'name'));

        $this->get(self::S . "/orders/{$order->id}/invoice-pdf")->assertOk();
        $html = view('invoices.pdf', ['order' => $order->fresh()->load('customer', 'items.product', 'items.variant'), 'settings' => collect()])->render();
        $this->assertStringContainsString('Sold Kurta', $html);
        $this->assertStringContainsString('KURTA-1', $html);
        $this->assertStringContainsString('Silk Saree', $html);

        $this->get(self::S . "/customers/{$this->customer->id}")->assertOk();
    }

    public function test_sales_and_profit_reports_are_identical_before_and_after_archiving(): void
    {
        $this->createOrder([$this->line($this->sold, 2), $this->line($this->variable, 1, $this->red)], ['status' => 'delivered']);
        $this->createOrder([$this->line($this->sold, 1), $this->line($this->unused, 3)], ['status' => 'confirmed']);
        $sales = $this->salesReport();
        $profit = $this->profitReport();
        $this->assertGreaterThan(0, $profit['revenue'] ?? 1, 'reports have data');

        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();
        $this->delete(self::S . "/products/{$this->variable->id}")->assertRedirect();

        $this->assertSame($sales, $this->salesReport(), 'sales report unchanged');
        $this->assertSame($profit, $this->profitReport(), 'profit & loss report unchanged');
        $this->get(self::S . '/reports/export/margin?' . $this->allTime())->assertOk();
    }

    public function test_editing_an_order_that_contains_an_archived_product_keeps_its_lines_and_gst(): void
    {
        $order = $this->createOrder([$this->line($this->sold, 1), $this->line($this->unused, 1)]);
        $taxBefore = $order->items->pluck('tax_amount', 'product_id')->all();
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();

        $this->put(self::S . "/orders/{$order->id}", $this->payload([$this->line($this->sold, 1), $this->line($this->unused, 1)], ['notes' => 'edited']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $fresh = $order->fresh()->load('items');
        $this->assertSame([$this->sold->id, $this->unused->id], $fresh->items->pluck('product_id')->all());
        $this->assertSame($taxBefore, $fresh->items->pluck('tax_amount', 'product_id')->all(), '18% GST still applied to the archived product line');
        $this->assertSame('100.25', $fresh->items[0]->unit_cost, 'cost snapshot kept');
    }

    public function test_deleting_a_delivered_order_still_restores_stock_of_an_archived_product(): void
    {
        $order = $this->createOrder([$this->line($this->sold, 2)], ['status' => 'delivered']);
        $this->assertSame(1, (int) $this->sold->fresh()->stock_qty);
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();

        $this->delete(self::S . "/orders/{$order->id}")->assertRedirect();

        $this->assertSame(3, (int) Product::withTrashed()->find($this->sold->id)->stock_qty);
    }

    // ------------------------------------- archived products are hidden where active ones are expected

    public function test_archived_products_are_hidden_from_products_pages_and_order_pickers(): void
    {
        $this->createOrder([$this->line($this->sold, 1), $this->line($this->variable, 1, $this->red)]);
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();
        $this->delete(self::S . "/products/{$this->variable->id}")->assertRedirect();

        $list = $this->props($this->get(self::S . '/products')->assertOk())['products']['data'];
        $this->assertSame(['Unused Cap'], array_column($list, 'name'));
        $this->assertSame(0, $this->props($this->get(self::S . '/products?search=Kurta')->assertOk())['products']['total']);

        // P3: an archived product keeps a read-only page (archived banner, history); it is reachable from past orders
        // and purchase bills, never from lists or pickers. Everything that would change it stays 404.
        $this->assertTrue($this->props($this->get(self::S . "/products/{$this->sold->id}")->assertOk())['archived']);
        $this->get(self::S . "/products/{$this->sold->id}/edit")->assertNotFound();
        $this->put(self::S . "/products/{$this->sold->id}", ['name' => 'X', 'type' => 'simple', 'status' => 'active'])->assertNotFound();
        $this->post(self::S . "/products/{$this->sold->id}/duplicate")->assertNotFound();
        $this->post(self::S . "/products/{$this->sold->id}/adjust-stock", ['adjustment' => 5])->assertNotFound();
        $this->delete(self::S . "/products/{$this->sold->id}")->assertNotFound();

        $pickable = array_column($this->props($this->get(self::S . '/orders/create')->assertOk())['products'], 'name');
        $this->assertSame(['Unused Cap'], $pickable);

        $this->getJson(self::S . '/products/lookup?code=KURTA-1')->assertJson(['found' => false]);
        $this->getJson(self::S . '/products/lookup?code=SAREE-RED')->assertJson(['found' => false]);
        $this->getJson(self::S . '/products/lookup?code=CAP-1')->assertJson(['found' => true]);
    }

    public function test_archived_products_are_hidden_from_purchase_pickers(): void
    {
        $this->createOrder([$this->line($this->sold, 1)]);
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();

        $this->assertSame([], $this->getJson(self::S . '/purchases/product-search?q=Kurta')->assertOk()->json('products'));
        $this->assertSame([], $this->getJson(self::S . '/purchases/product-name-match?name=Sold%20Kurta')->assertOk()->json('products'));

        $this->post(self::S . '/purchases', [
            'supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(),
            'items' => [['mode' => 'existing_simple', 'product_id' => $this->sold->id, 'qty' => 1, 'cost' => 1, 'gst_percent' => 0]],
        ])->assertSessionHasErrors('items.0.product_id');
    }

    public function test_archived_products_are_left_out_of_stock_reports_and_dashboard(): void
    {
        $this->createOrder([$this->line($this->sold, 1)]);
        $this->assertContains('Sold Kurta', array_column($this->props($this->get(self::S . '/dashboard')->assertOk())['lowStockProducts'], 'name'), 'low stock before');

        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();

        $inventory = $this->props($this->get(self::S . '/reports/inventory')->assertOk());
        $this->assertNotContains('Sold Kurta', array_column($inventory['products'], 'name'));
        $this->assertNotContains('Sold Kurta', array_column($inventory['slowMoving'], 'name'));
        $this->assertNotContains('Sold Kurta', array_column($this->props($this->get(self::S . '/dashboard')->assertOk())['lowStockProducts'], 'name'));
    }

    public function test_the_sku_of_an_archived_product_stays_reserved_with_a_clear_message(): void
    {
        $this->createOrder([$this->line($this->sold, 1), $this->line($this->variable, 1, $this->red)]);
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();
        $this->delete(self::S . "/products/{$this->variable->id}")->assertRedirect();

        $this->post(self::S . '/products', $this->form(['name' => 'New', 'sku' => 'kurta-1', 'type' => 'simple', 'status' => 'active', 'selling_price' => 1]))
            ->assertSessionHasErrors(['sku' => 'SKU "kurta-1" is already used by archived product "Sold Kurta" in this store. SKUs must be unique.']);
        $this->post(self::S . '/products', $this->form(['name' => 'New', 'sku' => 'SAREE-RED', 'type' => 'simple', 'status' => 'active', 'selling_price' => 1]))
            ->assertSessionHasErrors(['sku' => 'SKU "SAREE-RED" is already used by a variant of "Silk Saree" in this store. SKUs must be unique.']);
        $this->post(self::S . '/products', $this->form(['name' => 'New', 'sku' => 'NEW-1', 'type' => 'simple', 'status' => 'active', 'selling_price' => 1]))
            ->assertSessionHasNoErrors();
    }

    public function test_existing_product_workflows_still_work_alongside_archived_products(): void
    {
        $this->createOrder([$this->line($this->sold, 1)]);
        $this->delete(self::S . "/products/{$this->sold->id}")->assertRedirect();

        $this->post(self::S . '/products', $this->form(['name' => 'Fresh', 'sku' => 'FRESH-1', 'type' => 'simple', 'status' => 'active', 'selling_price' => 5, 'stock_qty' => 2]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $fresh = Product::where('sku', 'FRESH-1')->firstOrFail();
        $this->put(self::S . "/products/{$fresh->id}", $this->form(['name' => 'Fresh 2', 'sku' => 'FRESH-1', 'type' => 'simple', 'status' => 'active', 'selling_price' => 6, 'stock_qty' => 2]))
            ->assertSessionHasNoErrors();
        $this->post(self::S . "/products/{$fresh->id}/duplicate")->assertRedirect();
        $this->post(self::S . "/products/{$fresh->id}/adjust-stock", ['variant_id' => null, 'direction' => 'increase', 'quantity' => 3, 'reason' => 'found_in_count'])->assertRedirect();
        $this->assertSame(5, (int) $fresh->fresh()->stock_qty);
        $this->createOrder([$this->line($fresh->fresh(), 1)]);
        $this->get(self::S . '/categories')->assertOk();
    }

    // ---------------------------------------------------------------- helpers

    /** Product form payload with the keys the real form always sends. */
    private function form(array $fields): array
    {
        return $fields + ['barcode' => '', 'category_id' => null, 'description' => '', 'cost_price' => null, 'tax_rate' => 0, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'variants' => []];
    }

    private function product(array $attributes): Product
    {
        return Product::create($attributes + [
            'store_id' => $this->store->id, 'type' => 'simple', 'tax_rate' => 0,
            'stock_qty' => 50, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);
    }

    private function variant(string $sku, array $attributes, float $cost, float $price): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $this->variable->id, 'store_id' => $this->store->id, 'sku' => $sku,
            'attributes' => $attributes, 'price' => $price, 'cost_price' => $cost, 'stock_qty' => 20, 'low_stock_threshold' => 5,
        ]);
    }

    private function line(Product $product, int $qty, ?ProductVariant $variant = null): array
    {
        return [
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'qty' => $qty,
            'unit_price' => (float) ($variant?->price ?? $product->selling_price),
        ];
    }

    private function payload(array $items, array $over = []): array
    {
        return $over + [
            'customer_id' => $this->customer->id,
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => $items,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ];
    }

    private function createOrder(array $items, array $over = []): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::S . '/orders', $this->payload($items, $over))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail()->load(['items' => fn ($q) => $q->orderBy('id')]);
    }

    /** Every stored column of the order and its lines. */
    private function snapshot(Order $order): array
    {
        return [
            'order' => Order::whereKey($order->id)->first()->getAttributes(),
            'items' => OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }

    private function allTime(): string
    {
        return 'period=custom&from=2000-01-01&to=2100-12-31';
    }

    private function salesReport(): array
    {
        $props = $this->props($this->get(self::S . '/reports/sales?' . $this->allTime())->assertOk());
        unset($props['auth'], $props['flash'], $props['errors']);

        return $props;
    }

    private function profitReport(): array
    {
        $props = $this->props($this->get(self::S . '/reports/profit-loss?' . $this->allTime())->assertOk());
        unset($props['auth'], $props['flash'], $props['errors']);

        return $props;
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }
}
