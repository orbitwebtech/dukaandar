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
 * Simple -> Variable stock conversion protection: the conversion is refused (error on `type`, nothing
 * written) when the product has order history (any status), purchase history or non-zero stock; when it
 * is allowed it needs at least one variant and keeps the saved selling price and low-stock threshold.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class SimpleToVariableConversionTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';
    private const TAIL = 'Create a new variable product instead. You can archive the old product once its stock is sold.';

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $shirt;  // simple, no history, stock 0, price 250.75, threshold 4

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Test Store', 'slug' => 'test-store', 'status' => 'active']);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Test Customer', 'whatsapp' => '919999999999']);

        $this->shirt = $this->simple('Linen Shirt', 'SHIRT', 0);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ allowed conversion

    public function test_a_product_with_no_history_and_zero_stock_converts_with_its_variants(): void
    {
        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 6), $this->variantRow('L', 'SHIRT-L', 0)])
            ->assertSessionHasNoErrors()->assertRedirect();

        $p = $this->shirt->fresh();
        $this->assertSame(['variable', 0], [$p->type, (int) $p->stock_qty]);
        $this->assertSame([6, 0], ProductVariant::where('product_id', $p->id)->orderBy('id')->pluck('stock_qty')->map(fn ($q) => (int) $q)->all());
        $this->assertNotNull($p->last_restocked_at);
    }

    public function test_a_converted_product_keeps_its_selling_price_threshold_and_other_fields(): void
    {
        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1)], ['selling_price' => 1, 'low_stock_threshold' => 99])->assertSessionHasNoErrors();

        $p = $this->shirt->fresh();
        $this->assertSame(['250.75', 4], [$p->selling_price, $p->low_stock_threshold], 'saved values kept (not the hidden form values, not NULL)');
        $this->assertSame(['SHIRT', '8901000000001', '100.25', '5.00'], [$p->sku, $p->barcode, $p->cost_price, $p->tax_rate]);
    }

    public function test_converting_with_zero_variants_is_refused(): void
    {
        $before = $this->rows($this->shirt);

        $this->convert($this->shirt, [])->assertSessionHasErrors(['variants' => 'Add at least one variant before changing this product to Variable.']);

        $this->assertSame($before, $this->rows($this->shirt));
    }

    // ------------------------------------------------------------------ refused conversions

    public function test_conversion_is_refused_for_order_history_in_every_status(): void
    {
        foreach (['delivered', 'confirmed', 'draft', 'cancelled'] as $status) {
            $p = $this->simple("Kurta $status", "KURTA-$status", 1);
            $this->order($p, $status);
            Product::whereKey($p->id)->update(['stock_qty' => 0]);         // isolate: history only
            $before = $this->rows($p);

            $this->convert($p, [$this->variantRow('M', "KURTA-$status-M", 1)])
                ->assertSessionHasErrors(['type' => $this->blocked('order history')]);

            $this->assertSame($before, $this->rows($p), "$status: nothing written");
        }
    }

    public function test_conversion_is_refused_for_purchase_history(): void
    {
        $this->purchase($this->shirt, 2);
        Product::whereKey($this->shirt->id)->update(['stock_qty' => 0]);

        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1)])->assertSessionHasErrors(['type' => $this->blocked('purchase history')]);

        $this->assertSame('simple', $this->shirt->fresh()->type);
        $this->assertSame($this->shirt->id, PurchaseItem::sole()->product_id);
    }

    public function test_conversion_is_refused_for_positive_or_negative_stock(): void
    {
        foreach ([[5, '5 units in stock'], [1, '1 unit in stock'], [-3, 'negative stock (-3 units)'], [-1, 'negative stock (-1 unit)']] as [$qty, $reason]) {
            Product::whereKey($this->shirt->id)->update(['stock_qty' => $qty]);
            $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1)])->assertSessionHasErrors(['type' => $this->blocked($reason)]);
            $this->assertSame([$qty, 'simple', 0], [(int) $this->shirt->fresh()->stock_qty, $this->shirt->fresh()->type, ProductVariant::count()]);
        }
    }

    public function test_the_message_lists_every_reason_that_applies(): void
    {
        Product::whereKey($this->shirt->id)->update(['stock_qty' => 10]);
        $this->order($this->shirt, 'delivered');                               // 10 -> 9
        $this->purchase($this->shirt, 1);                                      // 9 -> 10
        Product::whereKey($this->shirt->id)->update(['stock_qty' => 8]);

        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1)])
            ->assertSessionHasErrors(['type' => $this->blocked('order history, purchase history and 8 units in stock')]);

        Product::whereKey($this->shirt->id)->update(['stock_qty' => 0]);
        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1)])
            ->assertSessionHasErrors(['type' => $this->blocked('order history and purchase history')]);
    }

    public function test_a_refused_conversion_saves_none_of_the_other_changes(): void
    {
        $this->order($this->simpleWithStock(), 'confirmed');                   // unrelated
        Product::whereKey($this->shirt->id)->update(['stock_qty' => 3]);
        $before = $this->rows($this->shirt);

        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1), $this->variantRow('L', 'SHIRT-L', 2)],
            ['name' => 'Renamed', 'selling_price' => 1.5, 'cost_price' => 2.5, 'description' => 'changed'])->assertSessionHasErrors('type');

        $this->assertSame($before, $this->rows($this->shirt));
        $this->assertSame(0, ProductVariant::count(), 'no variants created');
    }

    public function test_history_invoices_purchases_and_reports_are_unchanged_by_a_refused_conversion(): void
    {
        Product::whereKey($this->shirt->id)->update(['stock_qty' => 10]);
        $order = $this->order($this->shirt, 'delivered');
        $this->purchase($this->shirt, 2);
        $sales = $this->report('sales');
        $profit = $this->report('profit-loss');
        $orderPage = $this->props($this->get(self::S . "/orders/{$order->id}")->assertOk())['order'];
        $line = PurchaseItem::sole()->getAttributes();
        $invoice = $this->invoice($order);

        $this->convert($this->shirt, [$this->variantRow('M', 'SHIRT-M', 1)])->assertSessionHasErrors('type');

        $this->assertSame($sales, $this->report('sales'));
        $this->assertSame($profit, $this->report('profit-loss'));
        $this->assertSame($orderPage, $this->props($this->get(self::S . "/orders/{$order->id}")->assertOk())['order']);
        $this->assertSame($line, PurchaseItem::sole()->getAttributes());
        $this->assertSame($invoice, $this->invoice($order));
    }

    // ------------------------------------------------------------- everything else unchanged

    public function test_normal_simple_edits_and_the_stock_rules_of_bug_3_and_high_1_are_unaffected(): void
    {
        Product::whereKey($this->shirt->id)->update(['stock_qty' => 10]);
        $form = $this->simpleForm($this->shirt);                                // shows 10
        $this->order($this->shirt, 'delivered');                               // 10 -> 9 while the form is open
        $this->put(self::S . "/products/{$this->shirt->id}", ['name' => 'Shirt 2', 'selling_price' => 300.5, 'stock_qty' => 15] + $form)->assertSessionHasNoErrors();
        $p = $this->shirt->fresh();
        $this->assertSame(['Shirt 2', '300.50', 14, 'simple'], [$p->name, $p->selling_price, (int) $p->stock_qty, $p->type], 'details saved; +5 typed on the latest 9');

        Product::whereKey($this->shirt->id)->update(['stock_qty' => -4]);
        $this->put(self::S . "/products/{$this->shirt->id}", ['description' => 'neg ok'] + $this->simpleForm($this->shirt))->assertSessionHasNoErrors();
        $this->assertSame([-4, 'neg ok'], [(int) $this->shirt->fresh()->stock_qty, $this->shirt->fresh()->description]);
    }

    public function test_variable_edits_and_the_variable_to_simple_protection_are_unaffected(): void
    {
        $saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'status' => 'active']);
        $red = ProductVariant::create(['product_id' => $saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900.5, 'stock_qty' => 5, 'low_stock_threshold' => 2]);
        $form = $this->variableForm($saree);

        $form['name'] = 'Saree 2';
        $form['variants'][0]['price'] = 999.5;
        $this->put(self::S . "/products/{$saree->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame(['Saree 2', '999.50', 5, 2, null], [$saree->fresh()->name, $red->fresh()->price, (int) $red->fresh()->stock_qty, $red->fresh()->low_stock_threshold, $saree->fresh()->selling_price]);

        $this->put(self::S . "/products/{$saree->id}", ['type' => 'simple', 'selling_price' => 1, 'stock_qty' => 0] + $this->variableForm($saree))
            ->assertSessionHasErrors('type');                                  // High #4: red still has 5 in stock
        $this->assertSame(['variable', 1], [$saree->fresh()->type, $saree->variants()->count()]);

        // an existing variable product may still be saved with no variants once they are safe to remove (Decision A is for conversions only)
        ProductVariant::whereKey($red->id)->update(['stock_qty' => 0]);
        $this->put(self::S . "/products/{$saree->id}", ['variants' => []] + $this->variableForm($saree))->assertSessionHasNoErrors();
        $this->assertSame(['variable', 0], [$saree->fresh()->type, $saree->variants()->count()]);
    }

    // ---------------------------------------------------------------- helpers

    private function simple(string $name, string $sku, int $stock): Product
    {
        return Product::create(['store_id' => $this->store->id, 'name' => $name, 'sku' => $sku, 'barcode' => $sku === 'SHIRT' ? '8901000000001' : null,
            'type' => 'simple', 'cost_price' => 100.25, 'selling_price' => 250.75, 'tax_rate' => 5, 'stock_qty' => $stock, 'low_stock_threshold' => 4, 'status' => 'active', 'description' => 'Old']);
    }

    private function simpleWithStock(): Product
    {
        return $this->simple('Other', 'OTHER-' . uniqid(), 5);
    }

    /** What Products/Form.jsx sends for a simple product as loaded now. */
    private function simpleForm(Product $p): array
    {
        $p = $p->fresh();

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => $p->barcode ?? '', 'type' => 'simple', 'category_id' => null, 'description' => $p->description,
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => $p->selling_price, 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => $p->low_stock_threshold, 'status' => $p->status, 'variants' => []];
    }

    private function variableForm(Product $p): array
    {
        $p = $p->fresh()->load(['variants' => fn ($q) => $q->orderBy('id')]);

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => '', 'tax_rate' => 0, 'selling_price' => '', 'stock_qty' => 0, 'stock_qty_original' => 0, 'low_stock_threshold' => 5, 'status' => 'active',
            'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold ?? '', 'is_default' => false,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all()])->all()];
    }

    private function variantRow(string $size, string $sku, int $stock): array
    {
        return ['attributes' => [['key' => 'Size', 'value' => $size]], 'sku' => $sku, 'barcode' => '', 'price' => 260.5, 'cost_price' => 110.25,
            'stock_qty' => $stock, 'low_stock_threshold' => 5, 'is_default' => false];
    }

    /** The real form after switching the type radio to Variable and adding variant rows. */
    private function convert(Product $p, array $variants, array $over = []): TestResponse
    {
        return $this->put(self::S . "/products/{$p->id}", $over + ['type' => 'variable', 'variants' => $variants] + $this->simpleForm($p));
    }

    private function blocked(string $reasons): string
    {
        return "This product cannot be changed to Variable because it has {$reasons}. " . self::TAIL;
    }

    private function order(Product $p, string $status): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::S . '/orders', ['customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 250.75]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status])->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    private function purchase(Product $p, int $qty): void
    {
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => [
            ['mode' => 'existing_simple', 'product_id' => $p->id, 'qty' => $qty, 'cost' => 100.25, 'gst_percent' => 0, 'update_cost_price' => false],
        ]])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** The product row, its variants and the order lines that point at it. */
    private function rows(Product $p): array
    {
        return [
            Product::whereKey($p->id)->first()->getAttributes(),
            ProductVariant::where('product_id', $p->id)->orderBy('id')->get()->map->getAttributes()->all(),
            OrderItem::where('product_id', $p->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }

    private function report(string $name): array
    {
        $props = $this->props($this->get(self::S . "/reports/$name?period=custom&from=2000-01-01&to=2100-12-31")->assertOk());
        unset($props['auth'], $props['flash'], $props['errors']);

        return $props;
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function invoice(Order $order): string
    {
        return view('invoices.pdf', ['order' => $order->fresh()->load('customer', 'items.product', 'items.variant'), 'settings' => collect()])->render();
    }
}
