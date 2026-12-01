<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Support\ProductPriceLimits;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P1: a JSON number like 1e400 / -1e400 arrives in PHP as INF / -INF. Laravel's min / max rules can't compare it (brick/math
 * throws an exception the rules don't catch: an HTTP 500). Every purchase quantity, cost, GST and id field now refuses it
 * cleanly before anything is read or written: integer fields stop at `integer` ("must be an integer"), cost and GST fields
 * at the finite-number check ("must be a number") - on create, update and the legacy single-item request. Strings ("INF",
 * "1e400"), valid values and every other message are unchanged; the product price limit fields keep their own handling.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class PurchaseNonFiniteInputTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    /** A raw JSON request: "__INF__" in the payload becomes the bare JSON number $number (json_decode turns 1e400 into INF). */
    private function raw(string $method, string $uri, array $payload, string $number, bool $wantsJson = false): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'] + ($wantsJson ? ['HTTP_ACCEPT' => 'application/json'] : []);
        return $this->call($method, $uri, [], [], [], $server, str_replace('"__INF__"', $number, json_encode($payload)));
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

    /**
     * 1e400 and -1e400 in the field "$key" (placeholder "__INF__" in $payload): a form request is redirected back with
     * exactly that one error, a JSON request gets HTTP 422 with it; no transaction, no write, nothing changed.
     */
    private function assertNonFiniteRefused(string $method, string $uri, array $payload, string $key, string $message, string $label): void
    {
        foreach (['1e400', '-1e400'] as $number) {
            $before = $this->snapshot();
            $writes = [];
            $transactions = 0;
            $recording = true;
            DB::listen(function ($q) use (&$recording, &$writes) {
                if ($recording && preg_match('/^\s*(insert|update|delete|replace)\b/i', $q->sql)) $writes[] = $q->sql;
            });
            Event::listen(TransactionBeginning::class, function () use (&$recording, &$transactions) { if ($recording) $transactions++; });
            $response = $this->raw($method, $uri, $payload, $number);
            $recording = false;

            $this->assertNotSame(500, $response->status(), "{$label} {$number}: no HTTP 500");
            $response->assertRedirect();
            $this->assertSame([$key => $message], $this->fieldErrors(), "{$label} {$number}: exactly this error");
            $this->assertSame([], $writes, "{$label} {$number}: no write");
            $this->assertSame(0, $transactions, "{$label} {$number}: refused before any transaction or lock");
            $this->assertSame($before, $this->snapshot(), "{$label} {$number}: nothing changed");

            $json = $this->raw($method, $uri, $payload, $number, true);
            $json->assertStatus(422);
            $this->assertSame([$key => [$message]], $json->json('errors'), "{$label} {$number}: JSON 422 with this error");
            $this->assertSame($before, $this->snapshot(), "{$label} {$number} (JSON): nothing changed");
        }
    }

    private function integer(string $field): string
    {
        return "The {$field} field must be an integer.";
    }

    private function number(string $field): string
    {
        return "The {$field} field must be a number.";
    }

    private function cards(): array
    {
        return [
            'expense' => ['mode' => 'expense', 'name' => 'Tape', 'qty' => 2, 'cost' => 15.5, 'gst_percent' => 0],
            'new_simple' => ['mode' => 'new_simple', 'name' => 'Linen Shirt', 'qty' => 2, 'cost' => 100, 'gst_percent' => 5, 'selling_price' => 250],
            'new_variable' => ['mode' => 'new_variable', 'name' => 'Linen Kurta', 'gst_percent' => 5, 'attributes' => [['name' => 'Size', 'values' => ['M']]],
                'variants' => [['attributes' => ['Size' => 'M'], 'qty' => 2, 'cost' => 100, 'selling_price' => 250]]],
            'existing_simple' => ['update_cost_price' => false] + $this->existingSimpleCard($this->cap, 2),
            'existing_variable' => $this->existingVariableCard($this->saree, [[$this->red, 2]]),
        ];
    }

    private function with(array $card, string $field): array
    {
        data_set($card, $field, '__INF__');
        return $card;
    }

    // ------------------------------------------------------------------ create

    public function test_every_quantity_cost_gst_and_id_field_refuses_infinity_on_create(): void
    {
        $cases = [
            ['expense', 'id', $this->integer('id')],
            ['expense', 'qty', $this->integer('qty')],
            ['expense', 'cost', $this->number('cost')],
            ['expense', 'gst_percent', $this->number('gst percent')],
            ['new_simple', 'id', $this->integer('id')],
            ['new_simple', 'qty', $this->integer('qty')],
            ['new_simple', 'gst_percent', $this->number('gst percent')],
            ['new_variable', 'id', $this->integer('id')],
            ['new_variable', 'gst_percent', $this->number('gst percent')],
            ['new_variable', 'variants.0.qty', $this->integer('variants.0.qty')],
            ['existing_simple', 'product_id', $this->integer('product id')],
            ['existing_simple', 'qty', $this->integer('qty')],
            ['existing_simple', 'cost', $this->number('cost')],
            ['existing_simple', 'gst_percent', $this->number('gst percent')],
            ['existing_variable', 'product_id', $this->integer('product id')],
            ['existing_variable', 'gst_percent', $this->number('gst percent')],
            ['existing_variable', 'variants.0.variant_id', $this->integer('variants.0.variant_id')],
            ['existing_variable', 'variants.0.qty', $this->integer('variants.0.qty')],
            ['existing_variable', 'variants.0.cost', $this->number('variants.0.cost')],
        ];
        foreach ($cases as [$mode, $field, $message]) {
            $this->assertNonFiniteRefused('POST', $this->s() . '/purchases', $this->purchasePayload([$this->with($this->cards()[$mode], $field)]),
                "items.0.{$field}", $message, "create {$mode} {$field}");
        }
    }

    // ------------------------------------------------------------------ update

    public function test_saved_lines_and_cards_refuse_infinity_on_update(): void
    {
        $simple = $this->createPurchase([$this->existingSimpleCard($this->cap, 1)]);
        $simpleCard = ['mode' => 'saved_product', 'id' => $simple->items()->sole()->id, 'qty' => 1, 'cost' => 45.5, 'gst_percent' => 0];
        foreach (['id' => $this->integer('id'), 'qty' => $this->integer('qty'), 'cost' => $this->number('cost'), 'gst_percent' => $this->number('gst percent')] as $field => $message) {
            $this->assertNonFiniteRefused('PUT', $this->s() . "/purchases/{$simple->id}", $this->purchasePayload([$this->with($simpleCard, $field)]),
                "items.0.{$field}", $message, "update saved simple line {$field}");
        }

        $variable = $this->createPurchase([$this->existingVariableCard($this->saree, [[$this->red, 1]])]);
        $linesCard = ['mode' => 'saved_product', 'gst_percent' => 0, 'lines' => [['id' => $variable->items()->sole()->id, 'qty' => 1, 'cost' => 150.75]]];
        foreach (['gst_percent' => $this->number('gst percent'), 'lines.0.id' => $this->integer('lines.0.id'), 'lines.0.qty' => $this->integer('lines.0.qty'),
            'lines.0.cost' => $this->number('lines.0.cost')] as $field => $message) {
            $this->assertNonFiniteRefused('PUT', $this->s() . "/purchases/{$variable->id}", $this->purchasePayload([$this->with($linesCard, $field)]),
                "items.0.{$field}", $message, "update saved variant lines {$field}");
        }

        $expense = $this->createPurchase([$this->cards()['expense']]);
        $line = $expense->items()->sole();
        $expenseCard = ['mode' => 'expense', 'id' => $line->id, 'name' => $line->item_name, 'qty' => 2, 'cost' => 15.5, 'gst_percent' => 0];
        foreach (['id' => $this->integer('id'), 'qty' => $this->integer('qty'), 'cost' => $this->number('cost'), 'gst_percent' => $this->number('gst percent')] as $field => $message) {
            $this->assertNonFiniteRefused('PUT', $this->s() . "/purchases/{$expense->id}", $this->purchasePayload([$this->with($expenseCard, $field)]),
                "items.0.{$field}", $message, "update saved expense line {$field}");
        }

        // a card added while editing
        $this->assertNonFiniteRefused('PUT', $this->s() . "/purchases/{$expense->id}", $this->purchasePayload([$expenseCard, $this->with($this->cards()['existing_variable'], 'variants.0.cost')]),
            'items.1.variants.0.cost', $this->number('variants.0.cost'), 'update: new existing-variable card cost');
    }

    // ------------------------------------------------------------------ legacy single-item request

    public function test_the_legacy_single_item_request_refuses_infinity_on_create_and_update(): void
    {
        $legacy = ['supplier' => 'Old Client', 'product_name' => 'Packing tape', 'qty' => 2, 'cost' => 15.5, 'gst_percent' => 0, 'purchase_date' => now()->toDateString()];
        $fields = ['qty' => $this->integer('qty'), 'cost' => $this->number('cost'), 'gst_percent' => $this->number('gst percent')];
        foreach ($fields as $field => $message) {
            $this->assertNonFiniteRefused('POST', $this->s() . '/purchases', [$field => '__INF__'] + $legacy, $field, $message, "legacy create {$field}");
        }

        $this->post($this->s() . '/purchases', $legacy)->assertSessionHasNoErrors()->assertRedirect();
        $purchase = Purchase::latest('id')->first();
        $this->assertSame([1, '31.00'], [$purchase->items()->count(), $purchase->total], 'a valid legacy request still saves');
        foreach ($fields as $field => $message) {
            $this->assertNonFiniteRefused('PUT', $this->s() . "/purchases/{$purchase->id}", [$field => '__INF__'] + $legacy, $field, $message, "legacy update {$field}");
        }
    }

    // ------------------------------------------------------------------ unchanged behaviour

    public function test_string_values_keep_the_message_the_form_shows(): void
    {
        $post = fn (array $card) => $this->post($this->s() . '/purchases', $this->purchasePayload([$card]));
        $expense = $this->cards()['expense'];
        foreach ([
            ['cost', 'INF', $this->number('cost')], ['cost', 'Infinity', $this->number('cost')], ['cost', 'NaN', $this->number('cost')],
            ['cost', '1e400', 'The cost field must not be greater than 9999999999.99.'], ['cost', '-1e400', 'The cost field must be at least 0.'],
            ['qty', 'INF', $this->integer('qty')], ['qty', 'Infinity', $this->integer('qty')], ['qty', 'NaN', $this->integer('qty')],
            ['gst_percent', 'INF', $this->number('gst percent')], ['gst_percent', '1e400', 'The gst percent field must not be greater than 100.'],
        ] as [$field, $value, $message]) {
            $post([$field => $value] + $expense)->assertRedirect();
            $this->assertSame(["items.0.{$field}" => $message], $this->fieldErrors(), "string {$field} \"{$value}\"");
        }

        // A value failing two rules at once: before P1 the error list held both "must be an integer." and "must not be greater
        // than 1000000."; with `bail` it holds only the first. The form shows only the first message of a field (Inertia
        // shares $errors[0]), so what the user sees is unchanged; a JSON client now gets that one message.
        $post(['qty' => '1e400'] + $expense)->assertRedirect();
        $this->assertSame(['items.0.qty' => $this->integer('qty')], $this->fieldErrors(), 'string qty "1e400": only the first (displayed) message');
    }

    public function test_existing_messages_for_invalid_values_are_unchanged(): void
    {
        $post = fn (array $card) => $this->post($this->s() . '/purchases', $this->purchasePayload([$card]));
        $c = $this->cards();
        foreach ([
            ['expense', 'cost', 'abc', $this->number('cost')],
            ['expense', 'cost', -1, 'The cost field must be at least 0.'],
            ['expense', 'cost', 10000000000, 'The cost field must not be greater than 9999999999.99.'],
            ['expense', 'qty', 0, 'The qty field must be at least 1.'],
            ['expense', 'qty', 1.5, $this->integer('qty')],
            ['expense', 'qty', 1000001, 'The qty field must not be greater than 1000000.'],
            ['expense', 'gst_percent', 101, 'The gst percent field must not be greater than 100.'],
            ['expense', 'gst_percent', -1, 'The gst percent field must be at least 0.'],
            ['expense', 'id', 0, 'The id field must be at least 1.'],
            ['existing_simple', 'product_id', 0, 'The product id field must be at least 1.'],
            ['existing_simple', 'product_id', '', 'Select a product.'],
            ['existing_variable', 'variants.0.qty', -1, 'The variants.0.qty field must be at least 0.'],
            ['existing_variable', 'variants.0.cost', 'abc', $this->number('variants.0.cost')],
            ['new_variable', 'variants.0.qty', 1000001, 'The variants.0.qty field must not be greater than 1000000.'],
        ] as [$mode, $field, $value, $message]) {
            $card = $c[$mode];
            data_set($card, $field, $value);
            $post($card)->assertRedirect();
            $this->assertSame(["items.0.{$field}" => $message], $this->fieldErrors(), "{$mode} {$field} = " . var_export($value, true));
        }

        $legacy = ['product_name' => 'Packing tape', 'qty' => 0, 'cost' => -1, 'gst_percent' => 101, 'purchase_date' => now()->toDateString()];
        $this->post($this->s() . '/purchases', $legacy)->assertRedirect();
        $this->assertSame(['cost' => 'The cost field must be at least 0.', 'gst_percent' => 'The gst percent field must not be greater than 100.',
            'qty' => 'The qty field must be at least 1.'], $this->fieldErrors(), 'legacy request messages');
    }

    public function test_the_product_price_limit_fields_keep_their_own_handling(): void
    {
        $c = $this->cards();
        foreach ([
            ['new_simple', 'selling_price', '1e400', ProductPriceLimits::SELLING_PRICE_TOO_LARGE],
            ['new_simple', 'selling_price', '-1e400', 'The selling_price field must be a number.'],
            ['new_simple', 'cost', '1e400', ProductPriceLimits::PURCHASE_NEW_COST_TOO_LARGE],
            ['new_variable', 'variants.0.cost', '-1e400', 'The variants.0.cost field must be a number.'],
            ['existing_variable', 'variants.0.selling_price', '1e400', ProductPriceLimits::SELLING_PRICE_TOO_LARGE],
        ] as [$mode, $field, $number, $message]) {
            $this->raw('POST', $this->s() . '/purchases', $this->purchasePayload([$this->with($c[$mode], $field)]), $number)->assertRedirect();
            $this->assertSame(["items.0.{$field}" => $message], $this->fieldErrors(), "{$mode} {$field} {$number} (accepted product price limits, unchanged)");
        }
    }

    public function test_valid_purchases_save_as_before(): void
    {
        $c = $this->cards();
        $this->post($this->s() . '/purchases', $this->purchasePayload(array_values($c)))->assertSessionHasNoErrors()->assertRedirect();
        $p = Purchase::latest('id')->first();
        // 2 x 15.50 = 31.00; 2 x 100 = 200.00 (+10.00); 2 x 100 = 200.00 (+10.00); 2 x 45.50 = 91.00; 2 x 150.75 = 301.50
        $this->assertSame(['823.50', '20.00', '843.50', 5], [$p->subtotal, $p->gst_amount, $p->total, $p->items()->count()]);

        // the same values sent as raw JSON numbers (not strings) also save
        $this->raw('POST', $this->s() . '/purchases', $this->purchasePayload([$c['expense']]), '0')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('31.00', Purchase::latest('id')->first()->total);
    }
}
