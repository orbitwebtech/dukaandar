<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * High priority #1: a product whose stock is already below zero (purchases allow it) must still be
 * editable. The typed stock only has to be >= min(0, stock the form loaded); Bug 3's rule (only the
 * user's own change is applied to the current stock) stays in force.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class ProductNegativeStockEditTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private User $owner;
    private Store $store;
    private Customer $customer;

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

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------- negative simple products

    public function test_a_product_with_stock_minus_5_can_be_saved_without_changing_its_stock(): void
    {
        $p = $this->simple(-5);

        $this->put(self::S . "/products/{$p->id}", $this->form($p))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(-5, $this->stock($p));
    }

    public function test_details_of_a_product_with_stock_minus_10_can_be_updated_while_stock_stays_minus_10(): void
    {
        $p = $this->simple(-10);

        $this->put(self::S . "/products/{$p->id}", ['name' => 'Renamed Shirt', 'selling_price' => 299.5, 'cost_price' => 120.25, 'description' => 'Fresh text'] + $this->form($p))
            ->assertSessionHasNoErrors();

        $fresh = $p->fresh();
        $this->assertSame(['Renamed Shirt', '299.50', '120.25', 'Fresh text'], [$fresh->name, $fresh->selling_price, $fresh->cost_price, $fresh->description]);
        $this->assertSame(-10, $this->stock($p));
    }

    public function test_negative_stock_stays_correct_when_a_purchase_changes_it_while_the_form_is_open(): void
    {
        $p = $this->simple(-10);
        $form = $this->form($p);                                          // shows -10
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => [
            ['mode' => 'existing_simple', 'product_id' => $p->id, 'qty' => 4, 'cost' => 50, 'gst_percent' => 0, 'update_cost_price' => false],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(-6, $this->stock($p));

        $this->put(self::S . "/products/{$p->id}", ['name' => 'Renamed'] + $form)->assertSessionHasNoErrors();

        $this->assertSame(-6, $this->stock($p), 'the stale -10 is not written back');
    }

    public function test_negative_stock_stays_correct_when_an_order_changes_it_while_the_form_is_open(): void
    {
        $p = $this->simple(20);
        $order = $this->deliverOrder($p, 3);                              // 17
        Product::whereKey($p->id)->update(['stock_qty' => -8]);           // e.g. a purchase line reduced later
        $form = $this->form($p);                                          // shows -8
        $this->delete(self::S . "/orders/{$order->id}")->assertRedirect(); // delivered order deleted: stock +3
        $this->assertSame(-5, $this->stock($p));

        $this->put(self::S . "/products/{$p->id}", ['selling_price' => 111.5] + $form)->assertSessionHasNoErrors();

        $this->assertSame(-5, $this->stock($p));
    }

    public function test_negative_stock_can_be_raised_in_the_form_and_the_change_applies_to_the_latest_stock(): void
    {
        $p = $this->simple(-10);
        $form = $this->form($p);
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => [
            ['mode' => 'existing_simple', 'product_id' => $p->id, 'qty' => 4, 'cost' => 50, 'gst_percent' => 0, 'update_cost_price' => false],
        ]]);                                                               // -6

        $this->put(self::S . "/products/{$p->id}", ['stock_qty' => -5] + $form)->assertSessionHasNoErrors(); // +5 typed

        $this->assertSame(-1, $this->stock($p));
    }

    public function test_a_new_or_lower_negative_stock_still_cannot_be_typed(): void
    {
        $negative = $this->simple(-5);
        $this->put(self::S . "/products/{$negative->id}", ['stock_qty' => -8] + $this->form($negative))
            ->assertSessionHasErrors(['stock_qty' => "Stock can't be set below -5."]);
        $this->assertSame(-5, $this->stock($negative));

        $positive = $this->simple(5);
        $this->put(self::S . "/products/{$positive->id}", ['stock_qty' => -1] + $this->form($positive))
            ->assertSessionHasErrors(['stock_qty' => "Stock can't be set below 0."]);
        $this->assertSame(5, $this->stock($positive));

        $form = $this->form($negative);
        unset($form['stock_qty_original']);                               // no baseline: the old min:0 applies
        $this->put(self::S . "/products/{$negative->id}", $form)->assertSessionHasErrors('stock_qty');
    }

    // ---------------------------------------------------------- zero / positive unchanged

    public function test_zero_and_positive_stock_products_work_as_before(): void
    {
        $zero = $this->simple(0);
        $this->put(self::S . "/products/{$zero->id}", ['name' => 'Zero renamed'] + $this->form($zero))->assertSessionHasNoErrors();
        $this->assertSame([0, 'Zero renamed'], [$this->stock($zero), $zero->fresh()->name]);
        $this->put(self::S . "/products/{$zero->id}", ['stock_qty' => -1] + $this->form($zero))->assertSessionHasErrors('stock_qty');

        $positive = $this->simple(20);
        $form = $this->form($positive);
        $this->deliverOrder($positive, 5);                                // 15
        $this->put(self::S . "/products/{$positive->id}", ['stock_qty' => 25] + $form)->assertSessionHasNoErrors();
        $this->assertSame(20, $this->stock($positive), '+5 typed on the latest 15 (Bug 3 rule)');
    }

    public function test_creating_a_product_still_rejects_negative_stock(): void
    {
        $this->post(self::S . '/products', ['name' => 'New', 'sku' => 'NEW-1', 'barcode' => '', 'category_id' => null, 'type' => 'simple',
            'status' => 'active', 'selling_price' => 10, 'stock_qty' => -3])->assertSessionHasErrors('stock_qty');
        $this->assertSame(0, Product::where('sku', 'NEW-1')->count());
    }

    // ------------------------------------------------------------------ variable products

    public function test_a_variable_product_with_a_negative_variant_can_be_edited_without_changing_stock(): void
    {
        [$p, $red, $blue] = $this->variable(-3, 10);

        $form = $this->variableForm($p);
        $form['name'] = 'Saree Renamed';
        $form['variants'][0]['price'] = 999.5;
        $this->put(self::S . "/products/{$p->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame('Saree Renamed', $p->fresh()->name);
        $this->assertSame('999.50', $red->fresh()->price);
        $this->assertSame([-3, 10], [$this->stock($red), $this->stock($blue)]);
    }

    public function test_variant_stock_floors_follow_each_variant_and_new_variants_stay_non_negative(): void
    {
        [$p, $red, $blue] = $this->variable(-3, 10);

        $form = $this->variableForm($p);
        $form['variants'][0]['stock_qty'] = -5;                           // below its own -3
        $this->put(self::S . "/products/{$p->id}", $form)->assertSessionHasErrors(['variants.0.stock_qty' => "Stock can't be set below -3."]);

        $form = $this->variableForm($p);
        $form['variants'][1]['stock_qty'] = -1;                           // positive variant can't go negative
        $this->put(self::S . "/products/{$p->id}", $form)->assertSessionHasErrors(['variants.1.stock_qty' => "Stock can't be set below 0."]);

        $form = $this->variableForm($p);
        $form['variants'][] = ['attributes' => [['key' => 'Color', 'value' => 'Green']], 'sku' => 'SAREE-GREEN', 'barcode' => '', 'price' => 700, 'cost_price' => 400, 'stock_qty' => -2, 'is_default' => false];
        $this->put(self::S . "/products/{$p->id}", $form)->assertSessionHasErrors('variants.2.stock_qty');
        $this->assertSame([-3, 10], [$this->stock($red), $this->stock($blue)]);

        $form = $this->variableForm($p);
        $form['variants'][0]['stock_qty'] = 2;                            // raise -3 -> 2 (+5)
        $this->put(self::S . "/products/{$p->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame([2, 10], [$this->stock($red), $this->stock($blue)]);
    }

    public function test_a_negative_variant_stays_correct_when_a_purchase_changes_it_while_the_form_is_open(): void
    {
        [$p, $red, $blue] = $this->variable(-3, 10);
        $form = $this->variableForm($p);
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => [
            ['mode' => 'existing_variable', 'product_id' => $p->id, 'gst_percent' => 0,
             'variants' => [['variant_id' => $red->id, 'qty' => 1, 'cost' => 10, 'update_cost_price' => false, 'selling_price' => null]]],
        ]])->assertSessionHasNoErrors();                                  // red -2

        $this->put(self::S . "/products/{$p->id}", ['name' => 'Saree X'] + $form)->assertSessionHasNoErrors();

        $this->assertSame([-2, 10], [$this->stock($red), $this->stock($blue)]);
    }

    // ---------------------------------------------------------------- helpers

    private function simple(int $stock): Product
    {
        return Product::create(['store_id' => $this->store->id, 'name' => 'Shirt ' . uniqid(), 'sku' => 'S-' . uniqid(), 'type' => 'simple',
            'cost_price' => 100.25, 'selling_price' => 250.75, 'tax_rate' => 5, 'stock_qty' => $stock, 'low_stock_threshold' => 5, 'status' => 'active', 'description' => 'Old']);
    }

    /** @return array{Product, ProductVariant, ProductVariant} */
    private function variable(int $redStock, int $blueStock): array
    {
        $p = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'cost_price' => 300,
            'selling_price' => null, 'tax_rate' => 5, 'stock_qty' => 0, 'status' => 'active']);
        $red = ProductVariant::create(['product_id' => $p->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900.5, 'cost_price' => 500, 'stock_qty' => $redStock, 'is_default' => true]);
        $blue = ProductVariant::create(['product_id' => $p->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950.5, 'cost_price' => 550, 'stock_qty' => $blueStock]);

        return [$p, $red, $blue];
    }

    /** What Products/Form.jsx sends for a simple product as loaded now. */
    private function form(Product $p): array
    {
        $p = $p->fresh();

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => $p->description,
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => $p->selling_price, 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => $p->low_stock_threshold, 'status' => $p->status, 'variants' => []];
    }

    /** What Products/Form.jsx sends for a variable product as loaded now. */
    private function variableForm(Product $p): array
    {
        $p = $p->fresh()->load(['variants' => fn ($q) => $q->orderBy('id')]);

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => '', 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => 5, 'status' => $p->status,
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'is_default' => $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all(),
            ])->all()];
    }

    private function stock($model): int
    {
        return (int) $model->fresh()->stock_qty;
    }

    private function deliverOrder(Product $p, int $qty): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::S . '/orders', [
            'customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => 250.75]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }
}
