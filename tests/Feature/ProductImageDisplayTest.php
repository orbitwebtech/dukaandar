<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\ProductImageFiles;
use App\Support\ProductImages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ProductImageFixtures;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5 display data: the Main Image (thumbnail, or the original when there is no thumbnail - decision 5) as a relative
 * URL (decision 6) in the product list, details gallery and edit form, the Order form's product list, the Purchase
 * picker endpoints and the saved Purchase cards / bill. All of it is read-only: no stock, ledger or file change.
 */
class ProductImageDisplayTest extends TestCase
{
    use StockLedgerFixtures;
    use ProductImageFixtures;

    private array $shirtImages;
    private array $capImages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        Storage::fake('public');
        // shirt: two images with thumbnails; cap: one image whose thumbnail is missing; saree: none
        $this->shirtImages = $this->place($this->shirt, 2);
        $this->capImages = $this->place($this->cap, 1);
        Storage::disk('public')->delete(ProductImageFiles::thumbnail($this->capImages[0]));
    }

    protected function tearDown(): void
    {
        $this->tearDownProductImageFixtures();
        parent::tearDown();
    }

    private function place(Product $product, int $n): array
    {
        $paths = [];
        for ($i = 0; $i < $n; $i++) {
            $path = ProductImageFiles::folder($product->store_id, $product->id) . "/img$i.png";
            Storage::disk('public')->put($path, $this->png(40, 20));
            ProductImages::generateThumbnail($path);
            $paths[] = $path;
        }
        $product->update(['images' => $paths]);

        return $paths;
    }

    private function props($response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function thumbUrl(string $path): string
    {
        return '/storage/' . ProductImageFiles::thumbnail($path);
    }

    /** Runs $read and asserts it changed no stock, ledger, product row or file. */
    private function readOnly(callable $read): mixed
    {
        $state = fn () => [StockMovement::count(), DB::table('products')->orderBy('id')->get()->toJson(),
            DB::table('product_variants')->orderBy('id')->get()->toJson(), Storage::disk('public')->allFiles()];
        $before = $state();
        $result = $read();
        $this->assertSame($before, $state(), 'display must not write anything');

        return $result;
    }

    public function test_the_product_list_carries_each_main_image_url(): void
    {
        $rows = collect($this->props($this->readOnly(fn () => $this->get($this->s() . '/products')->assertOk()))['products']['data'])->keyBy('id');

        $this->assertSame($this->thumbUrl($this->shirtImages[0]), $rows[$this->shirt->id]['main_image']);
        $this->assertSame('/storage/' . $this->capImages[0], $rows[$this->cap->id]['main_image'], 'no thumbnail: the original');
        $this->assertNull($rows[$this->saree->id]['main_image'], 'no images: null (placeholder)');
        $this->assertSame('/storage/' . $this->capImages[0], collect($this->props($this->get($this->s() . '/products?search=Cap'))['products']['data'])
            ->firstWhere('id', $this->cap->id)['main_image'], 'search results carry it too');
    }

    public function test_product_details_carry_the_gallery_main_image_first(): void
    {
        $props = $this->props($this->readOnly(fn () => $this->get($this->s() . "/products/{$this->shirt->id}")->assertOk()));

        $this->assertSame([
            ['path' => $this->shirtImages[0], 'url' => '/storage/' . $this->shirtImages[0], 'thumb' => $this->thumbUrl($this->shirtImages[0]), 'main' => true],
            ['path' => $this->shirtImages[1], 'url' => '/storage/' . $this->shirtImages[1], 'thumb' => $this->thumbUrl($this->shirtImages[1]), 'main' => false],
        ], $props['gallery']);
        $this->assertSame([], $this->props($this->get($this->s() . "/products/{$this->saree->id}"))['gallery']);
    }

    public function test_the_edit_form_receives_the_saved_images(): void
    {
        $props = $this->props($this->readOnly(fn () => $this->get($this->s() . "/products/{$this->cap->id}/edit")->assertOk()));

        $this->assertSame([['path' => $this->capImages[0], 'url' => '/storage/' . $this->capImages[0], 'thumb' => '/storage/' . $this->capImages[0], 'main' => true]],
            $props['productImages']);
    }

    public function test_the_order_form_products_carry_their_main_image(): void
    {
        $create = collect($this->props($this->readOnly(fn () => $this->get($this->s() . '/orders/create')->assertOk()))['products'])->keyBy('id');
        $this->assertSame($this->thumbUrl($this->shirtImages[0]), $create[$this->shirt->id]['main_image']);
        $this->assertSame('/storage/' . $this->capImages[0], $create[$this->cap->id]['main_image']);
        $this->assertNull($create[$this->saree->id]['main_image']);

        $order = $this->createOrder([$this->line($this->shirt, 1)]);
        $edit = collect($this->props($this->readOnly(fn () => $this->get($this->s() . "/orders/{$order->id}/edit")->assertOk()))['products'])->keyBy('id');
        $this->assertSame($this->thumbUrl($this->shirtImages[0]), $edit[$this->shirt->id]['main_image']);
    }

    public function test_the_purchase_picker_endpoints_return_the_main_image(): void
    {
        $search = $this->readOnly(fn () => $this->getJson($this->s() . '/purchases/product-search?q=Cotton')->assertOk()->json('products'));
        $this->assertSame($this->thumbUrl($this->shirtImages[0]), collect($search)->firstWhere('id', $this->shirt->id)['image']);

        $match = $this->readOnly(fn () => $this->getJson($this->s() . '/purchases/product-name-match?name=cap')->assertOk()->json('products'));
        $this->assertSame('/storage/' . $this->capImages[0], collect($match)->firstWhere('id', $this->cap->id)['image']);

        $none = $this->getJson($this->s() . '/purchases/product-search?q=Saree')->json('products');
        $this->assertNull(collect($none)->firstWhere('id', $this->saree->id)['image']);
    }

    public function test_saved_purchase_cards_and_the_bill_carry_the_main_image_also_for_an_archived_product(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->shirt, 2)]);
        $show = $this->props($this->readOnly(fn () => $this->get($this->s() . "/purchases/{$purchase->id}")->assertOk()));
        $this->assertSame($this->thumbUrl($this->shirtImages[0]), $show['cards'][0]['product']['image']);

        $edit = $this->props($this->readOnly(fn () => $this->get($this->s() . "/purchases/{$purchase->id}/edit")->assertOk()));
        $this->assertSame($this->thumbUrl($this->shirtImages[0]), $edit['cards'][0]['product']['image']);

        $this->delete($this->s() . "/products/{$this->shirt->id}")->assertSessionHasNoErrors(); // archive (P3)
        $archived = $this->props($this->get($this->s() . "/purchases/{$purchase->id}"));
        $this->assertTrue($archived['cards'][0]['product_archived']);
        $this->assertSame($this->thumbUrl($this->shirtImages[0]), $archived['cards'][0]['product']['image']);
    }
}
