<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Permissions;
use App\Support\ProductImageFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\ProductImageFixtures;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5: editing a product's images (decision 9). Saves without image fields leave `images` alone; edits send explicit
 * removals and an order, applied to the LOCKED row's current list; only paths that are on that list and inside the
 * product's own folder are ever removed, and only after the commit; new files are removed again when the save
 * fails; the 5-image limit is re-checked under the lock. Saves with files arrive as POST + _method=PUT.
 */
class ProductImageEditTest extends TestCase
{
    use StockLedgerFixtures;
    use ProductImageFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Product::flushEventListeners();
        $this->tearDownProductImageFixtures();
        parent::tearDown();
    }

    private function disk()
    {
        return Storage::disk('public');
    }

    /** The shirt fixture with $n images uploaded through the real create-time code path (via an edit). */
    private function shirtWithImages(int $n): array
    {
        $files = array_map(fn ($i) => $this->upload($this->jpeg(40 + $i, 30), "s$i.jpg"), range(1, $n));
        $this->saveImages($this->shirt, ['new_images' => $files])->assertSessionHasNoErrors();

        return $this->shirt->fresh()->images;
    }

    /** A save as the form sends it: POST + _method=PUT when there are files, PUT otherwise. */
    private function saveImages(Product $product, array $images, array $over = [])
    {
        $form = $this->productForm($product, $over) + $images;
        $uri = $this->s() . "/products/{$product->id}";

        return isset($images['new_images']) ? $this->post($uri, $form + ['_method' => 'PUT']) : $this->put($uri, $form);
    }

    private function saved(string ...$paths): array
    {
        return array_map(fn ($p) => "saved:$p", $paths);
    }

    private function assertFilesExist(array $paths, bool $exist = true): void
    {
        foreach ($paths as $path) {
            $exist ? $this->disk()->assertExists($path) : $this->disk()->assertMissing($path);
            $exist ? $this->disk()->assertExists(ProductImageFiles::thumbnail($path)) : $this->disk()->assertMissing(ProductImageFiles::thumbnail($path));
        }
    }

    // ------------------------------------------------------------------ preservation

    public function test_saving_the_form_without_image_fields_keeps_every_image(): void
    {
        $images = $this->shirtWithImages(3);

        $this->put($this->s() . "/products/{$this->shirt->id}", $this->productForm($this->shirt, ['name' => 'Renamed shirt']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed shirt', $this->shirt->fresh()->name);
        $this->assertSame($images, $this->shirt->fresh()->images);
        $this->assertFilesExist($images);
    }

    public function test_new_images_are_added_after_the_saved_ones_with_post_and_method_put(): void
    {
        $images = $this->shirtWithImages(2);

        $this->saveImages($this->shirt, ['new_images' => [$this->upload($this->png(), 'new.png')],
            'image_order' => [...$this->saved(...$images), 'new:0']])->assertSessionHasNoErrors()->assertRedirect();

        $now = $this->shirt->fresh()->images;
        $this->assertCount(3, $now);
        $this->assertSame($images, array_slice($now, 0, 2), 'saved images keep their place');
        $this->assertSame('png', pathinfo($now[2], PATHINFO_EXTENSION));
        $this->assertFilesExist($now);
    }

    // ------------------------------------------------------------------ removal, promotion, order

    public function test_an_explicitly_removed_image_and_its_thumbnail_are_deleted_after_the_commit(): void
    {
        [$a, $b, $c] = $this->shirtWithImages(3);

        $this->saveImages($this->shirt, ['removed_images' => [$b], 'image_order' => $this->saved($a, $c)])->assertSessionHasNoErrors();

        $this->assertSame([$a, $c], $this->shirt->fresh()->images);
        $this->assertFilesExist([$b], false);
        $this->assertFilesExist([$a, $c]);
    }

    public function test_removing_the_main_image_promotes_the_next_one(): void
    {
        [$a, $b, $c] = $this->shirtWithImages(3);

        $this->saveImages($this->shirt, ['removed_images' => [$a], 'image_order' => $this->saved($b, $c)])->assertSessionHasNoErrors();

        $this->assertSame([$b, $c], $this->shirt->fresh()->images, 'the next image is now the Main Image');
    }

    public function test_any_saved_or_new_image_can_become_the_main_image_and_images_can_be_reordered(): void
    {
        [$a, $b, $c] = $this->shirtWithImages(3);

        $this->saveImages($this->shirt, ['image_order' => $this->saved($c, $a, $b)])->assertSessionHasNoErrors();
        $this->assertSame([$c, $a, $b], $this->shirt->fresh()->images);

        $this->saveImages($this->shirt, ['new_images' => [$this->upload($this->webp(), 'n.webp')],
            'image_order' => ['new:0', ...$this->saved($c, $b, $a)]])->assertSessionHasNoErrors();
        $now = $this->shirt->fresh()->images;
        $this->assertSame('webp', pathinfo($now[0], PATHINFO_EXTENSION), 'a new upload chosen as Main Image is first');
        $this->assertSame([$c, $b, $a], array_slice($now, 1));
    }

    public function test_removing_every_image_leaves_an_empty_list(): void
    {
        $images = $this->shirtWithImages(2);

        $this->saveImages($this->shirt, ['removed_images' => $images, 'image_order' => []])->assertSessionHasNoErrors();

        $this->assertSame([], $this->shirt->fresh()->images);
        $this->assertFilesExist($images, false);
        $this->get($this->s() . "/products/{$this->shirt->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('gallery', []));
    }

    // ------------------------------------------------------------------ never trust client paths

    public function test_removals_of_paths_that_are_not_this_products_images_are_ignored(): void
    {
        $images = $this->shirtWithImages(2);
        $otherProduct = ProductImageFiles::folder($this->store->id, $this->cap->id) . '/cap.jpg';
        $otherStore = ProductImageFiles::folder($this->store->id + 1, $this->shirt->id) . '/x.jpg';
        $this->disk()->put($otherProduct, 'cap image');
        $this->disk()->put($otherStore, 'other store');
        $this->disk()->put('keep.txt', 'disk root file');

        $this->saveImages($this->shirt, ['removed_images' => [$otherProduct, $otherStore, '../keep.txt', '/etc/passwd', 'keep.txt', 'C:\\Windows\\win.ini'],
            'image_order' => [...$this->saved(...$images), "saved:$otherProduct", 'saved:../keep.txt', 'new:7']])->assertSessionHasNoErrors();

        $this->assertSame($images, $this->shirt->fresh()->images, 'foreign paths are neither removed nor added');
        $this->assertSame('cap image', $this->disk()->get($otherProduct));
        $this->assertSame('other store', $this->disk()->get($otherStore));
        $this->assertSame('disk root file', $this->disk()->get('keep.txt'));
        $this->assertFilesExist($images);
    }

    public function test_a_stale_form_never_deletes_an_image_someone_else_added_meanwhile(): void
    {
        [$a, $b] = $this->shirtWithImages(2);
        $form = $this->productForm($this->shirt); // user 1 opens the form: images a, b
        // meanwhile user 2 adds image c
        $this->saveImages($this->shirt, ['new_images' => [$this->upload($this->png(), 'c.png')]])->assertSessionHasNoErrors();
        $c = $this->shirt->fresh()->images[2];

        // user 1 saves: removes b, orders what they saw - they never knew about c
        $this->put($this->s() . "/products/{$this->shirt->id}", $form + ['removed_images' => [$b], 'image_order' => $this->saved($a)])
            ->assertSessionHasNoErrors();

        $this->assertSame([$a, $c], $this->shirt->fresh()->images);
        $this->assertFilesExist([$a, $c]);
        $this->assertFilesExist([$b], false);
    }

    // ------------------------------------------------------------------ the five-image limit

    public function test_more_than_five_images_in_total_are_refused_and_the_new_files_removed(): void
    {
        $images = $this->shirtWithImages(4);

        $this->saveImages($this->shirt, ['new_images' => [$this->upload($this->jpeg(), 'n1.jpg'), $this->upload($this->png(), 'n2.png')]])
            ->assertSessionHasErrors(['new_images' => 'A product can have at most 5 images. It has 4 now, so at most 1 more can be added.']);

        $this->assertSame($images, $this->shirt->fresh()->images);
        $this->assertCount(8, $this->disk()->allFiles(), 'only the 4 originals and their thumbnails');

        // removing one in the same save makes room
        $this->saveImages($this->shirt, ['removed_images' => [$images[0]],
            'new_images' => [$this->upload($this->jpeg(), 'n1.jpg'), $this->upload($this->png(), 'n2.png')]])->assertSessionHasNoErrors();
        $this->assertCount(5, $this->shirt->fresh()->images);
    }

    public function test_the_limit_is_rechecked_on_the_locked_row_when_images_were_added_meanwhile(): void
    {
        $images = $this->shirtWithImages(3);
        $concurrent = ProductImageFiles::folder($this->store->id, $this->shirt->id) . '/concurrent.jpg';
        $this->disk()->put($concurrent, $this->jpeg());
        // The early check sees 3 + 2 = 5 (allowed). Right before the row is locked, another save adds a 4th image.
        $injected = false;
        DB::listen(function ($query) use (&$injected, $images, $concurrent) {
            if (!$injected && DB::transactionLevel() > 0 && str_contains($query->sql, 'from "store_locks"')) { // Store Lock A2: the catalog lock
                $injected = true;
                DB::table('products')->where('id', $this->shirt->id)->update(['images' => json_encode([...$images, $concurrent])]);
            }
        });

        $this->saveImages($this->shirt, ['new_images' => [$this->upload($this->jpeg(), 'n1.jpg'), $this->upload($this->png(), 'n2.png')]])
            ->assertSessionHasErrors(['new_images' => 'A product can have at most 5 images. It has 4 now, so at most 1 more can be added.']);

        $this->assertTrue($injected);
        $this->assertSame($images, $this->shirt->fresh()->images, 'the refused save rolled back (with the simulated change)');
        $this->assertFilesExist($images);
        $this->disk()->assertExists($concurrent);
        $this->assertCount(7, $this->disk()->allFiles(), 'no new file from the refused save is left');
    }

    // ------------------------------------------------------------------ failures

    public function test_a_failed_save_removes_its_new_files_and_keeps_every_existing_one(): void
    {
        [$a, $b] = $this->shirtWithImages(2);

        // SKU taken by another product: refused inside the transaction, after the new file was written
        $this->saveImages($this->shirt, ['removed_images' => [$b], 'new_images' => [$this->upload($this->png(), 'n.png')]], ['sku' => 'CAP'])
            ->assertSessionHasErrors('sku');

        $this->assertSame([$a, $b], $this->shirt->fresh()->images);
        $this->assertFilesExist([$a, $b], true);
        $this->assertCount(4, $this->disk()->allFiles(), 'the new file is gone; the "removed" image was not deleted');
    }

    public function test_a_database_failure_after_the_files_were_written_removes_only_the_new_files(): void
    {
        Log::spy();
        [$a, $b] = $this->shirtWithImages(2);
        Product::updating(function (Product $p) {
            if ($p->isDirty('images')) {
                throw new RuntimeException('simulated database failure');
            }
        });

        $this->saveImages($this->shirt, ['removed_images' => [$a], 'new_images' => [$this->upload($this->jpeg(), 'n.jpg')]])->assertStatus(500);

        Product::flushEventListeners();
        $this->assertSame([$a, $b], $this->shirt->fresh()->images);
        $this->assertFilesExist([$a, $b]);
        $this->assertCount(4, $this->disk()->allFiles());
    }

    public function test_a_failure_at_the_very_end_of_the_save_never_deletes_the_removed_files(): void
    {
        Log::spy();
        [$a, $b] = $this->shirtWithImages(2);
        // the save's LAST step (marking the restock after a stock increase) fails - after the new image list was written
        Product::updating(function (Product $p) {
            if ($p->isDirty('last_restocked_at')) {
                throw new RuntimeException('simulated database failure');
            }
        });

        $this->saveImages($this->shirt, ['removed_images' => [$b], 'image_order' => $this->saved($a)],
            ['stock_qty' => (int) $this->shirt->fresh()->stock_qty + 2])->assertStatus(500);

        Product::flushEventListeners();
        $this->assertSame([$a, $b], $this->shirt->fresh()->images);
        $this->assertFilesExist([$a, $b]);
    }

    public function test_an_invalid_file_in_the_batch_stores_nothing(): void
    {
        $images = $this->shirtWithImages(1);

        $this->saveImages($this->shirt, ['new_images' => [$this->upload($this->jpeg(), 'ok.jpg'), $this->upload($this->gif(), 'x.gif')]])
            ->assertSessionHasErrors('new_images.1');

        $this->assertSame($images, $this->shirt->fresh()->images);
        $this->assertCount(2, $this->disk()->allFiles());
    }

    // ------------------------------------------------------------------ permissions, isolation, archive

    public function test_users_without_products_update_and_other_stores_cannot_change_images(): void
    {
        $images = $this->shirtWithImages(1);
        $other = $this->product(['name' => 'Elsewhere', 'sku' => 'ELSE'], \App\Models\Store::create([
            'organization_id' => $this->store->organization_id, 'name' => 'Second', 'slug' => 'second-store', 'status' => 'active']));

        $this->actingAs($this->storeMember('employee', Permissions::defaultsFor('sales'), 'sales@test.local'));
        $this->saveImages($this->shirt, ['removed_images' => $images])->assertForbidden();

        $this->actingAs($this->owner);
        $this->post($this->s() . "/products/{$other->id}", $this->productForm($other) + ['_method' => 'PUT',
            'new_images' => [$this->upload($this->jpeg(), 'x.jpg')]])->assertNotFound();

        $this->assertSame($images, $this->shirt->fresh()->images);
        $this->assertNull($other->fresh()->images);
        $this->assertCount(2, $this->disk()->allFiles());
    }

    public function test_an_archived_product_cannot_be_edited_so_its_images_stay(): void
    {
        $images = $this->shirtWithImages(2);
        $this->delete($this->s() . "/products/{$this->shirt->id}")->assertSessionHasNoErrors();

        $this->saveImages($this->shirt, ['removed_images' => $images])->assertNotFound();

        $this->assertSame($images, Product::withTrashed()->find($this->shirt->id)->images);
        $this->assertFilesExist($images);
    }

    // ------------------------------------------------------------------ multipart vs JSON

    private function snapshot(Product $product): array
    {
        $product = $product->fresh('variants');
        $fields = ['name', 'barcode', 'type', 'description', 'cost_price', 'tax_rate', 'selling_price', 'stock_qty', 'low_stock_threshold', 'status'];

        return [
            'product' => array_intersect_key($product->getAttributes(), array_flip($fields)),
            'variants' => $product->variants->sortBy('id')->values()->map(fn ($v) => [
                'attributes' => $v->attributes, 'barcode' => $v->barcode, 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold, 'is_default' => (bool) $v->is_default,
            ])->all(),
            'ledger' => StockMovement::where('product_id', $product->id)->orderBy('id')->get(['type', 'quantity_change', 'balance_after'])
                ->map(fn ($m) => [$m->type, $m->quantity_change, $m->balance_after])->all(),
        ];
    }

    public function test_an_edit_sent_as_multipart_with_images_saves_the_same_as_a_json_edit(): void
    {
        // twins: identical products, edited with identical data - one as JSON, one as the multipart the form sends with files
        $twin = function (string $sku, bool $variable) {
            $p = $this->product(['name' => 'Twin', 'sku' => $sku, 'stock_qty' => $variable ? 0 : 6, 'type' => $variable ? 'variable' : 'simple',
                'selling_price' => $variable ? null : 99.5, 'low_stock_threshold' => $variable ? null : 4, 'barcode' => 'BC-' . $sku]);
            if ($variable) {
                $this->variant($p, "$sku-R", ['Color' => 'Red'], 5);
                $this->variant($p, "$sku-B", ['Color' => 'Blue'], 3)->update(['is_default' => true]);
            }

            return $p;
        };
        $edit = function (Product $p) {
            $form = $this->productForm($p, ['name' => 'Twin edited', 'barcode' => null, 'description' => null, 'cost_price' => 11.25,
                'low_stock_threshold' => null, 'stock_qty' => $p->type === 'simple' ? 9 : null]);
            foreach ($form['variants'] as $i => $v) {
                $form['variants'][$i] = ['is_default' => $i === 0, 'low_stock_threshold' => null, 'barcode' => '', 'cost_price' => null,
                    'stock_qty' => $v['stock_qty'] + 2, 'price' => 280 + $i] + $v;
            }

            return $form;
        };

        foreach (['simple' => false, 'variable' => true] as $label => $variable) {
            $json = $twin("J$label", $variable);
            $multi = $twin("M$label", $variable);

            $this->json('PUT', $this->s() . "/products/{$json->id}", $edit($json))->assertRedirect();
            $this->call('POST', $this->s() . "/products/{$multi->id}", $this->inertiaMultipart($edit($multi) + ['_method' => 'PUT']), [],
                ['new_images' => [$this->upload($this->jpeg(), 'a.jpg')]])->assertSessionHasNoErrors()->assertRedirect();

            $this->assertSame($this->snapshot($json), $this->snapshot($multi), "$label: identical result either way");
            $this->assertNull($json->fresh()->images);
            $this->assertCount(1, $multi->fresh()->images);
        }
    }
}
