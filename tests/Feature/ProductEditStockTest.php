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
 * Critical bug 3: saving the product edit form must never overwrite stock that orders or purchases
 * changed while the form was open. The form sends the stock it loaded (stock_qty_original); only the
 * user's own change (typed - loaded) is applied to the current stock.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class ProductEditStockTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $shirt;       // simple, stock 100
    private Product $saree;       // variable
    private ProductVariant $red;  // stock 50
    private ProductVariant $blue; // stock 30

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

        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT-1', 'type' => 'simple', 'cost_price' => 100.25,
            'selling_price' => 250.75, 'tax_rate' => 5, 'stock_qty' => 100, 'low_stock_threshold' => 5, 'status' => 'active', 'description' => 'Old']);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'cost_price' => 300,
            'selling_price' => null, 'tax_rate' => 5, 'stock_qty' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900.5, 'cost_price' => 500, 'stock_qty' => 50, 'is_default' => true]);
        $this->blue = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950.5, 'cost_price' => 550, 'stock_qty' => 30]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ simple products

    public function test_editing_only_the_name_keeps_stock_reduced_by_an_order_while_the_form_was_open(): void
    {
        $form = $this->openSimpleForm();                                  // shows stock 100
        $this->deliverOrder([$this->line($this->shirt, 5)]);              // stock 100 -> 95
        $this->assertSame(95, $this->stock($this->shirt));

        $this->put(self::S . "/products/{$this->shirt->id}", ['name' => 'Linen Shirt Renamed'] + $form)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Linen Shirt Renamed', $this->shirt->fresh()->name);
        $this->assertSame(95, $this->stock($this->shirt), 'the stale 100 from the form is not written back');
    }

    public function test_editing_details_keeps_stock_increased_by_a_purchase_while_the_form_was_open(): void
    {
        $form = $this->openSimpleForm();
        $this->purchase([['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 20, 'cost' => 100.25, 'gst_percent' => 0, 'update_cost_price' => false]]);
        $this->assertSame(120, $this->stock($this->shirt));

        $this->put(self::S . "/products/{$this->shirt->id}", ['selling_price' => 299.5, 'cost_price' => 110.5, 'description' => 'New text', 'tax_rate' => 12] + $form)
            ->assertSessionHasNoErrors();

        $fresh = $this->shirt->fresh();
        $this->assertSame(['299.50', '110.50', 'New text', '12.00'], [$fresh->selling_price, $fresh->cost_price, $fresh->description, $fresh->tax_rate], 'details saved');
        $this->assertSame(120, $this->stock($this->shirt), 'purchase stock kept');
    }

    public function test_a_stock_increase_typed_in_the_form_is_added_to_the_latest_stock(): void
    {
        $form = $this->openSimpleForm();
        $this->deliverOrder([$this->line($this->shirt, 5)]);              // 95

        $this->put(self::S . "/products/{$this->shirt->id}", ['stock_qty' => 110] + $form)->assertSessionHasNoErrors();

        $this->assertSame(105, $this->stock($this->shirt), '+10 typed, applied to the latest 95');
        $this->assertNotNull($this->shirt->fresh()->last_restocked_at);
    }

    public function test_a_stock_decrease_typed_in_the_form_is_taken_from_the_latest_stock(): void
    {
        $form = $this->openSimpleForm();
        $this->purchase([['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 20, 'cost' => 1, 'gst_percent' => 0, 'update_cost_price' => false]]); // 120

        $this->put(self::S . "/products/{$this->shirt->id}", ['stock_qty' => 90] + $form)->assertSessionHasNoErrors();

        $this->assertSame(110, $this->stock($this->shirt), '-10 typed, applied to the latest 120');
    }

    public function test_a_decrease_never_takes_stock_below_zero(): void
    {
        $form = $this->openSimpleForm();                                  // 100
        $this->deliverOrder([$this->line($this->shirt, 97)]);             // 3

        $this->put(self::S . "/products/{$this->shirt->id}", ['stock_qty' => 0] + $form)->assertSessionHasNoErrors();

        $this->assertSame(0, $this->stock($this->shirt));
    }

    public function test_without_change_the_edit_does_not_touch_stock_or_the_restock_date(): void
    {
        $this->shirt->forceFill(['last_restocked_at' => null])->save();
        $form = $this->openSimpleForm();
        $this->shirt->forceFill(['stock_qty' => 42])->save(); // any other writer

        $this->put(self::S . "/products/{$this->shirt->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame(42, $this->stock($this->shirt));
        $this->assertNull($this->shirt->fresh()->last_restocked_at);
    }

    public function test_a_request_without_the_loaded_stock_never_changes_stock(): void
    {
        $form = $this->openSimpleForm();
        unset($form['stock_qty_original']);

        $this->put(self::S . "/products/{$this->shirt->id}", ['stock_qty' => 7, 'name' => 'Renamed'] + $form)->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $this->shirt->fresh()->name);
        $this->assertSame(100, $this->stock($this->shirt));
    }

    public function test_a_rejected_edit_changes_nothing(): void
    {
        $form = $this->openSimpleForm();
        $this->deliverOrder([$this->line($this->shirt, 5)]);

        $this->put(self::S . "/products/{$this->shirt->id}", ['name' => '', 'stock_qty' => 500] + $form)->assertSessionHasErrors('name');

        $this->assertSame(95, $this->stock($this->shirt));
        $this->assertSame('Linen Shirt', $this->shirt->fresh()->name);
    }

    // ---------------------------------------------------------------- variable products

    public function test_editing_a_variable_product_keeps_variant_stock_changed_by_orders_and_purchases(): void
    {
        $form = $this->openVariableForm();                                // red 50, blue 30
        $this->deliverOrder([$this->line($this->saree, 5, $this->red)]);  // red 45
        $this->purchase([$this->existingVar([[$this->blue, 10]])]);       // blue 40

        $this->put(self::S . "/products/{$this->saree->id}", $this->variableEdit($form, ['name' => 'Silk Saree Deluxe'], [0 => ['price' => 999.5]]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Silk Saree Deluxe', $this->saree->fresh()->name);
        $this->assertSame('999.50', $this->red->fresh()->price, 'variant details saved');
        $this->assertSame([45, 40], [$this->stock($this->red), $this->stock($this->blue)], 'stale 50 / 30 not written back');
    }

    public function test_a_variant_stock_edit_is_applied_as_a_change_and_other_variants_are_untouched(): void
    {
        $form = $this->openVariableForm();
        $this->deliverOrder([$this->line($this->saree, 5, $this->red), $this->line($this->saree, 2, $this->blue)]); // red 45, blue 28

        $this->put(self::S . "/products/{$this->saree->id}", $this->variableEdit($form, [], [0 => ['stock_qty' => 60]]))->assertSessionHasNoErrors();

        $this->assertSame([55, 28], [$this->stock($this->red), $this->stock($this->blue)]);
        $this->assertNotNull($this->saree->fresh()->last_restocked_at);
    }

    public function test_adding_and_removing_variants_still_works(): void
    {
        $this->blue->update(['stock_qty' => 0]);         // only an unused variant with 0 stock may be removed (High #4)
        $form = $this->openVariableForm();
        $this->deliverOrder([$this->line($this->saree, 5, $this->red)]); // red 45
        $payload = $this->variableEdit($form);
        unset($payload['variants'][1]);                                  // remove blue
        $payload['variants'] = array_values($payload['variants']);
        $payload['variants'][] = ['attributes' => [['key' => 'Color', 'value' => 'Green']], 'sku' => 'SAREE-GREEN', 'barcode' => '', 'price' => 700.5, 'cost_price' => 400, 'stock_qty' => 12, 'is_default' => false];

        $this->put(self::S . "/products/{$this->saree->id}", $payload)->assertSessionHasNoErrors();

        $this->assertNull(ProductVariant::find($this->blue->id));
        $this->assertSame(45, $this->stock($this->red));
        $this->assertSame(12, (int) ProductVariant::where('sku', 'SAREE-GREEN')->value('stock_qty'));
    }

    public function test_type_changes_keep_their_existing_behaviour(): void
    {
        // simple -> variable: only allowed with no history and 0 stock (stock conversion protection)
        $this->shirt->update(['stock_qty' => 0]);
        $form = $this->openSimpleForm();
        $this->put(self::S . "/products/{$this->shirt->id}", ['type' => 'variable', 'variants' => [
            ['attributes' => [['key' => 'Size', 'value' => 'M']], 'sku' => 'SHIRT-M', 'barcode' => '', 'price' => 250, 'cost_price' => 100, 'stock_qty' => 8, 'is_default' => true],
        ]] + $form)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->stock($this->shirt));
        $this->assertSame(8, (int) ProductVariant::where('sku', 'SHIRT-M')->value('stock_qty'));

        // variable -> simple: the stock typed for the simple product is used, variants removed
        // (allowed only because these variants are unused and at 0 stock - High #4)
        ProductVariant::where('product_id', $this->saree->id)->update(['stock_qty' => 0]);
        $form = $this->openVariableForm();
        $this->put(self::S . "/products/{$this->saree->id}", ['type' => 'simple', 'selling_price' => 900, 'stock_qty' => 15, 'variants' => []] + $form)->assertSessionHasNoErrors();
        $this->assertSame(15, $this->stock($this->saree));
        $this->assertSame(0, ProductVariant::where('product_id', $this->saree->id)->count());
    }

    // ---------------------------------------------------------------- helpers

    /** What Products/Form.jsx sends for the simple product as loaded now (edit page). */
    private function openSimpleForm(): array
    {
        $p = $this->shirt->fresh();

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => $p->description,
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => $p->selling_price, 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => $p->low_stock_threshold, 'status' => $p->status, 'variants' => []];
    }

    /** What Products/Form.jsx sends for the variable product as loaded now. */
    private function openVariableForm(): array
    {
        $p = $this->saree->fresh()->load(['variants' => fn ($q) => $q->orderBy('id')]);

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => '', 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => 5, 'status' => $p->status,
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'is_default' => $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all(),
            ])->all()];
    }

    private function variableEdit(array $form, array $fields = [], array $variantChanges = []): array
    {
        foreach ($variantChanges as $i => $changes) {
            $form['variants'][$i] = $changes + $form['variants'][$i];
        }

        return $fields + $form;
    }

    private function stock($model): int
    {
        return (int) $model->fresh()->stock_qty;
    }

    private function line(Product $product, int $qty, ?ProductVariant $variant = null): array
    {
        return ['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => $qty, 'unit_price' => (float) ($variant?->price ?? $product->selling_price)];
    }

    private function deliverOrder(array $items): void
    {
        $this->post(self::S . '/orders', [
            'customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(), 'items' => $items,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function purchase(array $items): void
    {
        $this->post(self::S . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => $items])
            ->assertSessionHasNoErrors()->assertRedirect();
    }

    /** Rows: [variant, qty]. */
    private function existingVar(array $rows): array
    {
        return ['mode' => 'existing_variable', 'product_id' => $this->saree->id, 'gst_percent' => 0,
            'variants' => array_map(fn ($r) => ['variant_id' => $r[0]->id, 'qty' => $r[1], 'cost' => 10, 'update_cost_price' => false, 'selling_price' => null], $rows)];
    }
}
