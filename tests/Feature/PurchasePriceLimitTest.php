<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Support\ProductPriceLimits as Limits;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Product price limits (follow-up of Orders L3), purchases - wherever a purchase writes a price to a product:
 *  - selling price at most ₹10,00,000 on all four product cards (new simple, new variable rows, existing simple,
 *    existing variable rows), on create and edit of a purchase;
 *  - a new card's cost becomes the product's / variant's cost price: at most ₹9,99,99,999.99 (its column);
 *  - an existing card's cost is written to the product only while "Update cost price" is ticked (the default): at most
 *    ₹9,99,99,999.99 then, and up to the purchase line's own ₹9,99,99,99,999.99 when unticked, as before;
 *  - expense and saved-line costs keep their DECIMAL(12,2) limit, unchanged;
 *  - a refusal happens before the purchase transaction: no stock, ledger, product or purchase change.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class PurchasePriceLimitTest extends TestCase
{
    use StockLedgerFixtures;

    private const LIMITS = ['selling_price_max' => 1000000, 'product_cost_max' => 99999999.99];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function newSimpleCard(array $over = []): array
    {
        static $n = 0;
        $n++;
        return $over + ['mode' => 'new_simple', 'name' => "Bought Item {$n}", 'qty' => 1, 'cost' => 100, 'gst_percent' => 0, 'selling_price' => 200];
    }

    private function newVariableCard(array $rows, array $over = []): array
    {
        static $n = 0;
        $n++;
        $sizes = array_keys($rows);
        return $over + ['mode' => 'new_variable', 'name' => "Bought Variable {$n}", 'gst_percent' => 0,
            'attributes' => [['name' => 'Size', 'values' => $sizes]],
            'variants' => array_map(fn ($size, $row) => $row + ['attributes' => ['Size' => $size], 'qty' => 1, 'cost' => 100, 'selling_price' => 200], $sizes, $rows)];
    }

    private function postPurchase(array $cards): TestResponse
    {
        return $this->post($this->s() . '/purchases', $this->purchasePayload($cards));
    }

    private function putPurchase(Purchase $purchase, array $cards): TestResponse
    {
        return $this->put($this->s() . "/purchases/{$purchase->id}", $this->purchasePayload($cards));
    }

    private function rawJson(array $cards): TestResponse
    {
        return $this->call('POST', $this->s() . '/purchases', [], [], [], ['CONTENT_TYPE' => 'application/json'],
            str_replace('"__INF__"', '1e400', json_encode($this->purchasePayload($cards))));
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

    /** Exactly these field errors, no transaction, no write, nothing changed. */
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
        $this->assertSame($expected, $this->fieldErrors(), "{$label}: exactly these field errors");
        $this->assertSame([], $writes, "{$label}: no write");
        $this->assertSame(0, $transactions, "{$label}: refused before the purchase transaction");
        $this->assertSame($before, $this->snapshot(), "{$label}: no stock, ledger, product or purchase change");
    }

    private function assertSaved(TestResponse $response, string $label): void
    {
        $this->assertSame([], $this->fieldErrors(), "{$label}: no field error");
        $response->assertRedirect();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function cost(Product|\App\Models\ProductVariant $row): string
    {
        return $row->fresh()->cost_price;
    }

    // ------------------------------------------------------------------ pages

    public function test_the_create_and_edit_pages_receive_the_limits(): void
    {
        $this->assertSame(self::LIMITS, $this->props($this->get($this->s() . '/purchases/create')->assertOk())['limits']);
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->cap, 1)]);
        $this->assertSame(self::LIMITS, $this->props($this->get($this->s() . "/purchases/{$purchase->id}/edit")->assertOk())['limits']);
        $this->assertSame(self::LIMITS, Limits::forPurchaseForm(), 'read from OrderAmountLimits, no numbers of its own');
    }

    // ------------------------------------------------------------------ new simple

    public function test_a_new_simple_card_limits_its_selling_price_and_cost(): void
    {
        foreach (['selling 1000000.01' => [['selling_price' => 1000000.01], 'items.0.selling_price', Limits::SELLING_PRICE_TOO_LARGE],
            'selling one extra zero' => [['selling_price' => 10000000], 'items.0.selling_price', Limits::SELLING_PRICE_TOO_LARGE],
            'selling 10,00,00,000' => [['selling_price' => 100000000], 'items.0.selling_price', Limits::SELLING_PRICE_TOO_LARGE],
            'cost 10,00,00,000' => [['cost' => 100000000], 'items.0.cost', Limits::PURCHASE_NEW_COST_TOO_LARGE],
            'cost 99999999.999' => [['cost' => '99999999.999'], 'items.0.cost', Limits::PURCHASE_NEW_COST_TOO_LARGE]] as $label => [$over, $key, $message]) {
            $this->assertRefused(fn () => $this->postPurchase([$this->newSimpleCard($over)]), [$key => $message], "new simple: {$label}");
        }

        $this->assertSaved($this->postPurchase([$this->newSimpleCard(['name' => 'At The Limits', 'selling_price' => 1000000, 'cost' => 99999999.99])]), 'new simple at the limits');
        $product = Product::where('name', 'At The Limits')->sole();
        $this->assertSame(['1000000.00', '99999999.99', 1], [$product->selling_price, $product->cost_price, (int) $product->stock_qty]);
    }

    public function test_other_purchase_messages_are_unchanged(): void
    {
        $this->assertRefused(fn () => $this->postPurchase([$this->newSimpleCard(['selling_price' => ''])]),
            ['items.0.selling_price' => 'The selling price field is required.'], 'selling price missing');
        $this->assertRefused(fn () => $this->postPurchase([$this->newSimpleCard(['selling_price' => 'abc'])]),
            ['items.0.selling_price' => 'The selling price field must be a number.'], 'not a number');
        $this->assertRefused(fn () => $this->postPurchase([$this->newSimpleCard(['cost' => -1])]),
            ['items.0.cost' => 'The cost field must be at least 0.'], 'negative cost');
    }

    // ------------------------------------------------------------------ new variable

    public function test_a_new_variable_card_limits_every_variant_row(): void
    {
        $this->assertRefused(fn () => $this->postPurchase([$this->newVariableCard(['S' => [], 'M' => ['selling_price' => 1000000.01]])]),
            ['items.0.variants.1.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'new variable: selling 1000000.01');
        $this->assertRefused(fn () => $this->postPurchase([$this->newVariableCard(['S' => ['cost' => 100000000]])]),
            ['items.0.variants.0.cost' => Limits::PURCHASE_NEW_COST_TOO_LARGE], 'new variable: cost 10,00,00,000');

        $this->assertSaved($this->postPurchase([$this->newVariableCard(['S' => ['selling_price' => 1000000, 'cost' => 99999999.99]], ['name' => 'Variable At The Limits'])]),
            'new variable at the limits');
        $variant = Product::where('name', 'Variable At The Limits')->sole()->variants()->sole();
        $this->assertSame(['1000000.00', '99999999.99'], [$variant->price, $variant->cost_price]);
    }

    // ------------------------------------------------------------------ existing simple

    public function test_an_existing_simple_card_limits_its_new_selling_price(): void
    {
        $this->assertRefused(fn () => $this->postPurchase([['selling_price' => 1000000.01] + $this->existingSimpleCard($this->cap, 1)]),
            ['items.0.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'existing simple: selling 1000000.01');
        $this->assertSaved($this->postPurchase([['selling_price' => 1000000] + $this->existingSimpleCard($this->cap, 1)]), 'existing simple: selling 1000000');
        $this->assertSame('1000000.00', $this->cap->fresh()->selling_price);
    }

    public function test_an_existing_simple_card_cost_is_capped_only_while_update_cost_price_is_ticked(): void
    {
        $card = fn (array $over) => $over + $this->existingSimpleCard($this->cap, 1);
        $ticked = ['ticked' => true, 'ticked "1"' => '1', 'not sent (ticked by default)' => '__absent__', 'null (ticked by default)' => null];
        foreach ($ticked as $label => $value) {
            $sent = $card(['cost' => 100000000, 'update_cost_price' => $value]);
            if ($value === '__absent__') unset($sent['update_cost_price']);
            $this->assertRefused(fn () => $this->postPurchase([$sent]), ['items.0.cost' => Limits::PURCHASE_UPDATE_COST_TOO_LARGE], "existing simple, {$label}: cost 10,00,00,000");
        }

        $this->assertSaved($this->postPurchase([$card(['cost' => 99999999.99, 'update_cost_price' => true])]), 'ticked: cost at the column maximum');
        $this->assertSame('99999999.99', $this->cost($this->cap));

        // unticked: the cost stays on the purchase line only - its own DECIMAL(12,2) limit, as before
        $this->assertSaved($this->postPurchase([$card(['cost' => 9999999999.99, 'update_cost_price' => false])]), 'unticked: cost 9,99,99,99,999.99');
        $this->assertSame('9999999999.99', PurchaseItem::orderByDesc('id')->value('cost'));
        $this->assertSame('99999999.99', $this->cost($this->cap), 'unticked: product cost price not changed');
        $this->assertRefused(fn () => $this->postPurchase([$card(['cost' => 10000000000, 'update_cost_price' => false])]),
            ['items.0.cost' => 'The cost field must not be greater than 9999999999.99.'], 'unticked: over the purchase line column, as before');
    }

    // ------------------------------------------------------------------ existing variable

    public function test_an_existing_variable_card_limits_every_row(): void
    {
        $card = function (array $rows) {
            $card = $this->existingVariableCard($this->saree, array_map(fn ($r) => [$r[0], $r[1] ?? 1], $rows));
            foreach ($rows as $n => $r) $card['variants'][$n] = ($r[2] ?? []) + $card['variants'][$n];
            return $card;
        };

        $this->assertRefused(fn () => $this->postPurchase([$card([[$this->red], [$this->blue, 1, ['selling_price' => 1000000.01]]])]),
            ['items.0.variants.1.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'existing variable: selling 1000000.01');
        $this->assertRefused(fn () => $this->postPurchase([$card([[$this->red, 1, ['cost' => 100000000, 'update_cost_price' => true]]])]),
            ['items.0.variants.0.cost' => Limits::PURCHASE_UPDATE_COST_TOO_LARGE], 'existing variable, ticked: cost 10,00,00,000');
        $this->assertRefused(function () use ($card) {
            $sent = $card([[$this->red], [$this->green, 2, ['cost' => 100000000]]]);
            unset($sent['variants'][1]['update_cost_price']); // not sent = ticked by default
            return $this->postPurchase([$sent]);
        }, ['items.0.variants.1.cost' => Limits::PURCHASE_UPDATE_COST_TOO_LARGE], 'existing variable, ticked by default: second row');

        // a row without a quantity is skipped by design - nothing of it is written, so its cost is not checked
        $this->assertSaved($this->postPurchase([$card([[$this->red], [$this->blue, 0, ['cost' => 100000000, 'update_cost_price' => true]]])]), 'skipped row');

        $this->assertSaved($this->postPurchase([$card([[$this->red, 1, ['cost' => 100000000, 'update_cost_price' => false]],
            [$this->blue, 1, ['cost' => 99999999.99, 'update_cost_price' => true, 'selling_price' => 1000000]]])]), 'unticked over, ticked at the limits');
        $this->assertSame('150.25', $this->cost($this->red), 'unticked: variant cost price not changed');
        $this->assertSame(['99999999.99', '1000000.00'], [$this->cost($this->blue), $this->blue->fresh()->price]);
    }

    // ------------------------------------------------------------------ unchanged costs

    public function test_expense_and_saved_line_costs_keep_their_own_limit(): void
    {
        $this->assertSaved($this->postPurchase([['mode' => 'expense', 'name' => 'Shop fit-out', 'qty' => 1, 'cost' => 9999999999.99, 'gst_percent' => 0]]), 'expense at its column maximum');
        $this->assertRefused(fn () => $this->postPurchase([['mode' => 'expense', 'name' => 'Too much', 'qty' => 1, 'cost' => 10000000000, 'gst_percent' => 0]]),
            ['items.0.cost' => 'The cost field must not be greater than 9999999999.99.'], 'expense over its column, as before');

        $purchase = $this->createPurchase([$this->existingSimpleCard($this->cap, 1)]);
        $line = $purchase->items()->sole();
        $this->assertSaved($this->putPurchase($purchase, [['mode' => 'saved_product', 'id' => $line->id, 'qty' => 1, 'cost' => 9999999999.99, 'gst_percent' => 0]]),
            'saved line at its column maximum');
        $this->assertSame('9999999999.99', $line->fresh()->cost);
    }

    // ------------------------------------------------------------------ edit

    public function test_cards_added_while_editing_a_purchase_are_limited_too(): void
    {
        $purchase = $this->createPurchase([$this->existingSimpleCard($this->cap, 1)]);
        $saved = ['mode' => 'saved_product', 'id' => $purchase->items()->sole()->id, 'qty' => 1, 'cost' => 45.5, 'gst_percent' => 0];

        $this->assertRefused(fn () => $this->putPurchase($purchase, [$saved, $this->newSimpleCard(['selling_price' => 1000000.01])]),
            ['items.1.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'edit: new simple selling');
        $this->assertRefused(fn () => $this->putPurchase($purchase, [$saved, $this->newVariableCard(['S' => ['cost' => 100000000]])]),
            ['items.1.variants.0.cost' => Limits::PURCHASE_NEW_COST_TOO_LARGE], 'edit: new variable cost');
        $this->assertRefused(fn () => $this->putPurchase($purchase, [$saved, ['cost' => 100000000, 'update_cost_price' => true] + $this->existingSimpleCard($this->shirt, 1)]),
            ['items.1.cost' => Limits::PURCHASE_UPDATE_COST_TOO_LARGE], 'edit: existing simple, ticked cost');
        $this->assertRefused(function () use ($purchase, $saved) {
            $card = $this->existingVariableCard($this->saree, [[$this->red, 1]]);
            $card['variants'][0]['selling_price'] = 1200000;
            return $this->putPurchase($purchase, [$saved, $card]);
        }, ['items.1.variants.0.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'edit: existing variable selling');

        $this->assertSaved($this->putPurchase($purchase, [$saved, $this->newSimpleCard(['name' => 'Added On Edit', 'selling_price' => 1000000])]), 'edit: new simple at the limit');
        $this->assertSame('1000000.00', Product::where('name', 'Added On Edit')->sole()->selling_price);
    }

    // ------------------------------------------------------------------ infinity

    public function test_an_infinite_selling_price_or_new_card_cost_in_raw_json_is_refused(): void
    {
        $this->assertRefused(fn () => $this->rawJson([$this->newSimpleCard(['selling_price' => '__INF__'])]),
            ['items.0.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'new simple selling 1e400');
        $this->assertRefused(fn () => $this->rawJson([$this->newSimpleCard(['cost' => '__INF__'])]),
            ['items.0.cost' => Limits::PURCHASE_NEW_COST_TOO_LARGE], 'new simple cost 1e400');
        $this->assertRefused(fn () => $this->rawJson([$this->newVariableCard(['S' => ['selling_price' => '__INF__']])]),
            ['items.0.variants.0.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'new variable selling 1e400');
        $this->assertRefused(fn () => $this->rawJson([['selling_price' => '__INF__'] + $this->existingSimpleCard($this->cap, 1)]),
            ['items.0.selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'existing simple selling 1e400');
    }
}
