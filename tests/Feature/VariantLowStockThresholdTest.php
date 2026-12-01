<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * High priority #2: editing a variable product must keep each variant's saved low-stock threshold;
 * an intentional change is saved; a request without a threshold never wipes it.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class VariantLowStockThresholdTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private User $owner;
    private Store $store;
    private Product $saree;
    private ProductVariant $red;    // threshold 2
    private ProductVariant $blue;   // threshold 7
    private ProductVariant $green;  // threshold null (no alert)

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Test Store', 'slug' => 'test-store', 'status' => 'active']);

        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'cost_price' => 300,
            'selling_price' => null, 'tax_rate' => 5, 'stock_qty' => 0, 'status' => 'active']);
        $this->red = $this->variant('SAREE-RED', 'Red', 50, 2, true);
        $this->blue = $this->variant('SAREE-BLUE', 'Blue', 30, 7);
        $this->green = $this->variant('SAREE-GREEN', 'Green', 10, null);

        $this->actingAs($this->owner);
    }

    public function test_saving_without_changing_thresholds_keeps_every_threshold(): void
    {
        $this->save($this->form())->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([2, 7, null], $this->thresholds());
    }

    public function test_changing_one_variants_threshold_changes_only_that_variant(): void
    {
        $form = $this->form();
        $form['variants'][1]['low_stock_threshold'] = 12;

        $this->save($form)->assertSessionHasNoErrors();

        $this->assertSame([2, 12, null], $this->thresholds());
    }

    public function test_a_threshold_can_be_set_on_a_variant_without_one_and_cleared_on_purpose(): void
    {
        $form = $this->form();
        $form['variants'][2]['low_stock_threshold'] = 4;   // green: none -> 4
        $form['variants'][0]['low_stock_threshold'] = '';  // red: cleared -> no alert
        $this->save($form)->assertSessionHasNoErrors();

        $this->assertSame([null, 7, 4], $this->thresholds());
    }

    public function test_editing_price_cost_sku_barcode_attributes_and_stock_does_not_reset_thresholds(): void
    {
        $form = $this->form();
        $form['name'] = 'Silk Saree Deluxe';
        $form['variants'][0] = ['price' => 999.5, 'cost_price' => 555.25, 'sku' => 'SAREE-RED-2', 'barcode' => '8901000000011', 'stock_qty' => 60,
            'attributes' => [['key' => 'Color', 'value' => 'Crimson']]] + $form['variants'][0];
        $form['variants'][1] = ['price' => 1000.5, 'stock_qty' => 25] + $form['variants'][1];

        $this->save($form)->assertSessionHasNoErrors();

        $red = $this->red->fresh();
        $this->assertSame(['999.50', '555.25', 'SAREE-RED-2', '8901000000011', ['Color' => 'Crimson'], 60],
            [$red->price, $red->cost_price, $red->sku, $red->barcode, $red->attributes, (int) $red->stock_qty], 'details saved');
        $this->assertSame([2, 7, null], $this->thresholds());
    }

    public function test_adding_a_variant_keeps_existing_thresholds_and_the_new_one_gets_its_own(): void
    {
        $form = $this->form();
        $form['variants'][] = ['attributes' => [['key' => 'Color', 'value' => 'Pink']], 'sku' => 'SAREE-PINK', 'barcode' => '', 'price' => 800.5,
            'cost_price' => 400, 'stock_qty' => 6, 'low_stock_threshold' => 5, 'is_default' => false]; // the form's default for a new variant

        $this->save($form)->assertSessionHasNoErrors();

        $this->assertSame([2, 7, null], $this->thresholds());
        $this->assertSame(5, ProductVariant::where('sku', 'SAREE-PINK')->value('low_stock_threshold'));
    }

    public function test_removing_a_variant_keeps_the_remaining_thresholds(): void
    {
        $this->blue->update(['stock_qty' => 0]);           // only an unused variant with 0 stock may be removed (High #4)
        $form = $this->form();
        unset($form['variants'][1]);                       // remove blue
        $form['variants'] = array_values($form['variants']);

        $this->save($form)->assertSessionHasNoErrors();

        $this->assertNull(ProductVariant::find($this->blue->id));
        $this->assertSame([2, null], [$this->red->fresh()->low_stock_threshold, $this->green->fresh()->low_stock_threshold]);
    }

    public function test_a_request_without_thresholds_never_wipes_them(): void
    {
        $form = $this->form();
        foreach ($form['variants'] as &$v) {
            unset($v['low_stock_threshold']);              // e.g. an old browser tab still running the previous form
        }

        $this->save($form)->assertSessionHasNoErrors();

        $this->assertSame([2, 7, null], $this->thresholds());
    }

    public function test_a_negative_threshold_is_rejected(): void
    {
        $form = $this->form();
        $form['variants'][0]['low_stock_threshold'] = -1;

        $this->save($form)->assertSessionHasErrors('variants.0.low_stock_threshold');
        $this->assertSame([2, 7, null], $this->thresholds());
    }

    public function test_threshold_handling_keeps_the_stock_rules_of_bug_3_and_high_1(): void
    {
        $this->blue->update(['stock_qty' => -4]);
        $form = $this->form();                             // red 50, blue -4
        ProductVariant::whereKey($this->red->id)->update(['stock_qty' => 45]); // e.g. an order while the form is open
        $form['variants'][1]['low_stock_threshold'] = 9;

        $this->save($form)->assertSessionHasNoErrors();

        $this->assertSame([45, -4], [(int) $this->red->fresh()->stock_qty, (int) $this->blue->fresh()->stock_qty], 'stale stock not written; negative variant saved');
        $this->assertSame([2, 9, null], $this->thresholds());
    }

    public function test_simple_products_keep_their_threshold_behaviour(): void
    {
        $shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Shirt', 'sku' => 'SHIRT', 'type' => 'simple', 'selling_price' => 100,
            'stock_qty' => 10, 'low_stock_threshold' => 3, 'status' => 'active']);
        $payload = ['name' => 'Shirt', 'sku' => 'SHIRT', 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => '', 'cost_price' => null,
            'tax_rate' => 0, 'selling_price' => 100, 'stock_qty' => 10, 'stock_qty_original' => 10, 'low_stock_threshold' => 3, 'status' => 'active', 'variants' => []];

        $this->put(self::S . "/products/{$shirt->id}", $payload)->assertSessionHasNoErrors();
        $this->assertSame(3, $shirt->fresh()->low_stock_threshold);

        $this->put(self::S . "/products/{$shirt->id}", ['low_stock_threshold' => 8] + $payload)->assertSessionHasNoErrors();
        $this->assertSame(8, $shirt->fresh()->low_stock_threshold);
    }

    public function test_creating_a_variable_product_saves_the_variant_thresholds_sent_by_the_form(): void
    {
        $this->post(self::S . '/products', ['name' => 'Kurta', 'sku' => 'KURTA', 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'status' => 'active', 'variants' => [
            ['attributes' => [['key' => 'Size', 'value' => 'M']], 'sku' => 'KURTA-M', 'barcode' => '', 'price' => 400, 'cost_price' => 200, 'stock_qty' => 5, 'low_stock_threshold' => 5, 'is_default' => true],
            ['attributes' => [['key' => 'Size', 'value' => 'L']], 'sku' => 'KURTA-L', 'barcode' => '', 'price' => 450, 'cost_price' => 220, 'stock_qty' => 5, 'low_stock_threshold' => 3, 'is_default' => false],
        ]])->assertSessionHasNoErrors();

        $this->assertSame([5, 3], ProductVariant::whereIn('sku', ['KURTA-M', 'KURTA-L'])->orderBy('id')->pluck('low_stock_threshold')->all());
    }

    // ---------------------------------------------------------------- helpers

    private function variant(string $sku, string $color, int $stock, ?int $threshold, bool $default = false): ProductVariant
    {
        return ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => $sku, 'attributes' => ['Color' => $color],
            'price' => 900.5, 'cost_price' => 500, 'stock_qty' => $stock, 'low_stock_threshold' => $threshold, 'is_default' => $default]);
    }

    /** What Products/Form.jsx sends for the variable product as loaded now (thresholds included, blank when none). */
    private function form(): array
    {
        $p = $this->saree->fresh()->load(['variants' => fn ($q) => $q->orderBy('id')]);

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => '', 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => 5, 'status' => $p->status,
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id, 'sku' => $v->sku, 'barcode' => $v->barcode ?? '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold ?? '',
                'is_default' => $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all(),
            ])->all()];
    }

    private function save(array $payload)
    {
        return $this->put(self::S . "/products/{$this->saree->id}", $payload);
    }

    /** Thresholds of red, blue, green (null = no alert / variant gone). */
    private function thresholds(): array
    {
        return array_map(fn ($v) => ProductVariant::find($v->id)?->low_stock_threshold, [$this->red, $this->blue, $this->green]);
    }
}
