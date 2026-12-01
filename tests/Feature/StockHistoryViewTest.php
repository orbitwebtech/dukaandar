<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P2 Stock History on the product page: the `movements` prop (newest first, 20 per page via ?movements_page=N, only
 * this product's rows of this store), the row details the card shows, the `adjustmentReasons` list (C6, display
 * order), the partial reload of just the history, and who may see it.
 */
class StockHistoryViewTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function page(Product $product, string $query = ''): array
    {
        return $this->props($this->get($this->s() . "/products/{$product->id}" . $query)->assertOk());
    }

    private function adjust(Product $product, ?ProductVariant $variant, string $direction, int $qty, string $reason, ?string $note = null): void
    {
        $this->post($this->s() . "/products/{$product->id}/adjust-stock", ['variant_id' => $variant?->id, 'direction' => $direction, 'quantity' => $qty, 'reason' => $reason, 'note' => $note])
            ->assertSessionHasNoErrors();
    }

    public function test_the_history_lists_every_change_newest_first_with_its_details(): void
    {
        $this->adjust($this->shirt, null, 'increase', 5, 'found_in_count', 'Back shelf');
        $order = $this->createOrder([$this->line($this->shirt, 2)]);
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->shirt, 3)]);

        $movements = $this->page($this->shirt)['movements'];
        $this->assertSame(3, $movements['total']);
        [$bought, $sold, $added] = $movements['data'];

        $this->assertSame(['purchase', 3, 56, "Purchase #{$purchase->id}", $purchase->id, null], [$bought['type'], $bought['quantity_change'], $bought['balance_after'], $bought['reference_label'], $bought['purchase_id'], $bought['order_id']]);
        $this->assertSame(['sale', -2, 53, $order->order_number, $order->id], [$sold['type'], $sold['quantity_change'], $sold['balance_after'], $sold['reference_label'], $sold['order_id']]);
        $this->assertSame(['manual_increase', 5, 55, 'found_in_count', 'Found during stock count', 'Back shelf', 'Ledger Owner'],
            [$added['type'], $added['quantity_change'], $added['balance_after'], $added['reason'], $added['reason_label'], $added['note'], $added['user_name']]);
        $this->assertNotEmpty($added['created_at']);
        $this->assertFalse($added['variant_deleted']);
    }

    public function test_the_history_is_paged_twenty_rows_at_a_time(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->adjust($this->cap, null, 'increase', 1, 'found_in_count', "n$i");
        }

        $first = $this->page($this->cap)['movements'];
        $this->assertSame([20, 25, 1, 2], [count($first['data']), $first['total'], $first['current_page'], $first['last_page']]);
        $this->assertSame('n25', $first['data'][0]['note'], 'newest first');

        $second = $this->page($this->cap, '?movements_page=2')['movements'];
        $this->assertSame([5, 2], [count($second['data']), $second['current_page']]);
        $this->assertSame(['n5', 'n1'], [$second['data'][0]['note'], $second['data'][4]['note']]);
    }

    public function test_paging_reloads_only_the_history(): void
    {
        $this->adjust($this->cap, null, 'increase', 2, 'found_in_count');
        $version = $this->get($this->s() . "/products/{$this->cap->id}")->assertOk()->viewData('page')['version'];

        $response = $this->get($this->s() . "/products/{$this->cap->id}?movements_page=1", [
            'X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Vendor/Products/Show', 'X-Inertia-Partial-Data' => 'movements',
        ])->assertOk();

        $props = $response->json('props');
        $this->assertArrayHasKey('movements', $props);
        $this->assertArrayNotHasKey('product', $props, 'the rest of the page is not sent again');
        $this->assertSame(1, $props['movements']['total']);
    }

    public function test_variant_rows_keep_their_label_and_show_when_the_variant_was_deleted(): void
    {
        $this->adjust($this->saree, $this->green, 'decrease', 3, 'damaged');
        // a variant created with stock, emptied, then removed from the product (allowed at 0 stock without history)
        $form = $this->productForm($this->saree);
        $form['variants'][] = ['sku' => 'SAREE-PINK', 'barcode' => '', 'price' => 310.5, 'cost_price' => 150.25, 'stock_qty' => 2, 'low_stock_threshold' => 5, 'is_default' => false,
            'attributes' => [['key' => 'Color', 'value' => 'Pink'], ['key' => 'Size', 'value' => 'S']]];
        $this->put($this->s() . "/products/{$this->saree->id}", $form)->assertSessionHasNoErrors();
        $pink = ProductVariant::where('sku', 'SAREE-PINK')->sole();
        $this->adjust($this->saree, $pink, 'decrease', 2, 'count_correction');
        $form = $this->productForm($this->saree);
        $form['variants'] = array_values(array_filter($form['variants'], fn ($v) => $v['sku'] !== 'SAREE-PINK'));
        $this->put($this->s() . "/products/{$this->saree->id}", $form)->assertSessionHasNoErrors();
        $this->assertNull(ProductVariant::find($pink->id));

        $rows = collect($this->page($this->saree)['movements']['data']);
        $green = $rows->firstWhere('variant_id', $this->green->id);
        $this->assertSame(['Color: Green, Size: L', false, -3], [$green['variant_label'], $green['variant_deleted'], $green['quantity_change']]);
        $pinkRows = $rows->where('variant_label', 'Color: Pink, Size: S')->values();
        $this->assertCount(2, $pinkRows, 'initial stock + the decrease');
        $this->assertTrue($pinkRows->every(fn ($r) => $r['variant_id'] === null && $r['variant_deleted'] === true));
    }

    public function test_a_product_without_changes_has_an_empty_history_and_the_reasons_come_in_display_order(): void
    {
        $props = $this->page($this->shirt);

        $this->assertSame(0, $props['movements']['total']);
        $this->assertSame([], $props['movements']['data']);
        $this->assertSame([
            'increase' => [
                ['value' => 'received_without_bill', 'label' => 'Received without purchase bill'],
                ['value' => 'found_in_count', 'label' => 'Found during stock count'],
                ['value' => 'customer_return', 'label' => 'Returned by customer'],
                ['value' => 'count_correction', 'label' => 'Stock count correction'],
                ['value' => 'other', 'label' => 'Other'],
            ],
            'decrease' => [
                ['value' => 'damaged', 'label' => 'Damaged'],
                ['value' => 'expired', 'label' => 'Expired'],
                ['value' => 'lost_or_stolen', 'label' => 'Lost or stolen'],
                ['value' => 'used_internally', 'label' => 'Used internally / sample'],
                ['value' => 'returned_to_supplier', 'label' => 'Returned to supplier'],
                ['value' => 'count_correction', 'label' => 'Stock count correction'],
                ['value' => 'other', 'label' => 'Other'],
            ],
        ], $props['adjustmentReasons']);
    }

    public function test_only_this_products_rows_of_this_store_are_shown_and_other_stores_are_not_found(): void
    {
        $this->adjust($this->shirt, null, 'increase', 1, 'found_in_count');
        $this->adjust($this->cap, null, 'increase', 2, 'found_in_count');
        $otherStore = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $foreign = $this->product(['name' => 'Foreign', 'sku' => 'FOREIGN', 'stock_qty' => 3], $otherStore);

        $rows = $this->page($this->shirt)['movements']['data'];
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['quantity_change']);
        $this->get($this->s() . "/products/{$foreign->id}")->assertNotFound();
    }

    public function test_anyone_who_can_read_products_sees_the_history(): void
    {
        $this->adjust($this->shirt, null, 'increase', 1, 'found_in_count');
        $sales = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Sales Person', 'email' => 'sales@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $sales->id, 'role' => 'employee', 'permissions' => Permissions::defaultsFor('sales')]);
        $blocked = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'No Products', 'email' => 'none@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $blocked->id, 'role' => 'employee', 'permissions' => ['orders.read']]);

        $props = $this->props($this->actingAs($sales)->get($this->s() . "/products/{$this->shirt->id}")->assertOk());
        $this->assertSame(1, $props['movements']['total']);
        $this->actingAs($blocked)->get($this->s() . "/products/{$this->shirt->id}")->assertForbidden();
    }
}
