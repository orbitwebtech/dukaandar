<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1 stock ledger, end to end: the history starts (opening balances), then every kind of stock change runs - product
 * form, import, Adjust Stock, purchases (new, existing, line edits, archived product), orders (create, edit, quick
 * status changes, delete, archived product) - and afterwards EVERY stock row of the store reconciles:
 * stock_qty = sum(quantity_change) = balance_after of its latest row; each balance chains; no zero rows.
 */
class StockLedgerReconciliationTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    public function test_after_a_mixed_sequence_of_every_stock_source_every_stock_row_reconciles(): void
    {
        $this->migrationInstance(database_path('migrations/2024_01_01_000039_record_opening_stock_balances.php'))->up();
        $s = $this->s();

        // product form + import
        $this->post("$s/products", ['name' => 'Mug', 'sku' => 'MUG', 'type' => 'simple', 'barcode' => '', 'category_id' => null, 'description' => '', 'cost_price' => 5.5,
            'tax_rate' => 0, 'selling_price' => 9.5, 'stock_qty' => 12, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []])->assertSessionHasNoErrors();
        $this->post("$s/products/import", ['file' => UploadedFile::fake()->createWithContent('p.csv',
            "type,name,sku,stock_qty,selling_price,status\nsimple,Imported Lamp,LAMP,6,49.5,active\n")])->assertRedirect();
        $this->put("$s/products/{$this->shirt->id}", $this->productForm($this->shirt, ['stock_qty' => 52]))->assertSessionHasNoErrors();
        $form = $this->productForm($this->saree);
        $form['variants'][2]['stock_qty'] = 17; // green 20 -> 17
        $this->put("$s/products/{$this->saree->id}", $form)->assertSessionHasNoErrors();

        // Adjust Stock
        $this->post("$s/products/{$this->cap->id}/adjust-stock", ['variant_id' => null, 'direction' => 'increase', 'quantity' => 4, 'reason' => 'found_in_count'])->assertSessionHas('success');
        $this->post("$s/products/{$this->saree->id}/adjust-stock", ['variant_id' => $this->blue->id, 'direction' => 'decrease', 'quantity' => 2, 'reason' => 'damaged'])->assertSessionHas('success');

        // purchases
        $bill = $this->createPurchase([$this->existingSimpleCard($this->shirt, 5), $this->existingVariableCard($this->saree, [[$this->red, 3]])]);
        $lines = $bill->items()->orderBy('id')->get();
        $this->put("$s/purchases/{$bill->id}", $this->purchasePayload([
            ['mode' => 'saved_product', 'id' => $lines[0]->id, 'qty' => 8, 'cost' => 45.5, 'gst_percent' => 0],
            ['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $lines[1]->id, 'qty' => 1, 'cost' => 150.75]]],
        ]))->assertSessionHasNoErrors();
        $this->createPurchase([['mode' => 'new_simple', 'name' => 'Bought Bottle', 'sku' => 'BOTTLE', 'qty' => 9, 'cost' => 3.5, 'selling_price' => 7.5, 'gst_percent' => 0]]);

        // orders
        $o1 = $this->createOrder([$this->line($this->shirt, 3), $this->line($this->saree, 2, $this->red), $this->line(Product::where('sku', 'MUG')->sole(), 1)]);
        $this->put("$s/orders/{$o1->id}", $this->orderPayload([$this->line($this->shirt, 1), $this->line($this->saree, 2, $this->blue)]))->assertSessionHasNoErrors();
        $o2 = $this->createOrder([$this->line($this->cap, 2), $this->line($this->saree, 1, $this->green)], ['status' => 'confirmed']);
        $this->quick($o2, 'delivered')->assertSessionHas('success');
        $this->quick($o2, 'confirmed')->assertSessionHas('success');
        $this->quick($o2, 'delivered')->assertSessionHas('success');
        $o3 = $this->createOrder([$this->line(Product::where('sku', 'LAMP')->sole(), 2)]);

        // archived products keep moving: the lamp is archived (it has an order), then its order is deleted
        $this->delete("$s/products/" . Product::where('sku', 'LAMP')->sole()->id)->assertSessionHas('success');
        $this->delete("$s/orders/{$o3->id}")->assertSessionHas('success');
        // and the shirt (purchase history) is archived, then its purchase line is edited (D3)
        $this->delete("$s/products/{$this->shirt->id}")->assertSessionHas('success');
        $lines = $bill->items()->orderBy('id')->get();
        $this->put("$s/purchases/{$bill->id}", $this->purchasePayload([
            ['mode' => 'saved_product', 'id' => $lines[0]->id, 'qty' => 6, 'cost' => 45.5, 'gst_percent' => 0],
            ['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $lines[1]->id, 'qty' => 1, 'cost' => 150.75]]],
        ]))->assertSessionHasNoErrors();
        $this->delete("$s/orders/{$o1->id}")->assertSessionHas('success');

        // ---- every stock row of the store reconciles
        $simple = Product::withTrashed()->where('store_id', $this->store->id)->where('type', 'simple')->get();
        $variants = ProductVariant::where('store_id', $this->store->id)->get();
        $this->assertSame(['BOTTLE', 'CAP', 'LAMP', 'MUG', 'SHIRT'], $simple->pluck('sku')->sort()->values()->all());
        $this->assertCount(3, $variants);
        foreach ([...$simple, ...$variants] as $row) {
            $this->assertChains($row, 0);
        }
        $this->assertSame(0, StockMovement::where('quantity_change', 0)->count());
        $this->assertSame(0, StockMovement::whereNull('variant_id')->whereIn('product_id', Product::withTrashed()->where('type', 'variable')->pluck('id'))->count(),
            'no row on a variable product itself');

        // spot checks of the expected kinds of rows
        $types = StockMovement::pluck('type')->unique()->sort()->values()->all();
        $this->assertSame(['import', 'initial_stock', 'manual_decrease', 'manual_increase', 'opening_balance', 'order_edit', 'product_edit', 'purchase', 'purchase_edit', 'sale', 'sale_reversal'], $types);
    }
}
