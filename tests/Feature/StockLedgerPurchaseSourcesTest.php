<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockMovement;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1 stock ledger, purchase sources: new simple / variable products (S14/S15), stock added to existing products and
 * variants (S16/S17), quantity edits of saved lines (S18), expense -> product conversion (S19), and D3: a saved line
 * of an ARCHIVED product now moves that product's stock too (stock and stock_applied stay consistent).
 */
class StockLedgerPurchaseSourcesTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    private function editLines(Purchase $purchase, array $cards)
    {
        return $this->put($this->s() . "/purchases/{$purchase->id}", $this->purchasePayload($cards));
    }

    private function savedSimple(PurchaseItem $line, int $qty): array
    {
        return ['mode' => 'saved_product', 'id' => $line->id, 'qty' => $qty, 'cost' => (float) $line->cost, 'gst_percent' => 0];
    }

    public function test_a_new_simple_product_bought_on_a_bill_records_its_purchase(): void
    {
        $purchase = $this->createPurchase([['mode' => 'new_simple', 'name' => 'Bought Mug', 'sku' => 'BMUG', 'qty' => 6, 'cost' => 30.5, 'selling_price' => 60.5, 'gst_percent' => 0]]);
        $mug = Product::where('sku', 'BMUG')->sole();

        $this->assertSame([['purchase', 6, 6]], $this->ledgerOf($mug));
        $m = $this->movementsOf($mug)->sole();
        $this->assertSame([$purchase->id, "Purchase #{$purchase->id}", $this->owner->id], [(int) $m->purchase_id, $m->reference_label, (int) $m->user_id]);
    }

    public function test_a_new_variable_product_records_each_variant_bought(): void
    {
        $this->createPurchase([['mode' => 'new_variable', 'name' => 'Bought Kurti', 'gst_percent' => 0,
            'attributes' => [['name' => 'Size', 'values' => ['S', 'M']]],
            'variants' => [['attributes' => ['Size' => 'S'], 'qty' => 3, 'cost' => 200.5, 'selling_price' => 450.5], ['attributes' => ['Size' => 'M'], 'qty' => 0, 'cost' => 200.5, 'selling_price' => 450.5]]]]);
        $kurti = Product::where('name', 'Bought Kurti')->sole()->load('variants');

        $this->assertCount(1, $kurti->variants, 'zero-qty variants are not created');
        $this->assertSame([['purchase', 3, 3]], $this->ledgerOf($kurti->variants->sole()));
        $this->assertSame('Size: S', $this->movementsOf($kurti->variants->sole())->sole()->variant_label);
        $this->assertSame([], $this->ledgerOf($kurti));
    }

    public function test_stock_added_to_existing_products_and_variants_is_recorded_from_the_locked_value(): void
    {
        $this->createPurchase([$this->existingSimpleCard($this->shirt, 5), $this->existingVariableCard($this->saree, [[$this->red, 3], [$this->blue, 0]])]);

        $this->assertSame([['purchase', 5, 55]], $this->ledgerOf($this->shirt));
        $this->assertSame([['purchase', 3, 23]], $this->ledgerOf($this->red));
        $this->assertSame([], $this->ledgerOf($this->blue), 'blank / zero rows are skipped');
        $this->assertChains($this->shirt, 50);
        $this->assertChains($this->red, 20);
    }

    public function test_quantity_edits_of_saved_lines_record_purchase_edit(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->shirt, 5)]);
        $line = $purchase->items()->sole();
        $this->editLines($purchase, [$this->savedSimple($line, 7)])->assertSessionHasNoErrors();
        $this->editLines($purchase, [$this->savedSimple($line->fresh(), 4)])->assertSessionHasNoErrors();

        $this->assertSame([['purchase', 5, 55], ['purchase_edit', 2, 57], ['purchase_edit', -3, 54]], $this->ledgerOf($this->shirt));
        $this->assertSame(4, (int) $line->fresh()->stock_applied);
        $this->assertChains($this->shirt, 50);

        $variantBill = $this->createPurchase([$this->existingVariableCard($this->saree, [[$this->green, 2]])]);
        $vline = $variantBill->items()->sole();
        $this->editLines($variantBill, [['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $vline->id, 'qty' => 5, 'cost' => 150.75]]]])->assertSessionHasNoErrors();
        $this->assertSame([['purchase', 2, 22], ['purchase_edit', 3, 25]], $this->ledgerOf($this->green));
    }

    public function test_an_expense_line_converted_to_a_product_records_its_purchase(): void
    {
        $purchase = $this->createPurchase([['mode' => 'expense', 'name' => 'Packing tape', 'qty' => 2, 'cost' => 15.5, 'gst_percent' => 0]]);
        $line = $purchase->items()->sole();
        $this->editLines($purchase, [['mode' => 'new_simple', 'id' => $line->id, 'name' => 'Tape Roll', 'sku' => 'TAPE', 'qty' => 2, 'cost' => 15.5, 'selling_price' => 25.5, 'gst_percent' => 0]])->assertSessionHasNoErrors();

        $tape = Product::where('sku', 'TAPE')->sole();
        $this->assertSame([['purchase', 2, 2]], $this->ledgerOf($tape));
        $this->assertSame($purchase->id, (int) $this->movementsOf($tape)->sole()->purchase_id);
    }

    public function test_d3_editing_a_saved_line_of_an_archived_simple_product_moves_its_stock(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->shirt, 4)]);   // 50 -> 54
        $line = $purchase->items()->sole();
        $this->delete($this->s() . "/products/{$this->shirt->id}")->assertSessionHas('success'); // purchase history: archived
        $this->assertTrue(Product::withTrashed()->find($this->shirt->id)->trashed());
        $restockedBefore = Product::withTrashed()->find($this->shirt->id)->last_restocked_at;
        $this->travel(5)->minutes();

        $this->editLines($purchase, [$this->savedSimple($line, 7)])->assertSessionHasNoErrors();   // +3
        $this->editLines($purchase, [$this->savedSimple($line->fresh(), 5)])->assertSessionHasNoErrors(); // -2

        $shirt = Product::withTrashed()->find($this->shirt->id);
        $this->assertSame(55, (int) $shirt->stock_qty, 'stock moved with the line (it used to stay at 54)');
        $this->assertSame(5, (int) $line->fresh()->stock_applied, 'stock_applied and the stock agree');
        $this->assertSame([['purchase', 4, 54], ['purchase_edit', 3, 57], ['purchase_edit', -2, 55]], $this->ledgerOf($shirt));
        $this->assertTrue($shirt->last_restocked_at->gt($restockedBefore), 'the restock date of an archived product is updated too');
        $this->assertChains($shirt, 50);
    }

    public function test_d3_editing_a_saved_line_of_an_archived_variable_product_moves_the_variant(): void
    {
        $purchase = $this->createPurchase([$this->existingVariableCard($this->saree, [[$this->red, 2]])]);
        $line = $purchase->items()->sole();
        $this->saree->delete(); // archive the variable product
        $this->editLines($purchase, [['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $line->id, 'qty' => 5, 'cost' => 150.75]]]])->assertSessionHasNoErrors();

        $this->assertSame(25, (int) $this->red->fresh()->stock_qty);
        $this->assertSame([['purchase', 2, 22], ['purchase_edit', 3, 25]], $this->ledgerOf($this->red));
        $this->assertSame(5, (int) $line->fresh()->stock_applied);
    }

    public function test_a_refused_purchase_records_nothing(): void
    {
        // the same product twice on one bill is refused
        $this->post($this->s() . '/purchases', $this->purchasePayload([$this->existingSimpleCard($this->shirt, 1), $this->existingSimpleCard($this->shirt, 2)]))
            ->assertSessionHasErrors();
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
    }
}
