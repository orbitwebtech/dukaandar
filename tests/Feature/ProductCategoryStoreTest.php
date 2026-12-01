<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Medium #2 (Products): product create/update accept only a category of the CURRENT store
 * (category_id: nullable + exists in categories where store_id = this store). Another store's or another
 * organisation's category is refused with the usual category_id error and nothing is saved.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class ProductCategoryStoreTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';
    private const ERROR = 'The selected category id is invalid.';

    private User $owner;
    private Store $store;
    private Store $sibling;          // same organisation, other store
    private Store $foreignStore;     // other organisation
    private Category $own;           // store A "Shirts"
    private Category $own2;          // store A "Kurtas"
    private Category $siblingCat;    // store B (same org) "Sibling Cat"
    private Category $foreignCat;    // other org "Foreign Cat"
    private Product $shirt;          // simple, category Shirts
    private Product $saree;          // variable, category Shirts
    private ProductVariant $red;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->sibling = Store::create(['organization_id' => $org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $other = Organization::create(['name' => 'Org Z', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $otherOwner = User::create(['organization_id' => $other->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Z', 'email' => 'z@test.local', 'password' => 'password']);
        $other->update(['owner_user_id' => $otherOwner->id]);
        $this->foreignStore = Store::create(['organization_id' => $other->id, 'name' => 'Store Z', 'slug' => 'store-z', 'status' => 'active']);

        $this->own = Category::create(['store_id' => $this->store->id, 'name' => 'Shirts']);
        $this->own2 = Category::create(['store_id' => $this->store->id, 'name' => 'Kurtas']);
        $this->siblingCat = Category::create(['store_id' => $this->sibling->id, 'name' => 'Sibling Cat']);
        $this->foreignCat = Category::create(['store_id' => $this->foreignStore->id, 'name' => 'Foreign Cat']);

        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT', 'type' => 'simple', 'category_id' => $this->own->id,
            'selling_price' => 250.5, 'cost_price' => 100.25, 'tax_rate' => 5, 'stock_qty' => 10, 'low_stock_threshold' => 3, 'status' => 'active', 'description' => 'Orig']);
        $this->saree = Product::create(['store_id' => $this->store->id, 'name' => 'Silk Saree', 'sku' => 'SAREE', 'type' => 'variable', 'category_id' => $this->own->id,
            'stock_qty' => 0, 'status' => 'active']);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'],
            'price' => 900.5, 'cost_price' => 500.25, 'stock_qty' => 4, 'low_stock_threshold' => 2, 'is_default' => true]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ payloads (what Products/Form.jsx sends)

    private function newSimple(array $over = []): array
    {
        return $over + ['name' => 'New Kurta', 'sku' => 'NEW-1', 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => '',
            'cost_price' => 50.25, 'tax_rate' => 0, 'selling_price' => 99.5, 'stock_qty' => 3, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];
    }

    private function newVariable(array $over = []): array
    {
        return $over + ['name' => 'New Lehenga', 'sku' => 'LEH-1', 'barcode' => '', 'type' => 'variable', 'category_id' => null, 'description' => '',
            'cost_price' => '', 'tax_rate' => 0, 'selling_price' => '', 'stock_qty' => '', 'low_stock_threshold' => 5, 'status' => 'active',
            'variants' => [['sku' => 'LEH-1-M', 'barcode' => '', 'price' => 1200.5, 'cost_price' => 800.25, 'stock_qty' => 2, 'low_stock_threshold' => 1, 'is_default' => true,
                'attributes' => [['key' => 'Size', 'value' => 'M']]]]];
    }

    private function editSimple(array $over = []): array
    {
        $p = $this->shirt->fresh();
        return $over + ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'simple', 'category_id' => $p->category_id, 'description' => $p->description,
            'cost_price' => $p->cost_price, 'tax_rate' => $p->tax_rate, 'selling_price' => $p->selling_price, 'stock_qty' => $p->stock_qty,
            'stock_qty_original' => $p->stock_qty, 'low_stock_threshold' => $p->low_stock_threshold, 'status' => $p->status, 'variants' => []];
    }

    private function editVariable(array $over = []): array
    {
        $p = $this->saree->fresh()->load('variants');
        return $over + ['name' => $p->name, 'sku' => $p->sku, 'barcode' => '', 'type' => 'variable', 'category_id' => $p->category_id, 'description' => '',
            'cost_price' => '', 'tax_rate' => $p->tax_rate, 'selling_price' => '', 'stock_qty' => 0, 'stock_qty_original' => 0, 'low_stock_threshold' => 5, 'status' => $p->status,
            'variants' => $p->variants->map(fn ($v) => ['id' => $v->id, 'sku' => $v->sku, 'barcode' => '', 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'stock_qty_original' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold, 'is_default' => $v->is_default,
                'attributes' => collect($v->attributes)->map(fn ($val, $key) => ['key' => $key, 'value' => $val])->values()->all()])->all()];
    }

    /** Every stored column of the store's products and variants (to prove a refused save changed nothing). */
    private function snapshot(): string
    {
        return json_encode([Product::withTrashed()->orderBy('id')->get()->toArray(), ProductVariant::orderBy('id')->get()->toArray()]);
    }

    private function assertCategoryRefused($response): void
    {
        $response->assertSessionHasErrors(['category_id' => self::ERROR]);
    }

    // ------------------------------------------------------------------ create

    public function test_create_simple_with_own_store_category_is_saved(): void
    {
        $this->post(self::S . '/products', $this->newSimple(['category_id' => $this->own2->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->own2->id, Product::where('sku', 'NEW-1')->sole()->category_id);
    }

    public function test_create_variable_with_own_store_category_is_saved(): void
    {
        $this->post(self::S . '/products', $this->newVariable(['category_id' => $this->own2->id]))->assertSessionHasNoErrors();
        $p = Product::where('sku', 'LEH-1')->sole();
        $this->assertSame($this->own2->id, $p->category_id);
        $this->assertSame(1, $p->variants()->count());
    }

    public function test_create_simple_with_category_of_another_store_in_same_org_is_refused(): void
    {
        $before = $this->snapshot();
        $this->assertCategoryRefused($this->post(self::S . '/products', $this->newSimple(['category_id' => $this->siblingCat->id])));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_create_simple_with_category_of_another_organisation_is_refused(): void
    {
        $before = $this->snapshot();
        $this->assertCategoryRefused($this->post(self::S . '/products', $this->newSimple(['category_id' => $this->foreignCat->id])));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_create_variable_with_foreign_category_is_refused_and_no_variants_created(): void
    {
        $before = $this->snapshot();
        $this->assertCategoryRefused($this->post(self::S . '/products', $this->newVariable(['category_id' => $this->foreignCat->id])));
        $this->assertCategoryRefused($this->post(self::S . '/products', $this->newVariable(['category_id' => $this->siblingCat->id])));
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, ProductVariant::count());
    }

    public function test_create_without_category_still_works(): void
    {
        $this->post(self::S . '/products', $this->newSimple(['category_id' => null]))->assertSessionHasNoErrors();
        $this->post(self::S . '/products', $this->newSimple(['sku' => 'NEW-2', 'name' => 'Another', 'category_id' => '']))->assertSessionHasNoErrors();
        $this->post(self::S . '/products', $this->newVariable(['category_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull(Product::where('sku', 'NEW-1')->sole()->category_id);
        $this->assertNull(Product::where('sku', 'NEW-2')->sole()->category_id);
        $this->assertNull(Product::where('sku', 'LEH-1')->sole()->category_id);
    }

    public function test_create_with_non_existent_category_is_still_refused(): void
    {
        $this->assertCategoryRefused($this->post(self::S . '/products', $this->newSimple(['category_id' => 999999])));
        $this->assertSame(0, Product::where('sku', 'NEW-1')->count());
    }

    // ------------------------------------------------------------------ update

    public function test_update_simple_to_another_own_category_or_none(): void
    {
        $this->put(self::S . "/products/{$this->shirt->id}", $this->editSimple(['category_id' => $this->own2->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->own2->id, $this->shirt->fresh()->category_id);

        $this->put(self::S . "/products/{$this->shirt->id}", $this->editSimple(['category_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull($this->shirt->fresh()->category_id);
    }

    public function test_update_keeping_existing_category_while_editing_other_fields(): void
    {
        $this->put(self::S . "/products/{$this->shirt->id}", $this->editSimple(['name' => 'Renamed Shirt', 'selling_price' => 300.5]))->assertSessionHasNoErrors();
        $p = $this->shirt->fresh();
        $this->assertSame($this->own->id, $p->category_id);
        $this->assertSame('Renamed Shirt', $p->name);
        $this->assertSame('300.50', (string) $p->selling_price);
    }

    public function test_rejected_simple_update_leaves_the_whole_product_unchanged(): void
    {
        $before = $this->snapshot();
        foreach ([$this->siblingCat->id, $this->foreignCat->id] as $catId) {
            $r = $this->put(self::S . "/products/{$this->shirt->id}", $this->editSimple([
                'category_id' => $catId, 'name' => 'SHOULD NOT SAVE', 'selling_price' => 1, 'cost_price' => 2, 'description' => 'x', 'stock_qty' => 99, 'low_stock_threshold' => 0,
            ]));
            $this->assertCategoryRefused($r);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($this->own->id, $this->shirt->fresh()->category_id);
        $this->assertSame(10, $this->shirt->fresh()->stock_qty);
    }

    public function test_update_variable_to_another_own_category(): void
    {
        $this->put(self::S . "/products/{$this->saree->id}", $this->editVariable(['category_id' => $this->own2->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->own2->id, $this->saree->fresh()->category_id);
        $this->assertSame(4, $this->red->fresh()->stock_qty);
    }

    public function test_rejected_variable_update_leaves_product_and_variants_unchanged(): void
    {
        $before = $this->snapshot();
        $form = $this->editVariable(['category_id' => $this->foreignCat->id, 'name' => 'SHOULD NOT SAVE']);
        $form['variants'][0]['price'] = 1;
        $form['variants'][0]['stock_qty'] = 50;
        $form['variants'][] = ['sku' => 'SAREE-NEW', 'barcode' => '', 'price' => 10, 'cost_price' => 5, 'stock_qty' => 1, 'is_default' => false, 'attributes' => [['key' => 'Color', 'value' => 'Green']]];
        $this->assertCategoryRefused($this->put(self::S . "/products/{$this->saree->id}", $form));

        $form['category_id'] = $this->siblingCat->id;
        $this->assertCategoryRefused($this->put(self::S . "/products/{$this->saree->id}", $form));

        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ side effects on the other store

    public function test_refused_attempts_do_not_affect_the_other_stores_category_counts(): void
    {
        $this->post(self::S . '/products', $this->newSimple(['category_id' => $this->siblingCat->id]));
        $this->put(self::S . "/products/{$this->shirt->id}", $this->editSimple(['category_id' => $this->siblingCat->id]));

        $this->get('/store/store-b/categories')->assertOk()->assertInertia(fn ($page) => $page
            ->where('categories.data.0.name', 'Sibling Cat')->where('categories.data.0.products_count', 0));
        $this->assertSame(0, $this->siblingCat->products()->count());
        $this->assertSame(0, $this->foreignCat->products()->count());
    }

    // ------------------------------------------------------------------ unchanged paths

    public function test_duplicate_keeps_the_source_category(): void
    {
        $this->post(self::S . "/products/{$this->shirt->id}/duplicate")->assertRedirect();
        $copy = Product::where('name', 'Linen Shirt (Copy)')->sole();
        $this->assertSame($this->own->id, $copy->category_id);
    }

    public function test_csv_import_still_uses_and_creates_this_stores_categories(): void
    {
        $csv = "type,name,sku,barcode,category,description,cost_price,selling_price,stock_qty,low_stock_threshold,status,variant_attributes,variant_sku,variant_barcode,variant_cost,variant_price,variant_stock,variant_low_stock_threshold\n"
            . "simple,Csv Shirt,CSV-1,,Shirts,,10,20,1,1,active,,,,,,,\n"
            . "simple,Csv Cap,CSV-2,,Sibling Cat,,10,20,1,1,active,,,,,,,\n";
        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);
        $this->post(self::S . '/products/import', ['file' => $file])->assertRedirect();

        $this->assertSame($this->own->id, Product::where('sku', 'CSV-1')->sole()->category_id);
        $capCat = Category::find(Product::where('sku', 'CSV-2')->sole()->category_id);
        $this->assertSame($this->store->id, $capCat->store_id);            // a NEW store A category, not store B's
        $this->assertNotSame($this->siblingCat->id, $capCat->id);
    }

    public function test_purchase_new_product_card_still_refuses_a_foreign_category(): void
    {
        $bill = fn ($catId) => ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(),
            'items' => [['mode' => 'new_simple', 'name' => 'Bought Shirt', 'qty' => 1, 'cost' => 100, 'selling_price' => 200, 'category_id' => $catId]]];
        $this->post(self::S . '/purchases', $bill($this->siblingCat->id))->assertSessionHasErrors('items.0.category_id');
        $this->assertSame(0, Product::where('name', 'Bought Shirt')->count());
        $this->post(self::S . '/purchases', $bill($this->own->id))->assertSessionHasNoErrors();
        $this->assertSame($this->own->id, Product::where('name', 'Bought Shirt')->sole()->category_id);
    }

    public function test_category_routes_still_404_across_stores(): void
    {
        $this->put(self::S . "/categories/{$this->siblingCat->id}", ['name' => 'Hijack'])->assertNotFound();
        $this->delete(self::S . "/categories/{$this->siblingCat->id}")->assertNotFound();
        $this->assertSame('Sibling Cat', $this->siblingCat->fresh()->name);
    }

    public function test_issue_1_read_permission_still_enforced_on_product_pages(): void
    {
        $this->get(self::S . '/products')->assertOk();
        $this->get(self::S . "/products/{$this->shirt->id}")->assertOk();
        $mw = fn (string $name) => app('router')->getRoutes()->getByName($name)->gatherMiddleware();
        $this->assertContains('store.can:products.read', $mw('products.index'));
        $this->assertContains('store.can:products.read', $mw('products.show'));
    }
}
