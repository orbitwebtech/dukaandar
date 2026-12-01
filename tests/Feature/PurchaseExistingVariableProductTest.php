<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Phase 6b: adding stock to EXISTING variants of an existing variable product.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class PurchaseExistingVariableProductTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const URL = '/store/store-a';

    private User $owner;
    private User $buyer;            // purchases.create + purchases.update, NO products.update
    private Store $store;
    private Store $otherStore;
    private Product $saree;         // variable, active, GST rate 5, parent stock 0
    private ProductVariant $red;    // cost 500, price 900, stock 3
    private ProductVariant $blue;   // cost 550, price 950, stock 0
    private ProductVariant $green;  // no cost, price 1000, stock -2
    private Product $lehenga;       // variable, draft (inactive)
    private ProductVariant $lehengaV;
    private Product $kurta;         // another variable product of the same store
    private ProductVariant $kurtaV;
    private Product $shirt;         // simple
    private Product $foreign;       // variable, other store
    private ProductVariant $foreignV;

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

        $this->saree = $this->variable($this->store, 'Silk Saree', 'SAREE', ['tax_rate' => 5]);
        $this->red = $this->variant($this->saree, ['Color' => 'Red', 'Fabric' => 'Silk'], 'SAREE-RED', '8901000000011', 500, 900, 3, true);
        $this->blue = $this->variant($this->saree, ['Color' => 'Blue', 'Fabric' => 'Silk'], 'SAREE-BLUE', '8901000000028', 550, 950, 0);
        $this->green = $this->variant($this->saree, ['Color' => 'Green', 'Fabric' => 'Silk'], 'SAREE-GREEN', null, null, 1000, -2);
        $this->lehenga = $this->variable($this->store, 'Bridal Lehenga', 'LEH', ['status' => 'draft']);
        $this->lehengaV = $this->variant($this->lehenga, ['Size' => 'M'], 'LEH-M', null, 3000, 6000, 1);
        $this->kurta = $this->variable($this->store, 'Cotton Kurta', 'KURTA');
        $this->kurtaV = $this->variant($this->kurta, ['Size' => 'L'], 'KURTA-L', null, 200, 450, 4);
        $this->shirt = Product::create(['store_id' => $this->store->id, 'name' => 'Linen Shirt', 'sku' => 'SHIRT-01', 'type' => 'simple', 'cost_price' => 100,
            'selling_price' => 250, 'tax_rate' => 12, 'stock_qty' => 10, 'low_stock_threshold' => 5, 'status' => 'active']);
        $this->foreign = $this->variable($this->otherStore, 'Silk Saree Store B', 'SAREE-B');
        $this->foreignV = $this->variant($this->foreign, ['Color' => 'Red'], 'SAREE-B-RED', '8901000000099', 480, 880, 6);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------- 1-3. selection + display

    public function test_search_finds_variable_products_by_name_sku_and_variant_codes(): void
    {
        $this->assertSame([$this->saree->id], $this->searchIds('silk saree'), 'name; the other store\'s "Silk Saree Store B" is excluded');
        $this->assertSame([$this->saree->id], $this->searchIds('SAREE'), 'parent SKU (the other store\'s SAREE-B is excluded)');

        $byVariantSku = $this->search('SAREE-BLUE')->json('products.0');
        $this->assertSame([$this->saree->id, true, $this->blue->id], [$byVariantSku['id'], $byVariantSku['exact'], $byVariantSku['matched_variant_id']],
            'a variant SKU finds its product, flagged exact, with the matched variant');
        $byScan = $this->search('8901000000011')->json('products.0');
        $this->assertSame([$this->saree->id, true, $this->red->id], [$byScan['id'], $byScan['exact'], $byScan['matched_variant_id']], 'variant barcode scan');

        $this->assertSame([], $this->searchIds('8901000000099'), "another store's variant barcode");
        $this->assertSame([$this->lehenga->id], $this->searchIds('lehenga'), 'draft (inactive) variable products are listed');
        $this->assertFalse($this->search('silk saree')->json('products.0.exact'));
    }

    public function test_search_returns_every_variant_with_attributes_codes_stock_and_prices(): void
    {
        $p = $this->search('silk saree')->json('products.0');

        $this->assertSame('variable', $p['type']);
        $this->assertEquals(5, $p['tax_rate']);
        $this->assertSame(['Color: Red, Fabric: Silk', 'Color: Blue, Fabric: Silk', 'Color: Green, Fabric: Silk'], array_column($p['variants'], 'label'));
        $this->assertEquals([
            'id' => $this->red->id, 'label' => 'Color: Red, Fabric: Silk', 'attributes' => ['Color' => 'Red', 'Fabric' => 'Silk'],
            'sku' => 'SAREE-RED', 'barcode' => '8901000000011', 'stock_qty' => 3, 'cost_price' => 500, 'selling_price' => 900,
        ], $p['variants'][0]);
        $this->assertNull($p['variants'][2]['cost_price']);
        $this->assertSame(-2, $p['variants'][2]['stock_qty']);
    }

    // ------------------------------------------- 4-10. quantities, stock, costs

    public function test_several_variants_in_one_card_blank_and_zero_rows_skipped(): void
    {
        $this->postPurchase([$this->existingVar($this->saree, [
            [$this->red, 2, 520], [$this->blue, null, 560], [$this->green, 3, 610], ['variant' => $this->blue, 'qty' => 0],
        ])])->assertSessionHasErrors('items.0.variants.3.variant_id'); // blue listed twice -> rejected (see duplicate test)

        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 2, 520], [$this->blue, null, 560], [$this->green, 3, 610]])])
            ->assertSessionHasNoErrors();

        $lines = PurchaseItem::orderBy('id')->get();
        $this->assertSame([$this->red->id, $this->green->id], $lines->pluck('variant_id')->all(), 'only variants with qty > 0 get a line');
        $this->assertSame(['existing_variable', 'existing_variable'], $lines->pluck('item_type')->all());
        $this->assertSame([1, 1], $lines->pluck('group_no')->all());
        $this->assertSame([1, 2], $lines->pluck('sort_order')->all());
        $this->assertSame(['Color: Red, Fabric: Silk', 'Color: Green, Fabric: Silk'], $lines->pluck('variant_label')->all());
        $this->assertSame(['520.00', '610.00'], $lines->pluck('cost')->all(), 'actual purchase cost per variant');
        $this->assertSame([2, 3], $lines->pluck('stock_applied')->all());

        $this->assertSame([5, 0, 1], [$this->red->fresh()->stock_qty, $this->blue->fresh()->stock_qty, $this->green->fresh()->stock_qty],
            'red 3+2, blue untouched, green -2+3 (negative stock policy)');
        $this->assertSame(0, $this->saree->fresh()->stock_qty, 'parent stock stays 0');
        $this->assertNotNull($this->saree->fresh()->last_restocked_at);
        $this->assertSame(0, ProductVariant::where('product_id', $this->saree->id)->count() - 3, 'no variants created');
    }

    public function test_at_least_one_variant_needs_a_positive_quantity(): void
    {
        $before = $this->snapshot();

        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, null, 500], [$this->blue, 0, 550]])])
            ->assertSessionHasErrors(['items.0.variants' => 'Enter a quantity for at least one variant.']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_cost_price_update_on_and_off_per_variant(): void
    {
        $this->postPurchase([$this->existingVar($this->saree, [
            [$this->red, 1, 520, ['update_cost_price' => true]],
            [$this->blue, 1, 575, ['update_cost_price' => false]],
            [$this->green, 1, 600], // flag not sent -> on by default
        ])])->assertSessionHasNoErrors();

        $this->assertSame(['520.00', '550.00', '600.00'], [$this->red->fresh()->cost_price, $this->blue->fresh()->cost_price, $this->green->fresh()->cost_price]);
        $lines = PurchaseItem::orderBy('id')->get();
        $this->assertSame(['520.00', '575.00', '600.00'], $lines->pluck('cost')->all(), 'line keeps the actual cost either way');
        $this->assertSame([true, false, true], $lines->pluck('cost_price_updated')->all());
        $this->assertSame(['500.00', '550.00', null], $lines->pluck('previous_cost_price')->all());
    }

    // ------------------------------------------------------- 11-12. selling price

    public function test_selling_price_blank_keeps_it_and_a_value_updates_that_variant_only(): void
    {
        $this->postPurchase([$this->existingVar($this->saree, [
            [$this->red, 1, 500, ['selling_price' => '']],
            [$this->blue, 1, 550, ['selling_price' => 999.5]],
        ])])->assertSessionHasNoErrors();

        $this->assertSame(['900.00', '999.50', '1000.00'], [$this->red->fresh()->price, $this->blue->fresh()->price, $this->green->fresh()->price]);
        $lines = PurchaseItem::orderBy('id')->get();
        $this->assertSame([null, '999.50'], $lines->pluck('new_selling_price')->all());
        $this->assertSame(['900.00', '950.00'], $lines->pluck('previous_selling_price')->all());
    }

    public function test_selling_price_needs_products_update_even_in_a_crafted_request(): void
    {
        $before = $this->snapshot();

        $this->actingAs($this->buyer)->postPurchase([$this->existingVar($this->saree, [
            [$this->red, 2, 500],
            [$this->blue, 1, 550, ['selling_price' => 1200]],
        ])])->assertSessionHasErrors('items.0.variants.1.selling_price');
        $this->assertSame($before, $this->snapshot(), 'nothing saved: no stock, no prices, no bill');

        // Without a selling price the same user can buy
        $this->actingAs($this->buyer)->postPurchase([$this->existingVar($this->saree, [[$this->red, 2, 510], [$this->blue, 1, 550]])])
            ->assertSessionHasNoErrors();
        $this->assertSame([5, '510.00', '900.00'], [$this->red->fresh()->stock_qty, $this->red->fresh()->cost_price, $this->red->fresh()->price]);
        $this->assertSame('950.00', $this->blue->fresh()->price);
    }

    // ------------------------------------------------- 13-14. GST + inactive

    public function test_supplier_gst_is_on_the_lines_and_nothing_else_changes(): void
    {
        $redBefore = $this->red->fresh()->only(['sku', 'barcode', 'low_stock_threshold', 'is_default', 'product_id', 'store_id']);
        $redAttributes = $this->red->fresh()->getAttribute('attributes');
        $sareeBefore = $this->saree->fresh()->only(['name', 'sku', 'tax_rate', 'status', 'category_id', 'stock_qty', 'cost_price', 'selling_price']);

        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 4, 500], [$this->blue, 2, 550]], ['gst_percent' => 12])])->assertSessionHasNoErrors();

        $lines = PurchaseItem::orderBy('id')->get();
        $this->assertSame(['12.00', '12.00'], $lines->pluck('gst_percent')->all());
        $this->assertSame(['2000.00', '1100.00'], $lines->pluck('subtotal')->all());
        $this->assertSame(['240.00', '132.00'], $lines->pluck('gst_amount')->all());
        $this->assertSame(['2240.00', '1232.00'], $lines->pluck('total')->all());

        $this->assertEquals($sareeBefore, $this->saree->fresh()->only(array_keys($sareeBefore)), 'parent product (GST rate 5, stock 0, prices) unchanged');
        $this->assertEquals($redBefore, $this->red->fresh()->only(array_keys($redBefore)), 'variant details unchanged');
        $this->assertSame($redAttributes, $this->red->fresh()->getAttribute('attributes'));
    }

    public function test_an_inactive_variable_product_stays_inactive(): void
    {
        $this->postPurchase([$this->existingVar($this->lehenga, [[$this->lehengaV, 2, 3100]])])->assertSessionHasNoErrors();

        $this->assertSame('draft', $this->lehenga->fresh()->status);
        $this->assertSame(3, $this->lehengaV->fresh()->stock_qty);
    }

    // ---------------------------------------------------- 15. store / ownership

    public function test_other_store_products_and_foreign_variants_are_rejected(): void
    {
        $before = $this->snapshot();
        $cases = [
            'other store\'s product' => [$this->existingVar($this->foreign, [[$this->foreignV, 1, 1]]), 'items.0.product_id'],
            'other store\'s variant on our product' => [$this->existingVar($this->saree, [[$this->red, 1, 1], [$this->foreignV, 1, 1]]), 'items.0.variants.1.variant_id'],
            'variant of another product (same store)' => [$this->existingVar($this->saree, [[$this->kurtaV, 1, 1]]), 'items.0.variants.0.variant_id'],
            'unknown variant id' => [$this->existingVar($this->saree, [['variant_id' => 999999, 'qty' => 1, 'cost' => 1]]), 'items.0.variants.0.variant_id'],
            'simple product sent as variable' => [$this->existingVar($this->shirt, [[$this->red, 1, 1]]), 'items.0.product_id'],
            'variable product sent as simple' => [['mode' => 'existing_simple', 'product_id' => $this->saree->id, 'qty' => 1, 'cost' => 1], 'items.0.product_id'],
        ];

        foreach ($cases as $label => [$card, $errorKey]) {
            $this->postPurchase([$card])->assertSessionHasErrors($errorKey);
            $this->assertSame($before, $this->snapshot(), "nothing saved for: $label");
        }
        $this->assertSame(6, $this->foreignV->fresh()->stock_qty);
    }

    public function test_invalid_rows_are_rejected(): void
    {
        $before = $this->snapshot();
        $cases = [
            'no rows' => [$this->existingVar($this->saree, []), 'items.0.variants'],
            'missing product' => [['mode' => 'existing_variable', 'variants' => [['variant_id' => $this->red->id, 'qty' => 1, 'cost' => 1]]], 'items.0.product_id'],
            'qty without cost' => [$this->existingVar($this->saree, [[$this->red, 2, '']]), 'items.0.variants.0.cost'],
            'negative qty' => [$this->existingVar($this->saree, [[$this->red, -1, 1]]), 'items.0.variants.0.qty'],
            'negative cost' => [$this->existingVar($this->saree, [[$this->red, 1, -1]]), 'items.0.variants.0.cost'],
            'negative selling price' => [$this->existingVar($this->saree, [[$this->red, 1, 1, ['selling_price' => -5]]]), 'items.0.variants.0.selling_price'],
            'bad cost flag' => [$this->existingVar($this->saree, [[$this->red, 1, 1, ['update_cost_price' => 'maybe']]]), 'items.0.variants.0.update_cost_price'],
            'missing variant id' => [$this->existingVar($this->saree, [['qty' => 1, 'cost' => 1]]), 'items.0.variants.0.variant_id'],
            'saved id on the card' => [$this->existingVar($this->saree, [[$this->red, 1, 1]], ['id' => 1]), 'items.0.id'],
        ];

        foreach ($cases as $label => [$card, $errorKey]) {
            $this->postPurchase([$card])->assertSessionHasErrors($errorKey);
            $this->assertSame($before, $this->snapshot(), "nothing saved for: $label");
        }
    }

    // ------------------------------------------------------- 16. editing qty

    public function test_editing_quantities_moves_variant_stock_by_the_difference_only(): void
    {
        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 2, 520], [$this->green, 3, 610]])])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        [$redLine, $greenLine] = $purchase->items()->get()->all();
        $this->assertSame([5, 1], [$this->red->fresh()->stock_qty, $this->green->fresh()->stock_qty]);

        $this->putPurchase($purchase, [['mode' => 'saved_product', 'gst_percent' => 18, 'lines' => [
            ['id' => $redLine->id, 'qty' => 5, 'cost' => 530],   // +3
            ['id' => $greenLine->id, 'qty' => 1, 'cost' => 610], // -2
        ]]])->assertSessionHasNoErrors();

        $this->assertSame([8, -1, 0], [$this->red->fresh()->stock_qty, $this->green->fresh()->stock_qty, $this->blue->fresh()->stock_qty]);
        $this->assertSame(0, $this->saree->fresh()->stock_qty);
        $this->assertSame(['520.00', '610.00'], [$this->red->fresh()->cost_price, $this->green->fresh()->cost_price], 'line cost edits never touch the variant');
        $this->assertSame('5.00', $this->saree->fresh()->tax_rate);

        $redLine->refresh();
        $this->assertSame([5, 5, '530.00', '18.00', '3127.00'], [$redLine->qty, $redLine->stock_applied, $redLine->cost, $redLine->gst_percent, $redLine->total]);
        $this->assertSame('3846.80', $purchase->fresh()->total, '3127.00 + 719.80');
    }

    public function test_saved_variant_lines_cannot_be_removed_and_the_bill_cannot_be_deleted(): void
    {
        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 2, 520], [$this->green, 3, 610]])])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $redLine = $purchase->items()->orderBy('id')->first();

        $this->putPurchase($purchase, [['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $redLine->id, 'qty' => 2, 'cost' => 520]]]])
            ->assertSessionHasErrors('items');
        $this->assertSame(1, $this->green->fresh()->stock_qty);

        $this->delete(self::URL . "/purchases/{$purchase->id}")->assertSessionHas('error');
        $this->assertNotNull($purchase->fresh());
    }

    public function test_show_and_edit_pages_carry_variant_lines_and_price_history(): void
    {
        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 2, 520, ['selling_price' => 925]], [$this->blue, 1, 575, ['update_cost_price' => false]]])])
            ->assertSessionHasNoErrors();
        $purchase = Purchase::sole();

        $show = $this->props($this->get(self::URL . "/purchases/{$purchase->id}")->assertOk());
        $card = $show['cards'][0];
        $this->assertSame(['existing_variable', 'saved_product', false], [$card['item_type'], $card['mode'], $show['canDelete']]);
        $this->assertSame(['Color: Red, Fabric: Silk', 'Color: Blue, Fabric: Silk'], array_column($card['lines'], 'variant_label'));
        $this->assertEquals(['previous_cost_price' => 500, 'cost_price_updated' => true, 'previous_selling_price' => 900, 'new_selling_price' => 925], $card['lines'][0]['price_changes']);
        $this->assertEquals(['previous_cost_price' => 550, 'cost_price_updated' => false, 'previous_selling_price' => 950, 'new_selling_price' => null], $card['lines'][1]['price_changes']);

        $edit = $this->props($this->get(self::URL . "/purchases/{$purchase->id}/edit")->assertOk());
        $this->assertSame([5, 1], array_column(array_column($edit['cards'][0]['lines'], 'variant'), 'stock_qty'));
    }

    // ------------------------------------------- 17. duplicates + double submit

    public function test_duplicate_variants_and_duplicate_products_are_rejected(): void
    {
        $before = $this->snapshot();

        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 1, 500], [$this->red, 2, 500]])])
            ->assertSessionHasErrors(['items.0.variants.1.variant_id' => 'This variant is listed more than once.']);
        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 1, 500]]), $this->existingVar($this->saree, [[$this->blue, 1, 550]])])
            ->assertSessionHasErrors('items.1.product_id');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_double_submitted_edits_cannot_add_variant_stock_twice(): void
    {
        $this->postPurchase([['mode' => 'expense', 'name' => 'Packing', 'qty' => 1, 'cost' => 40]])->assertSessionHasNoErrors();
        $purchase = Purchase::sole();
        $expense = ['mode' => 'expense', 'id' => $purchase->items()->sole()->id, 'name' => 'Packing', 'qty' => 1, 'cost' => 40];
        $payload = [$expense, $this->existingVar($this->saree, [[$this->red, 4, 500]])];

        $this->putPurchase($purchase, $payload)->assertSessionHasNoErrors();
        $this->putPurchase($purchase, $payload)->assertSessionHasErrors('items'); // stale form: saved variant line missing

        $redLine = $purchase->items()->where('item_type', 'existing_variable')->sole();
        $this->putPurchase($purchase, [
            $expense,
            ['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $redLine->id, 'qty' => 4, 'cost' => 500]]],
            $this->existingVar($this->saree, [[$this->blue, 1, 550]]),
        ])->assertSessionHasErrors('items.2.product_id'); // same product added again

        $this->assertSame([7, 0], [$this->red->fresh()->stock_qty, $this->blue->fresh()->stock_qty], 'stock added once');
    }

    // ------------------------------------------------ 18-19. mixed + totals

    public function test_mixed_bill_with_every_item_type_and_server_totals(): void
    {
        $this->postPurchase([
            ['mode' => 'expense', 'name' => 'Courier', 'qty' => 1, 'cost' => 150, 'gst_percent' => 18, 'total' => 1],
            ['mode' => 'new_simple', 'name' => 'Denim Jacket', 'qty' => 2, 'cost' => 800, 'gst_percent' => 12, 'selling_price' => 1500],
            ['mode' => 'new_variable', 'name' => 'Kurti', 'gst_percent' => 5, 'attributes' => [['name' => 'Size', 'values' => ['S']]],
                'variants' => [['attributes' => ['Size' => 'S'], 'qty' => 3, 'cost' => 200, 'selling_price' => 450]]],
            ['mode' => 'existing_simple', 'product_id' => $this->shirt->id, 'qty' => 5, 'cost' => 110, 'gst_percent' => 12],
            $this->existingVar($this->saree, [[$this->red, 2, 505.20], [$this->blue, null, 1], [$this->green, 1, 600]], ['gst_percent' => 5, 'subtotal' => 1]),
        ])->assertSessionHasNoErrors();

        $purchase = Purchase::sole();
        $items = $purchase->items()->get();
        $this->assertSame(['expense', 'new_simple', 'new_variable', 'existing_simple', 'existing_variable', 'existing_variable'], $items->pluck('item_type')->all());
        $this->assertSame([1, 2, 3, 4, 5, 5], $items->pluck('group_no')->all());
        // 2 x 505.20 = 1010.40 + 5% 50.52 = 1060.92 ; 600 + 5% = 630
        $this->assertSame(['177.00', '1792.00', '630.00', '616.00', '1060.92', '630.00'], $items->pluck('total')->all());

        // subtotal 150+1600+600+550+1010.40+600 = 4510.40 ; GST 27+192+30+66+50.52+30 = 395.52
        $this->assertSame(['4510.40', '395.52', '4905.92'], [$purchase->subtotal, $purchase->gst_amount, $purchase->total]);
        $this->assertEqualsWithDelta((float) $items->sum('total'), (float) $purchase->total, 0.001);

        $this->assertSame([15, 5, 0, -1], [$this->shirt->fresh()->stock_qty, $this->red->fresh()->stock_qty, $this->blue->fresh()->stock_qty, $this->green->fresh()->stock_qty]);
        $this->assertSame(0, $this->saree->fresh()->stock_qty);
    }

    // ------------------------------------------------------ transactions

    public function test_a_failure_part_way_through_rolls_back_every_variant(): void
    {
        $before = $this->snapshot();
        PurchaseItem::creating(function (PurchaseItem $item) {
            if ($item->item_name === 'BOOM') {
                throw new RuntimeException('Simulated failure after the variant lines');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->postPurchase([
                $this->existingVar($this->saree, [[$this->red, 5, 700, ['selling_price' => 1500]], [$this->green, 5, 700]]),
                ['mode' => 'expense', 'name' => 'BOOM', 'qty' => 1, 'cost' => 1],
            ]);
            $this->fail('The simulated failure should have been thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure after the variant lines', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot(), 'stock, costs, prices and the bill all rolled back');
    }

    // --------------------------------------------------------- migration

    public function test_the_migration_is_reversible_and_refuses_once_variant_lines_exist(): void
    {
        // The former migration 000035 (existing_variable) is now part of 000032, which creates
        // purchase_items; its rollback guard moved there unchanged.
        $migration = $this->migrationInstance(database_path('migrations/2024_01_01_000032_create_purchase_items_table.php'));

        $migration->down();
        $this->assertFalse(Schema::hasTable('purchase_items'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('purchase_items'));
        $this->postPurchase([$this->existingVar($this->saree, [[$this->red, 1, 500]])])->assertSessionHasNoErrors();

        try {
            $migration->down();
            $this->fail('Rollback should be refused while existing-variant lines exist.');
        } catch (RuntimeException $e) {
            $this->assertSame('Cannot roll back: purchases already contain existing-variant lines.', $e->getMessage());
        }
        $this->assertSame(1, PurchaseItem::where('item_type', 'existing_variable')->count());
        $this->assertTrue(Schema::hasTable('purchase_items'));
    }

    // ---------------------------------------------------------- helpers

    private function user(Organization $org, string $email): User
    {
        return User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => $email, 'email' => $email, 'password' => 'password']);
    }

    private function variable(Store $store, string $name, string $sku, array $over = []): Product
    {
        return Product::create($over + ['store_id' => $store->id, 'name' => $name, 'sku' => $sku, 'type' => 'variable', 'cost_price' => null,
            'selling_price' => null, 'tax_rate' => 0, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active']);
    }

    private function variant(Product $product, array $attributes, string $sku, ?string $barcode, ?float $cost, float $price, int $stock, bool $default = false): ProductVariant
    {
        return ProductVariant::create(['product_id' => $product->id, 'store_id' => $product->store_id, 'sku' => $sku, 'barcode' => $barcode,
            'attributes' => $attributes, 'price' => $price, 'cost_price' => $cost, 'stock_qty' => $stock, 'low_stock_threshold' => 2, 'is_default' => $default]);
    }

    /** Rows: [variant, qty, cost, extra] or a raw row array. */
    private function existingVar(Product $product, array $rows, array $over = []): array
    {
        return $over + [
            'mode' => 'existing_variable',
            'product_id' => $product->id,
            'gst_percent' => 0,
            'variants' => array_map(function ($row) {
                if (array_is_list($row)) {
                    [$variant, $qty, $cost] = $row;
                    return ($row[3] ?? []) + ['variant_id' => $variant->id, 'qty' => $qty, 'cost' => $cost, 'update_cost_price' => true, 'selling_price' => null];
                }
                if (isset($row['variant'])) {
                    $row['variant_id'] = $row['variant']->id;
                    unset($row['variant']);
                }
                return $row;
            }, $rows),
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

    private function snapshot(): array
    {
        return [
            'purchases' => Purchase::count(),
            'items' => PurchaseItem::count(),
            'products' => Product::orderBy('id')->get(['id', 'stock_qty', 'cost_price', 'selling_price', 'tax_rate', 'status', 'last_restocked_at'])->toArray(),
            'variants' => ProductVariant::orderBy('id')->get(['id', 'product_id', 'stock_qty', 'cost_price', 'price', 'sku', 'barcode'])->toArray(),
        ];
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }
}
