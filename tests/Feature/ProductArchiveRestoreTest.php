<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P3 archive and restore (D4 / D5): Delete always archives - the product, its status, variants, stock, SKUs, images,
 * stock history and order / purchase links stay exactly as they are - and archived products leave the product lists
 * and pickers but stay visible where history needs them. Restore (products.delete) brings a product back exactly as
 * it was, keeping its status; it never collides with or changes another product.
 * Image files live on a fake public disk (no real file is touched).
 */
class ProductArchiveRestoreTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        Storage::fake('public');
    }

    // ------------------------------------------------------------------ helpers

    private function archive(Product $product): TestResponse
    {
        return $this->delete($this->s() . "/products/{$product->id}")
            ->assertRedirect()->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Product archived.'));
    }

    private function restore(Product $product): TestResponse
    {
        return $this->from($this->s() . '/products?status=archived')->post($this->s() . "/products/{$product->id}/restore");
    }

    private function adjust(Product $product, ?ProductVariant $variant, string $direction, int $qty): void
    {
        $this->post($this->s() . "/products/{$product->id}/adjust-stock", ['variant_id' => $variant?->id, 'direction' => $direction,
            'quantity' => $qty, 'reason' => $direction === 'increase' ? 'found_in_count' : 'damaged'])->assertSessionHasNoErrors();
    }

    /** Two original images (paths in products.images) with their thumbnails, on the fake public disk. */
    private function giveImages(Product $product): array
    {
        $dir = "products/{$product->store_id}/{$product->id}";
        $paths = ["$dir/main.jpg", "$dir/side.png"];
        foreach ($paths as $p) {
            Storage::disk('public')->put($p, 'image-bytes');
            Storage::disk('public')->put($dir . '/thumbs/' . pathinfo($p, PATHINFO_FILENAME) . '.webp', 'thumb-bytes');
        }
        Product::withTrashed()->whereKey($product->id)->update(['images' => json_encode($paths)]);

        return $paths;
    }

    /** Everything archive / restore must keep: the product row (but deleted_at / updated_at), variants, ledger, files. */
    private function snapshot(Product $product): array
    {
        $row = (array) DB::table('products')->where('id', $product->id)->first();
        unset($row['deleted_at'], $row['updated_at']);
        $files = collect(Storage::disk('public')->allFiles("products/{$product->store_id}/{$product->id}"))->sort()->values()->all();

        return [
            'product' => $row,
            'variants' => DB::table('product_variants')->where('product_id', $product->id)->orderBy('id')->get()->map(fn ($v) => (array) $v)->all(),
            'ledger' => StockMovement::where('product_id', $product->id)->orderBy('id')->get()->toArray(),
            'files' => $files,
        ];
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function userWith(array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Limited ' . $email, 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => 'employee', 'permissions' => $permissions]);

        return $user;
    }

    // ------------------------------------------------------------------ archive

    public function test_delete_archives_the_product_even_when_it_was_never_ordered_or_bought(): void
    {
        $this->archive($this->cap);

        $kept = Product::withTrashed()->find($this->cap->id);
        $this->assertNotNull($kept, 'the row is kept');
        $this->assertTrue($kept->trashed(), 'archived (deleted_at set)');
        $this->assertNull(Product::find($this->cap->id), 'left out of normal queries');
    }

    public function test_archiving_keeps_the_product_its_variants_stock_images_and_stock_history_exactly(): void
    {
        $this->adjust($this->shirt, null, 'decrease', 4);           // ledger rows to keep
        $this->adjust($this->saree, $this->red, 'increase', 3);
        $shirtImages = $this->giveImages($this->shirt);
        $this->giveImages($this->saree);
        $shirtBefore = $this->snapshot($this->shirt);
        $sareeBefore = $this->snapshot($this->saree);

        $this->archive($this->shirt);
        $this->archive($this->saree);

        $this->assertSame($shirtBefore, $this->snapshot($this->shirt), 'product row, stock, images list, ledger and files unchanged');
        $this->assertSame($sareeBefore, $this->snapshot($this->saree), 'variants with their stock unchanged');
        $this->assertSame([46, 'active'], [(int) Product::withTrashed()->find($this->shirt->id)->stock_qty, Product::withTrashed()->find($this->shirt->id)->status]);
        foreach ($shirtImages as $path) {
            Storage::disk('public')->assertExists($path);
            Storage::disk('public')->assertExists(str_replace(['main.jpg', 'side.png'], ['thumbs/main.webp', 'thumbs/side.webp'], $path));
        }
        $this->assertCount(1, StockMovement::where('product_id', $this->shirt->id)->get(), 'archiving writes no ledger row');
    }

    public function test_archived_products_leave_the_product_list_and_the_order_and_purchase_pickers(): void
    {
        $this->archive($this->shirt);
        $this->archive($this->saree);

        foreach (['', '?status=active', '?search=Shirt'] as $query) {
            $names = collect($this->props($this->get($this->s() . "/products$query")->assertOk())['products']['data'])->pluck('name')->all();
            $this->assertNotContains('Cotton Shirt', $names, "list $query");
            $this->assertNotContains('Silk Saree', $names, "list $query");
        }
        $this->get($this->s() . '/products/lookup?code=SHIRT')->assertOk()->assertJson(['found' => false]);
        $this->get($this->s() . '/products/lookup?code=SAREE-RED')->assertOk()->assertJson(['found' => false]);
        $found = collect($this->get($this->s() . '/purchases/product-search?q=Shirt')->assertOk()->json('products'))->pluck('id')->all();
        $this->assertNotContains($this->shirt->id, $found, 'purchase picker');
        $this->get($this->s() . '/products/lookup?code=CAP')->assertOk()->assertJson(['found' => true, 'product_id' => $this->cap->id]);
    }

    public function test_the_archived_view_lists_only_archived_products_newest_first_with_their_date(): void
    {
        $this->archive($this->cap);
        $this->travel(5)->minutes();
        $this->archive($this->saree);

        $data = $this->props($this->get($this->s() . '/products?status=archived')->assertOk())['products']['data'];
        $this->assertSame(['Silk Saree', 'Cap'], array_column($data, 'name'), 'only archived, most recently archived first');
        $this->assertNotEmpty($data[0]['deleted_at']);
        $this->assertSame('active', $data[1]['status'], 'the status they had is shown');

        $searched = $this->props($this->get($this->s() . '/products?status=archived&search=Cap')->assertOk())['products']['data'];
        $this->assertSame(['Cap'], array_column($searched, 'name'), 'search works in the archived view');
    }

    public function test_orders_and_purchases_that_used_an_archived_product_still_show_it(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 2)]);
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->cap, 3)]);
        $orderBefore = [DB::table('orders')->where('id', $order->id)->first(), DB::table('order_items')->where('order_id', $order->id)->get()->all()];
        $purchaseBefore = DB::table('purchase_items')->where('purchase_id', $purchase->id)->get()->all();

        $this->archive($this->shirt);
        $this->archive($this->cap);

        $this->assertEquals($orderBefore, [DB::table('orders')->where('id', $order->id)->first(), DB::table('order_items')->where('order_id', $order->id)->get()->all()]);
        $this->assertEquals($purchaseBefore, DB::table('purchase_items')->where('purchase_id', $purchase->id)->get()->all());
        $this->get($this->s() . "/orders/{$order->id}")->assertOk();

        $card = $this->props($this->get($this->s() . "/purchases/{$purchase->id}")->assertOk())['cards'][0];
        $this->assertSame([true, false, 'CAP', $this->cap->id], [$card['product_archived'], $card['product_deleted'], $card['product']['sku'], $card['product']['id']],
            'the bill shows "Archived product" with its details and link, not "deleted"');
        $edit = $this->props($this->get($this->s() . "/purchases/{$purchase->id}/edit")->assertOk())['cards'][0];
        $this->assertTrue($edit['product_archived']);
        $row = $this->props($this->get($this->s() . '/purchases')->assertOk())['purchases']['data'][0];
        $this->assertStringContainsString('(SKU: CAP)', $row['items_summary'], 'the bill list keeps the archived product\'s SKU');
    }

    public function test_an_archived_product_has_a_read_only_page_with_its_stock_history(): void
    {
        $this->adjust($this->cap, null, 'increase', 2);
        $this->archive($this->cap);

        $props = $this->props($this->get($this->s() . "/products/{$this->cap->id}")->assertOk());
        $this->assertTrue($props['archived']);
        $this->assertNotNull($props['product']['deleted_at']);
        $this->assertSame(1, $props['movements']['total'], 'the stock history is shown');

        $this->get($this->s() . "/products/{$this->cap->id}/edit")->assertNotFound();
        $this->put($this->s() . "/products/{$this->cap->id}", $this->productForm($this->cap))->assertNotFound();
        $this->post($this->s() . "/products/{$this->cap->id}/duplicate")->assertNotFound();
        $this->post($this->s() . "/products/{$this->cap->id}/adjust-stock", ['variant_id' => null, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertNotFound();
        $this->delete($this->s() . "/products/{$this->cap->id}")->assertNotFound();
        $this->assertSame(12, (int) Product::withTrashed()->find($this->cap->id)->stock_qty);
    }

    // ------------------------------------------------------------------ restore

    public function test_restoring_an_archived_active_product_brings_it_back_exactly_as_it_was(): void
    {
        $this->adjust($this->shirt, null, 'increase', 5);
        $this->giveImages($this->shirt);
        $before = $this->snapshot($this->shirt);
        $this->archive($this->shirt);

        $this->restore($this->shirt)->assertRedirect($this->s() . '/products?status=archived')
            ->assertSessionHas('success', '"Cotton Shirt" restored as active. Its stock, variants and stock history are unchanged.');

        $restored = Product::find($this->shirt->id);
        $this->assertNotNull($restored, 'back in normal queries');
        $this->assertSame('active', $restored->status);
        $this->assertSame($before, $this->snapshot($this->shirt), 'stock, images, files and ledger unchanged');
        $names = collect($this->props($this->get($this->s() . '/products')->assertOk())['products']['data'])->pluck('name')->all();
        $this->assertContains('Cotton Shirt', $names);
        $this->get($this->s() . '/products/lookup?code=SHIRT')->assertJson(['found' => true]);
    }

    public function test_restoring_an_archived_draft_product_keeps_it_a_draft(): void
    {
        $draft = $this->product(['name' => 'Draft Kurta', 'sku' => 'DRAFT-1', 'status' => 'draft', 'stock_qty' => 0]);
        $this->archive($draft);

        $this->restore($draft)->assertSessionHas('success', '"Draft Kurta" restored as a draft. Its stock, variants and stock history are unchanged.');

        $this->assertSame('draft', Product::find($draft->id)->status, 'never switched to active (D5)');
    }

    public function test_restore_keeps_variants_and_the_stock_changes_recorded_while_archived(): void
    {
        $order = $this->createOrder([$this->line($this->saree, 2, $this->blue)]);
        $before = $this->snapshot($this->saree);
        $this->archive($this->saree);

        $this->delete($this->s() . "/orders/{$order->id}")->assertRedirect(); // stock comes back to the archived product
        $this->assertSame(20, (int) $this->blue->fresh()->stock_qty);

        $this->restore($this->saree)->assertSessionHasNoErrors();

        $this->assertSame(count($before['variants']), ProductVariant::where('product_id', $this->saree->id)->count());
        $this->assertSame([['sale', -2, 18], ['sale_reversal', 2, 20]], $this->ledgerOf($this->blue), 'history includes the change made while archived');
        $this->assertChains($this->blue, 20);
        $this->assertSame([20, 20, 20], ProductVariant::where('product_id', $this->saree->id)->orderBy('id')->pluck('stock_qty')->map(fn ($q) => (int) $q)->all());
    }

    public function test_only_users_who_may_delete_products_can_restore(): void
    {
        $this->archive($this->cap);
        $editor = $this->userWith(['products.read', 'products.update', 'products.create'], 'editor@test.local');

        $this->actingAs($editor)->post($this->s() . "/products/{$this->cap->id}/restore")->assertForbidden();
        $this->assertTrue(Product::withTrashed()->find($this->cap->id)->trashed(), 'still archived');

        $deleter = $this->userWith(['products.read', 'products.delete'], 'deleter@test.local');
        $this->actingAs($deleter)->from($this->s() . '/products?status=archived')->post($this->s() . "/products/{$this->cap->id}/restore")
            ->assertSessionHas('success');
        $this->assertFalse(Product::withTrashed()->find($this->cap->id)->trashed());
    }

    public function test_another_stores_archived_product_cannot_be_seen_or_restored(): void
    {
        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $foreign = $this->product(['name' => 'Foreign', 'sku' => 'FOREIGN'], $other);
        $foreign->delete();

        $this->get($this->s() . "/products/{$foreign->id}")->assertNotFound();
        $this->post($this->s() . "/products/{$foreign->id}/restore")->assertNotFound();
        $this->assertTrue(Product::withTrashed()->find($foreign->id)->trashed());
    }

    public function test_restoring_a_product_that_is_not_archived_changes_nothing(): void
    {
        $before = (array) DB::table('products')->where('id', $this->cap->id)->first();

        $this->from($this->s() . "/products/{$this->cap->id}")->post($this->s() . "/products/{$this->cap->id}/restore")
            ->assertRedirect($this->s() . "/products/{$this->cap->id}")
            ->assertSessionHas('error', '"Cap" is not archived, so there is nothing to restore.');

        $this->assertSame($before, (array) DB::table('products')->where('id', $this->cap->id)->first());
    }

    public function test_a_product_deleted_permanently_meanwhile_is_reported_not_restored(): void
    {
        $temp = $this->product(['name' => 'Temp', 'sku' => 'TEMP-1', 'stock_qty' => 0]);
        $this->archive($temp);
        // Another session deletes it permanently right after this request found it (the row lock then finds nothing)
        $fired = false;
        Product::retrieved(function (Product $p) use ($temp, &$fired) {
            if (!$fired && $p->id === $temp->id) {
                $fired = true;
                DB::table('products')->where('id', $temp->id)->delete();
            }
        });

        $this->post($this->s() . "/products/{$temp->id}/restore")
            ->assertRedirect($this->s() . '/products?status=archived')
            ->assertSessionHas('error', '"Temp" no longer exists: it was deleted permanently.');
        $this->assertNull(Product::withTrashed()->find($temp->id));
        Product::flushEventListeners();
    }

    public function test_an_archived_products_skus_stay_reserved_so_a_restore_cannot_collide(): void
    {
        $this->archive($this->saree);

        $form = ['name' => 'New', 'sku' => 'saree', 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => '',
            'cost_price' => 10, 'tax_rate' => 0, 'selling_price' => 20, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];
        $this->post($this->s() . '/products', $form)->assertSessionHasErrors('sku');
        $this->post($this->s() . '/products', ['sku' => 'SAREE-RED'] + $form)->assertSessionHasErrors('sku');

        $this->restore($this->saree)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse(Product::withTrashed()->find($this->saree->id)->trashed());
    }

    public function test_restore_refuses_when_older_data_gives_another_product_one_of_its_skus(): void
    {
        $this->archive($this->saree);
        // Data written outside the app's SKU rules (e.g. before they existed): another product's own SKU equals one of
        // the archived product's variant SKUs, in another case (products and variants are separate tables, so only
        // the app's check - not a database index - keeps those apart).
        $other = $this->product(['name' => 'Plain Dupatta', 'sku' => 'saree-red']);
        $otherBefore = (array) DB::table('products')->where('id', $other->id)->first();

        $this->restore($this->saree)->assertSessionHasErrors(['restore' =>
            '"Silk Saree" was not restored: SKU "SAREE-RED" is now used by product "Plain Dupatta". Give that product another SKU first, then restore this one.']);

        $this->assertTrue(Product::withTrashed()->find($this->saree->id)->trashed(), 'stays archived');
        $this->assertSame($otherBefore, (array) DB::table('products')->where('id', $other->id)->first(), 'the other product is not touched');
    }
}
