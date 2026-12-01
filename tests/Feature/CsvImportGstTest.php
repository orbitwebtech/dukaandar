<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Issue #6: CSV import GST support. The optional tax_rate column gives one GST rate per product:
 *  - blank or missing column = 0%; "18", "18%", "18 %", "18.0" = 18%; ".5" / "0.5" = 0.5%; "0.18" = 0.18%;
 *    rounded to 2 decimals (12.345 = 12.35%) without a warning;
 *  - invalid (abc, 150, -5, 100.01, 1e1, 5,5 ...) = product imported with 0% GST plus a warning in the issues list;
 *  - every row of a variable product must give the same effective rate (blank / invalid = 0%), otherwise the
 *    whole product is skipped (no product, variants or category); variants use the product's rate;
 *  - prices saved exactly as entered; the import stays create-only (existing SKUs skipped, never updated).
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class CsvImportGstTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';
    // The sample file's columns. (The import reads several optional columns directly, so a file without them fails
    // with a server error - an existing limitation left to Issue #7; these tests use the full column set.)
    private const HEADER = ['type', 'name', 'sku', 'barcode', 'category', 'description', 'cost_price', 'selling_price', 'tax_rate',
        'stock_qty', 'low_stock_threshold', 'status', 'variant_attributes', 'variant_sku', 'variant_barcode', 'variant_cost',
        'variant_price', 'variant_stock', 'variant_low_stock_threshold'];

    private User $owner;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ helpers

    /** A CSV text from a header and rows (each row an assoc array keyed by header column; missing = empty cell). */
    private function csv(array $rows, array $header = self::HEADER): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, $header);
        foreach ($rows as $row) {
            fputcsv($h, array_map(fn ($col) => $row[$col] ?? '', $header));
        }
        rewind($h);
        $text = stream_get_contents($h);
        fclose($h);

        return $text;
    }

    private function import(string $csv): TestResponse
    {
        return $this->post(self::S . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)])->assertRedirect();
    }

    private function simple(string $sku, string $taxRate, array $over = []): array
    {
        return $over + ['type' => 'simple', 'name' => "Item {$sku}", 'sku' => $sku, 'cost_price' => '60', 'selling_price' => '100', 'tax_rate' => $taxRate, 'stock_qty' => '5'];
    }

    /** One row per variant of a variable product; $taxRates = one tax_rate cell per row. */
    private function variable(string $sku, array $taxRates, array $over = []): array
    {
        $rows = [];
        foreach (array_values($taxRates) as $i => $tax) {
            $rows[] = $over + ['type' => 'variable', 'name' => "Var {$sku}", 'sku' => $sku, 'tax_rate' => $tax,
                'variant_attributes' => 'Size:S' . $i, 'variant_price' => '500', 'variant_stock' => '2'];
        }

        return $rows;
    }

    private function product(string $sku): ?Product
    {
        return Product::withTrashed()->where('sku', $sku)->first();
    }

    private function issues(): array
    {
        return session('importErrors') ?? [];
    }

    private function warning(int $row, string $sku, string $raw): string
    {
        return "Row {$row} (SKU {$sku}): tax_rate \"{$raw}\" is not a valid GST rate (0–100, e.g. 18 or 18%) — product imported with 0% GST.";
    }

    // ------------------------------------------------------------------ simple products: valid rates

    public function test_simple_products_save_slab_rates_exactly(): void
    {
        $rows = [];
        foreach (['0', '5', '12', '18', '28'] as $rate) {
            $rows[] = $this->simple("S{$rate}", $rate);
        }
        $this->import($this->csv($rows));

        foreach (['0' => '0.00', '5' => '5.00', '12' => '12.00', '18' => '18.00', '28' => '28.00'] as $rate => $saved) {
            $this->assertSame($saved, $this->product("S{$rate}")->tax_rate, "tax_rate {$rate}");
        }
        $this->assertSame([], $this->issues());
        $this->assertSame('Import complete: 5 created, 0 skipped', session('success'));
    }

    public function test_decimal_rates_and_the_0_and_100_boundaries(): void
    {
        $cases = ['0.25' => '0.25', '1.5' => '1.50', '3' => '3.00', '12.5' => '12.50', '0' => '0.00', '100' => '100.00'];
        $this->import($this->csv(array_map(fn ($rate, $i) => $this->simple("D{$i}", (string) $rate), array_keys($cases), array_keys(array_keys($cases)))));
        foreach (array_values($cases) as $i => $saved) {
            $this->assertSame($saved, $this->product("D{$i}")->tax_rate);
        }
        $this->assertSame([], $this->issues());
    }

    public function test_18_18percent_18space_percent_18tab_percent_and_18_0_are_the_same_rate(): void
    {
        $forms = ['18', '18%', '18 %', "18\t%", '18.0', '18.00 %'];
        $this->import($this->csv(array_map(fn ($form, $i) => $this->simple("F{$i}", $form), $forms, array_keys($forms))));
        foreach (array_keys($forms) as $i) {
            $this->assertSame('18.00', $this->product("F{$i}")->tax_rate, "form {$forms[$i]}");
        }
        $this->assertSame([], $this->issues());
    }

    public function test_leading_point_and_small_rates(): void
    {
        $this->import($this->csv([$this->simple('P1', '.5'), $this->simple('P2', '0.5'), $this->simple('P3', '0.18'), $this->simple('P4', '.5%')]));
        $this->assertSame(['0.50', '0.50', '0.18', '0.50'], [$this->product('P1')->tax_rate, $this->product('P2')->tax_rate, $this->product('P3')->tax_rate, $this->product('P4')->tax_rate]);
        $this->assertSame([], $this->issues(), '0.18 means 0.18%, not 18%');
    }

    public function test_more_than_two_decimals_is_rounded_without_a_warning_and_leading_zero_is_fine(): void
    {
        $this->import($this->csv([$this->simple('R1', '12.345'), $this->simple('R2', '05'), $this->simple('R3', '100.004')]));
        $this->assertSame(['12.35', '5.00', '100.00'], [$this->product('R1')->tax_rate, $this->product('R2')->tax_rate, $this->product('R3')->tax_rate]);
        $this->assertSame([], $this->issues());
    }

    // ------------------------------------------------------------------ simple products: missing / blank / invalid

    public function test_no_tax_rate_column_gives_0_percent_and_no_messages(): void
    {
        $header = array_values(array_diff(self::HEADER, ['tax_rate']));
        $this->import($this->csv([$this->simple('N1', ''), $this->simple('N2', '')] + [2 => $this->variable('NV', ['', ''])[0], 3 => $this->variable('NV', ['', ''])[1]], $header));

        $this->assertSame(['0.00', '0.00', '0.00'], [$this->product('N1')->tax_rate, $this->product('N2')->tax_rate, $this->product('NV')->tax_rate]);
        $this->assertSame(2, $this->product('NV')->variants()->count());
        $this->assertSame([], $this->issues());
        $this->assertSame('Import complete: 3 created, 0 skipped', session('success'), 'same result as before Issue #6');
    }

    public function test_blank_tax_rate_cell_gives_0_percent_without_a_warning(): void
    {
        $this->import($this->csv([$this->simple('B1', '')]));
        $this->assertSame('0.00', $this->product('B1')->tax_rate);
        $this->assertSame([], $this->issues());
    }

    public function test_invalid_values_import_the_product_with_0_percent_and_a_warning(): void
    {
        $invalid = ['abc', '150', '100.01', '-5', '+5', '1e1', '1E1', '5,5', '%5', '18%%', '18.'];
        $this->import($this->csv(array_map(fn ($raw, $i) => $this->simple("I{$i}", $raw), $invalid, array_keys($invalid))));

        $expected = [];
        foreach ($invalid as $i => $raw) {
            $product = $this->product("I{$i}");
            $this->assertNotNull($product, "{$raw}: the product is still imported");
            $this->assertSame('0.00', $product->tax_rate, "{$raw}: saved as 0%");
            $expected[] = $this->warning($i + 2, "I{$i}", $raw);
        }
        $this->assertSame($expected, $this->issues());
        $this->assertSame('Import complete: 11 created, 0 skipped, 11 issues', session('success'));
    }

    // ------------------------------------------------------------------ variable products

    public function test_variable_product_with_the_same_rate_in_different_forms_is_imported_with_it(): void
    {
        $this->import($this->csv($this->variable('V18', ['18', '18%', '18 %', '18.00'])));
        $product = $this->product('V18');
        $this->assertSame('18.00', $product->tax_rate);
        $this->assertSame(4, $product->variants()->count(), 'every variant created; they use the product rate');
        $this->assertSame([], $this->issues());
    }

    public function test_variable_rates_equal_after_rounding_or_leading_point_are_consistent(): void
    {
        $this->import($this->csv(array_merge($this->variable('VR', ['12.345', '12.35']), $this->variable('VP', ['.5', '0.5']))));
        $this->assertSame(['12.35', '0.50'], [$this->product('VR')->tax_rate, $this->product('VP')->tax_rate]);
        $this->assertSame([2, 2], [$this->product('VR')->variants()->count(), $this->product('VP')->variants()->count()]);
        $this->assertSame([], $this->issues());
    }

    public function test_variable_product_with_all_blank_rates_is_imported_at_0_percent_without_a_message(): void
    {
        $this->import($this->csv($this->variable('VB', ['', ''])));
        $this->assertSame('0.00', $this->product('VB')->tax_rate);
        $this->assertSame([], $this->issues());
    }

    public function test_variable_product_with_invalid_and_blank_rates_is_imported_at_0_percent_with_a_warning(): void
    {
        $this->import($this->csv($this->variable('VI', ['abc', ''])));
        $this->assertSame('0.00', $this->product('VI')->tax_rate);
        $this->assertSame(2, $this->product('VI')->variants()->count());
        $this->assertSame([$this->warning(2, 'VI', 'abc')], $this->issues());
        $this->assertSame('Import complete: 1 created, 0 skipped, 1 issues', session('success'));
    }

    public function test_variable_products_with_different_effective_rates_are_skipped_entirely(): void
    {
        $cases = [
            'VA' => [['5', ''], 'row 2: 5%, row 3: blank = 0%'],
            'VBX' => [['5', 'abc'], 'row 4: 5%, row 5: "abc" invalid = 0%'],
            'VC' => [['5', '12'], 'row 6: 5%, row 7: 12%'],
            'VD' => [['1e1', '10'], 'row 8: "1e1" invalid = 0%, row 9: 10%'],
        ];
        $rows = [];
        foreach ($cases as $sku => [$rates]) {
            $rows = array_merge($rows, $this->variable($sku, $rates, ['category' => "Cat {$sku}"]));
        }
        $this->import($this->csv($rows));

        $expected = [];
        $line = 2;
        foreach ($cases as $sku => [$rates, $found]) {
            $this->assertNull($this->product($sku), "{$sku}: no product");
            $this->assertNull(Category::where('name', "Cat {$sku}")->first(), "{$sku}: no category created");
            $expected[] = "Rows {$line}, " . ($line + 1) . " (SKU {$sku}): every row of a variable product must have the same tax_rate ({$found}) — product skipped.";
            $line += 2;
        }
        $this->assertSame(0, ProductVariant::count(), 'no variants at all');
        $this->assertSame($expected, $this->issues(), 'only the consistency errors: no "imported with 0% GST" warning');
        $this->assertSame('Import complete: 0 created, 4 skipped, 4 issues', session('success'));
    }

    public function test_a_skipped_variable_product_does_not_affect_other_products_in_the_file(): void
    {
        $this->import($this->csv(array_merge([$this->simple('OK1', '18')], $this->variable('BAD', ['5', '12']), [$this->simple('OK2', '5%')])));
        $this->assertSame(['18.00', '5.00'], [$this->product('OK1')->tax_rate, $this->product('OK2')->tax_rate]);
        $this->assertNull($this->product('BAD'));
        $this->assertSame('Import complete: 2 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_variable_product_whose_variant_rows_all_fail_is_not_created_and_gets_no_gst_warning(): void
    {
        // consistent (invalid) GST, but no variant_price on any row -> no valid variant rows (Issue #7): the product is
        // not created at all (not even archived), so it gets no "imported with 0% GST" warning either
        $this->import($this->csv($this->variable('NOVAR', ['abc', 'abc'], ['variant_price' => ''])));

        $issues = $this->issues();
        $this->assertSame([
            'Row 2 (SKU NOVAR): variant row needs variant_attributes, variant_price and variant_stock (missing: variant_price) — variant skipped.',
            'Row 3 (SKU NOVAR): variant row needs variant_attributes, variant_price and variant_stock (missing: variant_price) — variant skipped.',
            'Rows 2, 3 (SKU NOVAR): no valid variant rows — product skipped.',
        ], $issues);
        $this->assertSame([], array_values(array_filter($issues, fn ($m) => str_contains($m, 'imported with 0% GST'))));
        $this->assertNull($this->product('NOVAR'), 'no product at all, not even an archived one');
        $this->assertSame('Import complete: 0 created, 1 skipped, 3 issues', session('success'));
    }

    // ------------------------------------------------------------------ create-only, prices, sales, sample, manual form

    public function test_an_existing_sku_is_still_skipped_and_the_existing_product_is_untouched(): void
    {
        $existing = Product::create(['store_id' => $this->store->id, 'name' => 'Existing', 'sku' => 'EXIST', 'type' => 'simple', 'selling_price' => 250, 'tax_rate' => 5, 'stock_qty' => 3, 'status' => 'active']);
        $before = $existing->fresh()->getAttributes();

        $this->import($this->csv([$this->simple('EXIST', '18', ['selling_price' => '999'])]));

        $this->assertSame($before, $existing->fresh()->getAttributes(), 'GST and everything else unchanged');
        $this->assertSame(1, Product::count());
        $this->assertCount(1, $this->issues());
        $this->assertStringContainsString('(SKU EXIST): this SKU is already used by', $this->issues()[0]);
    }

    public function test_selling_and_variant_prices_are_saved_exactly_as_entered_in_both_tax_modes(): void
    {
        foreach (['0' => 'X', '1' => 'Y'] as $mode => $p) {
            $this->store->setSetting('prices_include_tax', $mode);
            $this->import($this->csv(array_merge(
                [$this->simple("{$p}S", '18', ['selling_price' => '599', 'cost_price' => '350'])],
                $this->variable("{$p}V", ['18', '18'], ['variant_price' => '2499'])
            )));
            $this->assertSame(['599.00', '350.00', '18.00'], [$this->product("{$p}S")->selling_price, $this->product("{$p}S")->cost_price, $this->product("{$p}S")->tax_rate], "mode {$mode}");
            $this->assertSame(['2499.00', '2499.00'], $this->product("{$p}V")->variants()->orderBy('id')->pluck('price')->all(), "mode {$mode}");
        }
    }

    public function test_a_sale_after_import_uses_the_imported_rate_in_both_tax_modes(): void
    {
        $this->import($this->csv([$this->simple('SALE', '18', ['selling_price' => '100', 'stock_qty' => '10'])]));
        $product = $this->product('SALE');
        $customer = Customer::create(['store_id' => $this->store->id, 'name' => 'C', 'whatsapp' => '919999999999']);
        $order = fn () => $this->post(self::S . '/orders', ['customer_id' => $customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered',
            'items' => [['product_id' => $product->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]]])->assertSessionHasNoErrors();

        $order();                                                       // exclusive (default): 18% added on top
        $first = Order::latest('id')->first()->items()->sole();
        $this->assertSame(['18.00', '18.00'], [(string) $first->tax_rate, (string) $first->tax_amount]);

        $this->store->setSetting('prices_include_tax', '1');            // inclusive: 18% extracted
        $order();
        $second = Order::latest('id')->first()->items()->sole();
        $this->assertSame(['18.00', '15.25'], [(string) $second->tax_rate, (string) $second->tax_amount]);
    }

    public function test_the_sample_csv_has_tax_rate_and_imports_cleanly(): void
    {
        $sample = $this->get(self::S . '/products/sample-csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('cost_price,selling_price,tax_rate,stock_qty', $sample);

        $this->import($sample);
        $this->assertSame([], $this->issues());
        $this->assertSame(['5.00', '12.00', '12.00'], [$this->product('KURTA-001')->tax_rate, $this->product('DUP-002')->tax_rate, $this->product('LEH-001')->tax_rate]);
        $this->assertSame(3, $this->product('LEH-001')->variants()->count());
    }

    public function test_the_manual_product_form_gst_behaviour_is_unchanged(): void
    {
        $form = ['name' => 'Manual', 'sku' => 'MAN-1', 'barcode' => '', 'type' => 'simple', 'category_id' => null, 'description' => '',
            'cost_price' => 50, 'tax_rate' => 18, 'selling_price' => 100, 'stock_qty' => 4, 'low_stock_threshold' => 5, 'status' => 'active', 'variants' => []];
        $this->post(self::S . '/products', $form)->assertSessionHasNoErrors();
        $p = $this->product('MAN-1');
        $this->assertSame('18.00', $p->tax_rate);

        $this->put(self::S . "/products/{$p->id}", ['tax_rate' => 5, 'stock_qty_original' => 4] + $form)->assertSessionHasNoErrors();
        $this->assertSame('5.00', $p->fresh()->tax_rate);
        $this->put(self::S . "/products/{$p->id}", ['tax_rate' => null, 'stock_qty_original' => 4] + $form)->assertSessionHasNoErrors();
        $this->assertSame('0.00', $p->fresh()->tax_rate, 'blank on the form = 0, as before');
        $this->put(self::S . "/products/{$p->id}", ['tax_rate' => 150, 'stock_qty_original' => 4] + $form)->assertSessionHasErrors('tax_rate');
    }
}
