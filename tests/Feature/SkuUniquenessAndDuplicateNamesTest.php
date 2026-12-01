<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Services\SkuService;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * SKU is the product identifier; product names may repeat.
 *  Phase 1: SKU uniqueness (Products create / edit / duplicate, CSV import, Purchase, DB indexes)
 *  Phase 2: duplicate product names (Purchase confirmation flag)
 *  Phase 3: SKU shown where names are ambiguous (reports), calculations unchanged
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class SkuUniquenessAndDuplicateNamesTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const B = '/store/store-b';

    private User $owner;
    private Store $store;
    private Store $otherStore;
    private Product $shirt;          // simple, SKU SHIRT-01
    private Product $saree;          // variable, SKU SAREE
    private ProductVariant $red;     // variant SKU SAREE-RED
    private ProductVariant $noSku;   // variant without SKU

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->otherStore = Store::create(['organization_id' => $org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $this->shirt = $this->makeProduct($this->store, 'Linen Shirt', 'SHIRT-01', ['cost_price' => 100, 'selling_price' => 250, 'stock_qty' => 10]);
        $this->saree = $this->makeProduct($this->store, 'Silk Saree', 'SAREE', ['type' => 'variable', 'selling_price' => null]);
        $this->red = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900, 'cost_price' => 500, 'stock_qty' => 3]);
        $this->noSku = ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => null, 'attributes' => ['Color' => 'Blue'], 'price' => 950, 'cost_price' => 550, 'stock_qty' => 1]);

        $this->actingAs($this->owner);
    }

    // =============================================== Phase 1: Products module

    public function test_same_name_with_a_different_sku_is_allowed(): void
    {
        $this->post(self::A . '/products', $this->simplePayload('Linen Shirt', 'SHIRT-02'))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(['SHIRT-01', 'SHIRT-02'], Product::where('store_id', $this->store->id)->where('name', 'Linen Shirt')->orderBy('id')->pluck('sku')->all());
    }

    public function test_same_name_with_the_same_sku_is_rejected(): void
    {
        $this->post(self::A . '/products', $this->simplePayload('Linen Shirt', 'SHIRT-01'))
            ->assertSessionHasErrors(['sku' => 'SKU "SHIRT-01" is already used by product "Linen Shirt" in this store. SKUs must be unique.']);
        $this->assertSame(1, Product::where('name', 'Linen Shirt')->count());
    }

    public function test_product_sku_conflicts_are_rejected_case_insensitively_and_trimmed(): void
    {
        $before = Product::count();
        foreach (['SHIRT-01' => 'other product', 'shirt-01' => 'case', '  Shirt-01  ' => 'spaces', 'saree-red' => 'existing variant SKU', ' SAREE ' => 'variable parent SKU'] as $sku => $why) {
            $this->post(self::A . '/products', $this->simplePayload('New Thing', $sku))->assertSessionHasErrors('sku');
            $this->assertSame($before, Product::count(), "rejected: $why");
        }
    }

    public function test_variant_sku_conflicts_are_rejected(): void
    {
        $before = [Product::count(), ProductVariant::count()];
        $cases = [
            'variant = existing variant SKU' => [['SAREE-RED'], 'variants.0.sku'],
            'variant = existing product SKU (case + spaces)' => [[' shirt-01 '], 'variants.0.sku'],
            'two variants with the same SKU' => [['K-1', 'k-1'], 'variants.1.sku'],
            'variant = this product\'s own SKU' => [['KURTA'], 'variants.0.sku'],
        ];
        foreach ($cases as $label => [$skus, $errorKey]) {
            $this->post(self::A . '/products', $this->variablePayload('Cotton Kurta', 'KURTA', $skus))->assertSessionHasErrors($errorKey);
            $this->assertSame($before, [Product::count(), ProductVariant::count()], "nothing saved: $label");
        }

        // Variant SKUs stay optional, and valid ones are stored trimmed
        $this->post(self::A . '/products', $this->variablePayload('Cotton Kurta', 'KURTA', ['  KURTA-S ', null, '']))->assertSessionHasNoErrors();
        $kurta = Product::where('sku', 'KURTA')->sole();
        $this->assertSame(['KURTA-S', null, null], $kurta->variants()->orderBy('id')->pluck('sku')->all());
    }

    public function test_the_same_sku_is_allowed_in_another_store(): void
    {
        $this->post(self::B . '/products', $this->simplePayload('Linen Shirt', 'SHIRT-01'))->assertSessionHasNoErrors();
        $this->post(self::B . '/products', $this->variablePayload('Silk Saree', 'SAREE-B', ['SAREE-RED']))->assertSessionHasNoErrors();

        $this->assertSame(1, Product::where('store_id', $this->otherStore->id)->where('sku', 'SHIRT-01')->count());
        $this->assertSame(1, ProductVariant::where('store_id', $this->otherStore->id)->where('sku', 'SAREE-RED')->count());
    }

    public function test_a_blank_sku_is_generated_and_unique(): void
    {
        $this->post(self::A . '/products', $this->simplePayload('No SKU Given', '   '))->assertSessionHasNoErrors();
        $this->post(self::A . '/products', $this->simplePayload('No SKU Given', ''))->assertSessionHasNoErrors();

        $skus = Product::where('name', 'No SKU Given')->pluck('sku')->all();
        $this->assertCount(2, $skus);
        $this->assertMatchesRegularExpression('/^SKU-[0-9A-F]{8}$/', $skus[0]);
        $this->assertNotSame($skus[0], $skus[1]);
    }

    public function test_generated_sku_collisions_are_skipped_safely(): void
    {
        $this->makeProduct($this->store, 'Taken', 'sku-aaaaaaaa'); // lower-case: the generator must still see the clash
        $this->fakeGenerator(['SKU-AAAAAAAA', 'SKU-BBBBBBBB', 'SKU-CCCCCCCC']);

        $this->post(self::A . '/products', $this->simplePayload('Generated', ''))->assertSessionHasNoErrors();
        $this->assertSame('SKU-BBBBBBBB', Product::where('name', 'Generated')->value('sku'));

        // Duplicate action uses the same generator
        $this->fakeGenerator(['SKU-BBBBBBBB', 'SKU-CCCCCCCC']);
        $this->post(self::A . "/products/{$this->shirt->id}/duplicate")->assertRedirect();
        $this->assertSame('SKU-CCCCCCCC', Product::where('name', 'Linen Shirt (Copy)')->value('sku'));

        // Purchase: a generated SKU also skips codes typed elsewhere on the same bill
        $this->fakeGenerator(['SKU-DDDDDDDD', 'SKU-EEEEEEEE']);
        $this->post(self::A . '/purchases', $this->bill([
            ['mode' => 'new_simple', 'name' => 'Generated On Bill', 'sku' => '', 'qty' => 1, 'cost' => 1, 'selling_price' => 2],
            ['mode' => 'new_simple', 'name' => 'Typed On Bill', 'sku' => 'sku-dddddddd', 'qty' => 1, 'cost' => 1, 'selling_price' => 2],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('SKU-EEEEEEEE', Product::where('name', 'Generated On Bill')->value('sku'));
        $this->assertSame('sku-dddddddd', Product::where('name', 'Typed On Bill')->value('sku'));
    }

    public function test_editing_keeps_its_own_skus_and_rejects_other_products_skus(): void
    {
        // Keep own SKU (unchanged, different case, or blank = keep) and own variant SKUs
        $this->put(self::A . "/products/{$this->shirt->id}", $this->simplePayload('Linen Shirt Renamed', 'SHIRT-01'))->assertSessionHasNoErrors();
        $this->put(self::A . "/products/{$this->shirt->id}", $this->simplePayload('Linen Shirt Renamed', ''))->assertSessionHasNoErrors();
        $this->assertSame(['Linen Shirt Renamed', 'SHIRT-01'], [$this->shirt->fresh()->name, $this->shirt->fresh()->sku]);

        $this->put(self::A . "/products/{$this->saree->id}", $this->variablePayload('Silk Saree', 'SAREE', ['SAREE-RED', 'SAREE-BLUE'], [$this->red->id, $this->noSku->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['SAREE-RED', 'SAREE-BLUE'], [$this->red->fresh()->sku, $this->noSku->fresh()->sku]);

        // Swapping SKUs between the product's own variants works (no false conflict, no index error)
        $this->put(self::A . "/products/{$this->saree->id}", $this->variablePayload('Silk Saree', 'SAREE', ['SAREE-BLUE', 'SAREE-RED'], [$this->red->id, $this->noSku->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['SAREE-BLUE', 'SAREE-RED'], [$this->red->fresh()->sku, $this->noSku->fresh()->sku]);

        // Another product's SKU / another product's variant SKU -> rejected, nothing changed
        $this->put(self::A . "/products/{$this->shirt->id}", $this->simplePayload('Linen Shirt Renamed', ' saree '))->assertSessionHasErrors('sku');
        $this->put(self::A . "/products/{$this->shirt->id}", $this->simplePayload('Linen Shirt Renamed', 'SAREE-RED'))->assertSessionHasErrors('sku');
        $this->put(self::A . "/products/{$this->saree->id}", $this->variablePayload('Silk Saree', 'SAREE', ['SHIRT-01', 'SAREE-RED'], [$this->red->id, $this->noSku->id]))
            ->assertSessionHasErrors('variants.0.sku');
        $this->assertSame('SHIRT-01', $this->shirt->fresh()->sku);
        $this->assertSame(['SAREE-BLUE', 'SAREE-RED'], [$this->red->fresh()->sku, $this->noSku->fresh()->sku]);
    }

    // ================================================== Phase 1: CSV import

    public function test_csv_import_rejects_skus_used_by_existing_products_and_variants(): void
    {
        $response = $this->import([
            ['simple', 'Linen Shirt', ' shirt-01 ', '', '', '', '100', '200', '1', '', 'active', '', '', '', '', '', '', ''],     // = product SKU
            ['simple', 'Red Thing', 'SAREE-RED', '', '', '', '100', '200', '1', '', 'active', '', '', '', '', '', '', ''],        // = variant SKU
            ['variable', 'Kurta', 'KURTA', '', '', '', '', '', '', '', 'active', 'Size:S', 'saree', '', '1', '2', '1', ''],       // variant = existing product SKU
            ['variable', 'Kurta', 'KURTA', '', '', '', '', '', '', '', 'active', 'Size:M', 'KURTA-M', '', '1', '2', '1', ''],
            ['simple', 'Linen Shirt', 'SHIRT-NEW', '', '', '', '100', '200', '1', '', 'active', '', '', '', '', '', '', ''],      // same name, new SKU: OK
        ]);

        $errors = session('importErrors');
        $this->assertStringContainsString('2 created, 2 skipped', session('success'));
        $this->assertTrue($this->hasLine($errors, 'Row 2 (SKU shirt-01): this SKU is already used by product "Linen Shirt"'));
        $this->assertTrue($this->hasLine($errors, 'Row 3 (SKU SAREE-RED): this SKU is already used by a variant of "Silk Saree"'));
        $this->assertTrue($this->hasLine($errors, 'Row 4 (SKU KURTA): variant SKU saree is already used by product "Silk Saree" — variant skipped'));
        $this->assertSame(['KURTA-M'], Product::where('sku', 'KURTA')->sole()->variants()->pluck('sku')->all());
        $this->assertSame(2, Product::where('store_id', $this->store->id)->where('name', 'Linen Shirt')->count());
        $response->assertRedirect();
    }

    public function test_csv_import_detects_duplicate_skus_inside_the_file(): void
    {
        $this->import([
            ['simple', 'Cap One', 'CAP-1', '', '', '', '', '10', '1', '', 'active', '', '', '', '', '', '', ''],
            ['simple', 'Cap Two', 'cap-1 ', '', '', '', '', '10', '1', '', 'active', '', '', '', '', '', '', ''],            // same SKU, other product
            ['variable', 'Dress', 'DRESS', '', '', '', '', '', '', '', 'active', 'Size:S', 'DRESS-S', '', '1', '2', '1', ''],
            ['variable', 'Dress', 'DRESS', '', '', '', '', '', '', '', 'active', 'Size:M', 'dress-s', '', '1', '2', '1', ''], // variant SKU twice
            ['variable', 'Dress', 'DRESS', '', '', '', '', '', '', '', 'active', 'Size:L', 'BELT', '', '1', '2', '1', ''],    // = a product SKU in the file
            ['simple', 'Belt', 'BELT', '', '', '', '', '10', '1', '', 'active', '', '', '', '', '', '', ''],
            ['variable', 'Gown', 'GOWN', '', '', '', '', '', '', '', 'active', 'Size:S', '', '', '1', '2', '1', ''],         // default variant SKU GOWN-1
        ]);

        $errors = session('importErrors');
        $this->assertTrue($this->hasLine($errors, 'Rows 2, 3: SKU CAP-1 appears more than once in the file for different products'));
        $this->assertTrue($this->hasLine($errors, 'Row 4 (SKU DRESS): variant SKU DRESS-S is used on more than one row (rows 4, 5) — variant skipped'));
        $this->assertTrue($this->hasLine($errors, 'Row 5 (SKU DRESS): variant SKU dress-s is used on more than one row (rows 4, 5) — variant skipped'));
        $this->assertTrue($this->hasLine($errors, 'Row 6 (SKU DRESS): variant SKU BELT is also a product SKU in this file — variant skipped'));
        $this->assertTrue($this->hasLine($errors, 'Row 7 (SKU BELT): this SKU is also used as a variant SKU on row 6 — skipped'));
        $this->assertSame(0, Product::whereIn('sku', ['CAP-1', 'cap-1', 'BELT'])->count());
        $this->assertSame('Rows 4, 5, 6 (SKU DRESS): no valid variant rows — product skipped.', collect($errors)->first(fn ($e) => str_contains($e, 'no valid variant rows')));
        $this->assertSame(0, Product::withTrashed()->where('sku', 'DRESS')->count(), 'not created, not even archived');
        $this->assertSame(['GOWN-1'], Product::where('sku', 'GOWN')->sole()->variants()->pluck('sku')->all());
    }

    public function test_csv_default_variant_sku_avoids_a_taken_code(): void
    {
        $this->makeProduct($this->store, 'Blocker', 'gown-1');
        $this->fakeGenerator(['SKU-FFFFFFFF']);

        $this->import([['variable', 'Gown', 'GOWN', '', '', '', '', '', '', '', 'active', 'Size:S', '', '', '1', '2', '1', '']]);

        $this->assertSame(['SKU-FFFFFFFF'], Product::where('sku', 'GOWN')->sole()->variants()->pluck('sku')->all());
    }

    // ================================================== Phase 1: database

    public function test_database_indexes_enforce_store_level_sku_uniqueness(): void
    {
        $this->expectException(QueryException::class);
        try {
            DB::table('products')->insert(['store_id' => $this->otherStore->id, 'name' => 'Same SKU, other store', 'sku' => 'SHIRT-01', 'type' => 'simple', 'status' => 'active', 'stock_qty' => 0]);
            DB::table('product_variants')->insert(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => null, 'attributes' => '{}', 'price' => 1, 'stock_qty' => 0]); // many NULLs OK
        } catch (QueryException $e) {
            $this->fail('Other-store SKU and NULL variant SKUs must be allowed: ' . $e->getMessage());
        }
        DB::table('products')->insert(['store_id' => $this->store->id, 'name' => 'Bypass', 'sku' => 'SHIRT-01', 'type' => 'simple', 'status' => 'active', 'stock_qty' => 0]);
    }

    public function test_the_index_migration_stops_on_existing_conflicts_without_changing_data(): void
    {
        $migration = $this->migrationInstance(database_path('migrations/2024_01_01_000036_add_unique_sku_indexes.php'));
        $migration->down();
        DB::table('product_variants')->insert(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => ' shirt-01', 'attributes' => '{}', 'price' => 1, 'stock_qty' => 0]);
        DB::table('products')->insert(['store_id' => $this->store->id, 'name' => 'Blank', 'sku' => '  ', 'type' => 'simple', 'status' => 'active', 'stock_qty' => 0]);

        try {
            $migration->up();
            $this->fail('The migration should stop on conflicts.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Resolve these SKU conflicts first', $e->getMessage());
            $this->assertStringContainsString('SKU used 2 times - product #' . $this->shirt->id . ' ("SHIRT-01"), variant #', $e->getMessage());
            $this->assertStringContainsString('has a blank SKU', $e->getMessage());
        }
        $this->assertSame(1, DB::table('product_variants')->where('sku', ' shirt-01')->count(), 'nothing changed automatically');

        DB::table('product_variants')->where('sku', ' shirt-01')->delete();
        DB::table('products')->where('name', 'Blank')->delete();
        $migration->up();
        $this->expectException(QueryException::class);
        DB::table('products')->insert(['store_id' => $this->store->id, 'name' => 'Bypass', 'sku' => 'SAREE', 'type' => 'simple', 'status' => 'active', 'stock_qty' => 0]);
    }

    // ================================== Phase 1 + 2: Purchase module

    public function test_purchase_keeps_rejecting_used_skus_in_every_product_workflow(): void
    {
        $before = [Purchase::count(), Product::count(), ProductVariant::count()];
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'new_simple', 'name' => 'X', 'sku' => ' saree-red', 'qty' => 1, 'cost' => 1, 'selling_price' => 2]]))
            ->assertSessionHasErrors('items.0.sku');
        $this->post(self::A . '/purchases', $this->bill([$this->newVariable('Y', ['SHIRT-01'])]))->assertSessionHasErrors('items.0.variants.0.sku');
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'expense', 'name' => 'Packing', 'qty' => 1, 'cost' => 5]]))->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $this->put(self::A . "/purchases/{$purchase->id}", $this->bill([['mode' => 'new_simple', 'id' => $purchase->items()->sole()->id, 'name' => 'Packing', 'sku' => 'SAREE', 'qty' => 1, 'cost' => 5, 'selling_price' => 9]]))
            ->assertSessionHasErrors('items.0.sku'); // expense -> product conversion

        $this->assertSame([$before[0] + 1, $before[1], $before[2]], [Purchase::count(), Product::count(), ProductVariant::count()]);
    }

    public function test_purchase_duplicate_name_needs_explicit_confirmation(): void
    {
        $before = [Purchase::count(), Product::count()];

        // No flag, false, "0", or a non-boolean string: never creates a duplicate
        foreach ([[], ['allow_duplicate_name' => false], ['allow_duplicate_name' => '0'], ['allow_duplicate_name' => 'false']] as $flag) {
            $this->post(self::A . '/purchases', $this->bill([['mode' => 'new_simple', 'name' => ' linen shirt ', 'sku' => 'SHIRT-02', 'qty' => 1, 'cost' => 1, 'selling_price' => 2] + $flag]))
                ->assertSessionHasErrors(($flag['allow_duplicate_name'] ?? null) === 'false' ? 'items.0.allow_duplicate_name' : 'items.0.name');
        }
        $this->post(self::A . '/purchases', $this->bill([$this->newVariable('SILK SAREE', ['SAREE-GREEN'])]))->assertSessionHasErrors('items.0.name');
        $this->assertSame($before, [Purchase::count(), Product::count()]);

        // Confirmed: separate products with the same name, each with its own SKU
        $this->post(self::A . '/purchases', $this->bill([
            ['mode' => 'new_simple', 'name' => 'Linen Shirt', 'sku' => '', 'qty' => 2, 'cost' => 110, 'selling_price' => 260, 'allow_duplicate_name' => true],
            $this->newVariable('Silk Saree', ['SAREE-GREEN'], ['allow_duplicate_name' => true]),
        ]))->assertSessionHasNoErrors();

        $shirts = Product::where('store_id', $this->store->id)->where('name', 'Linen Shirt')->orderBy('id')->get();
        $this->assertCount(2, $shirts);
        $this->assertSame([10, 2], $shirts->pluck('stock_qty')->all(), 'the existing product is untouched; the new one has its own stock');
        $this->assertNotSame($shirts[0]->sku, $shirts[1]->sku);
        $this->assertSame(2, Product::where('store_id', $this->store->id)->where('name', 'Silk Saree')->count());
        $this->assertSame(3, $this->red->fresh()->stock_qty);

        // The confirmation never bypasses SKU uniqueness
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'new_simple', 'name' => 'Linen Shirt', 'sku' => 'shirt-01', 'qty' => 1, 'cost' => 1, 'selling_price' => 2, 'allow_duplicate_name' => true]]))
            ->assertSessionHasErrors('items.0.sku');
    }

    public function test_same_name_twice_on_one_bill_and_conversion_need_the_flag_too(): void
    {
        $this->post(self::A . '/purchases', $this->bill([
            ['mode' => 'new_simple', 'name' => 'Denim Jacket', 'qty' => 1, 'cost' => 1, 'selling_price' => 2],
            ['mode' => 'new_simple', 'name' => 'denim jacket', 'qty' => 1, 'cost' => 1, 'selling_price' => 2],
        ]))->assertSessionHasErrors('items.1.name');
        $this->assertSame(0, Product::where('name', 'like', 'denim jacket')->count());

        $this->post(self::A . '/purchases', $this->bill([
            ['mode' => 'new_simple', 'name' => 'Denim Jacket', 'qty' => 1, 'cost' => 1, 'selling_price' => 2],
            ['mode' => 'new_simple', 'name' => 'denim jacket', 'qty' => 1, 'cost' => 1, 'selling_price' => 2, 'allow_duplicate_name' => true],
        ]))->assertSessionHasNoErrors();
        $this->assertSame(2, Product::whereRaw('LOWER(name) = ?', ['denim jacket'])->count());

        // Expense -> product conversion with an existing name
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'expense', 'name' => 'Linen Shirt', 'qty' => 1, 'cost' => 50]]))->assertSessionHasNoErrors();
        $purchase = Purchase::latest('id')->first();
        $card = ['mode' => 'new_simple', 'id' => $purchase->items()->sole()->id, 'name' => 'Linen Shirt', 'qty' => 1, 'cost' => 50, 'selling_price' => 99];
        $this->put(self::A . "/purchases/{$purchase->id}", $this->bill([$card]))->assertSessionHasErrors('items.0.name');
        $this->put(self::A . "/purchases/{$purchase->id}", $this->bill([$card + ['allow_duplicate_name' => true]]))->assertSessionHasNoErrors();
        $this->assertSame(2, Product::where('name', 'Linen Shirt')->count());
    }

    public function test_use_existing_product_instead_still_works_and_lists_same_name_products_with_skus(): void
    {
        $twin = $this->makeProduct($this->store, 'linen shirt ', 'SHIRT-TWIN', ['stock_qty' => 4]);

        $matches = $this->getJson(self::A . '/purchases/product-name-match?name=Linen%20Shirt')->assertOk()->json('products');
        $this->assertSame([[$this->shirt->id, 'SHIRT-01'], [$twin->id, 'SHIRT-TWIN']], array_map(fn ($p) => [$p['id'], $p['sku']], $matches));

        // Switching to an existing product = an existing_simple card for the chosen product id
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_simple', 'product_id' => $twin->id, 'qty' => 3, 'cost' => 90, 'update_cost_price' => true]]))
            ->assertSessionHasNoErrors();
        $this->assertSame([10, 7], [$this->shirt->fresh()->stock_qty, $twin->fresh()->stock_qty], 'stock goes to the chosen product only');
        $this->assertSame('90.00', $twin->fresh()->cost_price);
    }

    // =========================== Phase 3: labels; calculations unchanged

    public function test_reports_keep_same_name_products_apart_with_their_skus(): void
    {
        $twin = $this->makeProduct($this->store, 'Linen Shirt', 'SHIRT-TWIN', ['cost_price' => 40, 'selling_price' => 90, 'stock_qty' => 5]);
        $customer = Customer::create(['store_id' => $this->store->id, 'name' => 'C', 'whatsapp' => '919999999999']);
        $order = fn (Product $p, int $qty) => $this->post(self::A . '/orders', [
            'customer_id' => $customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => $qty, 'unit_price' => (float) $p->selling_price]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed',
        ])->assertSessionHasNoErrors();
        $order($this->shirt, 2);   // 500 revenue, 200 cost
        $order($twin, 3);          // 270 revenue, 120 cost

        $period = 'period=custom&from=2000-01-01&to=2100-12-31';
        $sales = $this->props($this->get(self::A . "/reports/sales?$period")->assertOk());
        $top = collect($sales['topProducts']);
        $this->assertCount(2, $top->where('name', 'Linen Shirt'), 'grouped by product id, not merged by name');
        $this->assertEquals(['SHIRT-01' => 500, 'SHIRT-TWIN' => 270], $top->pluck('revenue', 'sku')->map(fn ($v) => (float) $v)->all());

        $pl = $this->props($this->get(self::A . "/reports/profit-loss?$period")->assertOk());
        $this->assertEquals(770, $pl['margin']['totals']['revenue']);
        $this->assertEquals(320, $pl['margin']['totals']['cogs']);
        $byProduct = collect($pl['margin']['top_products'])->keyBy('sku');
        $this->assertEquals([500, 200, 'Linen Shirt'], [$byProduct['SHIRT-01']['revenue'], $byProduct['SHIRT-01']['cost'], $byProduct['SHIRT-01']['name']]);
        $this->assertEquals([270, 120, 'Linen Shirt'], [$byProduct['SHIRT-TWIN']['revenue'], $byProduct['SHIRT-TWIN']['cost'], $byProduct['SHIRT-TWIN']['name']]);

        $csv = $this->get(self::A . "/reports/export/margin?$period")->streamedContent();
        $this->assertStringContainsString("Product,SKU,Category,Qty,Revenue,Cost,Margin,\"Margin %\"\n", $csv);
        // (fputcsv quotes values containing spaces)
        $this->assertStringContainsString('"Linen Shirt",SHIRT-01,Uncategorised,2,500.00,200.00,300.00,60', $csv);
        $this->assertStringContainsString('"Linen Shirt",SHIRT-TWIN,Uncategorised,3,270.00,120.00,150.00,55.6', $csv);

        $inventoryCsv = $this->get(self::A . '/reports/export/inventory')->streamedContent();
        $this->assertStringContainsString("Product,SKU,Category,Type,Stock,\"Low Stock Threshold\",Status\n", $inventoryCsv);
        $this->assertStringContainsString('"Linen Shirt",SHIRT-TWIN,,simple,5', $inventoryCsv);
        $inventory = $this->props($this->get(self::A . '/reports/inventory')->assertOk());
        $this->assertContains('SHIRT-TWIN', array_column($inventory['products'], 'sku'));
        $this->assertSame('SAREE-RED', collect($inventory['products'])->firstWhere('sku', 'SAREE')['variants'][0]['sku']);
    }

    public function test_purchase_list_and_dashboard_show_skus(): void
    {
        $this->post(self::A . '/purchases', $this->bill([['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 1, 'cost' => 100]]))->assertSessionHasNoErrors();

        $list = $this->props($this->get(self::A . '/purchases')->assertOk());
        $this->assertSame('Linen Shirt (SKU: SHIRT-01)', $list['purchases']['data'][0]['items_summary']);

        $this->shirt->update(['stock_qty' => 1, 'low_stock_threshold' => 5]);
        $dashboard = $this->props($this->get(self::A . '/dashboard')->assertOk());
        $this->assertSame('SHIRT-01', collect($dashboard['lowStockProducts'])->firstWhere('id', $this->shirt->id)['sku']);
    }

    // ---------------------------------------------------------------- helpers

    private function makeProduct(Store $store, string $name, string $sku, array $over = []): Product
    {
        return Product::create($over + ['store_id' => $store->id, 'name' => $name, 'sku' => $sku, 'type' => 'simple', 'cost_price' => 10, 'selling_price' => 20,
            'tax_rate' => 0, 'stock_qty' => 0, 'low_stock_threshold' => 0, 'status' => 'active']);
    }

    private function simplePayload(string $name, ?string $sku): array
    {
        // All fields the real product form sends (the controller reads barcode / category_id directly)
        return ['name' => $name, 'sku' => $sku, 'barcode' => '', 'category_id' => null, 'type' => 'simple', 'status' => 'active', 'selling_price' => 100, 'cost_price' => 50, 'stock_qty' => 1];
    }

    private function variablePayload(string $name, ?string $sku, array $variantSkus, array $ids = []): array
    {
        return ['name' => $name, 'sku' => $sku, 'barcode' => '', 'category_id' => null, 'type' => 'variable', 'status' => 'active', 'variants' => array_map(
            fn ($vSku, $i) => array_filter(['id' => $ids[$i] ?? null], fn ($v) => $v !== null) + ['attributes' => ['Size' => "S$i"], 'price' => 100, 'stock_qty' => 1, 'sku' => $vSku],
            $variantSkus, array_keys($variantSkus),
        )];
    }

    private function newVariable(string $name, array $variantSkus, array $over = []): array
    {
        $values = array_map(fn ($i) => "V$i", array_keys($variantSkus));
        return $over + ['mode' => 'new_variable', 'name' => $name, 'gst_percent' => 0, 'attributes' => [['name' => 'Size', 'values' => $values]],
            'variants' => array_map(fn ($sku, $i) => ['attributes' => ['Size' => "V$i"], 'sku' => $sku, 'qty' => 1, 'cost' => 1, 'selling_price' => 2], $variantSkus, array_keys($variantSkus))];
    }

    private function bill(array $items): array
    {
        return ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => $items];
    }

    private function import(array $rows): TestResponse
    {
        $header = ['type', 'name', 'sku', 'barcode', 'category', 'description', 'cost_price', 'selling_price', 'stock_qty', 'low_stock_threshold', 'status',
            'variant_attributes', 'variant_sku', 'variant_barcode', 'variant_cost', 'variant_price', 'variant_stock', 'variant_low_stock_threshold'];
        $csv = implode("\n", array_map(fn ($r) => implode(',', array_map(fn ($v) => '"' . str_replace('"', '""', $v) . '"', $r)), array_merge([$header], $rows))) . "\n";

        return $this->post(self::A . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)]);
    }

    private function hasLine(?array $errors, string $start): bool
    {
        return collect($errors ?? [])->contains(fn ($e) => str_starts_with($e, $start));
    }

    /** Make SkuService::generate() try the given candidates first (to force collisions). */
    private function fakeGenerator(array $candidates): void
    {
        $this->app->bind(SkuService::class, fn () => new class($candidates) extends SkuService {
            private int $n = 0;

            public function __construct(private array $candidates)
            {
            }

            protected function candidate(int $attempt): string
            {
                return $this->candidates[$this->n++] ?? parent::candidate($attempt);
            }
        });
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }
}
