<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Original audit High #9: ProductVariant::getAttributeLabel() must build "Key: Value, ..." from the JSON
 * `attributes` column - never from Eloquent's raw attribute array (ids, prices, cost, stock, timestamps).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class VariantLabelTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/test-store';
    private const INTERNAL = ['id:', 'product_id', 'store_id', 'sku', 'SAREE-RED', 'price', 'cost_price', '777', 'stock_qty', 'created_at', 'updated_at', 'is_default', 'barcode'];

    private User $owner;
    private Store $store;
    private Customer $customer;
    private Product $saree;
    private ProductVariant $red;   // Color: Red, Size: M — cost 777.25, stock 2
    private Product $shirt;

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

        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'stock_qty' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'barcode' => '8901234567012',
            'attributes' => ['Color' => 'Red', 'Size' => 'M'], 'price' => 900.5, 'cost_price' => 777.25, 'stock_qty' => 2, 'low_stock_threshold' => 3, 'is_default' => true]);
        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT', 'barcode' => '8909999000001', 'type' => 'simple',
            'selling_price' => 250.5, 'cost_price' => 100.25, 'stock_qty' => 10, 'status' => 'active']);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ the method

    public function test_multiple_attributes_give_a_clean_label(): void
    {
        $this->assertSame('Color: Red, Size: M', $this->red->getAttributeLabel());
        $this->assertSame('Color: Red, Size: M', ProductVariant::find($this->red->id)->getAttributeLabel(), 'freshly loaded from the database');
        $this->assertSame('Size: L', $this->variant(['Size' => 'L'])->getAttributeLabel());
    }

    public function test_empty_attributes_give_an_empty_string(): void
    {
        $this->assertSame('', $this->variant([])->getAttributeLabel());
    }

    public function test_unexpected_attribute_data_is_handled_safely(): void
    {
        $v = $this->variant(['Size' => 'S']);
        $raw = fn ($json) => DB::table('product_variants')->where('id', $v->id)->update(['attributes' => $json]);

        $raw('"just a string"');
        $this->assertSame('', ProductVariant::find($v->id)->getAttributeLabel(), 'JSON scalar');
        $raw('not json at all');
        $this->assertSame('', ProductVariant::find($v->id)->getAttributeLabel(), 'invalid JSON');
        $raw('null');
        $this->assertSame('', ProductVariant::find($v->id)->getAttributeLabel(), 'JSON null');
        $raw('{"Size":["S","M"],"Fit":{"a":1},"Pack":3,"Note":null}');
        $this->assertSame('Size: ["S","M"], Fit: {"a":1}, Pack: 3, Note: ', ProductVariant::find($v->id)->getAttributeLabel(), 'nested / non-string values never throw');
    }

    public function test_the_label_never_contains_internal_fields(): void
    {
        $label = ProductVariant::find($this->red->id)->getAttributeLabel();

        foreach (self::INTERNAL as $leak) {
            $this->assertStringNotContainsString($leak, $label);
        }
        $this->assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}/', $label, 'no timestamps');
    }

    public function test_calling_it_does_not_modify_the_model_or_the_database(): void
    {
        $v = ProductVariant::find($this->red->id);
        $before = DB::table('product_variants')->where('id', $v->id)->first();
        $original = $v->getAttributes();

        $v->getAttributeLabel();
        $v->getAttributeLabel();

        $this->assertFalse($v->isDirty());
        $this->assertSame($original, $v->getAttributes());
        $this->assertEquals($before, DB::table('product_variants')->where('id', $v->id)->first());
    }

    // ------------------------------------------------------------------ callers

    public function test_lookup_by_variant_sku_or_barcode_returns_the_clean_label(): void
    {
        foreach (['SAREE-RED', '8901234567012'] as $code) {
            $json = $this->getJson(self::S . '/products/lookup?code=' . $code)->assertOk()->json();
            $this->assertSame(['found' => true, 'product_id' => $this->saree->id, 'product_name' => 'Silk Saree', 'variant_id' => $this->red->id,
                'variant_label' => 'Color: Red, Size: M', 'price' => 900.5, 'stock' => 2], $json, "code $code");
        }
    }

    public function test_lookup_of_a_simple_product_keeps_variant_label_null(): void
    {
        $this->getJson(self::S . '/products/lookup?code=SHIRT')->assertOk()
            ->assertExactJson(['found' => true, 'product_id' => $this->shirt->id, 'product_name' => 'Linen Shirt', 'variant_id' => null, 'variant_label' => null, 'price' => 250.5, 'stock' => 10]);
    }

    public function test_variant_stock_messages_use_the_clean_label(): void
    {
        $this->order(5)->assertSessionHasErrors(['items.0.qty' => 'Only 2 in stock for Silk Saree (Color: Red, Size: M)']);

        $this->red->update(['stock_qty' => 0]);
        $this->order(1)->assertSessionHasErrors(['items.0.qty' => 'Out of stock: Silk Saree (Color: Red, Size: M)']);

        $this->assertSame(0, Order::count());
    }

    // ---------------------------------------------------------------- helpers

    private function variant(array $attributes): ProductVariant
    {
        return ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'V-' . uniqid(),
            'attributes' => $attributes, 'price' => 1, 'stock_qty' => 0]);
    }

    private function order(int $qty)
    {
        return $this->post(self::S . '/orders', ['customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->saree->id, 'variant_id' => $this->red->id, 'qty' => $qty, 'unit_price' => 900.5]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered']);
    }
}
