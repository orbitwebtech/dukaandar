<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1 stock ledger, product-side sources: product create (S1), the edit form's stock fields (S2/S3, recorded as
 * product_edit - C3), variants added on edit (S4), conversions / zero-stock removals (S5/S6, nothing), Adjust Stock
 * (S7 - its existing rules are unchanged in P1; the actually applied change is recorded), CSV import (S8) and
 * duplicate (S9, nothing).
 */
class StockLedgerProductSourcesTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    private function newProductForm(array $over): array
    {
        return $over + ['barcode' => '', 'category_id' => null, 'description' => '', 'cost_price' => 10.5, 'tax_rate' => 0,
            'selling_price' => 20.5, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];
    }

    // ------------------------------------------------------------------ S1 product create

    public function test_a_simple_product_created_with_stock_records_its_initial_stock(): void
    {
        $this->post($this->s() . '/products', $this->newProductForm(['name' => 'Mug', 'sku' => 'MUG', 'type' => 'simple', 'stock_qty' => 7]))->assertSessionHasNoErrors();
        $mug = Product::where('sku', 'MUG')->sole();

        $this->assertSame([['initial_stock', 7, 7]], $this->ledgerOf($mug));
        $m = $this->movementsOf($mug)->sole();
        $this->assertSame([$this->owner->id, 'Ledger Owner', null, null], [(int) $m->user_id, $m->user_name, $m->reference_label, $m->reason]);
    }

    public function test_a_product_created_without_stock_records_nothing(): void
    {
        $this->post($this->s() . '/products', $this->newProductForm(['name' => 'Bowl', 'sku' => 'BOWL', 'type' => 'simple', 'stock_qty' => 0]))->assertSessionHasNoErrors();
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_variable_product_records_each_variant_created_with_stock_and_never_the_parent(): void
    {
        $variant = fn ($sku, $color, $stock) => ['sku' => $sku, 'barcode' => '', 'attributes' => [['key' => 'Color', 'value' => $color]], 'price' => 50.5, 'cost_price' => 20.25, 'stock_qty' => $stock, 'low_stock_threshold' => 5, 'is_default' => false];
        $this->post($this->s() . '/products', $this->newProductForm(['name' => 'Dupatta', 'sku' => 'DUP', 'type' => 'variable', 'selling_price' => null,
            'variants' => [$variant('DUP-R', 'Rose', 3), $variant('DUP-G', 'Grey', 0), $variant('DUP-B', 'Black', 5)]]))->assertSessionHasNoErrors();
        $dup = Product::where('sku', 'DUP')->sole();
        $v = fn ($sku) => ProductVariant::where('sku', $sku)->sole();

        $this->assertSame([['initial_stock', 3, 3]], $this->ledgerOf($v('DUP-R')));
        $this->assertSame([], $this->ledgerOf($v('DUP-G')));
        $this->assertSame([['initial_stock', 5, 5]], $this->ledgerOf($v('DUP-B')));
        $this->assertSame('Color: Rose', $this->movementsOf($v('DUP-R'))->sole()->variant_label);
        $this->assertSame([], $this->ledgerOf($dup), 'no row for the variable product itself');
    }

    // ------------------------------------------------------------------ S2/S3 edit form stock (C3: product_edit)

    public function test_editing_simple_stock_records_the_change_as_product_edit(): void
    {
        $this->put($this->s() . "/products/{$this->shirt->id}", $this->productForm($this->shirt, ['stock_qty' => 53]))->assertSessionHasNoErrors();
        $this->put($this->s() . "/products/{$this->shirt->id}", $this->productForm($this->shirt, ['stock_qty' => 49]))->assertSessionHasNoErrors();

        $this->assertSame([['product_edit', 3, 53], ['product_edit', -4, 49]], $this->ledgerOf($this->shirt));
        $this->assertSame(['product_edit', 'product_edit'], $this->movementsOf($this->shirt)->pluck('reason')->all());
        $this->assertChains($this->shirt, 50);
    }

    public function test_an_unchanged_save_records_nothing(): void
    {
        $this->put($this->s() . "/products/{$this->shirt->id}", $this->productForm($this->shirt))->assertSessionHasNoErrors();
        $this->put($this->s() . "/products/{$this->saree->id}", $this->productForm($this->saree))->assertSessionHasNoErrors();
        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_edit_made_while_stock_changed_records_the_change_actually_applied(): void
    {
        $form = $this->productForm($this->shirt, ['stock_qty' => 45]); // opened at 50, typed 45: -5
        $this->createOrder([$this->line($this->shirt, 3)]);           // meanwhile: 50 -> 47
        $this->put($this->s() . "/products/{$this->shirt->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame([['sale', -3, 47], ['product_edit', -5, 42]], $this->ledgerOf($this->shirt));
        $this->assertChains($this->shirt, 50);
    }

    public function test_a_decrease_floored_by_the_edit_rule_records_the_actual_change(): void
    {
        $form = $this->productForm($this->cap, ['stock_qty' => 2]); // opened at 10, typed 2: -8
        $this->createOrder([$this->line($this->cap, 5)]);          // meanwhile: 10 -> 5; 5 - 8 is floored at 0
        $this->put($this->s() . "/products/{$this->cap->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame(0, (int) $this->cap->fresh()->stock_qty);
        $this->assertSame([['sale', -5, 5], ['product_edit', -5, 0]], $this->ledgerOf($this->cap));
    }

    public function test_editing_negative_stock_records_the_change(): void
    {
        $neg = $this->product(['name' => 'Oversold', 'sku' => 'NEG', 'stock_qty' => -10]);
        $this->put($this->s() . "/products/{$neg->id}", $this->productForm($neg, ['stock_qty' => -4]))->assertSessionHasNoErrors();

        $this->assertSame([['product_edit', 6, -4]], $this->ledgerOf($neg));
    }

    public function test_editing_variant_stock_and_adding_a_variant_with_stock(): void
    {
        $form = $this->productForm($this->saree);
        $form['variants'][0]['stock_qty'] = 26; // red 20 -> 26
        $form['variants'][] = ['sku' => 'SAREE-PINK', 'barcode' => '', 'price' => 310.5, 'cost_price' => 150.25, 'stock_qty' => 4, 'low_stock_threshold' => 5, 'is_default' => false,
            'attributes' => [['key' => 'Color', 'value' => 'Pink'], ['key' => 'Size', 'value' => 'S']]];
        $this->put($this->s() . "/products/{$this->saree->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame([['product_edit', 6, 26]], $this->ledgerOf($this->red));
        $pink = ProductVariant::where('sku', 'SAREE-PINK')->sole();
        $this->assertSame([['initial_stock', 4, 4]], $this->ledgerOf($pink));
        $this->assertSame([], $this->ledgerOf($this->blue));
        $this->assertSame([], $this->ledgerOf($this->saree));
    }

    public function test_conversions_and_zero_stock_variant_removals_record_nothing_for_the_removed_or_converted_rows(): void
    {
        $plain = $this->product(['name' => 'Plain', 'sku' => 'PLAIN', 'stock_qty' => 0]);
        $this->put($this->s() . "/products/{$plain->id}", $this->productForm($plain, ['type' => 'variable', 'selling_price' => null, 'variants' => [
            ['sku' => 'PLAIN-1', 'barcode' => '', 'price' => 10.5, 'cost_price' => 5.25, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'is_default' => true, 'attributes' => [['key' => 'Size', 'value' => 'S']]],
            ['sku' => 'PLAIN-2', 'barcode' => '', 'price' => 10.5, 'cost_price' => 5.25, 'stock_qty' => 0, 'low_stock_threshold' => 5, 'is_default' => false, 'attributes' => [['key' => 'Size', 'value' => 'M']]],
        ]]))->assertSessionHasNoErrors();
        $plain = $plain->fresh('variants');
        $this->assertSame('variable', $plain->type);

        $form = $this->productForm($plain);
        array_pop($form['variants']); // remove the 0-stock PLAIN-2
        $this->put($this->s() . "/products/{$plain->id}", $form)->assertSessionHasNoErrors();

        $this->assertSame(0, StockMovement::count());
    }

    public function test_duplicating_a_product_records_nothing(): void
    {
        $this->post($this->s() . "/products/{$this->saree->id}/duplicate")->assertRedirect();
        $this->post($this->s() . "/products/{$this->shirt->id}/duplicate")->assertRedirect();
        $this->assertSame(0, StockMovement::count());
    }

    // ------------------------------------------------------------------ S8 CSV import

    public function test_the_csv_import_records_products_and_variants_created_with_stock(): void
    {
        $csv = "type,name,sku,stock_qty,selling_price,status,variant_attributes,variant_price,variant_stock\n"
            . "simple,Imported Bag,IMP-BAG,4,99.5,active,,,\n"
            . "simple,Imported Pen,IMP-PEN,0,9.5,active,,,\n"
            . "variable,Imported Kurti,IMP-KUR,,,active,Size:S,199.5,2\n"
            . "variable,Imported Kurti,IMP-KUR,,,active,Size:M,199.5,0\n";
        $this->post($this->s() . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)])->assertRedirect();

        $bag = Product::where('sku', 'IMP-BAG')->sole();
        $this->assertSame([['import', 4, 4]], $this->ledgerOf($bag));
        $this->assertSame('CSV import', $this->movementsOf($bag)->sole()->reference_label);
        $this->assertSame([], $this->ledgerOf(Product::where('sku', 'IMP-PEN')->sole()));
        $kurti = Product::where('sku', 'IMP-KUR')->sole()->load('variants');
        $byStock = $kurti->variants->sortBy('id')->values();
        $this->assertSame([['import', 2, 2]], $this->ledgerOf($byStock[0]));
        $this->assertSame([], $this->ledgerOf($byStock[1]));
        $this->assertSame(2, StockMovement::count());
    }

    // ------------------------------------------------------------------ S7 Adjust Stock (P2 rules: D6 / D7; the change is recorded)

    private function adjust(Product $product, ?int $variantId, string $direction, int $quantity, string $reason)
    {
        return $this->post($this->s() . "/products/{$product->id}/adjust-stock", ['variant_id' => $variantId, 'direction' => $direction, 'quantity' => $quantity, 'reason' => $reason]);
    }

    public function test_adjust_stock_records_the_change_it_applied(): void
    {
        $this->adjust($this->shirt, null, 'increase', 5, 'found_in_count')->assertSessionHas('success', 'Stock adjusted.');
        $this->adjust($this->shirt, null, 'decrease', 3, 'damaged')->assertSessionHas('success');
        $this->adjust($this->saree, $this->red->id, 'increase', 2, 'customer_return')->assertSessionHas('success');
        $this->adjust($this->cap, null, 'decrease', 100, 'lost_or_stolen')->assertSessionHasErrors('quantity'); // D6: refused, never clamped

        $this->assertSame([['manual_increase', 5, 55], ['manual_decrease', -3, 52]], $this->ledgerOf($this->shirt));
        $this->assertSame(['found_in_count', 'damaged'], $this->movementsOf($this->shirt)->pluck('reason')->all());
        $this->assertSame([['manual_increase', 2, 22]], $this->ledgerOf($this->red));
        $this->assertSame([], $this->ledgerOf($this->cap), 'a refused decrease writes nothing');
        $this->assertSame(10, (int) $this->cap->fresh()->stock_qty);
        $this->assertChains($this->shirt, 50);
    }

    public function test_adjust_stock_on_negative_stock_refuses_a_decrease_and_adds_an_increase_exactly(): void
    {
        $neg = $this->product(['name' => 'Oversold', 'sku' => 'NEG2', 'stock_qty' => -10]);
        $this->adjust($neg, null, 'decrease', 1, 'damaged')->assertSessionHasErrors('quantity');
        $this->adjust($neg, null, 'increase', 3, 'count_correction')->assertSessionHas('success');

        $this->assertSame(-7, (int) $neg->fresh()->stock_qty, 'no jump to 0: -10 + 3');
        $this->assertSame([['manual_increase', 3, -7]], $this->ledgerOf($neg));
    }

    public function test_a_failed_adjust_stock_writes_no_movement(): void
    {
        Product::saving(function () { throw new RuntimeException('boom'); });
        try {
            $this->adjust($this->saree, $this->red->id, 'increase', 3, 'found_in_count')->assertStatus(500);
        } finally {
            Product::flushEventListeners();
        }
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(20, (int) $this->red->fresh()->stock_qty);
    }

    public function test_a_failed_product_create_writes_no_movement(): void
    {
        ProductVariant::creating(function ($v) { if ($v->sku === 'BAD-2') throw new RuntimeException('boom'); });
        try {
            $variant = fn ($sku, $stock) => ['sku' => $sku, 'barcode' => '', 'attributes' => [['key' => 'Size', 'value' => $sku]], 'price' => 50.5, 'cost_price' => 20.25, 'stock_qty' => $stock, 'low_stock_threshold' => 5, 'is_default' => false];
            $this->post($this->s() . '/products', $this->newProductForm(['name' => 'Bad', 'sku' => 'BAD', 'type' => 'variable', 'selling_price' => null,
                'variants' => [$variant('BAD-1', 3), $variant('BAD-2', 4)]]))->assertStatus(500);
        } finally {
            ProductVariant::flushEventListeners();
        }
        $this->assertSame(0, StockMovement::count(), 'the first variant\'s initial_stock row rolled back with the product');
        $this->assertNull(Product::withTrashed()->where('sku', 'BAD')->first());
    }
}
