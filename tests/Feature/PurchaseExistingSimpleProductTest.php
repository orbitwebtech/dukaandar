<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Phase 6a: adding an EXISTING simple product to a purchase bill.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class PurchaseExistingSimpleProductTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const URL = '/store/store-a';

    private User $owner;
    private User $buyer;       // purchases.create + purchases.update, NO products.update
    private User $viewer;      // purchases.read only
    private Store $store;
    private Store $otherStore;
    private Category $category;
    private Product $shirt;    // simple, active: cost 100, selling 250, GST rate 12, stock 10
    private Product $cap;      // simple, draft (inactive): cost 50, selling 120, stock 0
    private Product $saree;    // variable
    private Product $foreign;  // simple, other store

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Test Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = $this->user($org, 'owner@test.local');
        $org->update(['owner_user_id' => $this->owner->id]);

        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->otherStore = Store::create(['organization_id' => $org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $this->buyer = $this->user($org, 'buyer@test.local');
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $this->buyer->id, 'role' => 'manager',
            'permissions' => ['purchases.create', 'purchases.read', 'purchases.update', 'products.read']]);
        $this->viewer = $this->user($org, 'viewer@test.local');
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $this->viewer->id, 'role' => 'employee', 'permissions' => ['purchases.read']]);

        $this->category = Category::create(['store_id' => $this->store->id, 'name' => 'Shirts']);
        $this->shirt = $this->product(['name' => 'Linen Shirt', 'sku' => 'SHIRT-01', 'barcode' => '8900000000011', 'cost_price' => 100, 'selling_price' => 250, 'tax_rate' => 12, 'stock_qty' => 10, 'category_id' => $this->category->id]);
        $this->cap = $this->product(['name' => 'Cotton Cap', 'sku' => 'CAP-01', 'barcode' => '8900000000028', 'cost_price' => 50, 'selling_price' => 120, 'tax_rate' => 5, 'stock_qty' => 0, 'status' => 'draft']);
        $this->saree = $this->product(['name' => 'Silk Saree', 'sku' => 'SAREE-01', 'type' => 'variable', 'cost_price' => null, 'selling_price' => null, 'stock_qty' => 0]);
        ProductVariant::create(['product_id' => $this->saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900, 'cost_price' => 500, 'stock_qty' => 3]);
        $this->foreign = Product::create(['store_id' => $this->otherStore->id, 'name' => 'Linen Shirt Store B', 'sku' => 'SHIRT-B', 'barcode' => '8900000000099',
            'type' => 'simple', 'cost_price' => 90, 'selling_price' => 200, 'tax_rate' => 12, 'stock_qty' => 7, 'low_stock_threshold' => 5, 'status' => 'active']);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------ 1. selection

    public function test_search_finds_simple_products_of_this_store_by_name_sku_and_barcode(): void
    {
        $this->assertSame([$this->shirt->id], $this->searchIds('linen'), 'name, case-insensitive; other store\'s "Linen Shirt Store B" excluded');
        $this->assertSame([$this->shirt->id], $this->searchIds('SHIRT-01'));
        $this->assertSame([$this->shirt->id], $this->searchIds('8900000000011'));
        $this->assertSame([$this->cap->id], $this->searchIds('cap'), 'draft (inactive) products are listed');
        $this->assertSame([$this->saree->id], $this->searchIds('saree'), 'variable products are offered since Phase 6b (covered in PurchaseExistingVariableProductTest)');
        $this->assertSame([], $this->searchIds('SHIRT-B'), 'another store\'s SKU');
        $this->assertSame([], $this->searchIds('8900000000099'), 'another store\'s barcode');

        $hit = $this->search('8900000000011')->json('products.0');
        $this->assertTrue($hit['exact'], 'barcode scan = exact match (picked automatically by the UI)');
        $this->assertEquals(['stock_qty' => 10, 'cost_price' => 100, 'selling_price' => 250, 'tax_rate' => 12, 'status' => 'active', 'category' => 'Shirts'],
            array_intersect_key($hit, array_flip(['stock_qty', 'cost_price', 'selling_price', 'tax_rate', 'status', 'category'])));
        $this->assertFalse($this->search('linen')->json('products.0.exact'));
    }

    public function test_exact_code_matches_are_listed_first(): void
    {
        $this->product(['name' => 'Shirt Hanger', 'sku' => 'HANG-1', 'barcode' => 'SHIRT-01X']);
        $ids = $this->searchIds('SHIRT-01');

        $this->assertSame($this->shirt->id, $ids[0]);
        $this->assertCount(2, $ids);
    }

    public function test_search_needs_purchase_create_or_update_permission(): void
    {
        $this->actingAs($this->viewer)->get(self::URL . '/purchases/product-search?q=linen')->assertForbidden();
        $this->actingAs($this->buyer)->get(self::URL . '/purchases/product-search?q=linen')->assertOk();
    }

    // ------------------------------------------------------- 2. store scope

    public function test_a_product_from_another_store_is_rejected(): void
    {
        $before = $this->snapshot();

        $this->postPurchase([$this->existing($this->foreign, 2, 90)])
            ->assertSessionHasErrors(['items.0.product_id' => 'The selected product is not available in this store.']);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(7, $this->foreign->fresh()->stock_qty);
    }

    // ------------------------------------------------- 3. inactive product

    public function test_an_inactive_product_can_be_purchased_and_stays_inactive(): void
    {
        $this->postPurchase([$this->existing($this->cap, 4, 55)])->assertSessionHasNoErrors();

        $cap = $this->cap->fresh();
        $this->assertSame('draft', $cap->status);
        $this->assertSame(4, $cap->stock_qty);
    }

    // ----------------------------------------------------------- 4. stock

    public function test_stock_increases_by_the_purchased_quantity(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 5, 100)])->assertSessionHasNoErrors();

        $this->assertSame(15, $this->shirt->fresh()->stock_qty);
        $this->assertNotNull($this->shirt->fresh()->last_restocked_at);
        $item = PurchaseItem::sole();
        $this->assertSame(PurchaseItem::TYPE_EXISTING_SIMPLE, $item->item_type);
        $this->assertSame(5, $item->stock_applied);
        $this->assertSame('Linen Shirt', $item->item_name);
    }

    public function test_stock_is_added_on_top_of_negative_stock(): void
    {
        $this->shirt->update(['stock_qty' => -3]);

        $this->postPurchase([$this->existing($this->shirt, 2, 100)])->assertSessionHasNoErrors();

        $this->assertSame(-1, $this->shirt->fresh()->stock_qty);
    }

    // ------------------------------------------- 5-7. cost price + line cost

    public function test_cost_price_is_updated_when_the_checkbox_is_on(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 5, 120)])->assertSessionHasNoErrors();

        $this->assertSame('120.00', $this->shirt->fresh()->cost_price);
        $item = PurchaseItem::sole();
        $this->assertSame('120.00', $item->cost, 'actual purchase cost on the line');
        $this->assertTrue($item->cost_price_updated);
        $this->assertSame('100.00', $item->previous_cost_price);
    }

    public function test_cost_price_update_is_on_by_default_when_the_flag_is_not_sent(): void
    {
        $card = $this->existing($this->shirt, 1, 110);
        unset($card['update_cost_price']);

        $this->postPurchase([$card])->assertSessionHasNoErrors();

        $this->assertSame('110.00', $this->shirt->fresh()->cost_price);
    }

    public function test_cost_price_is_unchanged_when_the_checkbox_is_off(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 5, 120, ['update_cost_price' => false])])->assertSessionHasNoErrors();

        $this->assertSame('100.00', $this->shirt->fresh()->cost_price);
        $item = PurchaseItem::sole();
        $this->assertSame('120.00', $item->cost, 'actual purchase cost still recorded');
        $this->assertFalse($item->cost_price_updated);
        $this->assertSame('100.00', $item->previous_cost_price);
        $this->assertSame(15, $this->shirt->fresh()->stock_qty);
    }

    // ------------------------------------------------------- 8-9. selling price

    public function test_selling_price_is_unchanged_when_left_blank(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 1, 100, ['selling_price' => ''])])->assertSessionHasNoErrors();

        $this->assertSame('250.00', $this->shirt->fresh()->selling_price);
        $item = PurchaseItem::sole();
        $this->assertNull($item->new_selling_price);
        $this->assertSame('250.00', $item->previous_selling_price);
    }

    public function test_selling_price_is_updated_by_a_user_with_products_update(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 1, 100, ['selling_price' => 279.5])])->assertSessionHasNoErrors();

        $this->assertSame('279.50', $this->shirt->fresh()->selling_price);
        $item = PurchaseItem::sole();
        $this->assertSame('279.50', $item->new_selling_price);
        $this->assertSame('250.00', $item->previous_selling_price);
    }

    public function test_selling_price_change_without_products_update_is_rejected_by_the_server(): void
    {
        $before = $this->snapshot();

        $this->actingAs($this->buyer)
            ->postPurchase([$this->existing($this->shirt, 3, 120, ['selling_price' => 300])])
            ->assertSessionHasErrors('items.0.selling_price');

        $this->assertSame($before, $this->snapshot(), 'nothing saved: no bill, no stock, no price change');

        // The same user can still buy it when the selling price is left blank
        $this->actingAs($this->buyer)->postPurchase([$this->existing($this->shirt, 3, 120)])->assertSessionHasNoErrors();
        $shirt = $this->shirt->fresh();
        $this->assertSame([13, '120.00', '250.00'], [$shirt->stock_qty, $shirt->cost_price, $shirt->selling_price]);
    }

    public function test_purchasing_needs_purchases_create(): void
    {
        $before = $this->snapshot();

        $this->actingAs($this->viewer)->postPurchase([$this->existing($this->shirt, 1, 100)])->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    // -------------------------------------------------------------- 10. GST

    public function test_line_gst_is_saved_without_changing_the_product_gst_rate(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 4, 125, ['gst_percent' => 18])])->assertSessionHasNoErrors();

        $item = PurchaseItem::sole();
        $this->assertSame(['18.00', '500.00', '90.00', '590.00'], [$item->gst_percent, $item->subtotal, $item->gst_amount, $item->total]);
        $this->assertSame('12.00', $this->shirt->fresh()->tax_rate);
    }

    // --------------------------------------------------- 11 + 14. mixed + totals

    public function test_mixed_bill_with_expense_new_and_existing_products_and_server_totals(): void
    {
        $this->postPurchase([
            ['mode' => 'expense', 'name' => 'Courier', 'qty' => 1, 'cost' => 150, 'gst_percent' => 18, 'total' => 1],
            ['mode' => 'new_simple', 'name' => 'Denim Jacket', 'qty' => 2, 'cost' => 800, 'gst_percent' => 12, 'selling_price' => 1500, 'category_id' => $this->category->id],
            ['mode' => 'new_variable', 'name' => 'Kurti', 'gst_percent' => 5,
                'attributes' => [['name' => 'Size', 'values' => ['S', 'M']]],
                'variants' => [['attributes' => ['Size' => 'S'], 'qty' => 3, 'cost' => 200, 'selling_price' => 450], ['attributes' => ['Size' => 'M'], 'qty' => 0, 'cost' => 200, 'selling_price' => 450]]],
            $this->existing($this->shirt, 5, 110, ['gst_percent' => 12, 'subtotal' => 9999]),
            $this->existing($this->cap, 10, 45.5, ['gst_percent' => 0, 'update_cost_price' => false]),
        ])->assertSessionHasNoErrors();

        $purchase = Purchase::sole();
        $items = $purchase->items()->get();
        $this->assertSame(['expense', 'new_simple', 'new_variable', 'existing_simple', 'existing_simple'], $items->pluck('item_type')->all());
        $this->assertSame([1, 2, 3, 4, 5], $items->pluck('group_no')->all());
        $this->assertSame(['177.00', '1792.00', '630.00', '616.00', '455.00'], $items->pluck('total')->all(), 'client-sent totals are ignored');

        // 150+1600+600+550+455 = 3355 ; GST 27+192+30+66+0 = 315
        $this->assertSame(['3355.00', '315.00', '3670.00'], [$purchase->subtotal, $purchase->gst_amount, $purchase->total]);
        $this->assertSame((string) $items->sum('total'), (string) (float) $purchase->total);

        $this->assertSame([15, '110.00'], [$this->shirt->fresh()->stock_qty, $this->shirt->fresh()->cost_price]);
        $this->assertSame([10, '50.00'], [$this->cap->fresh()->stock_qty, $this->cap->fresh()->cost_price]);
        $this->assertSame(2, Product::where('name', 'Denim Jacket')->sole()->stock_qty);
        $this->assertSame(3, ProductVariant::whereHas('product', fn ($q) => $q->where('name', 'Kurti'))->sole()->stock_qty);
    }

    public function test_existing_products_can_be_added_while_editing_a_bill(): void
    {
        $this->postPurchase([['mode' => 'expense', 'name' => 'Packing', 'qty' => 1, 'cost' => 40]])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $expense = $purchase->items()->sole();

        $this->putPurchase($purchase, [
            ['mode' => 'expense', 'id' => $expense->id, 'name' => 'Packing', 'qty' => 1, 'cost' => 40],
            $this->existing($this->shirt, 2, 105),
        ])->assertSessionHasNoErrors();

        $this->assertSame(12, $this->shirt->fresh()->stock_qty);
        $this->assertSame('250.00', $purchase->fresh()->total);
    }

    // ------------------------------------------------------- 12. editing qty

    public function test_editing_quantity_moves_stock_by_the_difference_and_line_edits_leave_product_prices_alone(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 5, 120)])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $line = $purchase->items()->sole();
        $this->assertSame(15, $this->shirt->fresh()->stock_qty);

        $this->putPurchase($purchase, [['mode' => 'saved_product', 'id' => $line->id, 'qty' => 8, 'cost' => 130, 'gst_percent' => 5]])->assertSessionHasNoErrors();
        $this->assertSame(18, $this->shirt->fresh()->stock_qty);

        $this->putPurchase($purchase, [['mode' => 'saved_product', 'id' => $line->id, 'qty' => 3, 'cost' => 130, 'gst_percent' => 5]])->assertSessionHasNoErrors();
        $shirt = $this->shirt->fresh();
        $this->assertSame(13, $shirt->stock_qty);
        $this->assertSame(['120.00', '250.00', '12.00'], [$shirt->cost_price, $shirt->selling_price, $shirt->tax_rate],
            'cost / GST edits change only the line; the product keeps the cost set at first save');

        $line->refresh();
        $this->assertSame([3, 3, '130.00', '5.00', '409.50'], [$line->qty, $line->stock_applied, $line->cost, $line->gst_percent, $line->total]);
        $this->assertSame('409.50', $purchase->fresh()->total);
    }

    public function test_a_saved_existing_product_line_cannot_be_removed_and_the_bill_cannot_be_deleted(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 5, 100), ['mode' => 'expense', 'name' => 'Courier', 'qty' => 1, 'cost' => 50]])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $expense = $purchase->items()->where('item_type', 'expense')->sole();

        $this->putPurchase($purchase, [['mode' => 'expense', 'id' => $expense->id, 'name' => 'Courier', 'qty' => 1, 'cost' => 50]])
            ->assertSessionHasErrors('items');
        $this->assertSame(15, $this->shirt->fresh()->stock_qty);

        $this->delete(self::URL . "/purchases/{$purchase->id}")->assertSessionHas('error');
        $this->assertNotNull($purchase->fresh());
    }

    public function test_saved_existing_lines_show_their_price_history_on_the_bill(): void
    {
        $this->postPurchase([$this->existing($this->shirt, 2, 120, ['selling_price' => 260])])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();

        $show = $this->props($this->get(self::URL . "/purchases/{$purchase->id}")->assertOk());
        $this->assertFalse($show['canDelete']);
        $this->assertSame('existing_simple', $show['cards'][0]['item_type']);
        $this->assertSame('saved_product', $show['cards'][0]['mode']);
        $this->assertEquals(['previous_cost_price' => 100, 'cost_price_updated' => true, 'previous_selling_price' => 250, 'new_selling_price' => 260],
            $show['cards'][0]['lines'][0]['price_changes']);

        $edit = $this->props($this->get(self::URL . "/purchases/{$purchase->id}/edit")->assertOk());
        $this->assertSame(12, $edit['cards'][0]['product']['stock_qty']);
    }

    // -------------------------------------------- 13. invalid + duplicate input

    public function test_invalid_existing_product_cards_are_rejected_and_nothing_is_saved(): void
    {
        $before = $this->snapshot();
        $cases = [
            'missing product' => [[['mode' => 'existing_simple', 'qty' => 1, 'cost' => 100]], 'items.0.product_id'],
            'unknown product' => [[$this->existing($this->shirt, 1, 100, ['product_id' => 999999])], 'items.0.product_id'],
            'variable product' => [[$this->existing($this->saree, 1, 100)], 'items.0.product_id'],
            'qty 0' => [[$this->existing($this->shirt, 0, 100)], 'items.0.qty'],
            'negative cost' => [[$this->existing($this->shirt, 1, -5)], 'items.0.cost'],
            'missing cost' => [[$this->existing($this->shirt, 1, '')], 'items.0.cost'],
            'negative selling price' => [[$this->existing($this->shirt, 1, 100, ['selling_price' => -1])], 'items.0.selling_price'],
            'GST over 100' => [[$this->existing($this->shirt, 1, 100, ['gst_percent' => 101])], 'items.0.gst_percent'],
            'bad cost flag' => [[$this->existing($this->shirt, 1, 100, ['update_cost_price' => 'maybe'])], 'items.0.update_cost_price'],
            'saved id on an existing card' => [[$this->existing($this->shirt, 1, 100, ['id' => 1])], 'items.0.id'],
            'same product twice' => [[$this->existing($this->shirt, 1, 100), $this->existing($this->shirt, 2, 100)], 'items.1.product_id'],
            'valid existing card + invalid expense card' => [[$this->existing($this->shirt, 1, 100), ['mode' => 'expense', 'name' => '', 'qty' => 1, 'cost' => 1]], 'items.1.name'],
            'valid existing card + duplicate new product name' => [[$this->existing($this->shirt, 1, 100), ['mode' => 'new_simple', 'name' => 'linen shirt', 'qty' => 1, 'cost' => 1, 'selling_price' => 2]], 'items.1.name'],
        ];

        foreach ($cases as $label => [$items, $errorKey]) {
            $this->postPurchase($items)->assertSessionHasErrors($errorKey, null, 'default');
            $this->assertSame($before, $this->snapshot(), "nothing saved for: $label");
        }
    }

    public function test_a_repeated_edit_cannot_add_the_same_existing_product_twice(): void
    {
        $this->postPurchase([['mode' => 'expense', 'name' => 'Packing', 'qty' => 1, 'cost' => 40]])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $expenseId = $purchase->items()->sole()->id;
        $payload = [['mode' => 'expense', 'id' => $expenseId, 'name' => 'Packing', 'qty' => 1, 'cost' => 40], $this->existing($this->shirt, 4, 100)];

        $this->putPurchase($purchase, $payload)->assertSessionHasNoErrors();

        // Double submit of the same form: the now-saved line is missing from the stale payload -> rejected
        $this->putPurchase($purchase, $payload)->assertSessionHasErrors(['items' => 'Product items can\'t be removed from a purchase yet ("Linen Shirt").']);

        // Fresh form that keeps the saved line AND adds the same product again -> rejected as a duplicate
        $savedLine = $purchase->items()->where('item_type', 'existing_simple')->sole();
        $this->putPurchase($purchase, [
            $payload[0],
            ['mode' => 'saved_product', 'id' => $savedLine->id, 'qty' => 4, 'cost' => 100, 'gst_percent' => 0],
            $this->existing($this->shirt, 4, 100),
        ])->assertSessionHasErrors(['items.2.product_id']);

        $this->assertSame(14, $this->shirt->fresh()->stock_qty, 'stock added once');
        $this->assertSame(1, $purchase->items()->where('item_type', 'existing_simple')->count());
    }

    // ---------------------------------------------------- 15. transactions

    public function test_a_failure_part_way_through_saving_rolls_everything_back(): void
    {
        $before = $this->snapshot();
        $shirtBefore = $this->shirt->fresh()->only(['stock_qty', 'cost_price', 'selling_price', 'last_restocked_at']);

        // The existing-product line is written first (stock + prices updated), then the next line fails.
        PurchaseItem::creating(function (PurchaseItem $item) {
            if ($item->item_name === 'BOOM') {
                throw new RuntimeException('Simulated failure while saving the second line');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->postPurchase([
                $this->existing($this->shirt, 5, 140, ['selling_price' => 300]),
                ['mode' => 'expense', 'name' => 'BOOM', 'qty' => 1, 'cost' => 1],
            ]);
            $this->fail('The simulated failure should have been thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure while saving the second line', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot(), 'no purchase or items left behind');
        $this->assertEquals($shirtBefore, $this->shirt->fresh()->only(['stock_qty', 'cost_price', 'selling_price', 'last_restocked_at']),
            'stock and prices rolled back');
    }

    // ------------------------------------------------------------- migration

    public function test_the_migration_is_reversible_and_refuses_once_existing_lines_exist(): void
    {
        // The former migration 000034 (existing_simple + audit columns) is now part of 000032,
        // which creates purchase_items; its rollback guard moved there unchanged.
        $migration = $this->migrationInstance(database_path('migrations/2024_01_01_000032_create_purchase_items_table.php'));
        $columns = ['previous_cost_price', 'cost_price_updated', 'previous_selling_price', 'new_selling_price'];

        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumns('purchase_items', $columns));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('purchase_items'));
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('purchase_items', $columns));

        $this->postPurchase([$this->existing($this->shirt, 1, 100)])->assertSessionHasNoErrors();
        try {
            $migration->down();
            $this->fail('Rollback should be refused while existing-product lines exist.');
        } catch (RuntimeException $e) {
            $this->assertSame('Cannot roll back: purchases already contain existing-product lines.', $e->getMessage());
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('purchase_items', $columns));
        $this->assertSame(1, PurchaseItem::where('item_type', 'existing_simple')->count());
    }

    // ---------------------------------------------------------------- helpers

    private function user(Organization $org, string $email): User
    {
        return User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => $email, 'email' => $email, 'password' => 'password']);
    }

    private function product(array $attributes): Product
    {
        return Product::create($attributes + [
            'store_id' => $this->store->id, 'type' => 'simple', 'tax_rate' => 0, 'stock_qty' => 0,
            'low_stock_threshold' => 5, 'status' => 'active', 'cost_price' => 10, 'selling_price' => 20,
        ]);
    }

    private function existing(Product $product, $qty, $cost, array $over = []): array
    {
        return $over + [
            'mode' => 'existing_simple',
            'product_id' => $product->id,
            'qty' => $qty,
            'cost' => $cost,
            'gst_percent' => 0,
            'update_cost_price' => true,
            'selling_price' => null,
        ];
    }

    private function postPurchase(array $items): TestResponse
    {
        return $this->post(self::URL . '/purchases', ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => $items]);
    }

    private function putPurchase(Purchase $purchase, array $items): TestResponse
    {
        return $this->put(self::URL . "/purchases/{$purchase->id}", ['supplier' => 'Test Supplier', 'purchase_date' => now()->toDateString(), 'items' => $items]);
    }

    private function search(string $q): TestResponse
    {
        return $this->getJson(self::URL . '/purchases/product-search?q=' . urlencode($q))->assertOk();
    }

    private function searchIds(string $q): array
    {
        return array_column($this->search($q)->json('products'), 'id');
    }

    /** Everything a purchase could touch. */
    private function snapshot(): array
    {
        return [
            'purchases' => Purchase::count(),
            'items' => PurchaseItem::count(),
            'products' => Product::orderBy('id')->get(['id', 'stock_qty', 'cost_price', 'selling_price', 'tax_rate', 'status'])->toArray(),
            'variants' => ProductVariant::orderBy('id')->get(['id', 'stock_qty', 'cost_price', 'price'])->toArray(),
        ];
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }
}
