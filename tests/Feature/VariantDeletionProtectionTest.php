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
 * High priority #4: a variant is only ever deleted (product switched to Simple, or a saved variant
 * removed in the editor) when it has no order lines, no purchase lines and exactly 0 stock. Otherwise
 * the whole save is refused: errors on `type` (switch) or `variants` (removal), nothing written.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class VariantDeletionProtectionTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $saree;
    private ProductVariant $red;   // SAREE-RED
    private ProductVariant $blue;  // SAREE-BLUE
    private ProductVariant $green; // SAREE-GREEN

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

        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'cost_price' => 300,
            'selling_price' => null, 'tax_rate' => 5, 'stock_qty' => 0, 'status' => 'active']);
        $this->red = $this->variant('Red', 'SAREE-RED', 500.25, 2);
        $this->blue = $this->variant('Blue', 'SAREE-BLUE', 550.25, 7);
        $this->green = $this->variant('Green', 'SAREE-GREEN', 600.25, null);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------- Variable -> Simple

    public function test_switching_to_simple_is_refused_when_a_variant_has_order_history(): void
    {
        $order = $this->order($this->red, 1, 'delivered');         // red stock 5 -> 4
        $this->setStock([$this->red, $this->blue, $this->green], 0); // isolate: history only
        $before = $this->snapshot($order);

        $this->toSimple()->assertSessionHasErrors(['type' => $this->switchMessage('Variant "Color: Red" (SKU SAREE-RED) appears in past orders')]);

        $this->assertSame($before, $this->snapshot($order), 'product, variants and order unchanged');
    }

    public function test_draft_and_cancelled_orders_count_as_history_too(): void
    {
        $this->order($this->red, 1, 'draft');
        $this->order($this->blue, 1, 'cancelled');
        $this->setStock([$this->red, $this->blue, $this->green], 0);

        $this->toSimple()->assertSessionHasErrors('type');
        $this->assertSame(3, $this->saree->variants()->count());
    }

    public function test_switching_to_simple_is_refused_when_a_variant_has_purchase_history(): void
    {
        $this->purchase($this->blue, 2);
        $this->setStock([$this->red, $this->blue, $this->green], 0);

        $this->toSimple()->assertSessionHasErrors(['type' => $this->switchMessage('Variant "Color: Blue" (SKU SAREE-BLUE) appears in purchase bills')]);

        $this->assertSame(3, $this->saree->variants()->count());
        $this->assertSame($this->blue->id, PurchaseItem::sole()->variant_id, 'purchase line keeps its variant');
        $this->assertSame('variable', $this->saree->fresh()->type);
    }

    public function test_switching_to_simple_is_refused_when_a_variant_holds_positive_or_negative_stock(): void
    {
        $this->setStock([$this->red, $this->blue, $this->green], 0);
        $this->setStock([$this->green], 4);
        $this->toSimple()->assertSessionHasErrors(['type' => $this->switchMessage('Variant "Color: Green" (SKU SAREE-GREEN) still has 4 in stock')]);

        $this->setStock([$this->green], -3);
        $this->toSimple()->assertSessionHasErrors(['type' => $this->switchMessage('Variant "Color: Green" (SKU SAREE-GREEN) still has -3 in stock')]);

        $this->assertSame([0, 0, -3], $this->stocks());
        $this->assertSame('variable', $this->saree->fresh()->type);
    }

    public function test_the_message_lists_every_protected_variant_and_all_its_reasons(): void
    {
        $this->order($this->red, 1, 'delivered');                   // red: order + 4 stock
        $this->purchase($this->red, 1);                             // red: purchase too, stock 5
        $this->setStock([$this->blue], 0);

        $this->toSimple()->assertSessionHasErrors(['type' => $this->switchMessage(
            'Variant "Color: Red" (SKU SAREE-RED) appears in past orders and appears in purchase bills and still has 5 in stock; '
            . 'Variant "Color: Green" (SKU SAREE-GREEN) still has 5 in stock')]);
    }

    public function test_switching_to_simple_without_history_and_with_zero_stock_still_works(): void
    {
        $this->setStock([$this->red, $this->blue, $this->green], 0);

        $this->toSimple(['stock_qty' => 12, 'selling_price' => 999.5])->assertSessionHasNoErrors()->assertRedirect();

        $p = $this->saree->fresh();
        $this->assertSame(['simple', 12, '999.50'], [$p->type, (int) $p->stock_qty, $p->selling_price]);
        $this->assertSame(0, ProductVariant::where('product_id', $p->id)->count());
    }

    // ------------------------------------------------------------- removing one variant

    public function test_removing_a_variant_with_order_history_is_refused_and_names_it(): void
    {
        $order = $this->order($this->blue, 2, 'delivered');
        $this->setStock([$this->blue], 0);
        $before = $this->snapshot($order);

        $this->removeVariants([$this->blue])->assertSessionHasErrors(['variants' => $this->removeMessage('Variant "Color: Blue" (SKU SAREE-BLUE) appears in past orders')]);

        $this->assertSame($before, $this->snapshot($order));
    }

    public function test_removing_a_variant_with_purchase_history_is_refused(): void
    {
        $this->purchase($this->green, 3);
        $this->setStock([$this->green], 0);

        $this->removeVariants([$this->green])->assertSessionHasErrors(['variants' => $this->removeMessage('Variant "Color: Green" (SKU SAREE-GREEN) appears in purchase bills')]);

        $this->assertNotNull($this->green->fresh());
        $this->assertSame($this->green->id, PurchaseItem::sole()->variant_id);
    }

    public function test_removing_a_variant_with_positive_or_negative_stock_is_refused(): void
    {
        $this->removeVariants([$this->blue])->assertSessionHasErrors(['variants' => $this->removeMessage('Variant "Color: Blue" (SKU SAREE-BLUE) still has 5 in stock')]);

        $this->setStock([$this->blue], -2);
        $this->removeVariants([$this->blue])->assertSessionHasErrors(['variants' => $this->removeMessage('Variant "Color: Blue" (SKU SAREE-BLUE) still has -2 in stock')]);

        $this->assertSame([5, -2, 5], $this->stocks());
    }

    public function test_removing_an_unused_variant_with_zero_stock_still_works(): void
    {
        $this->setStock([$this->green], 0);

        $this->removeVariants([$this->green])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull(ProductVariant::find($this->green->id));
        $this->assertSame([5, 5], [(int) $this->red->fresh()->stock_qty, (int) $this->blue->fresh()->stock_qty]);
    }

    public function test_when_only_one_of_several_removed_variants_is_protected_nothing_is_removed(): void
    {
        $this->order($this->red, 1, 'delivered');
        $this->setStock([$this->red, $this->green], 0);              // red: history; green: safe

        $this->removeVariants([$this->red, $this->green])->assertSessionHasErrors(['variants' => $this->removeMessage('Variant "Color: Red" (SKU SAREE-RED) appears in past orders')]);

        $this->assertSame(3, $this->saree->variants()->count(), 'the safe variant is not removed either');
    }

    public function test_a_refused_save_writes_nothing_at_all(): void
    {
        $this->order($this->red, 1, 'delivered');                   // red protected
        $before = $this->rows();
        $form = $this->form();
        $form['name'] = 'Renamed';
        $form['variants'][1]['price'] = 1.5;                        // blue edit
        $form['variants'][1]['stock_qty'] = 50;                     // blue stock change (+45)
        $form['variants'][1]['low_stock_threshold'] = 9;
        $form['variants'][] = ['attributes' => [['key' => 'Color', 'value' => 'Pink']], 'sku' => 'SAREE-PINK', 'barcode' => '', 'price' => 1, 'cost_price' => 1, 'stock_qty' => 3, 'low_stock_threshold' => 5, 'is_default' => false];
        unset($form['variants'][0]);                                // remove red
        $form['variants'] = array_values($form['variants']);

        $this->put(self::S . "/products/{$this->saree->id}", $form)->assertSessionHasErrors('variants');
        $this->assertSame($before, $this->rows(), 'no partial update of the product or any variant');

        $form['type'] = 'simple';
        $this->put(self::S . "/products/{$this->saree->id}", $form)->assertSessionHasErrors('type');
        $this->assertSame($before, $this->rows());
    }

    public function test_history_reports_invoices_and_purchases_stay_identical_after_refused_attempts(): void
    {
        $order = $this->order($this->red, 2, 'delivered');
        $this->purchase($this->blue, 3);
        $sales = $this->report('sales');
        $profit = $this->report('profit-loss');
        $orderPage = $this->props($this->get(self::S . "/orders/{$order->id}")->assertOk())['order']['items'];
        $purchaseLine = PurchaseItem::sole()->getAttributes();

        $this->toSimple()->assertSessionHasErrors('type');
        $this->removeVariants([$this->red, $this->blue])->assertSessionHasErrors('variants');

        $this->assertSame($sales, $this->report('sales'));
        $this->assertSame($profit, $this->report('profit-loss'));
        $this->assertSame($orderPage, $this->props($this->get(self::S . "/orders/{$order->id}")->assertOk())['order']['items']);
        $this->assertSame($purchaseLine, PurchaseItem::sole()->getAttributes());
        $html = view('invoices.pdf', ['order' => $order->fresh()->load('customer', 'items.product', 'items.variant'), 'settings' => collect()])->render();
        $this->assertStringContainsString('Color: Red', $html);
        $this->assertStringContainsString('SAREE-RED', $html);
    }

    public function test_editing_kept_variants_still_works_normally(): void
    {
        $this->order($this->red, 1, 'delivered');                   // red has history but is KEPT
        $form = $this->form();
        $form['variants'][0]['price'] = 777.5;
        $form['variants'][0]['low_stock_threshold'] = 3;

        $this->put(self::S . "/products/{$this->saree->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame(['777.50', 3, 4], [$this->red->fresh()->price, $this->red->fresh()->low_stock_threshold, (int) $this->red->fresh()->stock_qty]);
    }

    // ---------------------------------------------------------------- helpers

    private function variant(string $color, string $sku, float $cost, ?int $threshold): ProductVariant
    {
        return ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => $sku, 'attributes' => ['Color' => $color],
            'price' => $cost * 2, 'cost_price' => $cost, 'stock_qty' => 5, 'low_stock_threshold' => $threshold]);
    }

    private function setStock(array $variants, int $qty): void
    {
        ProductVariant::whereIn('id', array_map(fn ($v) => $v->id, $variants))->update(['stock_qty' => $qty]);
    }

    private function stocks(): array
    {
        return array_map(fn ($v) => (int) $v->fresh()->stock_qty, [$this->red, $this->blue, $this->green]);
    }

    /** What Products/Form.jsx sends for the saree as loaded now. */
    private function form(): array
    {
        $p = $this->saree->fresh()->load(['variants' => fn ($q) => $q->orderBy('id')]);

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => '', 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => 5, 'status' => 'active',
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold ?? '', 'is_default' => false,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all(),
            ])->all()];
    }

    /** The form with the type radio switched to Simple (the variant rows are still sent, as the real form does). */
    private function toSimple(array $over = []): TestResponse
    {
        return $this->put(self::S . "/products/{$this->saree->id}", $over + ['type' => 'simple', 'selling_price' => 900, 'stock_qty' => 0] + $this->form());
    }

    private function removeVariants(array $variants): TestResponse
    {
        $ids = array_map(fn ($v) => $v->id, $variants);
        $form = $this->form();
        $form['variants'] = array_values(array_filter($form['variants'], fn ($v) => !in_array($v['id'], $ids, true)));

        return $this->put(self::S . "/products/{$this->saree->id}", $form);
    }

    private function switchMessage(string $details): string
    {
        return "This product can't be changed to Simple: its variants would be deleted. {$details}. "
            . 'Variants used in orders or purchases are kept for history and variant stock is never discarded. '
            . 'Keep it as a Variable product, or archive it and create a new simple product.';
    }

    private function removeMessage(string $details): string
    {
        return "{$details}, so it can't be removed. A variant can only be removed when it has no orders, no purchases and 0 stock. Reload the page to bring it back.";
    }

    private function order(ProductVariant $variant, int $qty, string $status): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::S . '/orders', [
            'customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->saree->id, 'variant_id' => $variant->id, 'qty' => $qty, 'unit_price' => (float) $variant->price]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    private function purchase(ProductVariant $variant, int $qty): void
    {
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => [
            ['mode' => 'existing_variable', 'product_id' => $this->saree->id, 'gst_percent' => 0,
             'variants' => [['variant_id' => $variant->id, 'qty' => $qty, 'cost' => 10, 'update_cost_price' => false, 'selling_price' => null]]],
        ]])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** Every stored column of the product, its variants and the order's lines. */
    private function snapshot(Order $order): array
    {
        return [$this->rows(), OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all()];
    }

    private function rows(): array
    {
        return [
            Product::whereKey($this->saree->id)->first()->getAttributes(),
            ProductVariant::where('product_id', $this->saree->id)->orderBy('id')->get()->map->getAttributes()->all(),
            ProductVariant::count(),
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
}
