<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Services\PurchaseService;
use App\Support\OrderAmountLimits;
use App\Support\PurchaseAmountLimits as Limits;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P2: purchase subtotal overflow. A purchase line's subtotal (qty × cost), GST amount and total, and the bill's sums of
 * them, are DECIMAL(12,2) columns (at most ₹9,99,99,99,999.99). Inputs that pass the field rules can still multiply or add
 * up past that, which MySQL strict mode refuses (an HTTP 500). Such a purchase is now refused before the transaction:
 * an over-capacity line under its own quantity field (original row / line index), an over-capacity bill under `items`;
 * nothing is written. recalculateTotals() refuses an over-capacity bill too (backstop for any other path).
 * SQLite does not enforce DECIMAL limits, so here the refusals themselves are what is checked; the MySQL behaviour was
 * verified separately on a throwaway database.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class PurchaseCapacityTest extends TestCase
{
    use StockLedgerFixtures;

    private const MAX = 9999999999.99;           // DECIMAL(12,2)
    private const NEW_COST_MAX = 99999999.99;    // a new card's cost (product price limits)

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function expense(float $cost, int $qty = 1, float $gst = 0, array $over = []): array
    {
        static $n = 0;
        $n++;
        return $over + ['mode' => 'expense', 'name' => "Expense {$n}", 'qty' => $qty, 'cost' => $cost, 'gst_percent' => $gst];
    }

    private function newSimple(int $qty, float $cost, float $gst = 0, array $over = []): array
    {
        static $n = 0;
        $n++;
        return $over + ['mode' => 'new_simple', 'name' => "Bought Item {$n}", 'qty' => $qty, 'cost' => $cost, 'gst_percent' => $gst, 'selling_price' => 200];
    }

    private function postPurchase(array $cards): TestResponse
    {
        return $this->post($this->s() . '/purchases', $this->purchasePayload($cards));
    }

    private function putPurchase(Purchase $purchase, array $cards): TestResponse
    {
        return $this->put($this->s() . "/purchases/{$purchase->id}", $this->purchasePayload($cards));
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['products', 'product_variants', 'stock_movements', 'purchases', 'purchase_items'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    private function fieldErrors(): array
    {
        $bag = session('errors');
        $all = is_object($bag) ? $bag->getBag('default')->toArray() : (is_array($bag) ? ($bag['default']['messages'] ?? []) : []);
        ksort($all);
        return array_map(fn ($messages) => implode(' | ', (array) $messages), $all);
    }

    /** Exactly these errors; no transaction, no write; no purchase, product, stock, ledger or saved-line change. */
    private function assertRefused(callable $send, array $expected, string $label): void
    {
        $before = $this->snapshot();
        $writes = [];
        $transactions = 0;
        $recording = true;
        DB::listen(function ($q) use (&$recording, &$writes) {
            if ($recording && preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) $writes[] = $q->sql;
        });
        Event::listen(TransactionBeginning::class, function () use (&$recording, &$transactions) { if ($recording) $transactions++; });
        $response = $send();
        $recording = false;

        $response->assertRedirect();
        ksort($expected);
        $this->assertSame($expected, $this->fieldErrors(), "{$label}: exactly these errors");
        $this->assertSame([], $writes, "{$label}: no write");
        $this->assertSame(0, $transactions, "{$label}: refused before the purchase transaction (and its locks)");
        $this->assertSame($before, $this->snapshot(), "{$label}: no purchase, product, stock, ledger or saved-line change");
    }

    private function assertSaved(TestResponse $response, string $label): void
    {
        $this->assertSame([], $this->fieldErrors(), "{$label}: no error");
        $response->assertRedirect();
    }

    /** The newest purchase: [subtotal, gst_amount, total] as stored. */
    private function lastBill(): array
    {
        $p = Purchase::latest('id')->first();
        return [$p->subtotal, $p->gst_amount, $p->total];
    }

    private function line(): string
    {
        return Limits::LINE_TOO_LARGE;
    }

    // ------------------------------------------------------------------ the pure check

    public function test_the_capacity_is_read_from_the_order_limits_and_checked_in_paise(): void
    {
        $this->assertSame(OrderAmountLimits::DECIMAL_12_2_MAX, Limits::CAPACITY);
        $this->assertFalse(Limits::tooLarge(9999999999.99));
        $this->assertFalse(Limits::tooLarge('9999999999.99'));
        $this->assertTrue(Limits::tooLarge(10000000000.00));
        $this->assertTrue(Limits::tooLarge(INF));

        $fits = ['subtotal' => 6000000000.00, 'gst_amount' => 0.00, 'total' => 6000000000.00];
        $this->assertSame([], Limits::refusal(['items.0.qty' => $fits]));
        $this->assertSame(['items' => [Limits::BILL_TOO_LARGE]], Limits::refusal(['items.0.qty' => $fits, 'items.1.qty' => $fits]), 'two fitting lines, an over-capacity bill');
        $over = ['subtotal' => 10000000000.00, 'gst_amount' => 0.00, 'total' => 10000000000.00];
        $this->assertSame(['items.1.qty' => [Limits::LINE_TOO_LARGE]], Limits::refusal(['items.0.qty' => $fits, 'items.1.qty' => $over]), 'a line over: its own error, no bill error');
        $this->assertSame([], Limits::refusal(['a' => ['subtotal' => 9999999999.00, 'gst_amount' => 0, 'total' => 9999999999.00], 'b' => ['subtotal' => 0.99, 'gst_amount' => 0, 'total' => 0.99]]), 'bill exactly at the maximum');
    }

    // ------------------------------------------------------------------ line capacity

    public function test_an_expense_line_at_the_exact_maximum_saves_and_one_paisa_over_is_refused(): void
    {
        $this->assertSaved($this->postPurchase([$this->expense(self::MAX)]), '1 x 9,99,99,99,999.99');
        $this->assertSame(['9999999999.99', '0.00', '9999999999.99'], $this->lastBill());
        $this->assertSaved($this->postPurchase([$this->expense(4999999999.99, 2)]), '2 x 4,99,99,99,999.99');
        $this->assertSame(['9999999999.98', '0.00', '9999999999.98'], $this->lastBill());

        $this->assertRefused(fn () => $this->postPurchase([$this->expense(5000000000.00, 2)]), ['items.0.qty' => $this->line()], '2 x 5,00,00,00,000 (one paisa over)');
    }

    public function test_gst_can_push_an_expense_line_over_even_when_its_subtotal_fits(): void
    {
        $this->assertSaved($this->postPurchase([$this->expense(8474576271.18, 1, 18)]), '8,47,45,76,271.18 @18% (total = maximum)');
        $this->assertSame(['8474576271.18', '1525423728.81', '9999999999.99'], $this->lastBill());

        $this->assertRefused(fn () => $this->postPurchase([$this->expense(8474576271.19, 1, 18)]), ['items.0.qty' => $this->line()], '8,47,45,76,271.19 @18% (total one paisa over)');
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(self::MAX, 1, 5)]), ['items.0.qty' => $this->line()], 'maximum cost @5%');
    }

    public function test_a_new_simple_card_100_units_fit_and_101_do_not(): void
    {
        $this->assertSaved($this->postPurchase([$this->newSimple(100, self::NEW_COST_MAX, 0, ['name' => 'Hundred Units'])]), '100 x 9,99,99,999.99');
        $this->assertSame(['9999999999.00', '0.00', '9999999999.00'], $this->lastBill());
        $this->assertSame(100, (int) Product::where('name', 'Hundred Units')->sole()->stock_qty);

        $this->assertRefused(fn () => $this->postPurchase([$this->newSimple(101, self::NEW_COST_MAX, 0, ['name' => 'Too Many'])]), ['items.0.qty' => $this->line()], '101 x 9,99,99,999.99');
        $this->assertRefused(fn () => $this->postPurchase([$this->newSimple(100, self::NEW_COST_MAX, 18, ['name' => 'Too Much GST'])]), ['items.0.qty' => $this->line()], '100 x 9,99,99,999.99 @18%');
        $this->assertSame(0, Product::whereIn('name', ['Too Many', 'Too Much GST'])->count());
    }

    public function test_an_existing_simple_card_with_update_cost_price_unticked(): void
    {
        $card = fn (float $cost, float $gst) => ['cost' => $cost, 'gst_percent' => $gst, 'update_cost_price' => false] + $this->existingSimpleCard($this->cap, 1);
        $this->assertRefused(fn () => $this->postPurchase([$card(self::MAX, 5)]), ['items.0.qty' => $this->line()], 'unticked: maximum cost @5%');
        $this->assertSame(10, (int) $this->cap->fresh()->stock_qty, 'stock unchanged');

        $this->assertSaved($this->postPurchase([$card(self::MAX, 0)]), 'unticked: maximum cost, no GST');
        $this->assertSame([11, '9999999999.99'], [(int) $this->cap->fresh()->stock_qty, $this->lastBill()[2]]);
    }

    public function test_new_variable_rows_are_refused_under_their_original_row_index(): void
    {
        $card = ['mode' => 'new_variable', 'name' => 'Big Variable', 'gst_percent' => 0, 'attributes' => [['name' => 'Size', 'values' => ['S', 'M', 'L']]], 'variants' => [
            ['attributes' => ['Size' => 'S'], 'qty' => 1, 'cost' => 1, 'selling_price' => 2],
            ['attributes' => ['Size' => 'M'], 'qty' => 0, 'cost' => 1, 'selling_price' => 2],                    // skipped: no quantity
            ['attributes' => ['Size' => 'L'], 'qty' => 101, 'cost' => self::NEW_COST_MAX, 'selling_price' => 2]]];
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(10), $card]), ['items.1.variants.2.qty' => $this->line()], 'second card, third row');
        $this->assertSame(0, Product::where('name', 'Big Variable')->count());

        $card['variants'][0]['cost'] = 0;
        $card['variants'][2]['qty'] = 100;
        $this->assertSaved($this->postPurchase([$card]), 'third row at 100 units (bill 9,99,99,99,999.00)');
        $this->assertSame(['9999999999.00', '0.00', '9999999999.00'], $this->lastBill());
    }

    public function test_existing_variable_rows_are_refused_under_their_original_row_index(): void
    {
        $card = $this->existingVariableCard($this->saree, [[$this->red, 1], [$this->blue, 0], [$this->green, 2, 5000000000]]);
        $this->assertRefused(fn () => $this->postPurchase([$card]), ['items.0.variants.2.qty' => $this->line()], 'third row, 2 x 5,00,00,00,000');
        $this->assertSame([20, 20, 20], [(int) $this->red->fresh()->stock_qty, (int) $this->blue->fresh()->stock_qty, (int) $this->green->fresh()->stock_qty]);
    }

    public function test_a_saved_simple_line_raised_past_the_capacity_on_edit(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->cap, 1)]);
        $line = $purchase->items()->sole();
        $saved = fn (int $qty, float $cost) => ['mode' => 'saved_product', 'id' => $line->id, 'qty' => $qty, 'cost' => $cost, 'gst_percent' => 0];

        $this->assertRefused(fn () => $this->putPurchase($purchase, [$saved(1000000, 50000)]), ['items.0.qty' => $this->line()], '10,00,000 x 50,000');
        $this->assertSame([1, '45.50', 11], [(int) $line->fresh()->qty, $line->fresh()->cost, (int) $this->cap->fresh()->stock_qty], 'saved line and stock unchanged');

        $this->assertSaved($this->putPurchase($purchase, [$saved(2, 45.5)]), 'a normal edit');
        $this->assertSame([2, 12], [(int) $line->fresh()->qty, (int) $this->cap->fresh()->stock_qty]);
    }

    public function test_saved_variant_lines_raised_past_the_capacity_on_edit(): void
    {
        $purchase = $this->createPurchase([$this->existingVariableCard($this->saree, [[$this->red, 1], [$this->blue, 1]])]);
        [$red, $blue] = $purchase->items()->orderBy('id')->get()->all();
        $this->assertRefused(fn () => $this->putPurchase($purchase, [['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [
            ['id' => $red->id, 'qty' => 1, 'cost' => 150.75], ['id' => $blue->id, 'qty' => 1000000, 'cost' => 50000]]]]),
            ['items.0.lines.1.qty' => $this->line()], 'second line, 10,00,000 x 50,000');
        $this->assertSame([1, 21], [(int) $blue->fresh()->qty, (int) $this->blue->fresh()->stock_qty], 'saved line and stock unchanged');
    }

    // ------------------------------------------------------------------ bill capacity

    public function test_two_fitting_lines_can_overflow_the_bill(): void
    {
        $bill = [Limits::BILL_KEY => Limits::BILL_TOO_LARGE];
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(6000000000), $this->expense(6000000000)]), $bill, 'two lines of 6,00,00,00,000');

        $this->assertSaved($this->postPurchase([$this->expense(9999999999.00), $this->expense(0.99)]), 'bill exactly at the maximum');
        $this->assertSame(['9999999999.99', '0.00', '9999999999.99'], $this->lastBill());
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(9999999999.00), $this->expense(1.00)]), $bill, 'bill one paisa over');
    }

    public function test_a_mixed_bill_is_checked_as_a_whole(): void
    {
        $variant = $this->existingVariableCard($this->saree, [[$this->red, 1, 1.00]]);
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(5000000000), $this->newSimple(50, self::NEW_COST_MAX, 0, ['name' => 'Mixed New']), $variant]),
            [Limits::BILL_KEY => Limits::BILL_TOO_LARGE], 'expense 5e9 + new simple 50 x 9,99,99,999.99 + variant 1 x 1 = 10,00,00,00,000.50');
        $this->assertSame([0, 20], [Product::where('name', 'Mixed New')->count(), (int) $this->red->fresh()->stock_qty]);
    }

    public function test_gst_can_push_a_bill_over_even_when_its_subtotal_fits(): void
    {
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(4500000000, 1, 18), $this->expense(4500000000, 1, 18)]),
            [Limits::BILL_KEY => Limits::BILL_TOO_LARGE], 'two lines of 4,50,00,00,000 @18% (subtotal 9e9 fits, total 1.062e10)');
    }

    public function test_adding_a_line_to_a_bill_near_the_capacity_on_edit(): void
    {
        $purchase = $this->createPurchase([$this->expense(9999999999.00)]);
        $line = $purchase->items()->sole();
        $kept = ['mode' => 'expense', 'id' => $line->id, 'name' => $line->item_name, 'qty' => 1, 'cost' => 9999999999.00, 'gst_percent' => 0];

        $this->assertRefused(fn () => $this->putPurchase($purchase, [$kept, $this->expense(1.00)]), [Limits::BILL_KEY => Limits::BILL_TOO_LARGE], 'edit: + 1.00');
        $this->assertSame([1, '9999999999.00'], [$purchase->items()->count(), $purchase->fresh()->total], 'the saved bill is unchanged');

        $this->assertSaved($this->putPurchase($purchase, [$kept, $this->expense(0.99)]), 'edit: + 0.99 (bill = maximum)');
        $this->assertSame([2, '9999999999.99'], [$purchase->items()->count(), $purchase->fresh()->total]);
    }

    // ------------------------------------------------------------------ order of checks, normal purchases

    public function test_field_errors_come_first_and_capacity_is_only_checked_when_every_field_is_valid(): void
    {
        $this->assertRefused(fn () => $this->postPurchase([$this->expense(5000000000, 2), $this->newSimple(1, 100, 0, ['selling_price' => ''])]),
            ['items.1.selling_price' => 'The selling price field is required.'], 'a field error on another card');
    }

    public function test_a_normal_purchase_is_unchanged(): void
    {
        $this->assertSaved($this->postPurchase([$this->expense(120.50, 3, 18), $this->newSimple(10, 45.20, 5, ['name' => 'Normal Item']),
            $this->existingVariableCard($this->saree, [[$this->red, 2, 150.75]])]), 'a normal mixed purchase');
        // 3 x 120.50 = 361.50 (+65.07); 10 x 45.20 = 452.00 (+22.60); 2 x 150.75 = 301.50
        $this->assertSame(['1115.00', '87.67', '1202.67'], $this->lastBill());
    }

    // ------------------------------------------------------------------ backstop

    public function test_recalculate_totals_refuses_an_over_capacity_bill_written_by_another_path(): void
    {
        $bill = Purchase::create(['store_id' => $this->store->id, 'recorded_by' => $this->owner->id, 'purchase_date' => now()->toDateString(), 'subtotal' => 0, 'gst_amount' => 0, 'total' => 0]);
        $addLine = fn (int $n, float $amount) => $bill->items()->create(['store_id' => $this->store->id, 'group_no' => $n, 'sort_order' => 1, 'item_type' => PurchaseItem::TYPE_EXPENSE,
            'item_name' => "Direct {$n}", 'qty' => 1, 'cost' => $amount, 'gst_percent' => 0, 'subtotal' => $amount, 'gst_amount' => 0, 'total' => $amount, 'stock_applied' => 0]);
        $recalculate = fn () => DB::transaction(fn () => (new \ReflectionMethod(PurchaseService::class, 'recalculateTotals'))->invoke(app(PurchaseService::class), $bill));

        $addLine(1, 6000000000);
        $recalculate();
        $this->assertSame('6000000000.00', $bill->fresh()->total, 'a bill that fits is written as before');

        $addLine(2, 6000000000); // written directly, bypassing the purchase validation
        try {
            $recalculate();
            $this->fail('an over-capacity bill must be refused');
        } catch (ValidationException $e) {
            $this->assertSame([Limits::BILL_KEY => [Limits::BILL_TOO_LARGE]], $e->errors());
        }
        $this->assertSame('6000000000.00', $bill->fresh()->total, 'the header was not written');
    }
}
