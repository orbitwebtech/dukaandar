<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Phase 6d: historical cost snapshot on order items (order_items.unit_cost).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class OrderCostSnapshotTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $simple;      // cost 100, price 250
    private Product $other;       // cost 40, price 90 (used for replacements)
    private Product $noCost;      // no cost anywhere
    private Product $variable;    // product-level cost 50
    private ProductVariant $red;  // cost 300, price 600
    private ProductVariant $blue; // cost 350, price 700
    private ProductVariant $green; // no own cost -> falls back to product cost 50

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

        $this->simple = $this->product(['name' => 'Simple', 'cost_price' => 100, 'selling_price' => 250]);
        $this->other = $this->product(['name' => 'Other', 'cost_price' => 40, 'selling_price' => 90]);
        $this->noCost = $this->product(['name' => 'No Cost', 'cost_price' => null, 'selling_price' => 75]);
        $this->variable = $this->product(['name' => 'Variable', 'type' => 'variable', 'cost_price' => 50, 'selling_price' => null, 'stock_qty' => 0]);
        $this->red = $this->variant(['Color' => 'Red'], 300, 600);
        $this->blue = $this->variant(['Color' => 'Blue'], 350, 700);
        $this->green = $this->variant(['Color' => 'Green'], null, 500);

        $this->actingAs($this->owner);
    }

    // ---------------------------------------------------------------- creation

    public function test_creating_an_order_saves_the_simple_product_cost_snapshot(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 2)]);

        $this->assertSame('100.00', $order->items[0]->unit_cost);
    }

    public function test_creating_an_order_saves_the_selected_variant_cost_snapshot(): void
    {
        $order = $this->createOrder([
            $this->line($this->variable, 1, $this->red),
            $this->line($this->variable, 1, $this->blue),
            $this->line($this->variable, 1, $this->green),
        ]);

        $this->assertSame(['300.00', '350.00', '50.00'], $order->items->pluck('unit_cost')->all(),
            'each line gets its own variant cost; a variant without a cost falls back to the product cost, as reports do');
    }

    public function test_a_line_with_no_known_cost_gets_a_null_snapshot(): void
    {
        $order = $this->createOrder([$this->line($this->noCost, 1)]);

        $this->assertNull($order->items[0]->unit_cost);
    }

    public function test_changing_the_product_cost_after_the_order_does_not_change_its_snapshot(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 2)]);
        $this->simple->update(['cost_price' => 175]);

        $this->assertSame('100.00', $order->items[0]->fresh()->unit_cost);
    }

    public function test_changing_the_variant_cost_after_the_order_does_not_change_its_snapshot(): void
    {
        $order = $this->createOrder([$this->line($this->variable, 1, $this->red)]);
        $this->red->update(['cost_price' => 999]);
        $this->variable->update(['cost_price' => 888]);

        $this->assertSame('300.00', $order->items[0]->fresh()->unit_cost);
    }

    public function test_duplicating_an_order_snapshots_todays_cost_for_the_copy(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 1)]);
        $this->simple->update(['cost_price' => 130]);

        $this->post("/store/test-store/orders/{$order->id}/duplicate")->assertRedirect();

        $copy = Order::where('id', '!=', $order->id)->latest('id')->first();
        $this->assertSame('130.00', $copy->items[0]->unit_cost);
        $this->assertSame('100.00', $order->items[0]->fresh()->unit_cost, 'original order untouched');
    }

    // ----------------------------------------------------------------- editing

    public function test_editing_keeps_unchanged_lines_snapshot_and_recaptures_edited_lines(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 2), $this->line($this->variable, 1, $this->red)]);
        $this->simple->update(['cost_price' => 120]);
        $this->red->update(['cost_price' => 330]);

        // Line 1 unchanged, line 2 qty 1 -> 2, plus a brand-new line
        $this->updateOrder($order, [
            $this->line($this->simple, 2),
            $this->line($this->variable, 2, $this->red),
            $this->line($this->other, 1),
        ]);

        $this->assertSame(['100.00', '330.00', '40.00'], $order->fresh()->items->pluck('unit_cost')->all());
    }

    public function test_editing_only_order_details_keeps_every_snapshot(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 2), $this->line($this->variable, 1, $this->red)]);
        $this->simple->update(['cost_price' => 120]);
        $this->red->update(['cost_price' => 330]);

        $this->updateOrder($order, [$this->line($this->simple, 2), $this->line($this->variable, 1, $this->red)], ['notes' => 'changed note', 'status' => 'delivered']);

        $this->assertSame(['100.00', '300.00'], $order->fresh()->items->pluck('unit_cost')->all());
    }

    public function test_changing_a_lines_unit_price_or_discount_counts_as_an_edit(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 1), $this->line($this->other, 1)]);
        $this->simple->update(['cost_price' => 120]);
        $this->other->update(['cost_price' => 45]);

        $this->updateOrder($order, [
            $this->line($this->simple, 1, null, ['unit_price' => 260]),
            $this->line($this->other, 1, null, ['line_discount_type' => 'flat', 'line_discount_value' => 10]),
        ]);

        $this->assertSame(['120.00', '45.00'], $order->fresh()->items->pluck('unit_cost')->all());
    }

    public function test_replacing_a_line_does_not_keep_the_previous_items_snapshot(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 1), $this->line($this->variable, 1, $this->red)]);

        // Simple -> Other product, Red -> Blue variant (same qty / price as before)
        $this->updateOrder($order, [
            $this->line($this->other, 1, null, ['unit_price' => 250]),
            $this->line($this->variable, 1, $this->blue, ['unit_price' => 600]),
        ]);

        $items = $order->fresh()->items;
        $this->assertSame([$this->other->id, $this->variable->id], $items->pluck('product_id')->all());
        $this->assertSame([null, $this->blue->id], $items->pluck('variant_id')->all());
        $this->assertSame(['40.00', '350.00'], $items->pluck('unit_cost')->all());
    }

    public function test_removing_a_line_leaves_the_remaining_lines_snapshot_alone(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 1), $this->line($this->other, 1)]);
        $this->other->update(['cost_price' => 45]);

        $this->updateOrder($order, [$this->line($this->other, 1)]);

        $items = $order->fresh()->items;
        $this->assertCount(1, $items);
        $this->assertSame('40.00', $items[0]->unit_cost);
    }

    public function test_editing_one_order_does_not_touch_another_orders_snapshots(): void
    {
        $first = $this->createOrder([$this->line($this->simple, 1)]);
        $second = $this->createOrder([$this->line($this->simple, 1)]);
        $this->simple->update(['cost_price' => 120]);

        $this->updateOrder($second, [$this->line($this->simple, 3)]);

        $this->assertSame('100.00', $first->items[0]->fresh()->unit_cost);
        $this->assertSame('120.00', $second->fresh()->items[0]->unit_cost);
    }

    // ------------------------------------------------- old orders (NULL snapshot)

    public function test_old_orders_with_null_snapshots_keep_working(): void
    {
        $legacy = $this->legacyOrder([[$this->simple, 2, null], [$this->other, 1, null]], 'confirmed');

        $this->get("/store/test-store/orders/{$legacy->id}")->assertOk();
        $this->get("/store/test-store/orders/{$legacy->id}/edit")->assertOk();
        $this->patch("/store/test-store/orders/{$legacy->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertRedirect();
        $this->assertSame('delivered', $legacy->fresh()->status);
        $this->assertSame(48, $this->simple->fresh()->stock_qty, 'status change still moves stock');

        // Edit: the unchanged old line stays NULL (no backfill), the edited one gets today's cost
        $this->simple->update(['cost_price' => 120]);
        $this->updateOrder($legacy, [$this->line($this->simple, 2), $this->line($this->other, 5)], ['status' => 'delivered']);
        $this->assertSame([null, '40.00'], $legacy->fresh()->items->pluck('unit_cost')->all());
    }

    public function test_cost_snapshot_is_not_exposed_in_order_page_props(): void
    {
        $order = $this->createOrder([$this->line($this->simple, 1)]);

        $props = $this->props($this->get("/store/test-store/orders/{$order->id}")->assertOk());

        $this->assertArrayHasKey('unit_price', $props['order']['items'][0]);
        $this->assertArrayNotHasKey('unit_cost', $props['order']['items'][0]);
    }

    // ---------------------------------------------------------------- reports

    public function test_profit_report_uses_the_saved_snapshot_when_present(): void
    {
        $this->createOrder([$this->line($this->simple, 2), $this->line($this->variable, 1, $this->red)]);
        $this->simple->update(['cost_price' => 120]);
        $this->red->update(['cost_price' => 330]);

        $margin = $this->profitReport()['margin'];

        $this->assertEquals(1100, $margin['totals']['revenue']);
        $this->assertEquals(500, $margin['totals']['cogs'], '2 x 100 + 1 x 300 (snapshots), not 2 x 120 + 330');
        $this->assertEquals(600, $margin['totals']['gross_margin']);
        $this->assertSame(0, $margin['totals']['missing_cost_count']);
        $this->assertEquals(500, collect($margin['daily'])->sum('cost'));
        $this->assertEquals(200, collect($margin['top_products'])->firstWhere('name', 'Simple')['cost']);
        $this->assertEquals(500, collect($margin['by_category'])->sum('cost'));

        $csv = $this->get('/store/test-store/reports/export/margin?' . $this->allTime())->assertOk()->streamedContent();
        $this->assertStringContainsString("Simple,{$this->simple->sku},Uncategorised,2,500.00,200.00,300.00,60", $csv);
        $this->assertStringContainsString("Variable,{$this->variable->sku},Uncategorised,1,600.00,300.00,300.00,50", $csv);
    }

    public function test_profit_report_falls_back_to_current_cost_when_the_snapshot_is_null(): void
    {
        $this->legacyOrder([[$this->simple, 3, null], [$this->variable, 1, $this->red]], 'delivered');

        $this->assertEquals(600, $this->profitReport()['margin']['totals']['cogs'], '3 x 100 + 300 at current cost');

        $this->simple->update(['cost_price' => 120]);
        $this->red->update(['cost_price' => 330]);
        $margin = $this->profitReport()['margin'];
        $this->assertEquals(690, $margin['totals']['cogs'], 'old lines follow the current cost, exactly as before 6d');
        $this->assertEquals(690, collect($margin['daily'])->sum('cost'));

        $csv = $this->get('/store/test-store/reports/export/margin?' . $this->allTime())->streamedContent();
        $this->assertStringContainsString("Simple,{$this->simple->sku},Uncategorised,3,750.00,360.00,390.00,52", $csv);
    }

    public function test_missing_cost_count_still_flags_lines_with_no_cost_anywhere(): void
    {
        $this->legacyOrder([[$this->noCost, 1, null]], 'confirmed');   // old line, no cost
        $this->createOrder([$this->line($this->noCost, 2)]);           // new line, null snapshot
        $this->createOrder([$this->line($this->simple, 1)]);           // costed

        $totals = $this->profitReport()['margin']['totals'];
        $this->assertSame(2, $totals['missing_cost_count']);
        $this->assertEquals(100, $totals['cogs']);
    }

    public function test_mixed_old_and_new_orders_combine_snapshot_and_fallback(): void
    {
        $this->legacyOrder([[$this->simple, 1, null]], 'confirmed'); // fallback
        $this->createOrder([$this->line($this->simple, 1)]);         // snapshot 100
        $this->simple->update(['cost_price' => 150]);

        $this->assertEquals(250, $this->profitReport()['margin']['totals']['cogs'], '150 (current, old line) + 100 (snapshot)');
    }

    public function test_revenue_status_filter_and_unrelated_totals_are_unchanged(): void
    {
        $this->createOrder([$this->line($this->simple, 2)]);                                               // confirmed 500
        // Order-level discount (non-whole on purpose: SQLite stores whole decimals as integers and would
        // integer-divide the existing revenue-allocation SQL; MySQL doesn't)
        $this->createOrder([$this->line($this->other, 3)], ['status' => 'delivered', 'discount_type' => 'flat', 'discount_value' => 27.5]); // 270 - 27.50
        $this->legacyOrder([[$this->variable, 1, $this->red]], 'delivered');                              // 600, old line
        $this->createOrder([$this->line($this->simple, 10)], ['status' => 'draft']);                       // excluded
        $this->createOrder([$this->line($this->simple, 20)], ['status' => 'cancelled']);                   // excluded
        Purchase::create(['store_id' => $this->store->id, 'recorded_by' => $this->owner->id, 'supplier' => 'S',
            'subtotal' => 400, 'gst_amount' => 20, 'total' => 420, 'purchase_date' => now()->toDateString()]);
        Expense::create(['organization_id' => $this->store->organization_id, 'store_id' => $this->store->id, 'recorded_by' => $this->owner->id,
            'category' => 'Rent', 'amount' => 150, 'expense_date' => now()->toDateString()]);

        $before = $this->profitReport();
        $salesBefore = $this->salesReport();

        $this->assertEquals(1342.5, $before['margin']['totals']['revenue'], '500 + (270 - 27.50) + 600; draft and cancelled excluded');
        $this->assertEquals(200 + 120 + 300, $before['margin']['totals']['cogs']);
        $this->assertEquals(1342.5, $before['profit']['totals']['revenue']);
        $this->assertEquals(420, $before['profit']['totals']['cogs'], 'cash P&L still uses purchase totals');
        $this->assertEquals(150, $before['profit']['totals']['opex']);
        $this->assertEquals(1342.5 - 420 - 150, $before['profit']['totals']['net_profit']);

        // Cost changes move only the old (fallback) line's cost; nothing else in any report moves
        $this->simple->update(['cost_price' => 999]);
        $this->other->update(['cost_price' => 999]);
        $this->red->update(['cost_price' => 310]);
        $after = $this->profitReport();

        $this->assertEquals(200 + 120 + 310, $after['margin']['totals']['cogs']);
        $this->assertEquals($before['margin']['totals']['revenue'], $after['margin']['totals']['revenue']);
        $this->assertEquals(collect($before['margin']['daily'])->sum('revenue'), collect($after['margin']['daily'])->sum('revenue'));
        $this->assertEquals($before['profit'], $after['profit']);
        $this->assertEquals($salesBefore, $this->salesReport());
    }

    // -------------------------------------------------------------- migration

    public function test_the_migration_is_reversible(): void
    {
        $migration = $this->migrationInstance(database_path('migrations/2024_01_01_000033_add_unit_cost_to_order_items.php'));
        $this->assertTrue(Schema::hasColumn('order_items', 'unit_cost'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('order_items', 'unit_cost'));
        $this->assertTrue(Schema::hasColumn('order_items', 'unit_price'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('order_items', 'unit_cost'));
    }

    public function test_the_migration_refuses_rollback_while_saved_cost_values_exist(): void
    {
        $migration = $this->migrationInstance(database_path('migrations/2024_01_01_000033_add_unit_cost_to_order_items.php'));
        $order = $this->createOrder([$this->line($this->simple, 2)]);
        $this->assertSame('100.00', $order->items[0]->unit_cost);

        try {
            $migration->down();
            $this->fail('Rollback should be refused while order items contain saved cost-at-sale values.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cannot roll back: order items already contain saved cost-at-sale values (order_items.unit_cost). '
                . 'Restore from the database backup instead.', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('order_items', 'unit_cost'), 'the column is kept');
        $this->assertSame('100.00', $order->items[0]->fresh()->unit_cost, 'the saved cost is kept');
    }

    public function test_the_migration_rolls_back_when_order_items_have_no_saved_cost(): void
    {
        $migration = $this->migrationInstance(database_path('migrations/2024_01_01_000033_add_unit_cost_to_order_items.php'));
        $legacy = $this->legacyOrder([[$this->simple, 2, null], [$this->other, 1, null]], 'confirmed');
        $this->assertSame([null, null], $legacy->items->pluck('unit_cost')->all());

        $migration->down();
        $this->assertFalse(Schema::hasColumn('order_items', 'unit_cost'));
        $this->assertSame(2, OrderItem::where('order_id', $legacy->id)->count(), 'order lines are untouched');

        $migration->up();
        $this->assertTrue(Schema::hasColumn('order_items', 'unit_cost'));
        $this->assertSame([null, null], $legacy->fresh()->items->pluck('unit_cost')->all());
    }

    // ---------------------------------------------------------------- helpers

    private function product(array $attributes): Product
    {
        return Product::create($attributes + [
            'store_id' => $this->store->id, 'type' => 'simple', 'sku' => 'SKU-' . uniqid(),
            'tax_rate' => 0, 'stock_qty' => 50, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);
    }

    private function variant(array $attributes, ?float $cost, float $price): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $this->variable->id, 'store_id' => $this->store->id, 'sku' => 'V-' . uniqid(),
            'attributes' => $attributes, 'price' => $price, 'cost_price' => $cost, 'stock_qty' => 20, 'low_stock_threshold' => 5,
        ]);
    }

    private function line(Product $product, int $qty, ?ProductVariant $variant = null, array $over = []): array
    {
        return $over + [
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
        $this->post('/store/test-store/orders', $this->payload($items, $over))->assertSessionHasNoErrors()->assertRedirect();
        $order = Order::where('id', '>', $before)->firstOrFail();

        return $order->load(['items' => fn ($q) => $q->orderBy('id')]);
    }

    private function updateOrder(Order $order, array $items, array $over = []): void
    {
        $this->put("/store/test-store/orders/{$order->id}", $this->payload($items, $over))->assertSessionHasNoErrors()->assertRedirect();
    }

    /** An order saved before Phase 6d: lines without a cost snapshot. Lines: [product, qty, variant]. */
    private function legacyOrder(array $lines, string $status): Order
    {
        $subtotal = 0;
        foreach ($lines as [$product, $qty, $variant]) {
            $subtotal += $qty * (float) ($variant?->price ?? $product->selling_price);
        }
        $order = Order::create([
            'store_id' => $this->store->id, 'order_number' => Order::generateOrderNumber($this->store->id),
            'customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'subtotal' => $subtotal, 'total' => $subtotal, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
        ]);
        foreach ($lines as [$product, $qty, $variant]) {
            $price = (float) ($variant?->price ?? $product->selling_price);
            OrderItem::create([
                'order_id' => $order->id, 'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => $variant?->id,
                'qty' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price,
            ]);
        }
        $this->assertSame($lines ? array_fill(0, count($lines), null) : [], $order->items()->orderBy('id')->pluck('unit_cost')->all());

        return $order;
    }

    private function allTime(): string
    {
        return 'period=custom&from=2000-01-01&to=2100-12-31';
    }

    private function profitReport(): array
    {
        return $this->props($this->get('/store/test-store/reports/profit-loss?' . $this->allTime())->assertOk());
    }

    private function salesReport(): array
    {
        $props = $this->props($this->get('/store/test-store/reports/sales?' . $this->allTime())->assertOk());
        unset($props['auth'], $props['flash'], $props['errors']);

        return $props;
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }
}
