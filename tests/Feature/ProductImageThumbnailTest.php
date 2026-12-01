<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\ImageMetadata;
use App\Support\ProductImageFiles;
use App\Support\ProductImages;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ProductImageFixtures;
use Tests\TestCase;

/**
 * P5 thumbnails (decisions 2, 3, 5, 7): 320 px longest side, WebP q80, never enlarged, aspect ratio and transparency
 * kept, EXIF orientation applied after downscaling; skipped (and logged) over 16 MP or without enough memory, and a
 * failure never touches the original - the original's URL is then shown instead.
 */
class ProductImageThumbnailTest extends TestCase
{
    use ProductImageFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        ProductImages::$maxThumbnailPixels = 16_000_000;
        ProductImages::$availableMemoryOverride = null;
        $this->tearDownProductImageFixtures();
        parent::tearDown();
    }

    /** Puts an original into product 7's folder of store 1 (cleaned like a real upload) and returns its path. */
    private function stored(string $bytes, string $ext, ?int &$orientation = null): string
    {
        $clean = ImageMetadata::strip($bytes, $ext, $orientation);
        $path = ProductImageFiles::folder(1, 7) . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
        Storage::disk('public')->put($path, $clean);

        return $path;
    }

    private function thumb(string $path): string
    {
        $thumb = ProductImageFiles::thumbnail($path);
        Storage::disk('public')->assertExists($thumb);

        return Storage::disk('public')->get($thumb);
    }

    /** Colours at the centres of the four quadrants: [top-left, top-right, bottom-left, bottom-right]. */
    private function layout(string $bytes): array
    {
        [$w, $h] = getimagesizefromstring($bytes);

        return [$this->colourAt($bytes, intdiv($w, 4), intdiv($h, 4)), $this->colourAt($bytes, intdiv(3 * $w, 4), intdiv($h, 4)),
            $this->colourAt($bytes, intdiv($w, 4), intdiv(3 * $h, 4)), $this->colourAt($bytes, intdiv(3 * $w, 4), intdiv(3 * $h, 4))];
    }

    public function test_the_thumbnail_is_a_320px_webp_with_the_aspect_ratio_kept(): void
    {
        foreach ([[800, 400, 320, 160], [400, 800, 160, 320], [1000, 1000, 320, 320], [640, 427, 320, 214]] as [$w, $h, $tw, $th]) {
            $path = $this->stored($this->jpeg($w, $h), 'jpg');

            $this->assertTrue(ProductImages::generateThumbnail($path));

            $info = getimagesizefromstring($this->thumb($path));
            $this->assertSame([$tw, $th, IMAGETYPE_WEBP], [$info[0], $info[1], $info[2]], "{$w}x{$h}");
            $this->assertStringEndsWith('/thumbs/' . pathinfo($path, PATHINFO_FILENAME) . '.webp', ProductImageFiles::thumbnail($path));
        }
    }

    public function test_a_small_image_is_never_enlarged(): void
    {
        $path = $this->stored($this->png(100, 50), 'png');

        $this->assertTrue(ProductImages::generateThumbnail($path));

        $info = getimagesizefromstring($this->thumb($path));
        $this->assertSame([100, 50, IMAGETYPE_WEBP], [$info[0], $info[1], $info[2]]);
    }

    public function test_jpeg_exif_orientation_6_and_8_turn_the_thumbnail_upright(): void
    {
        // original quadrants: red, green / blue, yellow (80 x 40)
        $expected = [
            6 => [40, 80, ['blue', 'red', 'yellow', 'green']],   // 90 degrees clockwise
            8 => [40, 80, ['green', 'yellow', 'red', 'blue']],   // 90 degrees anti-clockwise
        ];
        foreach ($expected as $o => [$tw, $th, $layout]) {
            $path = $this->stored($this->jpegWithMetadata($this->jpeg(80, 40), $o), 'jpg', $orientation);
            $this->assertSame($o, $orientation);

            // orientation read back from the stored (cleaned) file through the EXIF extension
            $this->assertTrue(ProductImages::generateThumbnail($path));

            $thumb = $this->thumb($path);
            $this->assertSame([$tw, $th], array_slice(getimagesizefromstring($thumb), 0, 2), "orientation $o swaps width and height");
            $this->assertSame($layout, $this->layout($thumb), "orientation $o");
        }
    }

    public function test_every_exif_orientation_is_applied_correctly(): void
    {
        $expected = [
            1 => ['red', 'green', 'blue', 'yellow'],
            2 => ['green', 'red', 'yellow', 'blue'],
            3 => ['yellow', 'blue', 'green', 'red'],
            4 => ['blue', 'yellow', 'red', 'green'],
            5 => ['red', 'blue', 'green', 'yellow'],
            6 => ['blue', 'red', 'yellow', 'green'],
            7 => ['yellow', 'green', 'blue', 'red'],
            8 => ['green', 'yellow', 'red', 'blue'],
        ];
        foreach ($expected as $o => $layout) {
            $path = $this->stored($this->jpeg(80, 40), 'jpg');
            $this->assertTrue(ProductImages::generateThumbnail($path, $o)); // orientation handed over (as after an upload)
            $this->assertSame($layout, $this->layout($this->thumb($path)), "orientation $o");
        }
    }

    public function test_transparency_is_kept_in_png_and_webp_thumbnails(): void
    {
        foreach (['png' => $this->png(80, 40, true), 'webp' => $this->webp(80, 40, true)] as $ext => $bytes) {
            $path = $this->stored($bytes, $ext);

            $this->assertTrue(ProductImages::generateThumbnail($path));

            $thumb = $this->thumb($path);
            $this->assertSame('transparent', $this->colourAt($thumb, 20, 30), "$ext: the transparent half stays transparent");
            $this->assertSame('red', $this->colourAt($thumb, 20, 10), "$ext: the opaque half stays opaque");
        }
    }

    public function test_an_image_over_the_16_megapixel_limit_keeps_its_original_and_gets_no_thumbnail(): void
    {
        Log::spy();
        ProductImages::$maxThumbnailPixels = 3000; // 80 x 40 = 3200 pixels is "over the limit" here
        $path = $this->stored($this->jpeg(80, 40), 'jpg');

        $this->assertFalse(ProductImages::generateThumbnail($path));

        Storage::disk('public')->assertMissing(ProductImageFiles::thumbnail($path));
        $this->assertNotFalse(getimagesizefromstring(Storage::disk('public')->get($path)), 'the original stays readable');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, '16 MP'))->once();
        $this->assertSame(16_000_000, (new \ReflectionProperty(ProductImages::class, 'maxThumbnailPixels'))->getDefaultValue());
    }

    public function test_without_enough_memory_the_thumbnail_is_skipped_and_logged(): void
    {
        Log::spy();
        ProductImages::$availableMemoryOverride = 1024;
        $path = $this->stored($this->png(60, 60), 'png');

        $this->assertFalse(ProductImages::generateThumbnail($path));

        Storage::disk('public')->assertMissing(ProductImageFiles::thumbnail($path));
        Storage::disk('public')->assertExists($path);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'not enough memory'))->once();
    }

    public function test_a_thumbnail_failure_is_logged_and_the_original_stays_usable(): void
    {
        Log::spy();
        // a PNG with a valid header but broken image data: the header reads fine, decoding fails
        $png = $this->png(30, 30);
        $idat = strpos($png, 'IDAT');
        $len = unpack('N', $png, $idat - 4)[1];
        $broken = substr($png, 0, $idat + 4) . str_repeat("\x55", $len) . pack('N', crc32('IDAT' . str_repeat("\x55", $len))) . substr($png, $idat + 8 + $len);
        $path = ProductImageFiles::folder(1, 7) . '/broken.png';
        Storage::disk('public')->put($path, $broken);
        $this->assertNotFalse(getimagesizefromstring($broken), 'the header is valid');

        $this->assertFalse(ProductImages::generateThumbnail($path));

        Storage::disk('public')->assertMissing(ProductImageFiles::thumbnail($path));
        $this->assertSame($broken, Storage::disk('public')->get($path), 'the original is untouched');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'could not be decoded'))->once();
    }

    public function test_urls_are_relative_and_fall_back_to_the_original_when_a_thumbnail_is_missing(): void
    {
        $withThumb = $this->stored($this->jpeg(), 'jpg');
        $withoutThumb = $this->stored($this->png(), 'png');
        ProductImages::generateThumbnail($withThumb);
        $product = (new Product)->forceFill(['id' => 7, 'store_id' => 1, 'images' => [$withoutThumb, $withThumb,
            'products/1/8/other-product.jpg', '../products/1/7/escape.jpg', 'products/2/7/other-store.jpg']]);

        $images = ProductImages::present($product);

        $this->assertSame([
            ['path' => $withoutThumb, 'url' => "/storage/$withoutThumb", 'thumb' => "/storage/$withoutThumb", 'main' => true],
            ['path' => $withThumb, 'url' => "/storage/$withThumb", 'thumb' => '/storage/' . ProductImageFiles::thumbnail($withThumb), 'main' => false],
        ], $images, 'only the product\'s own files; the missing thumbnail falls back to the original');
        $this->assertSame("/storage/$withoutThumb", ProductImages::mainThumb($product));

        $product->images = [$withThumb];
        $this->assertSame('/storage/' . ProductImageFiles::thumbnail($withThumb), ProductImages::mainThumb($product));
        $product->images = null;
        $this->assertNull(ProductImages::mainThumb($product));
        $this->assertSame([], ProductImages::present($product));
        $this->assertSame('/storage/products/1/7/a%20b.jpg', ProductImages::url('products/1/7/a b.jpg'));
    }
}
