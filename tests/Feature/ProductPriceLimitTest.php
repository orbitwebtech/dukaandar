<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Support\ProductPriceLimits as Limits;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Product price limits (follow-up of Orders L3), product form:
 *  - a simple product's selling price and every variant's price (new and existing variants) at most ₹10,00,000 - the
 *    highest unit price an order takes - on create and edit, Draft products included;
 *  - product and variant cost prices at most ₹9,99,99,999.99, their column's maximum (no business limit);
 *  - a JSON 1e400 (INF) is refused with the field's message instead of an HTTP 500;
 *  - a refused price writes nothing; the create / edit pages receive the limits; a ₹10,00,000 product can be ordered.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class ProductPriceLimitTest extends TestCase
{
    use StockLedgerFixtures;

    private const LIMITS = ['selling_price_max' => 1000000, 'cost_price_max' => 99999999.99];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function newSimple(array $over = []): array
    {
        static $n = 0;
        $n++;
        return $over + ['name' => "Limit Product {$n}", 'sku' => "LIM-{$n}", 'barcode' => '', 'type' => 'simple', 'category_id' => null,
            'description' => '', 'cost_price' => null, 'tax_rate' => 0, 'selling_price' => 100, 'stock_qty' => 1, 'low_stock_threshold' => 5,
            'status' => 'active'];
    }

    private function newVariable(array $variants, array $over = []): array
    {
        return $this->newSimple($over + ['type' => 'variable', 'selling_price' => null, 'variants' => $variants]);
    }

    private function variantRow(string $color, $price, $cost = null): array
    {
        return ['sku' => '', 'barcode' => '', 'price' => $price, 'cost_price' => $cost, 'stock_qty' => 1, 'low_stock_threshold' => 2,
            'is_default' => false, 'attributes' => [['key' => 'Color', 'value' => $color]]];
    }

    private function createProduct(array $payload): TestResponse
    {
        return $this->post($this->s() . '/products', $payload);
    }

    private function updateProduct(Product $product, array $payload): TestResponse
    {
        return $this->put($this->s() . "/products/{$product->id}", $payload);
    }

    /** A raw JSON request: "__INF__" in the payload becomes 1e400 (json_decode turns it into INF), or -1e400. */
    private function rawJson(string $method, string $uri, array $payload, string $number = '1e400'): TestResponse
    {
        return $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => 'application/json'], str_replace('"__INF__"', $number, json_encode($payload)));
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['products', 'product_variants', 'stock_movements'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    /** field => message of the last response (the session may hold the error bag serialized). */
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
        $this->assertSame(0, $transactions, "{$label}: refused before any transaction");
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing changed");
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

    // ------------------------------------------------------------------ pages

    public function test_the_create_and_edit_pages_receive_the_limits(): void
    {
        $this->assertSame(self::LIMITS, $this->props($this->get($this->s() . '/products/create')->assertOk())['limits']);
        $this->assertSame(self::LIMITS, $this->props($this->get($this->s() . "/products/{$this->shirt->id}/edit")->assertOk())['limits']);
        $this->assertSame(self::LIMITS, $this->props($this->get($this->s() . "/products/{$this->saree->id}/edit")->assertOk())['limits']);
        $this->assertSame(self::LIMITS, Limits::forForm(), 'read from OrderAmountLimits, no numbers of its own');
    }

    // ------------------------------------------------------------------ selling price

    public function test_a_simple_selling_price_is_limited_to_ten_lakh_on_create(): void
    {
        foreach (['999999.99' => '999999.99', '1000000' => '1000000.00', '1000000.00' => '1000000.00', '0' => '0.00'] as $typed => $saved) {
            $this->assertSaved($this->createProduct($this->newSimple(['sku' => "OK-{$typed}", 'selling_price' => $typed])), "selling {$typed}");
            $this->assertSame($saved, Product::where('sku', "OK-{$typed}")->sole()->selling_price, "selling {$typed} saved");
        }
        $this->assertSaved($this->createProduct($this->newSimple(['sku' => 'OK-INT', 'selling_price' => 1000000])), 'selling 1000000 (JSON number)');
        $this->assertSame('1000000.00', Product::where('sku', 'OK-INT')->sole()->selling_price);

        foreach (['1000000.01' => 1000000.01, 'one extra zero' => 10000000, '10,00,001' => 1000001, 'a barcode typed by mistake' => '8901234567890'] as $label => $typed) {
            $this->assertRefused(fn () => $this->createProduct($this->newSimple(['selling_price' => $typed])),
                ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], "selling {$label}");
        }
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['selling_price' => 1000000.01, 'status' => 'draft'])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'a Draft product is limited too');
    }

    public function test_a_simple_selling_price_is_limited_on_edit(): void
    {
        $this->assertRefused(fn () => $this->updateProduct($this->shirt, $this->productForm($this->shirt, ['selling_price' => 1000000.01])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'edit: selling 1000000.01');
        $this->assertRefused(fn () => $this->updateProduct($this->shirt, $this->productForm($this->shirt, ['selling_price' => 1200000, 'status' => 'draft'])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'edit: Draft selling 12,00,000');

        $this->assertSaved($this->updateProduct($this->shirt, $this->productForm($this->shirt, ['selling_price' => 1000000])), 'edit: selling 1000000');
        $this->assertSame('1000000.00', $this->shirt->fresh()->selling_price);
    }

    public function test_other_selling_price_messages_are_unchanged(): void
    {
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['selling_price' => 'abc'])),
            ['selling_price' => 'The selling price field must be a number.'], 'not a number');
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['selling_price' => -1])),
            ['selling_price' => 'The selling price field must be at least 0.'], 'negative');
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', '')])),
            ['variants.0.price' => 'The price field is required.'], 'variant price missing');
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', -5)])),
            ['variants.0.price' => 'The price field must be at least 0.'], 'variant price negative');
    }

    public function test_a_variant_price_is_limited_for_new_and_existing_variants(): void
    {
        // create: every variant row
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 1000000.01)])),
            ['variants.0.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'create: variant 1000000.01');
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 500), $this->variantRow('Blue', 1500000)], ['status' => 'draft'])),
            ['variants.1.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'create: Draft, second variant 15,00,000');
        $this->assertSaved($this->createProduct($this->newVariable([$this->variantRow('Red', 1000000), $this->variantRow('Blue', '999999.99')], ['sku' => 'VAR-OK'])), 'create: variants at the limit');
        $this->assertSame(['1000000.00', '999999.99'], Product::where('sku', 'VAR-OK')->sole()->variants()->orderBy('id')->pluck('price')->all());

        // edit: an existing variant, and a variant added on the edit form
        $form = $this->productForm($this->saree);
        $form['variants'][0]['price'] = 1000000.01;
        $this->assertRefused(fn () => $this->updateProduct($this->saree, $form), ['variants.0.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'edit: existing variant');

        $form = $this->productForm($this->saree);
        $form['variants'][] = $this->variantRow('Yellow', 10000000);
        $this->assertRefused(fn () => $this->updateProduct($this->saree, $form), ['variants.3.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'edit: new variant');

        $form = $this->productForm($this->saree);
        $form['variants'][2]['price'] = 1000000;
        $this->assertSaved($this->updateProduct($this->saree, $form), 'edit: existing variant at the limit');
        $this->assertSame('1000000.00', $this->green->fresh()->price);
    }

    // ------------------------------------------------------------------ cost price

    public function test_cost_prices_are_capped_at_their_column_maximum(): void
    {
        foreach (['5000000' => '5000000.00', '99999999.99' => '99999999.99'] as $typed => $saved) {
            $this->assertSaved($this->createProduct($this->newSimple(['sku' => "COST-{$typed}", 'cost_price' => $typed])), "cost {$typed}");
            $this->assertSame($saved, Product::where('sku', "COST-{$typed}")->sole()->cost_price, "cost {$typed} saved");
        }
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['cost_price' => 100000000])),
            ['cost_price' => Limits::COST_PRICE_TOO_LARGE], 'create: cost 10,00,00,000');
        $this->assertRefused(fn () => $this->updateProduct($this->shirt, $this->productForm($this->shirt, ['cost_price' => '99999999.999'])),
            ['cost_price' => Limits::COST_PRICE_TOO_LARGE], 'edit: cost 99999999.999');

        $this->assertSaved($this->createProduct($this->newVariable([$this->variantRow('Red', 100, 99999999.99)], ['sku' => 'VCOST'])), 'variant cost at the column maximum');
        $this->assertSame('99999999.99', Product::where('sku', 'VCOST')->sole()->variants()->sole()->cost_price);
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 100, 100000000)])),
            ['variants.0.cost_price' => Limits::VARIANT_COST_TOO_LARGE], 'create: variant cost 10,00,00,000');
        $form = $this->productForm($this->saree);
        $form['variants'][1]['cost_price'] = 100000000;
        $this->assertRefused(fn () => $this->updateProduct($this->saree, $form), ['variants.1.cost_price' => Limits::VARIANT_COST_TOO_LARGE], 'edit: variant cost');
    }

    // ------------------------------------------------------------------ infinity

    public function test_an_infinite_number_in_a_raw_json_request_is_refused(): void
    {
        $cases = [
            'selling price' => [$this->newSimple(['selling_price' => '__INF__']), 'selling_price', Limits::SELLING_PRICE_TOO_LARGE],
            'cost price' => [$this->newSimple(['cost_price' => '__INF__']), 'cost_price', Limits::COST_PRICE_TOO_LARGE],
            'variant price' => [$this->newVariable([$this->variantRow('Red', '__INF__')]), 'variants.0.price', Limits::VARIANT_PRICE_TOO_LARGE],
            'variant cost' => [$this->newVariable([$this->variantRow('Red', 100, '__INF__')]), 'variants.0.cost_price', Limits::VARIANT_COST_TOO_LARGE],
        ];
        foreach ($cases as $label => [$payload, $key, $message]) {
            $this->assertRefused(fn () => $this->rawJson('POST', $this->s() . '/products', $payload), [$key => $message], "create: {$label} 1e400");
            // minus infinity is not a number at all: Laravel's usual message (as on the order form, L3)
            $this->assertRefused(fn () => $this->rawJson('POST', $this->s() . '/products', $payload, '-1e400'),
                [$key => trans('validation.numeric', ['attribute' => $key])], "create: {$label} -1e400");
        }
        $this->assertRefused(fn () => $this->rawJson('PUT', $this->s() . "/products/{$this->shirt->id}", $this->productForm($this->shirt, ['selling_price' => '__INF__'])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'edit: selling price 1e400');
        $form = $this->productForm($this->saree);
        $form['variants'][0]['price'] = '__INF__';
        $this->assertRefused(fn () => $this->rawJson('PUT', $this->s() . "/products/{$this->saree->id}", $form),
            ['variants.0.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'edit: variant price 1e400');
    }

    // ------------------------------------------------------------------ hidden section (review finding M1)
    // The form sends both sections whatever the type (Products/Form.jsx), but the server saves only the active one: a
    // variable product's selling_price is never saved, and a simple product's variants are never read. The ₹10,00,000 /
    // column maximum applies to the active section only; every other check on the hidden values stays as before.

    public function test_the_rule_helpers_drop_only_the_maximum_when_not_limited(): void
    {
        $finite = fn (array $rules) => array_map(fn ($r) => $r instanceof \Closure ? 'finite' : $r, $rules);
        $this->assertSame(['bail', 'nullable', 'numeric', 'finite', 'min:0', 'max:1000000'], $finite(Limits::sellingRules('nullable', Limits::SELLING_PRICE_TOO_LARGE)));
        $this->assertSame(['bail', 'nullable', 'numeric', 'finite', 'min:0'], $finite(Limits::sellingRules('nullable', Limits::SELLING_PRICE_TOO_LARGE, false)));
        $this->assertSame(['bail', 'required_with:variants', 'numeric', 'finite', 'min:0'], $finite(Limits::sellingRules('required_with:variants', Limits::VARIANT_PRICE_TOO_LARGE, false)));
        $this->assertSame(['bail', 'nullable', 'numeric', 'finite', 'min:0', 'max:99999999.99'], $finite(Limits::costRules('nullable', Limits::VARIANT_COST_TOO_LARGE)));
        $this->assertSame(['bail', 'nullable', 'numeric', 'finite', 'min:0'], $finite(Limits::costRules('nullable', Limits::VARIANT_COST_TOO_LARGE, false)));
    }

    public function test_create_a_variable_product_with_a_hidden_over_limit_selling_price(): void
    {
        // typed while Simple, then switched to Variable: the hidden selling price is not saved, so it is not limited
        $this->assertSaved($this->createProduct($this->newVariable([$this->variantRow('Red', 500)], ['sku' => 'HID-VAR', 'selling_price' => 1500000])), 'variable with hidden selling 15,00,000');
        $p = Product::where('sku', 'HID-VAR')->sole();
        $this->assertSame(['variable', null, ['500.00']], [$p->type, $p->selling_price, $p->variants()->pluck('price')->all()]);
    }

    public function test_create_a_simple_product_with_hidden_over_limit_variants(): void
    {
        // variants typed while Variable, then switched to Simple: the hidden variants are never read, so they are not limited
        $this->assertSaved($this->createProduct($this->newSimple(['sku' => 'HID-SIM', 'selling_price' => 100,
            'variants' => [$this->variantRow('Red', 1500000), $this->variantRow('Blue', 500, 100000000)]])), 'simple with hidden over-limit variants');
        $p = Product::where('sku', 'HID-SIM')->sole();
        $this->assertSame(['simple', '100.00', 0], [$p->type, $p->selling_price, $p->variants()->count()]);
    }

    public function test_edit_a_variable_product_with_a_hidden_over_limit_selling_price(): void
    {
        $this->assertSaved($this->updateProduct($this->saree, $this->productForm($this->saree, ['name' => 'Silk Saree Renamed', 'selling_price' => 1500000])), 'edit variable, hidden selling 15,00,000');
        $saree = $this->saree->fresh();
        $this->assertSame(['Silk Saree Renamed', 'variable', null, 3], [$saree->name, $saree->type, $saree->selling_price, $saree->variants()->count()]);
    }

    public function test_variable_to_simple_conversion_with_hidden_over_limit_variants(): void
    {
        // variants without stock or history may be deleted (VariantDeletionProtectionTest); their hidden prices are not limited
        $p = $this->product(['name' => 'Convert To Simple', 'sku' => 'CONV-S', 'type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        $this->variant($p, 'CONV-S-R', ['Color' => 'Red'], 0);
        $this->variant($p, 'CONV-S-B', ['Color' => 'Blue'], 0);
        $form = $this->productForm($p, ['type' => 'simple', 'selling_price' => 500, 'stock_qty' => 0]);
        $form['variants'][0]['price'] = 1500000;
        $form['variants'][1]['cost_price'] = 100000000;

        $this->assertSaved($this->updateProduct($p, $form), 'variable -> simple with hidden over-limit variants');
        $p = $p->fresh();
        $this->assertSame(['simple', '500.00', 0], [$p->type, $p->selling_price, $p->variants()->count()]);
    }

    public function test_simple_to_variable_conversion_with_a_hidden_legacy_selling_price(): void
    {
        // a simple product priced above the limit before it existed (no stock, no history) can still become Variable;
        // the conversion keeps the saved selling price, as it always has (ProductController::update(), not re-validated)
        $p = $this->product(['name' => 'Convert To Variable', 'sku' => 'CONV-V', 'selling_price' => 1500000, 'stock_qty' => 0]);
        $form = $this->productForm($p, ['type' => 'variable', 'variants' => [$this->variantRow('Red', 500)]]);
        $this->assertSame('1500000.00', $form['selling_price'], 'the form sends the saved price as a hidden field');

        $this->assertSaved($this->updateProduct($p, $form), 'simple -> variable with hidden selling 15,00,000');
        $p = $p->fresh();
        $this->assertSame(['variable', '1500000.00', ['500.00']], [$p->type, $p->selling_price, $p->variants()->pluck('price')->all()]);
    }

    public function test_an_existing_variable_product_with_a_retained_legacy_selling_price_can_be_edited(): void
    {
        // kept by an earlier Simple -> Variable conversion; the edit form sends it as a hidden field on every save
        $p = $this->product(['name' => 'Legacy Variable', 'sku' => 'LEG-VAR', 'type' => 'variable', 'selling_price' => 1500000, 'stock_qty' => 0]);
        $this->variant($p, 'LEG-VAR-R', ['Color' => 'Red']);
        $form = $this->productForm($p, ['name' => 'Legacy Variable Renamed']);
        $this->assertSame('1500000.00', $form['selling_price'], 'the form sends the retained price as a hidden field');

        $this->assertSaved($this->updateProduct($p, $form), 'edit legacy variable product');
        $p = $p->fresh();
        $this->assertSame(['Legacy Variable Renamed', null], [$p->name, $p->selling_price], 'a normal variable save clears the unused price, as before');
    }

    public function test_the_active_type_is_still_limited_when_the_hidden_section_has_values(): void
    {
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 1500000)], ['selling_price' => 1500000])),
            ['variants.0.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'create variable: active variant price, hidden selling');
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 500, 100000000)], ['selling_price' => 1500000])),
            ['variants.0.cost_price' => Limits::VARIANT_COST_TOO_LARGE], 'create variable: active variant cost, hidden selling');
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 500)], ['cost_price' => 100000000])),
            ['cost_price' => Limits::COST_PRICE_TOO_LARGE], 'create variable: product cost price is limited for both types');
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['selling_price' => 1500000, 'variants' => [$this->variantRow('Red', 1500000, 100000000)]])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'create simple: active selling, hidden variants');

        $form = $this->productForm($this->saree, ['selling_price' => 1500000]);
        $form['variants'][0]['price'] = 1500000;
        $this->assertRefused(fn () => $this->updateProduct($this->saree, $form), ['variants.0.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'edit variable: active variant price, hidden selling');
        $this->assertRefused(fn () => $this->updateProduct($this->shirt, $this->productForm($this->shirt, ['selling_price' => 1500000, 'variants' => [$this->variantRow('Red', 1500000)]])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'edit simple: active selling, hidden variants');
    }

    public function test_hidden_values_keep_their_existing_checks(): void
    {
        // only the maximum is dropped for the hidden section; everything else is refused exactly as before
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 500)], ['selling_price' => 'abc'])),
            ['selling_price' => 'The selling price field must be a number.'], 'hidden selling "abc"');
        $this->assertRefused(fn () => $this->createProduct($this->newVariable([$this->variantRow('Red', 500)], ['selling_price' => -1])),
            ['selling_price' => 'The selling price field must be at least 0.'], 'hidden selling -1');
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['variants' => [$this->variantRow('Red', '')]])),
            ['variants.0.price' => 'The price field is required.'], 'hidden variant price blank');
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['variants' => [$this->variantRow('Red', -5)]])),
            ['variants.0.price' => 'The price field must be at least 0.'], 'hidden variant price negative');
        $this->assertRefused(fn () => $this->createProduct($this->newSimple(['variants' => [$this->variantRow('Red', 500, 'abc')]])),
            ['variants.0.cost_price' => 'The cost field must be a number.'], 'hidden variant cost "abc"');
        // a crafted JSON infinity in a hidden field is still refused (never an HTTP 500)
        $this->assertRefused(fn () => $this->rawJson('POST', $this->s() . '/products', $this->newVariable([$this->variantRow('Red', 500)], ['selling_price' => '__INF__'])),
            ['selling_price' => Limits::SELLING_PRICE_TOO_LARGE], 'hidden selling 1e400');
        $this->assertRefused(fn () => $this->rawJson('POST', $this->s() . '/products', $this->newSimple(['variants' => [$this->variantRow('Red', '__INF__')]])),
            ['variants.0.price' => Limits::VARIANT_PRICE_TOO_LARGE], 'hidden variant price 1e400');
    }

    // ------------------------------------------------------------------ orders

    public function test_a_product_at_exactly_ten_lakh_can_be_ordered_at_its_price(): void
    {
        $this->assertSaved($this->createProduct($this->newSimple(['sku' => 'TEN-LAKH', 'selling_price' => 1000000, 'stock_qty' => 2])), 'simple at the limit');
        $this->assertSaved($this->createProduct($this->newVariable([$this->variantRow('Gold', 1000000)], ['sku' => 'TEN-LAKH-V'])), 'variant at the limit');
        $simple = Product::where('sku', 'TEN-LAKH')->sole();
        $variable = Product::where('sku', 'TEN-LAKH-V')->sole();

        $order = $this->createOrder([$this->line($simple, 1), $this->line($variable, 1, $variable->variants()->sole())], ['status' => 'confirmed']);
        $this->assertSame(['1000000.00', '1000000.00'], $order->items()->orderBy('id')->pluck('unit_price')->all());
        $this->assertSame(['2000000.00', '2000000.00'], [$order->subtotal, $order->total]);
        $this->assertInstanceOf(Order::class, $order);
    }
}
