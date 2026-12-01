<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Store;
use App\Support\ProductImageFiles;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\ProductImageFixtures;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5 with the accepted P3 lifecycle, using real stored images: archive and restore keep originals and thumbnails;
 * duplicate copies no image; permanent delete removes the product's originals, thumbnails and folder - only after
 * its commit, through P3's ProductImageFiles - and never another product's or store's files.
 */
class ProductImageLifecycleTest extends TestCase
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

    /** A product created through the real form with $n images (stock 0, so it can be deleted permanently). */
    private function pictured(int $n, string $sku): Product
    {
        $files = array_map(fn ($i) => $this->upload($this->png(30 + $i, 30), "i$i.png"), range(1, $n));
        $this->post($this->s() . '/products', $this->newProductForm(['sku' => $sku]) + ['new_images' => $files])->assertSessionHasNoErrors();

        return Product::where('sku', $sku)->sole();
    }

    /** Every original and thumbnail of these paths. */
    private function filesOf(array $paths): array
    {
        return collect($paths)->flatMap(fn ($p) => [$p, ProductImageFiles::thumbnail($p)])->all();
    }

    public function test_archive_and_restore_keep_the_images_and_thumbnails(): void
    {
        $product = $this->pictured(3, 'LIFE-A');
        $images = $product->images;
        $files = $this->filesOf($images);
        $bytes = array_map(fn ($f) => $this->disk()->get($f), $files);

        $this->delete($this->s() . "/products/{$product->id}")->assertSessionHasNoErrors();
        $this->assertSame($images, Product::withTrashed()->find($product->id)->images);
        $this->assertSame($bytes, array_map(fn ($f) => $this->disk()->get($f), $files), 'archive touches no file');
        $this->get($this->s() . "/products/{$product->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('archived', true)->has('gallery', 3));

        $this->post($this->s() . "/products/{$product->id}/restore")->assertSessionHasNoErrors();
        $this->assertSame($images, $product->fresh()->images);
        $this->assertSame($bytes, array_map(fn ($f) => $this->disk()->get($f), $files), 'restore touches no file');
    }

    public function test_a_duplicate_gets_no_images_and_the_source_keeps_its_own(): void
    {
        $product = $this->pictured(2, 'LIFE-D');
        $filesBefore = $this->disk()->allFiles();

        $this->post($this->s() . "/products/{$product->id}/duplicate")->assertSessionHasNoErrors();

        $copy = Product::where('name', $product->name . ' (Copy)')->sole();
        $this->assertNull($copy->images);
        $this->assertSame($product->images, $product->fresh()->images);
        $this->assertSame($filesBefore, $this->disk()->allFiles(), 'no file copied or created');
        $this->assertFalse($this->disk()->directoryExists(ProductImageFiles::folder($this->store->id, $copy->id)));
    }

    public function test_permanent_delete_removes_the_originals_thumbnails_and_folder_but_nothing_else(): void
    {
        $doomed = $this->pictured(3, 'LIFE-X');
        $neighbour = $this->pictured(2, 'LIFE-N');
        $otherStore = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Second', 'slug' => 'second-store', 'status' => 'active']);
        $sameIdOtherStore = ProductImageFiles::folder($otherStore->id, $doomed->id) . '/keep.png';
        $this->disk()->put($sameIdOtherStore, 'other store, same product id');
        $doomedFiles = $this->filesOf($doomed->images);

        $this->delete($this->s() . "/products/{$doomed->id}")->assertSessionHasNoErrors();
        $this->delete($this->s() . "/products/{$doomed->id}/permanent")->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertNull(Product::withTrashed()->find($doomed->id));
        foreach ($doomedFiles as $file) {
            $this->disk()->assertMissing($file);
        }
        $this->assertFalse($this->disk()->directoryExists(ProductImageFiles::folder($this->store->id, $doomed->id)));
        foreach ($this->filesOf($neighbour->images) as $file) {
            $this->disk()->assertExists($file);
        }
        $this->assertSame('other store, same product id', $this->disk()->get($sameIdOtherStore));
    }

    public function test_a_refused_permanent_delete_keeps_every_file(): void
    {
        $product = $this->pictured(2, 'LIFE-S');
        $product->update(['stock_qty' => 3]); // stock blocks a permanent delete (C4)
        $files = $this->filesOf($product->images);

        $this->delete($this->s() . "/products/{$product->id}")->assertSessionHasNoErrors();
        $this->delete($this->s() . "/products/{$product->id}/permanent")->assertSessionHasErrors('permanent_delete');

        foreach ($files as $file) {
            $this->disk()->assertExists($file);
        }
    }

    public function test_a_permanent_delete_that_rolls_back_keeps_every_file(): void
    {
        Log::spy();
        $product = $this->pictured(2, 'LIFE-R');
        $files = $this->filesOf($product->images);
        $this->delete($this->s() . "/products/{$product->id}")->assertSessionHasNoErrors();
        Product::forceDeleting(fn () => throw new RuntimeException('simulated database failure'));

        $this->delete($this->s() . "/products/{$product->id}/permanent")->assertStatus(500);

        $this->assertNotNull(Product::withTrashed()->find($product->id));
        foreach ($files as $file) {
            $this->disk()->assertExists($file);
        }
    }
}
