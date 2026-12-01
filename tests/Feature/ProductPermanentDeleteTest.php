<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P3 permanent delete (D4 / D9 / C4): a separate action, needing products.delete, only for an ARCHIVED product with no
 * stock on the product or any variant and no order or purchase lines. Every check reads fresh, locked rows; a refusal
 * changes nothing. A success removes the product, its variants and its ledger rows (and nothing else), and its image
 * files - but only after the transaction has committed.
 * Includes the two assertions moved here from ProductSafeDeletionTest (Q5 / §7.2). Image files live on a fake public
 * disk (no real file is touched). Real concurrency is covered on MySQL (lock-test scenarios L5-e, L8, L9).
 */
class ProductPermanentDeleteTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        Storage::fake('public');
    }

    // ------------------------------------------------------------------ helpers

    private function archive(Product $product): void
    {
        $this->delete($this->s() . "/products/{$product->id}")->assertRedirect()->assertSessionHas('success');
        $this->assertTrue(Product::withTrashed()->find($product->id)->trashed());
    }

    private function deletePermanently(Product $product): TestResponse
    {
        return $this->from($this->s() . "/products/{$product->id}")->delete($this->s() . "/products/{$product->id}/permanent");
    }

    private function adjust(Product $product, ?ProductVariant $variant, string $direction, int $qty): void
    {
        $this->post($this->s() . "/products/{$product->id}/adjust-stock", ['variant_id' => $variant?->id, 'direction' => $direction,
            'quantity' => $qty, 'reason' => $direction === 'increase' ? 'found_in_count' : 'damaged'])->assertSessionHasNoErrors();
    }

    /** A product created through the real form, so its stock has a full ledger (initial_stock first). */
    private function createViaForm(array $over): Product
    {
        $before = (int) Product::withTrashed()->max('id');
        $this->post($this->s() . '/products', $over + ['name' => 'Temp Kurta', 'sku' => 'TEMP-K', 'barcode' => '', 'type' => 'simple', 'category_id' => null,
            'description' => '', 'cost_price' => 10, 'tax_rate' => 0, 'selling_price' => 20, 'stock_qty' => 0, 'low_stock_threshold' => 5,
            'status' => 'active', 'variants' => []])->assertSessionHasNoErrors();

        return Product::where('id', '>', $before)->sole();
    }

    /** Originals + thumbnails + a leftover file, all inside the product's own folder; returns every path. */
    private function giveImages(Product $product): array
    {
        $dir = "products/{$product->store_id}/{$product->id}";
        $originals = ["$dir/main.jpg", "$dir/back.webp"];
        $files = [...$originals, "$dir/thumbs/main.webp", "$dir/thumbs/back.webp", "$dir/leftover.tmp"];
        foreach ($files as $f) {
            Storage::disk('public')->put($f, 'bytes');
        }
        Product::withTrashed()->whereKey($product->id)->update(['images' => json_encode($originals)]);

        return $files;
    }

    /** Everything a refused delete must leave exactly as it was. */
    private function snapshot(Product $product): array
    {
        return [
            'product' => (array) DB::table('products')->where('id', $product->id)->first(),
            'variants' => DB::table('product_variants')->where('product_id', $product->id)->orderBy('id')->get()->map(fn ($v) => (array) $v)->all(),
            'ledger' => DB::table('stock_movements')->where('product_id', $product->id)->orderBy('id')->get()->map(fn ($m) => (array) $m)->all(),
            'files' => collect(Storage::disk('public')->allFiles("products/{$product->store_id}/{$product->id}"))->sort()->values()->all(),
        ];
    }

    private function userWith(array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Limited ' . $email, 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => 'employee', 'permissions' => $permissions]);

        return $user;
    }

    private function refusal(TestResponse $response, string $message): void
    {
        $response->assertRedirect()->assertSessionHasErrors(['permanent_delete' => $message]);
    }

    // ------------------------------------------------------------------ successful deletes (D9)

    public function test_an_archived_product_without_stock_or_history_is_deleted_with_its_ledger_rows_and_files(): void
    {
        $temp = $this->createViaForm(['stock_qty' => 5]);
        $this->adjust($temp, null, 'decrease', 5);
        $this->assertSame([['initial_stock', 5, 5], ['manual_decrease', -5, 0]], $this->ledgerOf($temp));
        $files = $this->giveImages($temp);
        $this->adjust($this->shirt, null, 'increase', 1);
        $otherLedger = DB::table('stock_movements')->where('product_id', '!=', $temp->id)->orderBy('id')->get()->all();
        $this->archive($temp);

        $this->deletePermanently($temp)->assertRedirect($this->s() . '/products?status=archived')
            ->assertSessionHas('success', '"Temp Kurta" was deleted permanently, with its stock history.');

        $this->assertNull(Product::withTrashed()->find($temp->id), 'the row is gone');
        $this->assertSame(0, StockMovement::where('product_id', $temp->id)->count(), 'its ledger rows are gone (D9)');
        $this->assertEquals($otherLedger, DB::table('stock_movements')->orderBy('id')->get()->all(), 'no other ledger row changed');
        foreach ($files as $f) {
            Storage::disk('public')->assertMissing($f);
        }
        $this->assertFalse(Storage::disk('public')->directoryExists("products/{$temp->store_id}/{$temp->id}"), 'its folder is gone');
    }

    public function test_a_variable_product_goes_with_all_its_variants_once_every_variant_is_at_zero(): void
    {
        $temp = $this->createViaForm(['name' => 'Temp Lehenga', 'sku' => 'TEMP-L', 'type' => 'variable', 'selling_price' => null, 'variants' => [
            ['sku' => 'TEMP-L-R', 'barcode' => '', 'price' => 50, 'cost_price' => 20, 'stock_qty' => 2, 'low_stock_threshold' => 5, 'is_default' => true, 'attributes' => [['key' => 'Color', 'value' => 'Rose']]],
            ['sku' => 'TEMP-L-G', 'barcode' => '', 'price' => 50, 'cost_price' => 20, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'is_default' => false, 'attributes' => [['key' => 'Color', 'value' => 'Grey']]],
        ]]);
        $rose = ProductVariant::where('sku', 'TEMP-L-R')->sole();
        $this->adjust($temp, $rose, 'decrease', 2);
        $this->archive($temp);

        $this->deletePermanently($temp)->assertSessionHas('success', '"Temp Lehenga" was deleted permanently, with its 2 variants and its stock history.');

        $this->assertNull(Product::withTrashed()->find($temp->id));
        $this->assertSame(0, ProductVariant::where('product_id', $temp->id)->count(), 'variants removed with it (FK cascade)');
        $this->assertSame(0, StockMovement::where('product_id', $temp->id)->count());
    }

    /** Moved from ProductSafeDeletionTest (was: an unused product is permanently deleted by Delete). */
    public function test_a_product_never_used_in_an_order_or_purchase_can_be_removed_completely(): void
    {
        $unused = $this->product(['name' => 'Unused Cap', 'sku' => 'CAP-1', 'cost_price' => 10, 'selling_price' => 20.5]);
        $this->archive($unused);

        $this->deletePermanently($unused)->assertRedirect()->assertSessionHas('success');

        $this->assertNull(Product::withTrashed()->find($unused->id), 'row removed, not archived');
    }

    /** Moved from ProductSafeDeletionTest (was: an unused variable product is permanently deleted with its variants). */
    public function test_an_unused_variable_product_can_be_removed_with_its_variants(): void
    {
        $variable = $this->product(['name' => 'Plain Saree', 'sku' => 'PLAIN', 'type' => 'variable', 'selling_price' => null]);
        $this->variant($variable, 'PLAIN-RED', ['Color' => 'Red'], 0);
        $this->variant($variable, 'PLAIN-BLUE', ['Color' => 'Blue'], 0);
        $this->archive($variable);

        $this->deletePermanently($variable)->assertRedirect();

        $this->assertNull(Product::withTrashed()->find($variable->id));
        $this->assertSame(0, ProductVariant::where('product_id', $variable->id)->count());
    }

    // ------------------------------------------------------------------ refusals (C4 and its safeguards)

    public function test_only_archived_products_can_be_deleted_permanently(): void
    {
        $active = $this->product(['name' => 'Active Stole', 'sku' => 'STOLE', 'stock_qty' => 0]);
        $before = $this->snapshot($active);

        $this->refusal($this->deletePermanently($active), 'Only archived products can be deleted permanently. Archive "Active Stole" first.');

        $this->assertSame($before, $this->snapshot($active));
    }

    public function test_it_is_refused_while_the_product_has_stock_and_nothing_changes(): void
    {
        $this->adjust($this->shirt, null, 'decrease', 3);
        $this->giveImages($this->shirt);
        $this->archive($this->shirt);
        $before = $this->snapshot($this->shirt);

        $this->refusal($this->deletePermanently($this->shirt),
            '"Cotton Shirt" can\'t be deleted permanently: it still has stock (47). Bring the stock to 0 first: restore it, adjust the stock to 0, then archive it again.');

        $this->assertSame($before, $this->snapshot($this->shirt), 'product, stock, ledger rows and files untouched');
    }

    public function test_negative_stock_counts_as_stock(): void
    {
        $owed = $this->product(['name' => 'Oversold Belt', 'sku' => 'BELT', 'stock_qty' => -3]);
        $this->archive($owed);

        $this->refusal($this->deletePermanently($owed), '"Oversold Belt" can\'t be deleted permanently: it still has stock (-3). Bring the stock to 0 first: restore it, adjust the stock to 0, then archive it again.');

        $this->assertSame(-3, (int) Product::withTrashed()->find($owed->id)->stock_qty);
    }

    public function test_it_is_refused_when_any_variant_has_stock(): void
    {
        $this->adjust($this->saree, $this->blue, 'decrease', 20);
        $this->adjust($this->saree, $this->green, 'decrease', 20);
        $this->archive($this->saree);
        $before = $this->snapshot($this->saree);

        $this->refusal($this->deletePermanently($this->saree),
            '"Silk Saree" can\'t be deleted permanently: its variants still have stock (Color: Red, Size: M = 20). Bring the stock to 0 first: restore it, adjust the stock to 0, then archive it again.');

        $this->assertSame($before, $this->snapshot($this->saree), 'all three variants and the ledger untouched');
    }

    public function test_a_product_used_in_any_order_stays_archived_and_the_orders_stay_complete(): void
    {
        $cancelled = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'cancelled']);
        $draft = $this->createOrder([$this->line($this->cap, 2)], ['status' => 'draft']);
        $this->adjust($this->cap, null, 'decrease', 10);
        $this->archive($this->cap);
        $orders = DB::table('order_items')->whereIn('order_id', [$cancelled->id, $draft->id])->orderBy('id')->get()->all();
        $before = $this->snapshot($this->cap);

        $this->refusal($this->deletePermanently($this->cap),
            '"Cap" can\'t be deleted permanently: it appears in 2 orders. A product used in orders or purchases stays archived, so those records stay complete.');

        $this->assertEquals($orders, DB::table('order_items')->whereIn('order_id', [$cancelled->id, $draft->id])->orderBy('id')->get()->all(), 'order lines kept (no cascade)');
        $this->assertSame($before, $this->snapshot($this->cap));
    }

    public function test_a_product_on_a_purchase_bill_stays_archived_and_the_bill_stays_complete(): void
    {
        $bought = $this->product(['name' => 'Bought Scarf', 'sku' => 'SCARF', 'stock_qty' => 0]);
        $purchase = $this->createPurchase([$this->existingSimpleCard($bought, 2)]);
        $this->adjust($bought, null, 'decrease', 2);
        $this->archive($bought);
        $lines = DB::table('purchase_items')->where('purchase_id', $purchase->id)->get()->all();

        $this->refusal($this->deletePermanently($bought),
            '"Bought Scarf" can\'t be deleted permanently: it appears on 1 purchase bill. A product used in orders or purchases stays archived, so those records stay complete.');

        $this->assertEquals($lines, DB::table('purchase_items')->where('purchase_id', $purchase->id)->get()->all());
        $this->assertNotNull(Product::withTrashed()->find($bought->id));
    }

    public function test_every_reason_is_named_together(): void
    {
        $this->createOrder([$this->line($this->shirt, 1)], ['status' => 'cancelled']);
        $this->archive($this->shirt);

        $this->refusal($this->deletePermanently($this->shirt),
            '"Cotton Shirt" can\'t be deleted permanently: it still has stock (50); it appears in 1 order. A product used in orders or purchases stays archived, so those records stay complete.');
    }

    // ------------------------------------------------------------------ what a successful delete leaves alone

    public function test_only_the_products_own_rows_go_and_other_records_keep_their_references_and_snapshots(): void
    {
        $temp = $this->product(['name' => 'Temp Dupatta', 'sku' => 'TEMP-D', 'stock_qty' => 2]);
        // Orders audit M4: a deleted order keeps its lines, so a product in one can't be deleted permanently (covered in
        // OrderSoftDeleteTest) - the deleted order here has only the other product, and Temp's history comes from adjustments
        $gone = $this->createOrder([$this->line($this->shirt, 1)]);
        $kept = $this->createOrder([$this->line($this->shirt, 1)]);
        $bill = $this->createPurchase([$this->existingSimpleCard($this->shirt, 3)]);
        $goneNumber = $gone->order_number;
        $this->delete($this->s() . "/orders/{$gone->id}")->assertRedirect(); // order_id of its ledger rows -> NULL, label kept (C8)
        $this->adjust($temp, null, 'increase', 1);
        $this->adjust($temp, null, 'decrease', 3);
        $this->archive($temp);

        $shirtLedger = DB::table('stock_movements')->where('product_id', $this->shirt->id)->orderBy('id')->get()->all();
        $this->assertSame([[null, $goneNumber], [null, $goneNumber]],
            collect($shirtLedger)->where('reference_label', $goneNumber)->map(fn ($m) => [$m->order_id, $m->reference_label])->values()->all(),
            'precondition: the deleted order\'s rows kept their label with order_id NULL');
        $keptOrder = [DB::table('orders')->where('id', $kept->id)->first(), DB::table('order_items')->where('order_id', $kept->id)->get()->all()];
        $keptBill = [DB::table('purchases')->where('id', $bill->id)->first(), DB::table('purchase_items')->where('purchase_id', $bill->id)->get()->all()];
        $this->assertSame(2, StockMovement::where('product_id', $temp->id)->count(), 'the increase and the decrease');

        $this->deletePermanently($temp)->assertSessionHas('success');

        $this->assertSame(0, StockMovement::where('product_id', $temp->id)->count(), 'all its ledger rows went');
        $this->assertEquals($shirtLedger, DB::table('stock_movements')->where('product_id', $this->shirt->id)->orderBy('id')->get()->all(),
            'another product\'s rows - also those whose order was deleted - keep their references and labels');
        $this->assertEquals($keptOrder, [DB::table('orders')->where('id', $kept->id)->first(), DB::table('order_items')->where('order_id', $kept->id)->get()->all()]);
        $this->assertEquals($keptBill, [DB::table('purchases')->where('id', $bill->id)->first(), DB::table('purchase_items')->where('purchase_id', $bill->id)->get()->all()]);
        $this->assertChains($this->shirt, 50);
    }

    // ------------------------------------------------------------------ files: only after commit, only its own

    public function test_image_files_are_removed_only_after_the_database_delete_has_committed(): void
    {
        $temp = $this->product(['name' => 'Temp Shawl', 'sku' => 'TEMP-S', 'stock_qty' => 0]);
        $files = $this->giveImages($temp);
        $this->archive($temp);
        $seen = null;
        Product::forceDeleted(function (Product $p) use ($temp, $files, &$seen) {
            if ($p->id === $temp->id) { // runs inside the transaction, right after the DELETE statement
                $seen = ['in_transaction' => DB::transactionLevel() > 0, 'files_still_there' => collect($files)->every(fn ($f) => Storage::disk('public')->exists($f))];
            }
        });

        $this->deletePermanently($temp)->assertSessionHas('success');

        $this->assertSame(['in_transaction' => true, 'files_still_there' => true], $seen, 'nothing was removed before the commit');
        foreach ($files as $f) {
            Storage::disk('public')->assertMissing($f);
        }
        Product::flushEventListeners();
    }

    public function test_a_database_failure_after_the_deletes_rolls_everything_back_and_removes_no_file(): void
    {
        $temp = $this->createViaForm(['stock_qty' => 4]);
        $this->adjust($temp, null, 'decrease', 4);
        $files = $this->giveImages($temp);
        $this->archive($temp);
        $before = $this->snapshot($temp);
        // The failure comes after the ledger rows and the product row were deleted, just before the commit
        Product::forceDeleted(fn (Product $p) => $p->id === $temp->id ? throw new RuntimeException('simulated database failure') : null);

        $this->deletePermanently($temp)->assertStatus(500);

        Product::flushEventListeners();
        $this->assertSame($before, $this->snapshot($temp), 'product, ledger rows and files exactly as before');
        foreach ($files as $f) {
            Storage::disk('public')->assertExists($f);
        }
        $this->assertTrue(Product::withTrashed()->find($temp->id)->trashed(), 'still archived');
    }

    public function test_files_of_other_products_and_stores_are_never_touched(): void
    {
        $temp = $this->product(['name' => 'Temp Belt', 'sku' => 'TEMP-B', 'stock_qty' => 0]);
        $own = "products/{$temp->store_id}/{$temp->id}/own.jpg";
        $neighbour = "products/{$this->store->id}/{$this->shirt->id}/shirt.jpg";
        $otherStore = 'products/999/' . $temp->id . '/foreign.jpg';
        $sneaky = "products/{$temp->store_id}/{$temp->id}/../{$this->shirt->id}/sneaky.jpg";
        foreach ([$own, $neighbour, $otherStore, "products/{$this->store->id}/{$this->shirt->id}/sneaky.jpg", "products/{$this->store->id}/{$this->shirt->id}/thumbs/shirt.webp"] as $f) {
            Storage::disk('public')->put($f, 'bytes');
        }
        Product::whereKey($temp->id)->update(['images' => json_encode([$own, $neighbour, $otherStore, $sneaky, '/etc/passwd'])]);
        $this->archive($temp);

        $this->deletePermanently($temp)->assertSessionHas('success');

        Storage::disk('public')->assertMissing($own);
        foreach ([$neighbour, $otherStore, "products/{$this->store->id}/{$this->shirt->id}/sneaky.jpg", "products/{$this->store->id}/{$this->shirt->id}/thumbs/shirt.webp"] as $f) {
            Storage::disk('public')->assertExists($f);
        }
    }

    // ------------------------------------------------------------------ permissions and store isolation

    public function test_only_users_who_may_delete_products_can_delete_permanently(): void
    {
        $temp = $this->product(['name' => 'Temp Pouch', 'sku' => 'TEMP-P', 'stock_qty' => 0]);
        $this->archive($temp);
        $editor = $this->userWith(['products.read', 'products.update', 'products.create'], 'editor@test.local');

        $this->actingAs($editor)->delete($this->s() . "/products/{$temp->id}/permanent")->assertForbidden();
        $this->assertNotNull(Product::withTrashed()->find($temp->id));

        $other = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $foreign = $this->product(['name' => 'Foreign', 'sku' => 'FOREIGN'], $other);
        $foreign->delete();
        $this->actingAs($this->owner)->delete($this->s() . "/products/{$foreign->id}/permanent")->assertNotFound();
        $this->assertNotNull(Product::withTrashed()->find($foreign->id));
    }

    // ------------------------------------------------------------------ stale pages and repeated requests

    public function test_a_page_showing_zero_stock_cannot_bypass_the_stock_check(): void
    {
        $temp = $this->product(['name' => 'Temp Clutch', 'sku' => 'TEMP-C', 'stock_qty' => 0]);
        $this->archive($temp);
        $page = json_decode(json_encode($this->get($this->s() . "/products/{$temp->id}")->assertOk()->viewData('page')), true)['props'];
        $this->assertSame(0, $page['product']['stock_qty'], 'the page shows 0');
        Product::withTrashed()->whereKey($temp->id)->update(['stock_qty' => 4]); // stock written by another session meanwhile

        $this->refusal($this->deletePermanently($temp), '"Temp Clutch" can\'t be deleted permanently: it still has stock (4). Bring the stock to 0 first: restore it, adjust the stock to 0, then archive it again.');

        $this->assertNotNull(Product::withTrashed()->find($temp->id), 'the server re-read the stock and refused');
    }

    public function test_a_second_request_for_the_same_product_deletes_nothing_more(): void
    {
        $temp = $this->product(['name' => 'Temp Wallet', 'sku' => 'TEMP-W', 'stock_qty' => 0]);
        $this->archive($temp);
        // A second request that found the product just before another one deleted it: its row lock then finds nothing
        $fired = false;
        Product::retrieved(function (Product $p) use ($temp, &$fired) {
            if (!$fired && $p->id === $temp->id) {
                $fired = true;
                DB::table('products')->where('id', $temp->id)->delete();
            }
        });

        $this->deletePermanently($temp)->assertRedirect($this->s() . '/products?status=archived')
            ->assertSessionHas('error', '"Temp Wallet" was already deleted permanently.');
        Product::flushEventListeners();

        $this->delete($this->s() . "/products/{$temp->id}/permanent")->assertNotFound(); // and a later one finds no product at all
    }
}
