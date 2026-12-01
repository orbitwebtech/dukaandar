<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1 migrations: 000039 records one opening balance per stock row that holds stock when the history starts (D1 / C5:
 * active, draft and archived products and their variants; non-zero only, negatives included; never a variable
 * product itself; idempotent), and the rollback guards of 000038 / 000039.
 * The schema builder already ran both migrations on the empty database; here 000039 is run again after seeding.
 */
class StockOpeningBalanceTest extends TestCase
{
    use StockLedgerFixtures;

    private const M38 = '2024_01_01_000038_create_stock_movements_table.php';
    private const M39 = '2024_01_01_000039_record_opening_stock_balances.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures(); // shirt 50, cap 10, saree (variable) with red / blue / green 20 - no ledger rows yet
    }

    private function migration(string $file): object
    {
        return $this->migrationInstance(database_path('migrations/' . $file));
    }

    private function openings(): array
    {
        return StockMovement::where('type', 'opening_balance')->orderBy('id')->get()
            ->map(fn ($m) => [(int) $m->product_id, $m->variant_id === null ? null : (int) $m->variant_id, $m->quantity_change, $m->balance_after])->all();
    }

    public function test_every_non_zero_stock_row_gets_one_opening_balance_and_nothing_else_does(): void
    {
        $draft = $this->product(['name' => 'Draft', 'sku' => 'DRAFT', 'stock_qty' => 3, 'status' => 'draft']);
        $archived = $this->product(['name' => 'Archived', 'sku' => 'ARCH', 'stock_qty' => 7]);
        $archived->delete();
        $negative = $this->product(['name' => 'Oversold', 'sku' => 'NEG', 'stock_qty' => -4]);
        $zero = $this->product(['name' => 'Empty', 'sku' => 'ZERO', 'stock_qty' => 0]);
        $this->saree->update(['stock_qty' => 9]); // a variable product's own stock is not used: never recorded
        $this->blue->update(['stock_qty' => 0]);
        $this->green->update(['stock_qty' => -1]);
        $archivedVariable = $this->product(['name' => 'Old Lehenga', 'sku' => 'LEH', 'type' => 'variable', 'selling_price' => null]);
        $oldVariant = $this->variant($archivedVariable, 'LEH-1', ['Size' => 'XL'], 6);
        $archivedVariable->delete();
        $otherStore = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $elsewhere = $this->product(['name' => 'Elsewhere', 'sku' => 'ELSE', 'stock_qty' => 2], $otherStore);

        $this->migration(self::M39)->up();

        $this->assertEqualsCanonicalizing([
            [$this->shirt->id, null, 50, 50], [$this->cap->id, null, 10, 10], [$draft->id, null, 3, 3], [$archived->id, null, 7, 7],
            [$negative->id, null, -4, -4], [$elsewhere->id, null, 2, 2],
            [$this->saree->id, $this->red->id, 20, 20], [$this->saree->id, $this->green->id, -1, -1], [$archivedVariable->id, $oldVariant->id, 6, 6],
        ], $this->openings());
        $this->assertSame(0, StockMovement::where('product_id', $zero->id)->count());
        $this->assertSame(0, StockMovement::where('product_id', $this->saree->id)->whereNull('variant_id')->count());
        $this->assertSame(0, StockMovement::where('variant_id', $this->blue->id)->count());

        $red = StockMovement::where('variant_id', $this->red->id)->sole();
        $this->assertSame(['Color: Red, Size: M', 'Stock on hand when stock history started', null, null, null, null],
            [$red->variant_label, $red->note, $red->user_id, $red->user_name, $red->reason, $red->reference_label]);
        $this->assertSame($otherStore->id, (int) StockMovement::where('product_id', $elsewhere->id)->sole()->store_id);
        $this->assertSame($this->store->id, (int) $red->store_id);
    }

    public function test_running_it_again_adds_nothing_and_rows_already_in_the_history_are_skipped(): void
    {
        $this->post($this->s() . "/products/{$this->cap->id}/adjust-stock", ['variant_id' => null, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertSessionHas('success'); // cap already has a movement

        $this->migration(self::M39)->up();
        $count = StockMovement::count();
        $this->migration(self::M39)->up();

        $this->assertSame($count, StockMovement::count(), 'idempotent');
        $this->assertSame(0, StockMovement::where('product_id', $this->cap->id)->where('type', 'opening_balance')->count(), 'cap already had history');
        $this->assertSame(1, StockMovement::where('product_id', $this->shirt->id)->where('type', 'opening_balance')->count());
    }

    public function test_after_the_opening_balances_every_stock_row_reconciles(): void
    {
        $this->migration(self::M39)->up();
        $this->createOrder([$this->line($this->shirt, 4), $this->line($this->saree, 2, $this->blue)]);
        $this->post($this->s() . "/products/{$this->saree->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 3, 'reason' => 'found_in_count'])->assertSessionHas('success');

        foreach ([$this->shirt, $this->cap, $this->red, $this->blue, $this->green] as $row) {
            $this->assertChains($row, 0); // from zero: the opening balance is the first row
        }
    }

    public function test_the_opening_balances_roll_back_only_while_nothing_else_is_recorded(): void
    {
        $this->migration(self::M39)->up();
        $this->assertGreaterThan(0, StockMovement::count());
        $this->migration(self::M39)->down();
        $this->assertSame(0, StockMovement::count(), 'only opening balances existed: they are removed');

        $this->migration(self::M39)->up();
        $this->createOrder([$this->line($this->shirt, 1)]);
        try {
            $this->migration(self::M39)->down();
            $this->fail('expected the rollback to be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back', $e->getMessage());
        }
        $this->assertSame(1, StockMovement::where('type', 'sale')->count());
        $this->assertGreaterThan(1, StockMovement::where('type', 'opening_balance')->count(), 'nothing was deleted');
    }

    public function test_the_table_is_only_dropped_while_it_is_empty(): void
    {
        DB::transaction(fn () => app(\App\Services\StockService::class)->record($this->cap, 10, 11, 'manual_increase'));
        try {
            $this->migration(self::M38)->down();
            $this->fail('expected the rollback to be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('stock_movements'));

        StockMovement::query()->delete();
        $this->migration(self::M38)->down();
        $this->assertFalse(Schema::hasTable('stock_movements'));
    }
}
