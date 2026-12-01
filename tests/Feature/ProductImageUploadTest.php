<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\ProductImageFiles;
use App\Support\Permissions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\ProductImageFixtures;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5: creating a product with images. Limits (decision 4 and the approved list): at most 5 images, 2,048 KB per
 * image, 6,144 KB per save, JPG / PNG / WebP by content, at most 6000 x 6000. Originals are written inside the
 * create transaction (cleaned of metadata, UUID names, extension from the content), thumbnails after the commit,
 * and nothing is left behind when the save fails.
 */
class ProductImageUploadTest extends TestCase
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

    private function create(array $files, array $over = [])
    {
        return $this->post($this->s() . '/products', $this->newProductForm($over) + ['new_images' => $files]);
    }

    private function newest(): Product
    {
        return Product::orderByDesc('id')->firstOrFail();
    }

    /** Nothing created: no new product row and no file anywhere on the public disk. */
    private function assertNothingStored(int $productsBefore): void
    {
        $this->assertSame($productsBefore, Product::withTrashed()->count());
        $this->assertSame([], $this->disk()->allFiles());
    }

    // ------------------------------------------------------------------ successful creates

    public function test_a_product_is_created_with_its_images_main_first_and_thumbnails_after_the_commit(): void
    {
        $this->create([$this->upload($this->jpeg(), 'a.jpg'), $this->upload($this->png(), 'b.png'), $this->upload($this->webp(), 'c.webp')])
            ->assertSessionHasNoErrors()->assertRedirect();

        $product = $this->newest();
        $folder = ProductImageFiles::folder($this->store->id, $product->id);
        $this->assertCount(3, $product->images);
        foreach ($product->images as $i => $path) {
            $this->assertMatchesRegularExpression('#^' . preg_quote($folder) . '/[0-9a-f-]{36}\.(jpg|png|webp)$#', $path);
            $this->disk()->assertExists($path);
            $this->disk()->assertExists(ProductImageFiles::thumbnail($path));
            $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring($this->disk()->get(ProductImageFiles::thumbnail($path)))[2]);
        }
        $this->assertSame(['jpg', 'png', 'webp'], array_map(fn ($p) => pathinfo($p, PATHINFO_EXTENSION), $product->images), 'kept in the order sent');
        $this->assertSame(0, StockMovement::where('product_id', $product->id)->count(), 'images never touch stock or the ledger');
    }

    public function test_the_main_image_chosen_in_the_form_is_stored_first(): void
    {
        $this->create([$this->upload($this->jpeg(), 'a.jpg'), $this->upload($this->png(), 'b.png'), $this->upload($this->webp(), 'c.webp')],
            ['image_order' => ['new:2', 'new:0', 'new:1']])->assertSessionHasNoErrors();

        $this->assertSame(['webp', 'jpg', 'png'], array_map(fn ($p) => pathinfo($p, PATHINFO_EXTENSION), $this->newest()->images));
    }

    public function test_the_type_and_name_come_from_the_server_never_from_the_client_file_name(): void
    {
        $this->create([$this->upload($this->png(), 'photo.jpg'), $this->upload($this->jpeg(), '../../evil.php.jpg')])->assertSessionHasNoErrors();

        $images = $this->newest()->images;
        $this->assertSame('png', pathinfo($images[0], PATHINFO_EXTENSION), 'a PNG named .jpg is stored as .png');
        foreach ($images as $path) {
            $this->assertStringNotContainsString('evil', $path);
            $this->assertStringNotContainsString('..', $path);
        }
    }

    public function test_uploaded_originals_lose_their_metadata_and_keep_their_orientation(): void
    {
        $this->create([
            $this->upload($this->jpegWithMetadata($this->jpeg(80, 40), 6), 'camera.jpg'),
            $this->upload($this->pngWithMetadata($this->png(), 1), 'shot.png'),
            $this->upload($this->webpWithMetadata($this->webp(), 1), 'shot.webp'),
        ])->assertSessionHasNoErrors();

        [$jpg, $png, $webp] = $this->newest()->images;
        foreach ([$jpg, $png, $webp] as $path) {
            $this->assertNoSecrets($this->disk()->get($path));
        }
        $exif = exif_read_data($this->disk()->path($jpg), null, true);
        $this->assertSame(6, $exif['IFD0']['Orientation'], 'orientation kept, so the photo still shows upright');
        $this->assertArrayNotHasKey('GPS', $exif);
        $this->assertArrayNotHasKey('Make', $exif['IFD0']);
        // the thumbnail is turned upright (90 degrees clockwise: blue, red / yellow, green)
        $thumb = $this->disk()->get(ProductImageFiles::thumbnail($jpg));
        $this->assertSame([40, 80], array_slice(getimagesizefromstring($thumb), 0, 2));
        $this->assertSame('blue', $this->colourAt($thumb, 10, 20));
        $this->assertSame('green', $this->colourAt($thumb, 30, 60));
    }

    public function test_a_product_without_images_is_created_exactly_as_before(): void
    {
        $this->post($this->s() . '/products', $this->newProductForm())->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull($this->newest()->images);
        $this->assertSame([], $this->disk()->allFiles());
    }

    // ------------------------------------------------------------------ limits

    public function test_more_than_five_images_are_refused_and_nothing_is_stored(): void
    {
        $before = Product::withTrashed()->count();
        $files = array_map(fn ($i) => $this->upload($this->jpeg(), "p$i.jpg"), range(1, 6));

        $this->create($files)->assertSessionHasErrors(['new_images' => 'A product can have at most 5 images.']);

        $this->assertNothingStored($before);
        $this->create(array_slice($files, 0, 5))->assertSessionHasNoErrors();
        $this->assertCount(5, $this->newest()->images);
    }

    public function test_an_image_over_2_mb_is_refused_and_exactly_2_mb_is_accepted(): void
    {
        $before = Product::withTrashed()->count();

        $this->create([$this->upload($this->pngOfSize(2048 * 1024 + 1), 'big.png')])
            ->assertSessionHasErrors(['new_images.0' => 'Image 1 must be 2 MB or smaller.']);
        $this->assertNothingStored($before);

        $this->create([$this->upload($this->pngOfSize(2048 * 1024), 'limit.png')])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->newest()->images);
    }

    public function test_a_file_php_refused_as_too_large_gets_a_clear_message(): void
    {
        $before = Product::withTrashed()->count();

        $this->create([$this->upload($this->jpeg(), 'huge.jpg', UPLOAD_ERR_INI_SIZE)])
            ->assertSessionHasErrors(['new_images.0' => 'Image 1 could not be uploaded. Each image must be 2 MB or smaller.']);

        $this->assertNothingStored($before);
    }

    public function test_more_than_6_mb_of_new_images_in_one_save_is_refused_and_exactly_6_mb_is_accepted(): void
    {
        $before = Product::withTrashed()->count();
        $over = array_map(fn ($i) => $this->upload($this->pngOfSize(1600 * 1024), "p$i.png"), range(1, 4)); // 6,400 KB

        $this->create($over)->assertSessionHasErrors(['new_images' => 'The new images add up to more than 6 MB. Save fewer images at a time, then add the rest.']);
        $this->assertNothingStored($before);

        $exact = array_map(fn ($i) => $this->upload($this->pngOfSize(2048 * 1024), "q$i.png"), range(1, 3)); // 6,144 KB
        $this->create($exact)->assertSessionHasNoErrors();
        $this->assertCount(3, $this->newest()->images);
    }

    public function test_only_jpg_png_and_webp_content_is_accepted(): void
    {
        $before = Product::withTrashed()->count();
        $cases = [
            'GIF' => [$this->gif(), 'anim.gif', 'Image 1 must be a JPG, PNG or WebP image.'],
            'text named .jpg' => ['just some text, not an image', 'notes.jpg', 'Image 1 must be a JPG, PNG or WebP image.'],
            'SVG named .png' => ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>', 'logo.png', 'Image 1 must be a JPG, PNG or WebP image.'],
            'broken JPEG' => ["\xFF\xD8\xFF\xE0" . str_repeat("\x00", 200), 'broken.jpg', 'Image 1 is not a valid JPG, PNG or WebP image.'],
        ];
        foreach ($cases as $label => [$bytes, $name, $message]) {
            $this->create([$this->upload($bytes, $name)])->assertSessionHasErrors(['new_images.0' => $message]);
            $this->assertNothingStored($before);
        }
    }

    public function test_images_larger_than_6000_pixels_are_refused_and_6000_is_accepted(): void
    {
        $before = Product::withTrashed()->count();
        $png = function (int $w, int $h) {
            ob_start();
            imagepng(imagecreatetruecolor($w, $h));

            return ob_get_clean();
        };

        $this->create([$this->upload($png(6001, 2), 'wide.png')])
            ->assertSessionHasErrors(['new_images.0' => 'Image 1 is 6001 × 2 pixels; the maximum is 6000 × 6000.']);
        $this->create([$this->upload($png(2, 6001), 'tall.png')])->assertSessionHasErrors('new_images.0');
        $this->assertNothingStored($before);

        $this->create([$this->upload($png(6000, 2), 'max.png')])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->newest()->images);
    }

    public function test_one_bad_file_rejects_the_whole_save_and_names_the_file(): void
    {
        $before = Product::withTrashed()->count();

        $this->create([$this->upload($this->jpeg(), 'ok.jpg'), $this->upload('not an image', 'bad.webp')])
            ->assertSessionHasErrors(['new_images.1' => 'Image 2 must be a JPG, PNG or WebP image.']);

        $this->assertNothingStored($before);
    }

    // ------------------------------------------------------------------ failure, permissions, isolation

    public function test_when_the_create_fails_after_the_files_were_written_they_and_the_folder_are_removed(): void
    {
        Log::spy(); // the 500 is reported; keep it out of the application's log file
        $before = Product::withTrashed()->count();
        $nextId = (int) Product::withTrashed()->max('id') + 1;
        // the last step of the transaction - saving the image list - fails: the originals are already on disk then
        Product::updating(function (Product $p) {
            if ($p->isDirty('images')) {
                throw new RuntimeException('simulated database failure');
            }
        });

        $this->create([$this->upload($this->jpeg(), 'a.jpg'), $this->upload($this->png(), 'b.png')])->assertStatus(500);

        $this->assertNothingStored($before);
        $this->assertFalse($this->disk()->directoryExists(ProductImageFiles::folder($this->store->id, $nextId)));
    }

    public function test_a_duplicate_sku_writes_no_file(): void
    {
        $before = Product::withTrashed()->count();

        $this->create([$this->upload($this->jpeg(), 'a.jpg')], ['sku' => 'SHIRT'])->assertSessionHasErrors('sku');

        $this->assertNothingStored($before);
    }

    public function test_users_without_products_create_cannot_upload(): void
    {
        $before = Product::withTrashed()->count();
        $this->actingAs($this->storeMember('employee', Permissions::defaultsFor('sales'), 'sales@test.local'));

        $this->create([$this->upload($this->jpeg(), 'a.jpg')])->assertForbidden();

        $this->assertNothingStored($before);
    }

    public function test_images_go_into_the_new_products_own_store_folder_only(): void
    {
        $other = ProductImageFiles::folder($this->store->id + 1, 999) . '/keep.jpg';
        $this->disk()->put($other, 'another store');

        $this->create([$this->upload($this->jpeg(), 'a.jpg')])->assertSessionHasNoErrors();

        $product = $this->newest();
        $this->assertStringStartsWith("products/{$this->store->id}/{$product->id}/", $product->images[0]);
        $this->assertSame('another store', $this->disk()->get($other));
    }

    // ------------------------------------------------------------------ multipart vs JSON

    /** Product and variant fields that a save writes (ids, SKUs and timestamps aside). */
    private function snapshot(Product $product): array
    {
        $product = $product->fresh('variants');
        $fields = ['name', 'barcode', 'type', 'category_id', 'description', 'cost_price', 'tax_rate', 'selling_price', 'stock_qty', 'low_stock_threshold', 'status'];

        return [
            'product' => array_intersect_key($product->getAttributes(), array_flip($fields)),
            'variants' => $product->variants->sortBy('id')->values()->map(fn ($v) => [
                'attributes' => $v->attributes, 'barcode' => $v->barcode, 'price' => $v->price, 'cost_price' => $v->cost_price,
                'stock_qty' => $v->stock_qty, 'low_stock_threshold' => $v->low_stock_threshold, 'is_default' => (bool) $v->is_default,
            ])->all(),
            'ledger' => StockMovement::where('product_id', $product->id)->orderBy('id')->get(['type', 'quantity_change'])
                ->map(fn ($m) => [$m->type, $m->quantity_change])->all(),
        ];
    }

    public function test_a_create_sent_as_multipart_with_images_saves_the_same_product_as_a_json_create(): void
    {
        $simple = fn (string $sku) => $this->newProductForm(['name' => 'Twin', 'sku' => $sku, 'barcode' => null, 'description' => null,
            'low_stock_threshold' => null, 'stock_qty' => 7, 'cost_price' => 10.5, 'tax_rate' => 5, 'selling_price' => 20]);
        $variable = fn (string $sku) => $this->newProductForm(['name' => 'Twin Saree', 'sku' => $sku, 'type' => 'variable', 'selling_price' => null,
            'stock_qty' => null, 'low_stock_threshold' => null, 'variants' => [
                ['sku' => "$sku-R", 'barcode' => '', 'price' => 300, 'cost_price' => null, 'stock_qty' => 4, 'low_stock_threshold' => null,
                    'is_default' => true, 'attributes' => [['key' => 'Color', 'value' => 'Red']]],
                ['sku' => "$sku-B", 'barcode' => null, 'price' => 310.5, 'cost_price' => 150, 'stock_qty' => 0, 'low_stock_threshold' => 2,
                    'is_default' => false, 'attributes' => [['key' => 'Color', 'value' => 'Blue']]],
            ]]);

        foreach (['simple' => $simple, 'variable' => $variable] as $label => $payload) {
            $this->json('POST', $this->s() . '/products', $payload("J-$label"))->assertRedirect();
            $json = $this->newest();
            $this->call('POST', $this->s() . '/products', $this->inertiaMultipart($payload("M-$label")), [],
                ['new_images' => [$this->upload($this->jpeg(), 'a.jpg')]])->assertSessionHasNoErrors()->assertRedirect();
            $multipart = $this->newest();

            $this->assertNotSame($json->id, $multipart->id);
            $this->assertSame($this->snapshot($json), $this->snapshot($multipart), "$label: same product either way");
            $this->assertNull($json->images);
            $this->assertCount(1, $multipart->images);
        }
    }
}
