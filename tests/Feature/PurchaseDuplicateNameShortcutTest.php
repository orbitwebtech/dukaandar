<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Phase 6c: duplicate product name -> "Use Existing Product Instead".
 * The name-match endpoint feeds the shortcut; the switched card is then an ordinary 6a / 6b
 * existing-product card, and the server's duplicate-name rejection stays the final authority.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class PurchaseDuplicateNameShortcutTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const B = '/store/store-b';

    private User $owner;
    private User $buyer;   // purchases.create/update, NO products.update
    private User $viewer;  // purchases.read only
    private Store $store;
    private Store $otherStore;
    private Product $shirt;          // simple "Linen Shirt" (store A)
    private Product $saree;          // variable "Silk Saree" (store A)
    private ProductVariant $red;
    private ProductVariant $blue;
    private Product $shirtB;         // simple "Linen Shirt" (store B: same name, other store)
    private Product $kurtaB;         // "Cotton Kurta" exists ONLY in store B
    private ProductVariant $kurtaBVariant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = $this->user($org, 'owner@test.local');
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->otherStore = Store::create(['organization_id' => $org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);
        $this->buyer = $this->user($org, 'buyer@test.local');
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $this->buyer->id, 'role' => 'manager', 'permissions' => ['purchases.create', 'purchases.read', 'purchases.update']]);
        $this->viewer = $this->user($org, 'viewer@test.local');
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $this->viewer->id, 'role' => 'employee', 'permissions' => ['purchases.read']]);

        $this->shirt = $this->simple($this->store, 'Linen Shirt', 'SHIRT-A', ['cost_price' => 100, 'selling_price' => 250, 'tax_rate' => 12, 'stock_qty' => 10]);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE-A', 'type' => 'variable', 'tax_rate' => 5,
            'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900, 'cost_price' => 500, 'stock_qty' => 3]);
        $this->blue = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price' => 950, 'cost_price' => 550, 'stock_qty' => 1]);
        $this->shirtB = $this->simple($this->otherStore, 'Linen Shirt', 'SHIRT-B', ['stock_qty' => 7]);
        $this->kurtaB = Product::create(['store_id' => $this->otherStore->id, 'name' => 'Cotton Kurta', 'sku' => 'KURTA-B', 'type' => 'variable',
            'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active']);
        $this->kurtaBVariant = ProductVariant::create(['product_id' => $this->kurtaB->id, 'store_id' => $this->otherStore->id, 'sku' => 'KURTA-B-L', 'attributes' => ['Size' => 'L'], 'price' => 450, 'cost_price' => 200, 'stock_qty' => 4]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------- 1-5. duplicate detection

    public function test_detects_a_simple_product_with_the_same_name(): void
    {
        $matches = $this->match('Linen Shirt');

        $this->assertSame([$this->shirt->id], array_column($matches, 'id'), "store A only, not store B's \"Linen Shirt\"");
        $this->assertEquals(['type' => 'simple', 'name' => 'Linen Shirt', 'sku' => 'SHIRT-A', 'stock_qty' => 10, 'cost_price' => 100, 'selling_price' => 250, 'tax_rate' => 12, 'status' => 'active'],
            array_intersect_key($matches[0], array_flip(['type', 'name', 'sku', 'stock_qty', 'cost_price', 'selling_price', 'tax_rate', 'status'])));
        $this->assertNull($matches[0]['variants']);
    }

    public function test_detects_a_variable_product_with_the_same_name_including_its_variants(): void
    {
        $matches = $this->match('Silk Saree');

        $this->assertSame([$this->saree->id], array_column($matches, 'id'));
        $this->assertSame('variable', $matches[0]['type']);
        $this->assertSame(['Color: Red', 'Color: Blue'], array_column($matches[0]['variants'], 'label'));
        $this->assertSame([$this->red->id, $this->blue->id], array_column($matches[0]['variants'], 'id'));
        $this->assertEquals([3, 1], array_column($matches[0]['variants'], 'stock_qty'));
    }

    public function test_matching_ignores_case_and_surrounding_spaces_but_needs_the_whole_name(): void
    {
        foreach (['LINEN SHIRT', 'linen shirt', '  Linen Shirt  ', "\tlInEn sHiRt "] as $name) {
            $this->assertSame([$this->shirt->id], array_column($this->match($name), 'id'), "name: \"$name\"");
        }
        $padded = $this->simple($this->store, '  Padded Name  ', 'PAD-1');
        $this->assertSame([$padded->id], array_column($this->match('padded name'), 'id'), 'stored name with spaces');

        $this->assertSame([], $this->match('Linen'), 'partial names are not duplicates');
        $this->assertSame([], $this->match('Linen Shirts'));
        $this->assertSame([], $this->match('   '));
    }

    public function test_a_name_used_only_in_another_store_is_not_a_duplicate(): void
    {
        $this->assertSame([], $this->match('Cotton Kurta'), "store B's product is never revealed in store A");
        $this->assertSame([$this->kurtaB->id], array_column($this->match('Cotton Kurta', self::B), 'id'), 'but it is in store B');
        $this->assertSame([$this->shirtB->id], array_column($this->match('Linen Shirt', self::B), 'id'));

        // ...and the server lets store A create its own "Cotton Kurta"
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'new_simple', 'name' => 'Cotton Kurta', 'qty' => 1, 'cost' => 100, 'selling_price' => 200]]))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Product::where('store_id', $this->store->id)->where('name', 'Cotton Kurta')->count());
    }

    public function test_the_name_check_needs_purchase_permission(): void
    {
        $this->actingAs($this->viewer)->getJson(self::A . '/purchases/product-name-match?name=Linen%20Shirt')->assertForbidden();
        $this->actingAs($this->buyer)->getJson(self::A . '/purchases/product-name-match?name=Linen%20Shirt')->assertOk();
    }

    public function test_the_server_still_rejects_a_new_product_with_a_duplicate_name(): void
    {
        $before = $this->snapshot();

        $this->post(self::A . '/purchases', $this->bill([['mode' => 'new_simple', 'name' => '  linen SHIRT ', 'qty' => 1, 'cost' => 1, 'selling_price' => 2]]))
            ->assertSessionHasErrors(['items.0.name' => 'A product named "linen SHIRT" already exists in this store. Choose "Use Existing Product Instead", confirm "Create as a separate product", or use a different name.']);
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'new_variable', 'name' => 'SILK SAREE', 'gst_percent' => 0,
            'attributes' => [['name' => 'Color', 'values' => ['Green']]], 'variants' => [['attributes' => ['Color' => 'Green'], 'qty' => 1, 'cost' => 1, 'selling_price' => 2]]]]))
            ->assertSessionHasErrors('items.0.name');

        $this->assertSame($before, $this->snapshot(), 'no duplicate product, no bill');
    }

    // --------------------------------- 6-12. the switched card (6a / 6b rules)

    public function test_switched_simple_card_buys_the_existing_product_without_creating_a_duplicate(): void
    {
        $product = $this->match('linen shirt ')[0];

        $this->post(self::A . '/purchases', $this->bill([[
            'mode' => 'existing_simple', 'product_id' => $product['id'], 'qty' => 5, 'cost' => 120, 'gst_percent' => 18, 'update_cost_price' => true, 'selling_price' => null,
        ]]))->assertSessionHasNoErrors();

        $shirt = $this->shirt->fresh();
        $this->assertSame([15, '120.00', '250.00', '12.00'], [$shirt->stock_qty, $shirt->cost_price, $shirt->selling_price, $shirt->tax_rate]);
        $this->assertSame(1, Product::where('store_id', $this->store->id)->whereRaw('LOWER(TRIM(name)) = ?', ['linen shirt'])->count(), 'no duplicate created');
        $line = PurchaseItem::sole();
        $this->assertSame(['existing_simple', '120.00', '18.00', '708.00', '100.00'], [$line->item_type, $line->cost, $line->gst_percent, $line->total, $line->previous_cost_price]);
    }

    public function test_switched_variable_card_buys_existing_variants_without_creating_a_duplicate(): void
    {
        $product = $this->match('SILK saree')[0];
        [$redRow, $blueRow] = $product['variants'];

        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_variable', 'product_id' => $product['id'], 'gst_percent' => 5, 'variants' => [
            ['variant_id' => $redRow['id'], 'qty' => 4, 'cost' => 510, 'update_cost_price' => false, 'selling_price' => 925],
            ['variant_id' => $blueRow['id'], 'qty' => null, 'cost' => 550, 'update_cost_price' => true, 'selling_price' => null],
        ]]]))->assertSessionHasNoErrors();

        $this->assertSame([7, '500.00', '925.00'], [$this->red->fresh()->stock_qty, $this->red->fresh()->cost_price, $this->red->fresh()->price]);
        $this->assertSame([1, '550.00', '950.00'], [$this->blue->fresh()->stock_qty, $this->blue->fresh()->cost_price, $this->blue->fresh()->price], 'skipped');
        $this->assertSame([0, '5.00'], [$this->saree->fresh()->stock_qty, $this->saree->fresh()->tax_rate]);
        $this->assertSame(1, Product::where('store_id', $this->store->id)->where('name', 'Silk Saree')->count(), 'no duplicate created');
        $this->assertSame(2, ProductVariant::where('product_id', $this->saree->id)->count(), 'no variants created');
        $this->assertSame(['2142.00'], PurchaseItem::pluck('total')->all(), '4 x 510 + 5%');
    }

    public function test_selling_price_permission_still_applies_after_switching(): void
    {
        $before = $this->snapshot();
        $this->actingAs($this->buyer);

        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 1, 'cost' => 100, 'selling_price' => 300]]))
            ->assertSessionHasErrors('items.0.selling_price');
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_variable', 'product_id' => $this->saree->id, 'variants' => [
            ['variant_id' => $this->red->id, 'qty' => 1, 'cost' => 500, 'selling_price' => 999]]]]))
            ->assertSessionHasErrors('items.0.variants.0.selling_price');

        $this->assertSame($before, $this->snapshot());
    }

    // -------------------------------------------- 14. cross-store selections

    public function test_cross_store_selections_are_rejected(): void
    {
        $before = $this->snapshot();
        $productB = $this->match('Linen Shirt', self::B)[0]; // a store B id, e.g. copied from that store's form

        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_simple', 'product_id' => $productB['id'], 'qty' => 1, 'cost' => 1]]))
            ->assertSessionHasErrors(['items.0.product_id' => 'The selected product is not available in this store.']);
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_variable', 'product_id' => $this->kurtaB->id, 'variants' => [['variant_id' => $this->kurtaBVariant->id, 'qty' => 1, 'cost' => 1]]]]))
            ->assertSessionHasErrors('items.0.product_id');
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_variable', 'product_id' => $this->saree->id, 'variants' => [['variant_id' => $this->kurtaBVariant->id, 'qty' => 1, 'cost' => 1]]]]))
            ->assertSessionHasErrors('items.0.variants.0.variant_id');

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([7, 4], [$this->shirtB->fresh()->stock_qty, $this->kurtaBVariant->fresh()->stock_qty]);
    }

    // ------------------------------------------ 15. duplicate / double submits

    public function test_duplicate_and_double_submissions_are_handled_safely(): void
    {
        // Two cards both switched to the same existing product -> rejected
        $this->post(self::A . '/purchases', $this->bill([
            ['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 1, 'cost' => 100],
            ['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 2, 'cost' => 100],
        ]))->assertSessionHasErrors('items.1.product_id');
        $this->assertSame(0, Purchase::count());

        // A switched card added while editing, then the same form submitted again
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'expense', 'name' => 'Packing', 'qty' => 1, 'cost' => 40]]))->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $payload = $this->bill([
            ['mode' => 'expense', 'id' => $purchase->items()->sole()->id, 'name' => 'Packing', 'qty' => 1, 'cost' => 40],
            ['mode' => 'existing_variable', 'product_id' => $this->saree->id, 'variants' => [['variant_id' => $this->red->id, 'qty' => 2, 'cost' => 500]]],
        ]);
        $this->put(self::A . "/purchases/{$purchase->id}", $payload)->assertSessionHasNoErrors();
        $this->put(self::A . "/purchases/{$purchase->id}", $payload)->assertSessionHasErrors('items');

        $this->assertSame(5, $this->red->fresh()->stock_qty, 'stock added once');
        $this->assertSame(1, Product::where('name', 'Silk Saree')->where('store_id', $this->store->id)->count());
    }

    // ------------------------------------------------- 16-17. mixed + totals

    public function test_mixed_bill_with_new_and_switched_existing_cards(): void
    {
        $shirt = $this->match(' Linen Shirt')[0];
        $saree = $this->match('silk saree')[0];

        $this->post(self::A . '/purchases', $this->bill([
            ['mode' => 'expense', 'name' => 'Courier', 'qty' => 1, 'cost' => 150, 'gst_percent' => 18],
            ['mode' => 'new_simple', 'name' => 'Denim Jacket', 'qty' => 2, 'cost' => 800, 'gst_percent' => 12, 'selling_price' => 1500],
            ['mode' => 'new_variable', 'name' => 'Kurti', 'gst_percent' => 5, 'attributes' => [['name' => 'Size', 'values' => ['S']]],
                'variants' => [['attributes' => ['Size' => 'S'], 'qty' => 3, 'cost' => 200, 'selling_price' => 450]]],
            ['mode' => 'existing_simple', 'product_id' => $shirt['id'], 'qty' => 5, 'cost' => 110, 'gst_percent' => 12, 'update_cost_price' => false],
            ['mode' => 'existing_variable', 'product_id' => $saree['id'], 'gst_percent' => 5, 'variants' => [
                ['variant_id' => $saree['variants'][0]['id'], 'qty' => 2, 'cost' => 505.20], ['variant_id' => $saree['variants'][1]['id'], 'qty' => 1, 'cost' => 600]]],
        ]))->assertSessionHasNoErrors();

        $purchase = Purchase::sole();
        $items = $purchase->items()->get();
        $this->assertSame(['177.00', '1792.00', '630.00', '616.00', '1060.92', '630.00'], $items->pluck('total')->all());
        $this->assertSame(['4510.40', '395.52', '4905.92'], [$purchase->subtotal, $purchase->gst_amount, $purchase->total]);
        $this->assertEqualsWithDelta((float) $items->sum('total'), (float) $purchase->total, 0.001);
        $this->assertSame([15, '100.00'], [$this->shirt->fresh()->stock_qty, $this->shirt->fresh()->cost_price]);
        $this->assertSame([5, 2], [$this->red->fresh()->stock_qty, $this->blue->fresh()->stock_qty]);
        $this->assertSame(1, Product::where('store_id', $this->store->id)->where('name', 'Linen Shirt')->count());
        $this->assertSame(1, Product::where('store_id', $this->store->id)->where('name', 'Silk Saree')->count());
    }

    // ---------------------------------------------------------------- helpers

    private function user(Organization $org, string $email): User
    {
        return User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => $email, 'email' => $email, 'password' => 'password']);
    }

    private function simple(Store $store, string $name, string $sku, array $over = []): Product
    {
        return Product::create($over + ['store_id' => $store->id, 'name' => $name, 'sku' => $sku, 'type' => 'simple', 'cost_price' => 10, 'selling_price' => 20,
            'tax_rate' => 0, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active']);
    }

    private function match(string $name, string $store = self::A): array
    {
        return $this->getJson($store . '/purchases/product-name-match?name=' . urlencode($name))->assertOk()->json('products');
    }

    private function bill(array $items): array
    {
        return ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => $items];
    }

    private function snapshot(): array
    {
        return [
            'purchases' => Purchase::count(),
            'items' => PurchaseItem::count(),
            'products' => Product::orderBy('id')->get(['id', 'name', 'stock_qty', 'cost_price', 'selling_price', 'tax_rate', 'status'])->toArray(),
            'variants' => ProductVariant::orderBy('id')->get(['id', 'product_id', 'stock_qty', 'cost_price', 'price'])->toArray(),
        ];
    }
}
