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
 * High priority #3 (server side): variant validation errors come back keyed to the right variant
 * (variants.<index>.<field>) with readable messages that name only the field, because the product
 * form shows them on that variant's own card next to the field. The validation rules are unchanged.
 * The rendering side is checked by the UI script (scratchpad high3_ui.mjs).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class VariantValidationErrorsTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';

    private User $owner;
    private Store $store;
    private Product $saree;
    private ProductVariant $red;
    private ProductVariant $blue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Test Store', 'slug' => 'test-store', 'status' => 'active']);

        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900.5, 'cost_price' => 500, 'stock_qty' => 5, 'low_stock_threshold' => 2]);
        $this->blue = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950.5, 'cost_price' => 550, 'stock_qty' => 3, 'low_stock_threshold' => 7]);

        $this->actingAs($this->owner);
    }

    public function test_each_invalid_variant_field_gets_a_readable_error_on_its_own_variant(): void
    {
        $form = $this->form();
        $form['variants'][0] = ['attributes' => [], 'price' => '', 'cost_price' => -1, 'stock_qty' => '', 'barcode' => str_repeat('9', 101), 'low_stock_threshold' => -2] + $form['variants'][0];

        $errors = $this->putJson(self::S . "/products/{$this->saree->id}", $form)->assertStatus(422)->json('errors');

        $this->assertSame([
            'variants.0.attributes' => ['The attributes field is required.'],
            'variants.0.barcode' => ['The barcode field must not be greater than 100 characters.'],
            'variants.0.cost_price' => ['The cost field must be at least 0.'],
            'variants.0.low_stock_threshold' => ['The low stock alert field must be at least 0.'],
            'variants.0.price' => ['The price field is required.'],
            'variants.0.stock_qty' => ['The stock field is required.'],
        ], $this->sorted($errors));
    }

    public function test_type_errors_name_the_field(): void
    {
        $form = $this->form();
        $form['variants'][1] = ['price' => 'abc', 'cost_price' => 'x', 'stock_qty' => 1.5, 'low_stock_threshold' => 'y'] + $form['variants'][1];

        $errors = $this->putJson(self::S . "/products/{$this->saree->id}", $form)->assertStatus(422)->json('errors');

        $this->assertSame([
            'variants.1.cost_price' => ['The cost field must be a number.'],
            'variants.1.low_stock_threshold' => ['The low stock alert field must be an integer.'],
            'variants.1.price' => ['The price field must be a number.'],
            'variants.1.stock_qty' => ['The stock field must be an integer.'],
        ], $this->sorted($errors));
    }

    public function test_errors_of_several_variants_stay_with_their_own_variant(): void
    {
        $form = $this->form();
        $form['variants'][0]['price'] = '';                // red: price
        $form['variants'][1]['stock_qty'] = '';            // blue: stock
        $form['variants'][] = $this->newVariant('Green', 'SAREE-RED'); // new: duplicate SKU (red's)

        $errors = $this->putJson(self::S . "/products/{$this->saree->id}", $form)->assertStatus(422)->json('errors');

        $this->assertSame(['variants.0.price', 'variants.1.stock_qty'], array_keys($this->sorted($errors)), 'field errors first');
        $form['variants'][0]['price'] = 900.5;
        $form['variants'][1]['stock_qty'] = 3;
        $errors = $this->putJson(self::S . "/products/{$this->saree->id}", $form)->assertStatus(422)->json('errors');
        $this->assertSame(['variants.2.sku' => ['SKU "SAREE-RED" is used more than once in this product.']], $errors, 'SKU check runs once fields are valid');
    }

    public function test_sku_errors_are_reported_on_the_variant_that_uses_the_taken_sku(): void
    {
        $other = Product::create(['store_id' => $this->store->id, 'name' => 'Shirt', 'sku' => 'SHIRT-1', 'type' => 'simple', 'stock_qty' => 0, 'status' => 'active']);
        $form = $this->form();
        $form['variants'][1]['sku'] = 'shirt-1';

        $this->putJson(self::S . "/products/{$this->saree->id}", $form)->assertStatus(422)
            ->assertExactJson(['message' => 'SKU "shirt-1" is already used by product "Shirt" in this store. SKUs must be unique.',
                'errors' => ['variants.1.sku' => ['SKU "shirt-1" is already used by product "Shirt" in this store. SKUs must be unique.']]]);
        $this->assertSame('SHIRT-1', $other->fresh()->sku);
    }

    public function test_correcting_the_invalid_values_lets_the_form_submit(): void
    {
        $form = $this->form();
        $form['variants'][0]['price'] = '';
        $form['variants'][1]['low_stock_threshold'] = -1;
        $this->put(self::S . "/products/{$this->saree->id}", $form)->assertSessionHasErrors(['variants.0.price', 'variants.1.low_stock_threshold']);
        $this->assertSame('900.50', $this->red->fresh()->price, 'nothing saved while invalid');

        $form['variants'][0]['price'] = 999.5;
        $form['variants'][1]['low_stock_threshold'] = 4;
        $this->put(self::S . "/products/{$this->saree->id}", $form)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(['999.50', 4], [$this->red->fresh()->price, $this->blue->fresh()->low_stock_threshold]);
    }

    public function test_creating_a_variable_product_reports_variant_errors_the_same_way(): void
    {
        $payload = ['name' => 'Kurta', 'sku' => 'KURTA', 'barcode' => '', 'category_id' => null, 'type' => 'variable', 'status' => 'active', 'variants' => [
            $this->newVariant('M', 'KURTA-M'),
            ['price' => '', 'stock_qty' => -1] + $this->newVariant('L', 'KURTA-L'),
        ]];

        $errors = $this->postJson(self::S . '/products', $payload)->assertStatus(422)->json('errors');

        $this->assertSame(['variants.1.price' => ['The price field is required.'], 'variants.1.stock_qty' => ['The stock field must be at least 0.']], $this->sorted($errors));
        $this->assertSame(0, Product::where('sku', 'KURTA')->count());

        $payload['variants'][1] = $this->newVariant('L', 'KURTA-L');
        $this->post(self::S . '/products', $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, Product::where('sku', 'KURTA')->sole()->variants()->count());
    }

    public function test_existing_rules_and_the_stock_floor_message_are_unchanged(): void
    {
        $this->blue->update(['stock_qty' => -3]);
        $form = $this->form();
        $form['variants'][1]['stock_qty'] = -5;            // below its own -3 (High #1 rule)

        $this->putJson(self::S . "/products/{$this->saree->id}", $form)->assertStatus(422)
            ->assertJsonPath('errors', ['variants.1.stock_qty' => ["Stock can't be set below -3."]]);
    }

    public function test_simple_product_validation_messages_are_unaffected(): void
    {
        $shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Shirt', 'sku' => 'SHIRT', 'type' => 'simple', 'selling_price' => 100, 'stock_qty' => 10, 'status' => 'active']);
        $payload = ['name' => '', 'sku' => 'SHIRT', 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => '', 'cost_price' => -1,
            'tax_rate' => 101, 'selling_price' => 'abc', 'stock_qty' => 10, 'stock_qty_original' => 10, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];

        $errors = $this->putJson(self::S . "/products/{$shirt->id}", $payload)->assertStatus(422)->json('errors');

        $this->assertSame([
            'cost_price' => ['The cost price field must be at least 0.'],
            'name' => ['The name field is required.'],
            'selling_price' => ['The selling price field must be a number.'],
            'tax_rate' => ['The tax rate field must not be greater than 100.'],
        ], $this->sorted($errors));
    }

    // ---------------------------------------------------------------- helpers

    /** What Products/Form.jsx sends for the variable product as loaded now. */
    private function form(): array
    {
        $p = $this->saree->fresh()->load(['variants' => fn ($q) => $q->orderBy('id')]);

        return ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => '', 'tax_rate' => 0, 'selling_price' => '', 'stock_qty' => 0, 'stock_qty_original' => 0, 'low_stock_threshold' => 5, 'status' => 'active',
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold ?? '', 'is_default' => false,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all(),
            ])->all()];
    }

    private function newVariant(string $value, string $sku): array
    {
        return ['attributes' => [['key' => 'Size', 'value' => $value]], 'sku' => $sku, 'barcode' => '', 'price' => 400.5, 'cost_price' => 200,
            'stock_qty' => 4, 'low_stock_threshold' => 5, 'is_default' => false];
    }

    private function sorted(array $errors): array
    {
        ksort($errors);

        return $errors;
    }
}
