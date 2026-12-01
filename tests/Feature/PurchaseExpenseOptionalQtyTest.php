<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Services\PurchaseService;
use App\Support\PurchaseAmountLimits as Limits;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Purchases: Qty is optional on an EXPENSE line ("Add this to a Product?" unticked). Left empty it is saved empty
 * (purchase_items.qty NULL - migration 000043) and the line amount is the cost: subtotal = cost, GST on that, and the
 * bill totals and the capacity check (P2) use the same amounts. A typed Qty is validated exactly as before (a whole
 * number from 1 to 1,000,000).
 * Product lines still need a Qty: new simple, existing simple, an expense line being converted to a product, saved
 * product lines; variable products keep their per-variant rule (blank = skip that variant, at least one quantity).
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class PurchaseExpenseOptionalQtyTest extends TestCase
{
    use StockLedgerFixtures;

    /** expense(): leave the qty key out of the card altogether. */
    private const ABSENT = '__absent__';

    private const MIGRATION = '2024_01_01_000043_make_purchase_items_qty_nullable.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function expense(string $name, mixed $qty, float $cost, float $gst = 0, ?int $id = null): array
    {
        $card = ($id ? ['id' => $id] : []) + ['mode' => 'expense', 'name' => $name, 'qty' => $qty, 'cost' => $cost, 'gst_percent' => $gst];
        if ($qty === self::ABSENT) {
            unset($card['qty']);
        }
        return $card;
    }

    private function postPurchase(array $cards): TestResponse
    {
        return $this->post($this->s() . '/purchases', $this->purchasePayload($cards));
    }

    private function putPurchase(Purchase $purchase, array $cards): TestResponse
    {
        return $this->put($this->s() . "/purchases/{$purchase->id}", $this->purchasePayload($cards));
    }

    private function fieldErrors(): array
    {
        $bag = session('errors');
        $all = is_object($bag) ? $bag->getBag('default')->toArray() : (is_array($bag) ? ($bag['default']['messages'] ?? []) : []);
        ksort($all);
        return array_map(fn ($messages) => implode(' | ', (array) $messages), $all);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['products', 'product_variants', 'stock_movements', 'purchases', 'purchase_items'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    /** Exactly these errors, and nothing in purchases, lines, products, variants or stock history changed. */
    private function assertRefused(callable $send, array $expected, string $label): void
    {
        $before = $this->snapshot();
        $send()->assertRedirect();
        ksort($expected);
        $this->assertSame($expected, $this->fieldErrors(), "{$label}: exactly these errors");
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing changed");
    }

    /** [item_name, qty, cost, gst_percent, subtotal, gst_amount, total, item_type, stock_applied] of each line, in bill order. */
    private function lines(Purchase $purchase): array
    {
        return $purchase->items()->reorder()->orderBy('group_no')->orderBy('sort_order')->get()
            ->map(fn (PurchaseItem $l) => [$l->item_name, $l->qty, $l->cost, $l->gst_percent, $l->subtotal, $l->gst_amount, $l->total, $l->item_type, $l->stock_applied])
            ->all();
    }

    private function bill(Purchase $purchase): array
    {
        $purchase = $purchase->fresh();
        return [$purchase->subtotal, $purchase->gst_amount, $purchase->total];
    }

    /** The qty column exactly as stored (no model cast). */
    private function storedQty(string $name): mixed
    {
        return DB::table('purchase_items')->where('item_name', $name)->value('qty');
    }

    private function qtyColumnNullable(): bool
    {
        return (bool) collect(Schema::getColumns('purchase_items'))->firstWhere('name', 'qty')['nullable'];
    }

    // ------------------------------------------------------------------ expense lines: Qty optional, saved empty

    public function test_an_expense_line_saves_with_an_empty_qty_and_its_cost_as_the_amount(): void
    {
        $products = Product::count();

        $purchase = $this->createPurchase([
            $this->expense('Electricity bill', null, 1250.50, 18),      // null
            $this->expense('Courier charges', '', 80.25, 12),           // the field left empty
            $this->expense('Packing tape', self::ABSENT, 99.99),        // no qty sent at all
            $this->expense('Tea for staff', '   ', 10.40, 5),           // only spaces
            $this->expense('Boxes', 3, 45.50),                          // a typed qty is kept and used
        ]);

        $this->assertSame([
            ['Electricity bill', null, '1250.50', '18.00', '1250.50', '225.09', '1475.59', 'expense', 0],
            ['Courier charges', null, '80.25', '12.00', '80.25', '9.63', '89.88', 'expense', 0],
            ['Packing tape', null, '99.99', '0.00', '99.99', '0.00', '99.99', 'expense', 0],
            ['Tea for staff', null, '10.40', '5.00', '10.40', '0.52', '10.92', 'expense', 0],
            ['Boxes', 3, '45.50', '0.00', '136.50', '0.00', '136.50', 'expense', 0],
        ], $this->lines($purchase), 'an empty qty stays empty; the line amount is the cost');
        foreach (['Electricity bill', 'Courier charges', 'Packing tape', 'Tea for staff'] as $name) {
            $this->assertNull($this->storedQty($name), "{$name}: qty stored as NULL, not 1 or 0");
        }
        $this->assertSame(3, (int) $this->storedQty('Boxes'));
        $this->assertSame(['1577.64', '235.24', '1812.88'], $this->bill($purchase), 'subtotal, GST and grand total include the empty-qty lines');
        $this->assertSame($products, Product::count(), 'no product created');
        $this->assertSame(0, DB::table('stock_movements')->count(), 'no stock moved');
    }

    public function test_a_json_client_can_save_an_expense_line_without_a_qty(): void
    {
        $before = (int) Purchase::max('id');

        $this->postJson($this->s() . '/purchases', $this->purchasePayload([
            $this->expense('Shop rent', null, 15000.75),
            $this->expense('Internet', self::ABSENT, 999.50, 18),
        ]))->assertRedirect();

        $purchase = Purchase::where('id', '>', $before)->sole();
        $this->assertSame([
            ['Shop rent', null, '15000.75', '0.00', '15000.75', '0.00', '15000.75', 'expense', 0],
            ['Internet', null, '999.50', '18.00', '999.50', '179.91', '1179.41', 'expense', 0],
        ], $this->lines($purchase));
        $this->assertSame(['16000.25', '179.91', '16180.16'], $this->bill($purchase));
    }

    public function test_the_service_keeps_an_empty_or_blank_qty_empty_without_the_request_middleware(): void
    {
        // Called directly, no middleware turns '' into null first
        $purchase = app(PurchaseService::class)->create($this->store, $this->owner, ['purchase_date' => now()->toDateString()], [
            $this->expense('Stationery', '', 120.25),
            $this->expense('Cleaning', '  ', 60.50),
        ]);

        $this->assertSame([
            ['Stationery', null, '120.25', '0.00', '120.25', '0.00', '120.25', 'expense', 0],
            ['Cleaning', null, '60.50', '0.00', '60.50', '0.00', '60.50', 'expense', 0],
        ], $this->lines($purchase));
        $this->assertSame(['180.75', '0.00', '180.75'], $this->bill($purchase));
    }

    public function test_line_totals_use_the_cost_as_the_amount_when_there_is_no_quantity(): void
    {
        $this->assertSame(['subtotal' => 500.0, 'gst_amount' => 90.0, 'total' => 590.0], PurchaseService::lineTotals(null, 500, 18));
        $this->assertSame(['subtotal' => 1000.0, 'gst_amount' => 180.0, 'total' => 1180.0], PurchaseService::lineTotals(2, 500, 18), 'a quantity still multiplies');
        $this->assertSame(['subtotal' => 80.25, 'gst_amount' => 9.63, 'total' => 89.88], PurchaseService::lineTotals(null, 80.25, 12));
    }

    public function test_a_typed_expense_qty_is_still_validated_with_the_same_messages(): void
    {
        $cases = [
            [0, 'The qty field must be at least 1.'],
            [-2, 'The qty field must be at least 1.'],
            [1.5, 'The qty field must be an integer.'],
            ['abc', 'The qty field must be an integer.'],
            [1000001, 'The qty field must not be greater than 1000000.'],
        ];
        foreach ($cases as [$qty, $message]) {
            $this->assertRefused(
                fn () => $this->postPurchase([$this->expense('Fine', 2, 10.25), $this->expense('Typed qty', $qty, 10.25)]),
                ['items.1.qty' => $message],
                'qty ' . var_export($qty, true),
            );
        }

        // the other expense fields are still required
        $this->assertRefused(
            fn () => $this->postPurchase([['mode' => 'expense', 'name' => '', 'cost' => '', 'gst_percent' => 0]]),
            ['items.0.cost' => 'The cost field is required.', 'items.0.name' => 'The name field is required.'],
            'blank name and cost',
        );
    }

    public function test_editing_a_purchase_can_clear_a_saved_expense_qty_add_an_empty_one_and_type_one_in_later(): void
    {
        $purchase = $this->createPurchase([$this->expense('Printer ink', 4, 50.25)]);
        $line = $purchase->items()->sole();
        $this->assertSame(['201.00', '0.00', '201.00'], $this->bill($purchase));

        // clear the saved line's qty, add a new line without one
        $this->putPurchase($purchase, [
            $this->expense('Printer ink', '', 50.25, 0, $line->id),
            $this->expense('Auto fare', null, 20.40),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([
            ['Printer ink', null, '50.25', '0.00', '50.25', '0.00', '50.25', 'expense', 0],
            ['Auto fare', null, '20.40', '0.00', '20.40', '0.00', '20.40', 'expense', 0],
        ], $this->lines($purchase));
        $this->assertSame($line->id, $purchase->items()->reorder()->orderBy('group_no')->first()->id, 'the saved line was updated, not replaced');
        $this->assertSame(['70.65', '0.00', '70.65'], $this->bill($purchase));

        // later: type a qty into the first line, keep the second one empty
        $auto = $purchase->items()->where('item_name', 'Auto fare')->sole();
        $this->putPurchase($purchase, [
            $this->expense('Printer ink', 2, 50.25, 0, $line->id),
            $this->expense('Auto fare', null, 20.40, 0, $auto->id),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([
            ['Printer ink', 2, '50.25', '0.00', '100.50', '0.00', '100.50', 'expense', 0],
            ['Auto fare', null, '20.40', '0.00', '20.40', '0.00', '20.40', 'expense', 0],
        ], $this->lines($purchase));
        $this->assertSame(['120.90', '0.00', '120.90'], $this->bill($purchase));
    }

    public function test_the_edit_and_show_pages_send_an_empty_qty_as_null(): void
    {
        $purchase = $this->createPurchase([$this->expense('Water cans', null, 240.40, 5)]);

        foreach (["/purchases/{$purchase->id}/edit", "/purchases/{$purchase->id}"] as $path) {
            $this->get($this->s() . $path)->assertOk()->assertInertia(fn ($page) => $page
                ->where('cards.0.mode', 'expense')
                ->where('cards.0.lines.0.qty', null)
                ->where('cards.0.lines.0.cost', 240.4)
                ->where('cards.0.lines.0.subtotal', 240.4)
                ->where('cards.0.lines.0.gst_amount', 12.02)
                ->where('cards.0.lines.0.total', 252.42)
                ->etc());
        }
    }

    public function test_the_capacity_check_uses_the_cost_as_the_amount_of_an_empty_qty_line(): void
    {
        // the largest cost fits exactly
        $purchase = $this->createPurchase([$this->expense('Machine', null, 9999999999.99)]);
        $this->assertSame(['9999999999.99', '0.00', '9999999999.99'], $this->bill($purchase));
        $this->assertNull($this->storedQty('Machine'));

        // with GST the line is over the column capacity: refused under its qty field
        $this->assertRefused(fn () => $this->postPurchase([$this->expense('Machine with GST', null, 9999999999.99, 18)]),
            ['items.0.qty' => Limits::LINE_TOO_LARGE], 'one empty-qty line over capacity');
        // two empty-qty lines that each fit, but not together
        $this->assertRefused(fn () => $this->postPurchase([$this->expense('Part 1', '', 6000000000.00), $this->expense('Part 2', self::ABSENT, 6000000000.00)]),
            ['items' => Limits::BILL_TOO_LARGE], 'bill over capacity');
    }

    // ------------------------------------------------------------------ product lines: Qty still required

    public function test_new_and_existing_simple_product_cards_still_require_a_qty(): void
    {
        $newSimple = ['mode' => 'new_simple', 'name' => 'Bought Mug', 'qty' => null, 'cost' => 80.50, 'gst_percent' => 0, 'selling_price' => 150.50];
        $this->assertRefused(fn () => $this->postPurchase([$newSimple]), ['items.0.qty' => 'The qty field is required.'], 'new simple, qty null');
        unset($newSimple['qty']);
        $this->assertRefused(fn () => $this->postPurchase([$newSimple]), ['items.0.qty' => 'The qty field is required.'], 'new simple, no qty');

        $existing = $this->existingSimpleCard($this->shirt, 1);
        $existing['qty'] = '';
        $this->assertRefused(fn () => $this->postPurchase([$existing]), ['items.0.qty' => 'The qty field is required.'], 'existing simple, qty empty');
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
    }

    public function test_converting_an_expense_line_without_a_qty_to_a_product_requires_a_qty(): void
    {
        $purchase = $this->createPurchase([$this->expense('Ceramic bowl', null, 70.25)]);
        $line = $purchase->items()->sole();
        $this->assertNull($this->storedQty('Ceramic bowl'));
        $card = ['id' => $line->id, 'mode' => 'new_simple', 'name' => 'Ceramic bowl', 'qty' => null, 'cost' => 70.25, 'gst_percent' => 0, 'selling_price' => 120.50];

        $this->assertRefused(fn () => $this->putPurchase($purchase, [$card]), ['items.0.qty' => 'The qty field is required.'], 'conversion without a qty');
        $this->assertSame('expense', $line->fresh()->item_type);
        $this->assertSame(0, Product::where('name', 'Ceramic bowl')->count());

        // with a qty the conversion works as before: the same line becomes the product line
        $card['qty'] = 2;
        $this->putPurchase($purchase, [$card])->assertSessionHasNoErrors()->assertRedirect();
        $product = Product::where('name', 'Ceramic bowl')->sole();
        $this->assertSame(2, (int) $product->stock_qty);
        $this->assertSame([['Ceramic bowl', 2, '70.25', '0.00', '140.50', '0.00', '140.50', 'new_simple', 2]], $this->lines($purchase));
        $this->assertSame($line->id, $purchase->items()->sole()->id);
    }

    public function test_saved_product_lines_still_require_a_qty(): void
    {
        $simple = $this->createPurchase([$this->existingSimpleCard($this->shirt, 2)]);
        $line = $simple->items()->sole();
        $this->assertRefused(fn () => $this->putPurchase($simple, [['mode' => 'saved_product', 'id' => $line->id, 'qty' => null, 'cost' => 45.5, 'gst_percent' => 0]]),
            ['items.0.qty' => 'Quantity and cost are required.'], 'saved simple product line');

        $variable = $this->createPurchase([$this->existingVariableCard($this->saree, [[$this->red, 2]])]);
        $vline = $variable->items()->sole();
        $this->assertRefused(fn () => $this->putPurchase($variable, [['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $vline->id, 'qty' => '', 'cost' => 150.75]]]]),
            ['items.0.lines.0.qty' => 'The lines.0.qty field is required.'], 'saved variant line');

        $this->assertSame(52, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame(22, (int) $this->red->fresh()->stock_qty);
    }

    public function test_variable_product_cards_keep_their_per_variant_qty_rule(): void
    {
        $newVariable = ['mode' => 'new_variable', 'name' => 'Bought Kurta', 'gst_percent' => 0, 'attributes' => [['name' => 'Size', 'values' => ['S', 'M']]], 'variants' => [
            ['attributes' => ['Size' => 'S'], 'qty' => null, 'cost' => 100.5, 'selling_price' => 200.5],
            ['attributes' => ['Size' => 'M'], 'qty' => '', 'cost' => 100.5, 'selling_price' => 200.5]]];
        $this->assertRefused(fn () => $this->postPurchase([$newVariable]), ['items.0.variants' => 'Enter a quantity for at least one variant.'], 'new variable, no quantities');

        $this->assertRefused(fn () => $this->postPurchase([$this->existingVariableCard($this->saree, [[$this->red, null], [$this->blue, '']])]),
            ['items.0.variants' => 'Enter a quantity for at least one variant.'], 'existing variable, no quantities');
    }

    // ------------------------------------------------------------------ migration 000043

    public function test_the_migration_makes_qty_nullable_and_its_rollback_refuses_while_lines_without_a_qty_exist(): void
    {
        $migration = $this->migrationInstance(database_path('migrations/' . self::MIGRATION));
        $this->assertTrue($this->qtyColumnNullable(), 'after the migrations, qty accepts NULL');

        $purchase = $this->createPurchase([$this->expense('Generator diesel', null, 1800.75), $this->expense('Bulbs', 6, 45.25)]);
        $before = $this->snapshot();

        try {
            $migration->down();
            $this->fail('the rollback must refuse while a line without a qty exists');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back: some purchase lines have no quantity', $e->getMessage());
        }
        $this->assertTrue($this->qtyColumnNullable(), 'refused rollback: column unchanged');
        $this->assertSame($before, $this->snapshot(), 'refused rollback: no row changed');

        // once no line is without a qty, the rollback restores NOT NULL (existing rows kept), and up() again allows NULL
        DB::table('purchase_items')->where('item_name', 'Generator diesel')->update(['qty' => 1]);
        $migration->down();
        $this->assertFalse($this->qtyColumnNullable(), 'rolled back: qty is NOT NULL again');
        $this->assertSame(2, DB::table('purchase_items')->where('purchase_id', $purchase->id)->count(), 'rows kept by the rollback');
        try {
            DB::table('purchase_items')->where('item_name', 'Bulbs')->update(['qty' => null]);
            $this->fail('NOT NULL must refuse an empty qty after the rollback');
        } catch (QueryException) {
            // expected
        }
        // so without this migration an expense without a qty can't be saved: the insert fails and the purchase is rolled back
        $purchases = Purchase::count();
        try {
            app(PurchaseService::class)->create($this->store, $this->owner, ['purchase_date' => now()->toDateString()], [$this->expense('Needs 000043', null, 10.25)]);
            $this->fail('saving an empty qty must fail while the column is NOT NULL');
        } catch (QueryException $e) {
            $this->assertStringContainsString('NOT NULL', $e->getMessage());
        }
        $this->assertSame($purchases, Purchase::count(), 'nothing saved');

        $migration->up();
        $this->assertTrue($this->qtyColumnNullable(), 'migrated again: qty accepts NULL');
        $this->assertSame([6, 1], DB::table('purchase_items')->where('purchase_id', $purchase->id)->orderBy('item_name')->pluck('qty')->map(fn ($q) => (int) $q)->all(), 'Bulbs 6, Generator diesel 1');
    }
}
