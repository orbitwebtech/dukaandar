<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Services\SkuService;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Issue #7 - CSV import validation (Revision 4):
 *  - file checks: readable, UTF-8, byte-order mark, comma separator, header letter case (tax_rate exact), duplicate
 *    and missing columns, unknown columns, blank headers;
 *  - rows: missing optional columns = blank, blank rows ignored, unclosed quotes / extra values skip the record;
 *  - strict numbers (thousands and Indian grouping, no negatives, whole-number stock): invalid = blank / 0 + warning;
 *    an invalid variant_price skips that variant; an invalid simple selling_price imports the product as Draft (T6);
 *    a selling price / variant_price over ₹10,00,000 is handled the same way (product price limits, CsvImportPriceLimitTest);
 *  - length limits, status values, strict variant attributes and duplicate combinations;
 *  - every product is checked before anything of it is written; counts: created + skipped = products in the file;
 *  - default variant SKUs fall back to the unchanged generator (T3), whose 25-attempt limit rolls everything back.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class CsvImportValidationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';
    private const HEADER = ['type', 'name', 'sku', 'barcode', 'category', 'description', 'cost_price', 'selling_price', 'tax_rate',
        'stock_qty', 'low_stock_threshold', 'status', 'variant_attributes', 'variant_sku', 'variant_barcode', 'variant_cost',
        'variant_price', 'variant_stock', 'variant_low_stock_threshold'];
    private const AMOUNT = 'is not a valid amount (e.g. 1499.50 or 1,499.50)';
    private const WHOLE = 'is not a valid whole number (e.g. 25 or 1,000)';
    private const DRAFT = '— imported as Draft without selling_price. Enter the selling price and make the product Active before selling it.';

    private Organization $org;
    private User $owner;
    private Store $store;
    private Store $otherStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $this->org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $this->org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $this->org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $this->org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->otherStore = Store::create(['organization_id' => $this->org->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);
        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ helpers

    /** CSV text from a header and rows (each row an assoc array keyed by header column; missing = empty cell). */
    private function csv(array $rows, array $header = self::HEADER): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, $header, ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($h, array_map(fn ($col) => $row[$col] ?? '', $header), ',', '"', '\\');
        }
        rewind($h);
        $text = stream_get_contents($h);
        fclose($h);

        return $text;
    }

    private function post_(string $text): TestResponse
    {
        return $this->post(self::S . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $text)]);
    }

    private function import(string $text): TestResponse
    {
        return $this->post_($text)->assertRedirect();
    }

    private function simple(string $sku, array $over = []): array
    {
        return $over + ['type' => 'simple', 'name' => "Item {$sku}", 'sku' => $sku, 'selling_price' => '100', 'stock_qty' => '5'];
    }

    private function variant(string $sku, string $attributes, array $over = []): array
    {
        return $over + ['type' => 'variable', 'name' => "Var {$sku}", 'sku' => $sku, 'variant_attributes' => $attributes, 'variant_price' => '500', 'variant_stock' => '2'];
    }

    private function product(string $sku): ?Product
    {
        return Product::withTrashed()->where('store_id', $this->store->id)->where('sku', $sku)->first();
    }

    private function issues(): array
    {
        return session('importErrors') ?? [];
    }

    private function counts(): array
    {
        return [Product::withTrashed()->count(), ProductVariant::count(), Category::count()];
    }

    private function existing(Store $store, string $name, string $sku, array $over = []): Product
    {
        return Product::create($over + ['store_id' => $store->id, 'name' => $name, 'sku' => $sku, 'type' => 'simple', 'selling_price' => 250, 'stock_qty' => 3, 'status' => 'active']);
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    // ================================================== A. file level

    public function test_a_file_that_is_not_utf8_is_refused_and_nothing_is_imported(): void
    {
        $this->post_("type,name,sku\nsimple,Caf\xE9 Kurta,C1\n")->assertRedirect()
            ->assertSessionHasErrors(['file' => 'This file is not saved as UTF-8. In Excel use Save As → "CSV UTF-8 (Comma delimited) (*.csv)", then import again.']);
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_an_ascii_only_file_is_accepted(): void
    {
        $this->import("type,name,sku,selling_price\nsimple,Plain Kurta,P1,10\n");
        $this->assertSame('10.00', $this->product('P1')->selling_price);
        $this->assertSame('Import complete: 1 created, 0 skipped', session('success'));
    }

    public function test_a_byte_order_mark_is_removed_before_a_plain_or_quoted_header(): void
    {
        $this->import("\xEF\xBB\xBFtype,name,sku\nsimple,Bom One,BOM1\n");
        $this->assertSame([], $this->issues());
        $this->import("\xEF\xBB\xBF\"type\",\"name\",\"sku\"\nsimple,Bom Two,BOM2\n");
        $this->assertSame([], $this->issues());
        $this->assertNotNull($this->product('BOM1'));
        $this->assertNotNull($this->product('BOM2'));
    }

    public function test_a_file_with_only_a_byte_order_mark_is_empty(): void
    {
        $this->post_("\xEF\xBB\xBF")->assertRedirect()->assertSessionHasErrors(['file' => 'CSV is empty.']);
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_a_semicolon_separated_file_is_refused_with_a_clear_message(): void
    {
        $this->post_("type;name;sku;selling_price\nsimple;Semi Kurta;S1;10\n")->assertRedirect()->assertSessionHasErrors(['file' =>
            'This file uses semicolons (;) between columns. Save it as a comma-separated file (in Excel: Save As → "CSV UTF-8 (Comma delimited) (*.csv)") and import again.']);
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_a_column_given_twice_in_any_letter_case_refuses_the_file(): void
    {
        $this->post_("type,name,SKU,sku\nsimple,Dup,D1,D1\n")->assertRedirect()->assertSessionHasErrors(['file' =>
            'Duplicate column: "SKU" (column 3) and "sku" (column 4) are the same column. Each column may appear only once.']);
        $this->post_("type,name,sku,tax_rate,tax_rate\nsimple,Dup,D2,5,5\n")->assertRedirect()->assertSessionHasErrors(['file' =>
            'Duplicate column: "tax_rate" (column 4) and "tax_rate" (column 5) are the same column. Each column may appear only once.']);
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_a_tax_rate_lookalike_next_to_tax_rate_is_ignored_with_a_note(): void
    {
        $this->import("type,name,sku,tax_rate,TAX_RATE\nsimple,Gst Kurta,TX1,18,5\n");
        $this->assertSame('18.00', $this->product('TX1')->tax_rate);
        $this->assertSame(['Column "TAX_RATE" ignored: the GST column must be named exactly tax_rate (lowercase); GST was read from the tax_rate column.'], $this->issues());
    }

    public function test_a_tax_rate_lookalike_alone_gives_0_percent_with_a_note(): void
    {
        $this->import("type,name,sku,Tax_Rate\nsimple,Gst Kurta,TX2,18\n");
        $this->assertSame('0.00', $this->product('TX2')->tax_rate);
        $this->assertSame(['Column "Tax_Rate" ignored: the GST column must be named exactly tax_rate (lowercase) — GST was imported as 0%.'], $this->issues());
        $this->assertSame('Import complete: 1 created, 0 skipped, 1 issues', session('success'));
    }

    public function test_headers_in_any_letter_case_are_recognised_except_tax_rate_which_stays_exact(): void
    {
        $header = array_map(fn ($c) => $c === 'tax_rate' ? $c : strtoupper($c), self::HEADER);
        $header[1] = 'Name';
        $rows = [
            ['TYPE' => 'simple', 'Name' => 'Caps Kurta', 'SKU' => 'CAP1', 'BARCODE' => '890123', 'CATEGORY' => 'Caps', 'DESCRIPTION' => 'Soft',
                'COST_PRICE' => '60', 'SELLING_PRICE' => '100', 'tax_rate' => '12', 'STOCK_QTY' => '4', 'LOW_STOCK_THRESHOLD' => '2', 'STATUS' => 'draft'],
            ['TYPE' => 'variable', 'Name' => 'Caps Gown', 'SKU' => 'CAP2', 'tax_rate' => '5', 'VARIANT_ATTRIBUTES' => 'Size:M', 'VARIANT_SKU' => 'CAP2-M',
                'VARIANT_BARCODE' => '777', 'VARIANT_COST' => '300', 'VARIANT_PRICE' => '900', 'VARIANT_STOCK' => '3', 'VARIANT_LOW_STOCK_THRESHOLD' => '1'],
        ];
        $this->import($this->csv($rows, $header));

        $this->assertSame([], $this->issues());
        $kurta = $this->product('CAP1');
        $this->assertSame(['890123', 'Soft', '60.00', '100.00', '12.00', 4, 2, 'draft', 'Caps'],
            [$kurta->barcode, $kurta->description, $kurta->cost_price, $kurta->selling_price, $kurta->tax_rate, (int) $kurta->stock_qty, (int) $kurta->low_stock_threshold, $kurta->status, $kurta->category->name]);
        $v = $this->product('CAP2')->variants()->sole();
        $this->assertSame(['CAP2-M', '777', '300.00', '900.00', 3, 1, ['Size' => 'M']], [$v->sku, $v->barcode, $v->cost_price, $v->price, (int) $v->stock_qty, (int) $v->low_stock_threshold, $v->attributes]);
        $this->assertSame('5.00', $this->product('CAP2')->tax_rate);
    }

    public function test_a_missing_required_column_keeps_its_message_and_is_matched_in_any_letter_case(): void
    {
        $this->post_("TYPE,Name\nsimple,No Sku\n")->assertRedirect()->assertSessionHasErrors(['file' => 'Missing required column: sku']);
        $this->post_("name,sku\nNo Type,NT1\n")->assertRedirect()->assertSessionHasErrors(['file' => 'Missing required column: type']);
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_unknown_columns_give_one_warning_and_the_import_continues(): void
    {
        $this->import($this->csv([$this->simple('UNK1', ['notes' => 'x', 'hsn' => '6204'])], [...self::HEADER, 'notes', 'hsn']));
        $this->assertNotNull($this->product('UNK1'));
        $this->assertSame(['Unknown column(s) ignored: "notes", "hsn".'], $this->issues());
        $this->assertSame('Import complete: 1 created, 0 skipped, 1 issues', session('success'));
    }

    // ================================================== B. rows

    public function test_a_file_with_only_type_name_and_sku_imports_without_errors(): void
    {
        $this->import("type,name,sku\nsimple,Minimal Kurta,MIN1\nvariable,Minimal Gown,MIN2\n");

        $kurta = $this->product('MIN1');
        $this->assertSame([null, null, 0, null, 'active', '0.00', null, null], [$kurta->cost_price, $kurta->selling_price, (int) $kurta->stock_qty,
            $kurta->low_stock_threshold, $kurta->status, $kurta->tax_rate, $kurta->barcode, $kurta->category_id]);
        $this->assertNull($this->product('MIN2'), 'a variable product needs its variant columns');
        $this->assertSame([
            'Row 3 (SKU MIN2): variant row needs variant_attributes, variant_price and variant_stock (missing: variant_attributes, variant_price, variant_stock) — variant skipped.',
            'Row 3 (SKU MIN2): no valid variant rows — product skipped.',
        ], $this->issues());
        $this->assertSame('Import complete: 1 created, 1 skipped, 2 issues', session('success'));
    }

    public static function optionalColumns(): array
    {
        return array_map(fn ($c) => [$c], array_combine(
            array_values(array_diff(self::HEADER, ['type', 'name', 'sku'])),
            array_values(array_diff(self::HEADER, ['type', 'name', 'sku']))
        ));
    }

    #[DataProvider('optionalColumns')]
    public function test_each_optional_column_can_be_left_out(string $column): void
    {
        $header = array_values(array_diff(self::HEADER, [$column]));
        $this->import($this->csv([
            $this->simple('OPT1', ['barcode' => '111', 'category' => 'Opt', 'description' => 'D', 'cost_price' => '60', 'tax_rate' => '5', 'low_stock_threshold' => '1', 'status' => 'active']),
            $this->variant('OPT2', 'Size:S', ['variant_sku' => 'OPT2-S', 'variant_barcode' => '222', 'variant_cost' => '300', 'variant_low_stock_threshold' => '1', 'tax_rate' => '5']),
        ], $header));

        $this->assertNotNull($this->product('OPT1'), "{$column} left out: the simple product is imported");
        $variantRequired = in_array($column, ['variant_attributes', 'variant_price', 'variant_stock'], true);
        $this->assertSame(!$variantRequired, $this->product('OPT2') !== null, "{$column} left out: the variable product");
        $this->assertSame($variantRequired ? 'Import complete: 1 created, 1 skipped, 2 issues' : 'Import complete: 2 created, 0 skipped', session('success'));
    }

    public function test_blank_rows_are_ignored_and_not_counted(): void
    {
        $this->import("type,name,sku,status\nsimple,Kurta A1,A1,active\n\n,,,\n  ,  , ,\nsimple,Kurta A2,A2,bogus\n");
        $this->assertNotNull($this->product('A1'));
        $this->assertSame(['Row 6 (SKU A2): status "bogus" is not valid (use active or draft) — product skipped.'], $this->issues(), 'row numbers still count every line');
        $this->assertSame('Import complete: 1 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_an_unclosed_quote_skips_that_record(): void
    {
        $this->import("type,name,sku,selling_price\nsimple,Good Kurta,G1,10\nsimple,\"Broken Kurta,B1,10\nsimple,Lost Kurta,L1,10\n");
        $this->assertNotNull($this->product('G1'));
        $this->assertSame(1, Product::count(), 'nothing from the broken record');
        $this->assertSame(['Row 3: the value in column "name" contains a line break, usually caused by a quote (") that is not closed — row skipped. Later rows may have been read into this value; check the quotes and import those rows again.'], $this->issues());
        $this->assertSame('Import complete: 1 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_a_quoted_multi_line_description_is_imported(): void
    {
        $this->import($this->csv([$this->simple('ML1', ['description' => "Line one\nLine two"])]));
        $this->assertSame("Line one\nLine two", $this->product('ML1')->description);
        $this->assertSame([], $this->issues());
    }

    public function test_a_short_row_treats_its_missing_cells_as_blank(): void
    {
        $this->import("type,name,sku,barcode,category,selling_price\nsimple,Short Kurta,SH1\n");
        $this->assertNull($this->product('SH1')->selling_price);
        $this->assertSame([], $this->issues());
    }

    // ================================================== C. numbers

    /**
     * Every accepted amount format, read by the same parser for every amount column. Product price limits (follow-up of
     * Orders L3) cap a selling price at ₹10,00,000, so the four format cases above that - 12,345,678 / 12,34,567.50 /
     * 99,999,999.99 / 99999999.994 - would now import as Draft with a limit warning (CsvImportPriceLimitTest). They are
     * run through cost_price instead, which keeps the column maximum (99,999,999.99), so the test still proves the parser
     * reads large, Indian-grouped and rounded-to-the-maximum amounts. Same cases, same saved values, still no issues.
     */
    public function test_accepted_amount_formats(): void
    {
        $cases = ['1200' => '1200.00', '1499.5' => '1499.50', '.5' => '0.50', '0' => '0.00', '0.500' => '0.50', '007' => '7.00', '1,200' => '1200.00',
            '1,499.50' => '1499.50', '1,00,000' => '100000.00', '99.999' => '100.00', '1,000' => '1000.00'];
        $large = ['12,345,678' => '12345678.00', '12,34,567.50' => '1234567.50', '99,999,999.99' => '99999999.99',
            '99999999.994' => '99999999.99']; // rounded first, then checked against the maximum
        $rows = [];
        foreach (array_keys($cases) as $i => $raw) {
            $rows[] = $this->simple("AM{$i}", ['selling_price' => (string) $raw]);
        }
        foreach (array_keys($large) as $i => $raw) {
            $rows[] = $this->simple("AL{$i}", ['cost_price' => (string) $raw]);
        }
        $this->import($this->csv($rows));

        foreach (array_values($cases) as $i => $saved) {
            $this->assertSame($saved, $this->product("AM{$i}")->selling_price, (string) array_keys($cases)[$i]);
            $this->assertSame('active', $this->product("AM{$i}")->status);
        }
        foreach (array_values($large) as $i => $saved) {
            $this->assertSame($saved, $this->product("AL{$i}")->cost_price, (string) array_keys($large)[$i]);
            $this->assertSame(['100.00', 'active'], [$this->product("AL{$i}")->selling_price, $this->product("AL{$i}")->status]);
        }
        $this->assertSame([], $this->issues(), 'more than 2 decimals are rounded without a warning');
    }

    public function test_invalid_amounts_are_left_blank_with_the_exact_reason(): void
    {
        $cases = ['-10' => 'cannot be negative', '-0.5' => 'cannot be negative', '+5' => self::AMOUNT, '1e3' => self::AMOUNT, '1,2' => self::AMOUNT,
            '12,34' => self::AMOUNT, '1,,200' => self::AMOUNT, ',500' => self::AMOUNT, '1,2345' => self::AMOUNT, '123,45,678' => self::AMOUNT,
            '0,500' => self::AMOUNT, '01,200' => self::AMOUNT, '1 200' => self::AMOUNT, '₹599' => self::AMOUNT, 'Rs 599' => self::AMOUNT,
            '599/-' => self::AMOUNT, 'abc' => self::AMOUNT, '1499.' => self::AMOUNT, '100000000' => 'is too large (maximum 99,999,999.99)',
            '99999999.995' => 'is too large (maximum 99,999,999.99)'];
        $rows = [];
        $expected = [];
        foreach (array_keys($cases) as $i => $raw) {
            $rows[] = $this->simple("BA{$i}", ['cost_price' => (string) $raw]);
            $expected[] = 'Row ' . ($i + 2) . " (SKU BA{$i}): cost_price \"{$raw}\" {$cases[$raw]} — imported without cost_price.";
        }
        $this->import($this->csv($rows));

        foreach (array_keys($cases) as $i => $raw) {
            $this->assertNotNull($this->product("BA{$i}"), "{$raw}: still imported");
            $this->assertNull($this->product("BA{$i}")->cost_price, "{$raw}: left blank");
        }
        $this->assertSame($expected, $this->issues());
        $this->assertSame('Import complete: ' . count($cases) . ' created, 0 skipped, ' . count($cases) . ' issues', session('success'));
    }

    public function test_accepted_whole_number_formats(): void
    {
        $cases = ['5' => 5, '0' => 0, '1,000' => 1000, '1,00,000' => 100000, '2147483647' => 2147483647, '2,147,483,647' => 2147483647, '007' => 7];
        $rows = [];
        foreach (array_keys($cases) as $i => $raw) {
            $rows[] = $this->simple("WN{$i}", ['stock_qty' => (string) $raw]);
        }
        $this->import($this->csv($rows));

        foreach (array_values($cases) as $i => $saved) {
            $this->assertSame($saved, (int) $this->product("WN{$i}")->stock_qty);
        }
        $this->assertSame([], $this->issues());
    }

    public function test_invalid_whole_numbers_become_0_with_the_exact_reason(): void
    {
        $cases = ['5.7' => 'must be a whole number', '5.0' => 'must be a whole number', '.5' => 'must be a whole number', '-3' => 'cannot be negative',
            '-1' => 'cannot be negative', '+5' => self::WHOLE, '1e3' => self::WHOLE, '1,2' => self::WHOLE, 'abc' => self::WHOLE, '5.' => self::WHOLE,
            '01,200' => self::WHOLE, '2147483648' => 'is too large (maximum 2,147,483,647)', '2,147,483,648' => 'is too large (maximum 2,147,483,647)'];
        $rows = [];
        $expected = [];
        foreach (array_keys($cases) as $i => $raw) {
            $rows[] = $this->simple("BW{$i}", ['stock_qty' => (string) $raw]);
            $expected[] = 'Row ' . ($i + 2) . " (SKU BW{$i}): stock_qty \"{$raw}\" {$cases[$raw]} — imported with stock_qty 0.";
        }
        $this->import($this->csv($rows));

        foreach (array_keys($cases) as $i => $raw) {
            $this->assertSame(0, (int) $this->product("BW{$i}")->stock_qty, (string) $raw);
            $this->assertNull($this->product("BW{$i}")->last_restocked_at);
        }
        $this->assertSame($expected, $this->issues());
    }

    public function test_each_optional_number_field_gets_its_blank_or_0_and_its_message(): void
    {
        $this->import($this->csv([
            $this->simple('NF1', ['cost_price' => 'abc', 'stock_qty' => 'abc', 'low_stock_threshold' => 'abc']),
            $this->variant('NF2', 'Size:S', ['variant_cost' => 'abc', 'variant_stock' => 'abc', 'variant_low_stock_threshold' => 'abc']),
            $this->variant('NF2', 'Size:M'),
        ]));

        $simple = $this->product('NF1');
        $this->assertSame([null, 0, null, '100.00', 'active'], [$simple->cost_price, (int) $simple->stock_qty, $simple->low_stock_threshold, $simple->selling_price, $simple->status]);
        $v = $this->product('NF2')->variants()->where('sku', 'NF2-1')->sole();
        $this->assertSame([null, 0, null, '500.00'], [$v->cost_price, (int) $v->stock_qty, $v->low_stock_threshold, $v->price]);
        $this->assertSame([
            'Row 2 (SKU NF1): cost_price "abc" ' . self::AMOUNT . ' — imported without cost_price.',
            'Row 2 (SKU NF1): stock_qty "abc" ' . self::WHOLE . ' — imported with stock_qty 0.',
            'Row 2 (SKU NF1): low_stock_threshold "abc" ' . self::WHOLE . ' — imported without low_stock_threshold.',
            'Row 3 (SKU NF2): variant_cost "abc" ' . self::AMOUNT . ' — variant imported without variant_cost.',
            'Row 3 (SKU NF2): variant_stock "abc" ' . self::WHOLE . ' — variant imported with variant_stock 0.',
            'Row 3 (SKU NF2): variant_low_stock_threshold "abc" ' . self::WHOLE . ' — variant imported without variant_low_stock_threshold.',
        ], $this->issues());
        $this->assertSame('Import complete: 2 created, 0 skipped, 6 issues', session('success'));
    }

    public function test_decimal_values_are_rejected_in_all_four_whole_number_fields(): void
    {
        $this->import($this->csv([
            $this->simple('DS1', ['stock_qty' => '5.7', 'low_stock_threshold' => '5.0']),
            $this->variant('DS2', 'Size:S', ['variant_stock' => '5.0', 'variant_low_stock_threshold' => '5.7']),
        ]));

        $this->assertSame([0, null], [(int) $this->product('DS1')->stock_qty, $this->product('DS1')->low_stock_threshold]);
        $v = $this->product('DS2')->variants()->sole();
        $this->assertSame([0, null], [(int) $v->stock_qty, $v->low_stock_threshold]);
        $this->assertSame([
            'Row 2 (SKU DS1): stock_qty "5.7" must be a whole number — imported with stock_qty 0.',
            'Row 2 (SKU DS1): low_stock_threshold "5.0" must be a whole number — imported without low_stock_threshold.',
            'Row 3 (SKU DS2): variant_stock "5.0" must be a whole number — variant imported with variant_stock 0.',
            'Row 3 (SKU DS2): variant_low_stock_threshold "5.7" must be a whole number — variant imported without variant_low_stock_threshold.',
        ], $this->issues());
    }

    public function test_an_invalid_variant_price_skips_only_that_variant(): void
    {
        $this->import($this->csv([
            $this->variant('VP1', 'Size:S'),
            $this->variant('VP1', 'Size:M', ['variant_price' => 'abc']),
            $this->variant('VP1', 'Size:L', ['variant_price' => '-5']),
        ]));

        $this->assertSame(['VP1-1'], $this->product('VP1')->variants()->pluck('sku')->all(), 'no accidental zero-price variant');
        $this->assertSame([
            'Row 3 (SKU VP1): variant_price "abc" ' . self::AMOUNT . ' — variant skipped.',
            'Row 4 (SKU VP1): variant_price "-5" cannot be negative — variant skipped.',
        ], $this->issues());
        $this->assertSame('Import complete: 1 created, 0 skipped, 2 issues', session('success'));
    }

    public function test_when_every_variant_price_is_invalid_the_product_and_its_category_are_not_created(): void
    {
        $this->import($this->csv([
            $this->variant('VP2', 'Size:S', ['variant_price' => 'abc', 'category' => 'No Price Cat']),
            $this->variant('VP2', 'Size:M', ['variant_price' => '₹5', 'category' => 'No Price Cat']),
        ]));

        $this->assertNull($this->product('VP2'));
        $this->assertNull(Category::where('name', 'No Price Cat')->first());
        $this->assertSame('Rows 2, 3 (SKU VP2): no valid variant rows — product skipped.', $this->issues()[2]);
        $this->assertSame('Import complete: 0 created, 1 skipped, 3 issues', session('success'));
    }

    public function test_an_explicit_zero_variant_price_is_still_accepted(): void
    {
        $this->import($this->csv([$this->variant('VP3', 'Size:S', ['variant_price' => '0'])]));
        $this->assertSame('0.00', $this->product('VP3')->variants()->sole()->price);
        $this->assertSame([], $this->issues());
    }

    // ================================================== D. lengths

    public function test_sku_length_limit_is_100_characters_and_never_cut(): void
    {
        $ok = str_repeat('A', 100);
        $long = str_repeat('B', 101);
        $this->import($this->csv([$this->simple($ok), $this->simple($long)]));

        $this->assertSame($ok, $this->product($ok)->sku);
        $this->assertNull($this->product($long));
        $this->assertSame(0, Product::where('sku', 'like', 'BBBB%')->count(), 'not saved shortened');
        $this->assertSame(['Row 3 (SKU ' . str_repeat('B', 29) . '…): sku is longer than 100 characters (101) — product skipped.'], $this->issues());
        $this->assertSame('Import complete: 1 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_variant_sku_length_limit_is_100_characters(): void
    {
        $ok = str_repeat('V', 100);
        $this->import($this->csv([
            $this->variant('VSL', 'Size:S', ['variant_sku' => $ok]),
            $this->variant('VSL', 'Size:M', ['variant_sku' => str_repeat('W', 101)]),
        ]));

        $this->assertSame([$ok], $this->product('VSL')->variants()->pluck('sku')->all());
        $this->assertSame(['Row 3 (SKU VSL): variant_sku is longer than 100 characters (101) — variant skipped.'], $this->issues());
    }

    public function test_barcodes_over_100_characters_are_left_out_and_never_cut(): void
    {
        $ok = str_repeat('1', 100);
        $long = str_repeat('2', 101);
        $this->import($this->csv([
            $this->simple('BC1', ['barcode' => $ok]),
            $this->simple('BC2', ['barcode' => $long]),
            $this->variant('BC3', 'Size:S', ['variant_barcode' => $ok, 'variant_sku' => 'BC3-S']),
            $this->variant('BC3', 'Size:M', ['variant_barcode' => $long, 'variant_sku' => 'BC3-M']),
        ]));

        $this->assertSame([$ok, null], [$this->product('BC1')->barcode, $this->product('BC2')->barcode]);
        $variants = $this->product('BC3')->variants()->pluck('barcode', 'sku')->all();
        $this->assertSame(['BC3-S' => $ok, 'BC3-M' => null], $variants);
        $this->assertSame([
            'Row 3 (SKU BC2): barcode is longer than 100 characters (101) — imported without barcode.',
            'Row 5 (SKU BC3): variant_barcode is longer than 100 characters (101) — variant imported without variant_barcode.',
        ], $this->issues());
        $this->assertSame('Import complete: 3 created, 0 skipped, 2 issues', session('success'));
    }

    public function test_name_and_category_limits_are_255_characters(): void
    {
        $name = str_repeat('n', 255);
        $category = str_repeat('c', 255);
        $this->import($this->csv([
            $this->simple('NL1', ['name' => $name, 'category' => $category]),
            $this->simple('NL2', ['name' => str_repeat('m', 256)]),
            $this->simple('NL3', ['category' => str_repeat('d', 256)]),
        ]));

        $this->assertSame([$name, $category], [$this->product('NL1')->name, $this->product('NL1')->category->name]);
        $this->assertNull($this->product('NL2'));
        $this->assertNull($this->product('NL3'));
        $this->assertSame(1, Category::count(), 'no category for the skipped product');
        $this->assertSame([
            'Row 3 (SKU NL2): name is longer than 255 characters (256) — product skipped.',
            'Row 4 (SKU NL3): category is longer than 255 characters (256) — product skipped.',
        ], $this->issues());
    }

    public function test_description_limit_is_65535_bytes(): void
    {
        $ok = str_repeat('é', 32767) . 'a';     // 65,535 bytes
        $long = str_repeat('é', 32768);        // 65,536 bytes (32,768 characters)
        $this->import($this->csv([$this->simple('DL1', ['description' => $ok]), $this->simple('DL2', ['description' => $long])]));

        $this->assertSame($ok, $this->product('DL1')->description);
        $this->assertNull($this->product('DL2')->description);
        $this->assertSame(['Row 3 (SKU DL2): description is longer than 65,535 bytes — imported without description.'], $this->issues());
    }

    // ================================================== E. status

    public function test_status_accepts_active_and_draft_in_any_letter_case_and_blank_means_active(): void
    {
        $this->import($this->csv([
            $this->simple('ST1', ['status' => 'Active']), $this->simple('ST2', ['status' => 'DRAFT']), $this->simple('ST3', ['status' => 'draft']),
            $this->simple('ST4', ['status' => 'ACTIVE']), $this->simple('ST5', ['status' => '']),
        ]));
        $this->assertSame(['active', 'draft', 'draft', 'active', 'active'], array_map(fn ($s) => $this->product($s)->status, ['ST1', 'ST2', 'ST3', 'ST4', 'ST5']));
        $this->assertSame([], $this->issues());
    }

    public function test_any_other_status_skips_the_product_without_writing_its_category(): void
    {
        $this->import($this->csv([
            $this->simple('SX1', ['status' => 'inactive', 'category' => 'Status Cat']),
            $this->simple('SX2', ['status' => 'bogus']),
            $this->simple('SX3', ['status' => '0']),
        ]));
        $this->assertSame([0, 0, 0], $this->counts());
        $this->assertSame([
            'Row 2 (SKU SX1): status "inactive" is not valid (use active or draft) — product skipped.',
            'Row 3 (SKU SX2): status "bogus" is not valid (use active or draft) — product skipped.',
            'Row 4 (SKU SX3): status "0" is not valid (use active or draft) — product skipped.',
        ], $this->issues());
        $this->assertSame('Import complete: 0 created, 3 skipped, 3 issues', session('success'));
    }

    // ================================================== F. variable products

    public function test_a_partly_valid_variable_product_imports_its_valid_variants_and_counts_as_created(): void
    {
        $this->import($this->csv([$this->variant('PV1', 'Size:S'), $this->variant('PV1', 'Size'), $this->variant('PV1', 'Size:L')]));

        $this->assertSame(2, $this->product('PV1')->variants()->count());
        $this->assertSame(['Row 3 (SKU PV1): variant_attributes "Size" is not in the format Key:Value|Key:Value — variant skipped.'], $this->issues());
        $this->assertSame('Import complete: 1 created, 0 skipped, 1 issues', session('success'));
    }

    public function test_a_variable_product_without_valid_rows_writes_nothing_and_can_be_imported_again(): void
    {
        $this->import($this->csv([
            $this->variant('GHOST', 'nocolon', ['category' => 'Ghost Cat']),
            $this->variant('GHOST', 'Size:S', ['variant_stock' => '', 'category' => 'Ghost Cat']),
            $this->variant('ONE', 'bad'),
        ]));
        $this->assertSame([0, 0, 0], $this->counts(), 'no product (not even archived), variant or category');
        $this->assertSame([
            'Row 2 (SKU GHOST): variant_attributes "nocolon" is not in the format Key:Value|Key:Value — variant skipped.',
            'Row 3 (SKU GHOST): variant row needs variant_attributes, variant_price and variant_stock (missing: variant_stock) — variant skipped.',
            'Rows 2, 3 (SKU GHOST): no valid variant rows — product skipped.',
            'Row 4 (SKU ONE): variant_attributes "bad" is not in the format Key:Value|Key:Value — variant skipped.',
            'Row 4 (SKU ONE): no valid variant rows — product skipped.',
        ], $this->issues());
        $this->assertSame('Import complete: 0 created, 2 skipped, 5 issues', session('success'));

        $this->import($this->csv([$this->variant('GHOST', 'Size:S', ['category' => 'Ghost Cat'])]));
        $this->assertSame('Ghost Cat', $this->product('GHOST')->category->name);
        $this->assertSame([], $this->issues());
    }

    public function test_malformed_attributes_skip_only_their_row(): void
    {
        $bad = ['Color:Red|', 'nocolon', ':Red', 'Color:', '||', '|Color:Red'];
        $rows = [$this->variant('MA', 'Note:A:B')];
        foreach ($bad as $raw) {
            $rows[] = $this->variant('MA', $raw);
        }
        $this->import($this->csv($rows));

        $this->assertSame([['Note' => 'A:B']], $this->product('MA')->variants()->pluck('attributes')->all(), 'only the first colon splits');
        $expected = [];
        foreach ($bad as $i => $raw) {
            $expected[] = 'Row ' . ($i + 3) . " (SKU MA): variant_attributes \"{$raw}\" is not in the format Key:Value|Key:Value — variant skipped.";
        }
        $this->assertSame($expected, $this->issues());
    }

    public function test_a_repeated_attribute_key_skips_the_row(): void
    {
        $this->import($this->csv([$this->variant('RK', 'Color:Red|color:Blue'), $this->variant('RK', 'Size:M|Color:Red|Size:L'), $this->variant('RK', 'Size:S')]));
        $this->assertSame(1, $this->product('RK')->variants()->count());
        $this->assertSame([
            'Row 2 (SKU RK): variant_attributes repeats "color" — variant skipped.',
            'Row 3 (SKU RK): variant_attributes repeats "Size" — variant skipped.',
        ], $this->issues());
    }

    public function test_duplicate_combinations_ignore_order_and_letter_case_and_keep_the_first(): void
    {
        $this->import($this->csv([$this->variant('DC', 'Size:M|Color:Red'), $this->variant('DC', 'color:red|size:m'), $this->variant('DC', 'Size:L|Color:Red')]));
        $this->assertSame([['Size' => 'M', 'Color' => 'Red'], ['Size' => 'L', 'Color' => 'Red']], $this->product('DC')->variants()->orderBy('id')->pluck('attributes')->all());
        $this->assertSame(['Row 3 (SKU DC): variant_attributes "color:red|size:m" duplicates row 2 — variant skipped.'], $this->issues());
    }

    public function test_the_first_valid_row_of_a_combination_is_kept(): void
    {
        $this->import($this->csv([$this->variant('FV', 'Size:M', ['variant_price' => 'abc']), $this->variant('FV', 'size:m', ['variant_price' => '700'])]));
        $this->assertSame('700.00', $this->product('FV')->variants()->sole()->price);
        $this->assertSame(['Row 2 (SKU FV): variant_price "abc" ' . self::AMOUNT . ' — variant skipped.'], $this->issues());
    }

    public function test_the_default_variant_is_the_first_one_created_and_default_skus_keep_the_row_position(): void
    {
        $this->import($this->csv([$this->variant('POS', 'Size'), $this->variant('POS', 'Size:M'), $this->variant('POS', 'Size:L')]));
        $variants = $this->product('POS')->variants()->orderBy('id')->get();
        $this->assertSame(['POS-2', 'POS-3'], $variants->pluck('sku')->all(), '<SKU>-<n> with n = the row position, as before');
        $this->assertSame([true, false], $variants->map(fn ($v) => (bool) $v->is_default)->all());
    }

    public function test_later_rows_that_disagree_get_one_warning_per_field_and_the_first_row_wins(): void
    {
        $first = ['name' => 'Var DIS', 'barcode' => 'B1', 'category' => 'Ethnic', 'description' => 'First', 'cost_price' => '100', 'status' => 'active'];
        $this->import($this->csv([
            $this->variant('DIS', 'Size:S', $first),
            $this->variant('DIS', 'Size:M', ['name' => 'var dis', 'barcode' => 'B2', 'category' => 'Other', 'description' => 'Second', 'cost_price' => '1,00', 'status' => 'bogus'] + $first),
            $this->variant('DIS', 'Size:L', ['category' => 'ETHNIC', 'cost_price' => '100.00', 'status' => ''] + $first),
        ]));

        $p = $this->product('DIS');
        $this->assertSame(['Var DIS', 'B1', 'Ethnic', 'First', '100.00', 'active', 3], [$p->name, $p->barcode, $p->category->name, $p->description, $p->cost_price, $p->status, $p->variants()->count()]);
        $this->assertSame([
            'Rows 2, 3, 4 (SKU DIS): name differs between rows (row 2: "Var DIS"; row 3: "var dis") — row 2\'s value used.',
            'Rows 2, 3, 4 (SKU DIS): barcode differs between rows (row 2: "B1"; row 3: "B2") — row 2\'s value used.',
            'Rows 2, 3, 4 (SKU DIS): category differs between rows (row 2: "Ethnic"; row 3: "Other") — row 2\'s value used.',
            'Rows 2, 3, 4 (SKU DIS): description differs between rows (row 2: "First"; row 3: "Second") — row 2\'s value used.',
            'Rows 2, 3, 4 (SKU DIS): cost_price differs between rows (row 2: "100"; row 3: "1,00") — row 2\'s value used.',
            'Rows 2, 3, 4 (SKU DIS): status differs between rows (row 2: "active"; row 3: "bogus") — row 2\'s value used.',
        ], $this->issues());
        $this->assertSame(1, Category::count());
    }

    public function test_values_equal_after_normalising_give_no_disagreement_warning(): void
    {
        $this->import($this->csv([
            $this->variant('EQ', 'Size:S', ['cost_price' => '1,500', 'status' => 'Active', 'category' => 'Lehenga']),
            $this->variant('EQ', 'Size:M', ['cost_price' => '1500', 'status' => '', 'category' => 'lehenga']),
        ]));
        $this->assertSame('1500.00', $this->product('EQ')->cost_price);
        $this->assertSame([], $this->issues());
    }

    public function test_columns_not_used_by_the_product_type_are_ignored_without_warnings(): void
    {
        $this->import($this->csv([
            $this->simple('IG1', ['variant_attributes' => 'junk', 'variant_sku' => 'IG3', 'variant_price' => 'abc', 'variant_stock' => '5.7', 'variant_barcode' => str_repeat('9', 150)]),
            $this->variant('IG2', 'Size:S', ['selling_price' => 'abc', 'stock_qty' => '5.7', 'low_stock_threshold' => 'x']),
            $this->simple('IG3'),
        ]));

        $this->assertSame(['active', 'active', 'active'], [$this->product('IG1')->status, $this->product('IG2')->status, $this->product('IG3')->status]);
        $this->assertSame(0, (int) $this->product('IG2')->stock_qty);
        $this->assertNull($this->product('IG2')->selling_price);
        $this->assertSame([], $this->issues(), 'a variant SKU on a simple row is not used, so it blocks nothing');
        $this->assertSame('Import complete: 3 created, 0 skipped', session('success'));
    }

    // ================================================== G. counts

    public function test_one_file_with_every_kind_of_failure_gives_exact_counts_and_messages(): void
    {
        $this->existing($this->store, 'Existing', 'EXIST');
        $this->import($this->csv([
            $this->simple('OK1'),                                                       // 2 created
            $this->simple('CST', ['cost_price' => 'abc']),                              // 3 created + warning
            $this->variant('PV', 'Size:S'),                                             // 4 created
            $this->variant('PV', 'Size'),                                               // 5   + skipped variant row
            [],                                                                         // 6 blank row: ignored
            $this->simple('BADST', ['status' => 'inactive']),                           // 7 skipped
            $this->simple('EXIST'),                                                     // 8 skipped
            $this->variant('GSTX', 'Size:S', ['tax_rate' => '5']),                      // 9 skipped (GST)
            $this->variant('GSTX', 'Size:M', ['tax_rate' => '12']),                     // 10
            $this->variant('NOVR', 'bad'),                                              // 11 skipped (no valid rows)
            $this->variant('NOVR', 'worse'),                                            // 12
            ['type' => 'simple', 'name' => 'No Sku', 'sku' => ''],                      // 13 skipped (empty SKU)
            $this->simple('BUN', ['type' => 'bundle']),                                 // 14 skipped (type)
            $this->simple('NONAME', ['name' => '']),                                    // 15 skipped (name)
            $this->simple('T6G', ['selling_price' => 'abc']),                           // 16 created (Draft) + warning
        ], [...self::HEADER, 'notes']));

        $this->assertSame([
            'Unknown column(s) ignored: "notes".',
            'Row 3 (SKU CST): cost_price "abc" ' . self::AMOUNT . ' — imported without cost_price.',
            'Row 5 (SKU PV): variant_attributes "Size" is not in the format Key:Value|Key:Value — variant skipped.',
            'Row 7 (SKU BADST): status "inactive" is not valid (use active or draft) — product skipped.',
            'Row 8 (SKU EXIST): this SKU is already used by product "Existing" — skipped.',
            'Rows 9, 10 (SKU GSTX): every row of a variable product must have the same tax_rate (row 9: 5%, row 10: 12%) — product skipped.',
            'Row 11 (SKU NOVR): variant_attributes "bad" is not in the format Key:Value|Key:Value — variant skipped.',
            'Row 12 (SKU NOVR): variant_attributes "worse" is not in the format Key:Value|Key:Value — variant skipped.',
            'Rows 11, 12 (SKU NOVR): no valid variant rows — product skipped.',
            'Row 13: SKU is empty — row skipped.',
            "Row 14 (SKU BUN): type must be 'simple' or 'variable' — product skipped.",
            'Row 15 (SKU NONAME): name is required — product skipped.',
            'Row 16 (SKU T6G): selling_price "abc" ' . self::AMOUNT . ' ' . self::DRAFT,
        ], $this->issues());
        $this->assertSame('Import complete: 4 created, 7 skipped, 13 issues', session('success'));
        $this->assertSame(5, Product::count(), 'the existing product + 4 created');
    }

    // ================================================== H. unchanged rules

    public function test_an_existing_sku_or_variant_sku_is_skipped_and_left_untouched(): void
    {
        $shirt = $this->existing($this->store, 'Linen Shirt', 'SHIRT-01');
        $saree = $this->existing($this->store, 'Silk Saree', 'SAREE', ['type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        $red = ProductVariant::create(['product_id' => $saree->id, 'store_id' => $this->store->id, 'sku' => 'SAREE-RED', 'attributes' => ['Color' => 'Red'], 'price' => 900, 'stock_qty' => 5]);
        $before = [$shirt->fresh()->getAttributes(), $saree->fresh()->getAttributes(), $red->fresh()->getAttributes()];

        $this->import($this->csv([
            $this->simple(' shirt-01 ', ['selling_price' => '999']),
            $this->variant('KUR', 'Size:S', ['variant_sku' => 'saree-red']),
            $this->variant('KUR', 'Size:M'),
        ]));

        $this->assertSame($before, [$shirt->fresh()->getAttributes(), $saree->fresh()->getAttributes(), $red->fresh()->getAttributes()]);
        $this->assertSame(['KUR-2'], $this->product('KUR')->variants()->pluck('sku')->all());
        $this->assertSame([
            'Row 2 (SKU shirt-01): this SKU is already used by product "Linen Shirt" — skipped.',
            'Row 3 (SKU KUR): variant SKU saree-red is already used by a variant of "Silk Saree" — variant skipped.',
        ], $this->issues());
    }

    public function test_other_stores_skus_and_categories_are_never_used(): void
    {
        $this->existing($this->otherStore, 'Store B Shared', 'SHARED');
        $otherVar = $this->existing($this->otherStore, 'Store B Gown', 'BGOWN', ['type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
        ProductVariant::create(['product_id' => $otherVar->id, 'store_id' => $this->otherStore->id, 'sku' => 'SHARED-V', 'attributes' => ['Size' => 'S'], 'price' => 1, 'stock_qty' => 1]);
        $otherCat = Category::create(['store_id' => $this->otherStore->id, 'name' => 'Shared Cat']);

        $this->import($this->csv([$this->simple('SHARED', ['category' => 'Shared Cat']), $this->variant('VSH', 'Size:S', ['variant_sku' => 'SHARED-V'])]));

        $this->assertSame([], $this->issues());
        $mine = $this->product('SHARED');
        $this->assertSame($this->store->id, (int) $mine->category->store_id);
        $this->assertNotSame($otherCat->id, $mine->category_id);
        $this->assertSame(['SHARED-V'], $this->product('VSH')->variants()->pluck('sku')->all());
    }

    public function test_the_sample_csv_round_trip_imports_cleanly(): void
    {
        $sample = $this->get(self::S . '/products/sample-csv')->assertOk()->streamedContent();
        $this->import($sample);
        $this->assertSame('Import complete: 3 created, 0 skipped', session('success'));
        $this->assertSame([], $this->issues());
        $this->assertSame(3, $this->product('LEH-001')->variants()->count());
    }

    public function test_importing_needs_the_products_create_permission(): void
    {
        $member = User::create(['organization_id' => $this->org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Employee', 'email' => 'employee@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $member->id, 'role' => 'employee', 'permissions' => ['products.read']]);

        $this->actingAs($member)->post(self::S . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $this->csv([$this->simple('PERM')]))])
            ->assertForbidden();
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public static function generatorFallbackCases(): array
    {
        return [
            'default code already taken' => ['ROLLV', 'ROLLV-1'],
            'default code longer than 100 characters' => [str_repeat('R', 99), null],
        ];
    }

    /**
     * T3: when the default variant SKU needs the fallback and the UNCHANGED generator never finds a free code, its real
     * 25-attempt loop gives up with its exception inside the import transaction, and the whole import rolls back.
     * Only candidate() (the random part) is replaced, so generate() / taken() run their real code.
     */
    #[DataProvider('generatorFallbackCases')]
    public function test_t3_the_real_25_attempt_generator_limit_rolls_back_the_whole_import(string $failingSku, ?string $blocker): void
    {
        $preExisting = [$this->existing($this->store, 'Taken Code', 'SKU-AAAAAAAA')];
        if ($blocker !== null) {
            $preExisting[] = $this->existing($this->store, 'Blocker', $blocker);
        }
        $snapshots = array_map(fn ($p) => $p->fresh()->getAttributes(), $preExisting);
        $before = $this->counts();

        $generator = new class extends SkuService {
            public array $attempts = [];

            protected function candidate(int $attempt): string
            {
                $this->attempts[] = $attempt;

                return 'SKU-AAAAAAAA'; // always already used in the store
            }
        };
        $this->app->instance(SkuService::class, $generator);

        $csv = $this->csv([
            $this->variant('ROLLA', 'Size:S', ['variant_sku' => 'ROLLA-S', 'variant_stock' => '4', 'category' => 'Rollback Cat A']),
            $this->variant('ROLLA', 'Size:M', ['variant_sku' => 'ROLLA-M', 'variant_stock' => '3', 'category' => 'Rollback Cat A']),
            $this->simple('ROLLS', ['category' => 'Rollback Cat S', 'stock_qty' => '7']),
            $this->variant($failingSku, 'Size:S', ['category' => 'Rollback Cat V']), // blank variant_sku: default code needs the fallback
        ]);

        $this->withoutExceptionHandling();
        try {
            $this->post(self::S . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)]);
            $this->fail('the generator should have given up');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not generate a unique SKU. Please enter one.', $e->getMessage());
        }

        $this->assertSame(range(0, 24), $generator->attempts, 'exactly 25 real attempts (8-character codes for 10, then 12)');
        $this->assertSame($before, $this->counts(), 'products (archived included), variants and categories as before');
        foreach (['ROLLA', 'ROLLS', $failingSku] as $sku) {
            $this->assertNull($this->product($sku), "{$sku}: rolled back");
        }
        $this->assertSame(0, ProductVariant::whereIn('sku', ['ROLLA-S', 'ROLLA-M'])->count(), 'variants (and their restock date) rolled back');
        $this->assertSame(0, Category::whereIn('name', ['Rollback Cat A', 'Rollback Cat S', 'Rollback Cat V'])->count(), 'categories rolled back');
        foreach ($preExisting as $i => $product) {
            $this->assertSame($snapshots[$i], $product->fresh()->getAttributes(), 'existing products unchanged');
        }
        $this->assertNull(session('success'), 'no import result');
        $this->assertNull(session('importErrors'));
    }

    // ================================================== I. GST next to the new rules

    public function test_tax_rate_is_read_when_the_other_headers_are_in_mixed_case(): void
    {
        $this->import("Type,NAME,Sku,tax_rate,Selling_Price\nsimple,Mixed Kurta,MX1,18%,599\n");
        $this->assertSame(['18.00', '599.00'], [$this->product('MX1')->tax_rate, $this->product('MX1')->selling_price]);
        $this->assertSame([], $this->issues());
    }

    public function test_a_gst_disagreement_still_writes_no_category(): void
    {
        $this->import($this->csv([$this->variant('GD', 'Size:S', ['tax_rate' => '5', 'category' => 'Gst Cat']), $this->variant('GD', 'Size:M', ['tax_rate' => '12', 'category' => 'Gst Cat'])]));
        $this->assertSame([0, 0, 0], $this->counts());
    }

    public function test_an_invalid_gst_rate_and_an_invalid_number_on_one_row_both_warn(): void
    {
        $this->import($this->csv([$this->simple('GW', ['tax_rate' => 'abc', 'cost_price' => 'xyz'])]));
        $this->assertSame(['0.00', null], [$this->product('GW')->tax_rate, $this->product('GW')->cost_price]);
        $this->assertSame([
            'Row 2 (SKU GW): cost_price "xyz" ' . self::AMOUNT . ' — imported without cost_price.',
            'Row 2 (SKU GW): tax_rate "abc" is not a valid GST rate (0–100, e.g. 18 or 18%) — product imported with 0% GST.',
        ], $this->issues());
    }

    // ================================================== J. technical points T1-T7

    public function test_t1_names_differing_only_in_letter_case_are_one_product_with_a_warning(): void
    {
        $this->import($this->csv([$this->variant('NAM1', 'Size:S', ['name' => 'Designer Lehenga']), $this->variant('NAM1', 'Size:M', ['name' => 'designer lehenga'])]));
        $this->assertSame('Designer Lehenga', $this->product('NAM1')->name);
        $this->assertSame(['Rows 2, 3 (SKU NAM1): name differs between rows (row 2: "Designer Lehenga"; row 3: "designer lehenga") — row 2\'s value used.'], $this->issues());
    }

    public function test_t1_names_that_really_differ_skip_the_whole_group(): void
    {
        $this->import($this->csv([
            $this->variant('NAM2', 'Size:S', ['name' => 'Designer Lehenga', 'category' => 'T1 Cat']),
            $this->variant('NAM2', 'Size:M', ['name' => 'Bridal Lehenga', 'category' => 'T1 Cat']),
        ]));
        $this->assertSame([0, 0, 0], $this->counts());
        $this->assertSame(['Rows 2, 3: SKU NAM2 appears more than once in the file for different products (only a variable product repeats its SKU, one row per variant) — skipped.'], $this->issues());
        $this->assertSame('Import complete: 0 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_t2_an_invalid_first_row_status_skips_the_variable_product(): void
    {
        $this->import($this->csv([$this->variant('ST2A', 'Size:S', ['status' => 'bogus']), $this->variant('ST2A', 'Size:M', ['status' => 'active'])]));
        $this->assertNull($this->product('ST2A'));
        $this->assertSame(['Row 2 (SKU ST2A): status "bogus" is not valid (use active or draft) — product skipped.'], $this->issues());
    }

    public function test_t2_a_later_different_or_invalid_status_only_warns_and_the_first_row_decides(): void
    {
        $this->import($this->csv([
            $this->variant('ST2B', 'Size:S', ['status' => 'active']),
            $this->variant('ST2B', 'Size:M', ['status' => 'bogus']),
            $this->variant('ST2B', 'Size:L', ['status' => 'draft']),
        ]));
        $this->assertSame('active', $this->product('ST2B')->status);
        $this->assertSame(3, $this->product('ST2B')->variants()->count());
        $this->assertSame(['Rows 2, 3, 4 (SKU ST2B): status differs between rows (row 2: "active"; row 3: "bogus"; row 4: "draft") — row 2\'s value used.'], $this->issues());
    }

    public function test_t3_default_variant_skus_stay_within_100_characters_using_the_existing_generator(): void
    {
        $tenRows = function (string $sku) {
            $rows = [];
            for ($i = 1; $i <= 10; $i++) {
                $rows[] = $this->variant($sku, "Size:{$i}", ['variant_sku' => $i < 10 ? substr($sku, 0, 1) . "V{$i}" : '']);
            }

            return $rows;
        };
        [$p98, $p99, $p100, $x97, $y98] = [str_repeat('P', 98), str_repeat('Q', 99), str_repeat('W', 100), str_repeat('X', 97), str_repeat('Y', 98)];
        $this->import($this->csv([$this->variant($p98, 'Size:S'), $this->variant($p99, 'Size:S'), $this->variant($p100, 'Size:S'), ...$tenRows($x97), ...$tenRows($y98)]));

        $this->assertSame([], $this->issues());
        $this->assertSame($p98 . '-1', $this->product($p98)->variants()->sole()->sku, '100 characters: the default is kept');
        $this->assertMatchesRegularExpression('/^SKU-[0-9A-F]{8}$/', $this->product($p99)->variants()->sole()->sku);
        $this->assertMatchesRegularExpression('/^SKU-[0-9A-F]{8}$/', $this->product($p100)->variants()->sole()->sku);
        $this->assertSame($x97 . '-10', $this->product($x97)->variants()->where('attributes->Size', '10')->sole()->sku, 'position 10, 100 characters');
        $this->assertMatchesRegularExpression('/^SKU-[0-9A-F]{8}$/', $this->product($y98)->variants()->where('attributes->Size', '10')->sole()->sku);
        $this->assertSame(0, ProductVariant::whereRaw('LENGTH(sku) > 100')->count(), 'no SKU over 100 characters');
        $this->assertSame(0, ProductVariant::where('sku', 'like', 'QQQQ%')->orWhere('sku', 'like', 'WWWW%')->orWhere('sku', 'like', 'YYYY%')->count(), 'never cut short');
    }

    public function test_t4_a_row_with_extra_values_is_skipped_but_blank_extras_are_ignored(): void
    {
        $this->import("type,name,sku,selling_price\nsimple,Extra Kurta,EX1,10,surprise\nsimple,Trail Kurta,TR1,10,,,\n,,,,,,,,\n");
        $this->assertNull($this->product('EX1'));
        $this->assertNotNull($this->product('TR1'));
        $this->assertSame(['Row 2: has more values (5) than the header has columns (4), usually caused by a comma inside a value that is not in quotes — row skipped.'], $this->issues());
        $this->assertSame('Import complete: 1 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_t5_values_under_a_blank_header_are_ignored_with_one_warning_per_column(): void
    {
        $this->import("type,name,sku,,selling_price,\nsimple,T5 One,T5A,hello,10,\nsimple,T5 Two,T5B,again,20,\n");
        $this->assertSame(['10.00', '20.00'], [$this->product('T5A')->selling_price, $this->product('T5B')->selling_price]);
        $this->assertSame(['Column 4 has no header — its values were ignored.'], $this->issues(), 'one warning for column 4, none for the empty column 6');

        $this->import("type,name,sku,,selling_price,\nsimple,T5 Three,T5C,x,30,y\n");
        $this->assertSame(['Column 4 has no header — its values were ignored.', 'Column 6 has no header — its values were ignored.'], $this->issues());
    }

    public function test_t5_an_empty_blank_header_column_gives_no_warning(): void
    {
        $this->import("type,name,sku,,selling_price\nsimple,T5 Four,T5D,,40\n");
        $this->assertSame('40.00', $this->product('T5D')->selling_price);
        $this->assertSame([], $this->issues());
    }

    public function test_t6_an_invalid_selling_price_imports_an_active_product_as_draft_without_a_price(): void
    {
        $this->import($this->csv([$this->simple('T6A', ['selling_price' => 'abc', 'status' => 'active'])]));
        $p = $this->product('T6A');
        $this->assertSame(['draft', null], [$p->status, $p->selling_price]);
        $this->assertSame(['Row 2 (SKU T6A): selling_price "abc" is not a valid amount (e.g. 1499.50 or 1,499.50) — imported as Draft without selling_price. Enter the selling price and make the product Active before selling it.'], $this->issues());
        $this->assertSame('Import complete: 1 created, 0 skipped, 1 issues', session('success'), 'counted as created');
    }

    public function test_t6_a_draft_product_with_an_invalid_selling_price_stays_draft(): void
    {
        $this->import($this->csv([$this->simple('T6B', ['selling_price' => 'abc', 'status' => 'draft'])]));
        $this->assertSame(['draft', null], [$this->product('T6B')->status, $this->product('T6B')->selling_price]);
    }

    public function test_t6_a_valid_selling_price_keeps_the_csv_status(): void
    {
        $this->import($this->csv([$this->simple('T6C', ['selling_price' => '1,499.50', 'status' => 'active'])]));
        $this->assertSame(['active', '1499.50'], [$this->product('T6C')->status, $this->product('T6C')->selling_price]);
        $this->assertSame([], $this->issues());
    }

    public function test_t6_an_invalid_status_still_skips_the_product_when_the_selling_price_is_invalid_too(): void
    {
        $this->import($this->csv([$this->simple('T6D', ['selling_price' => 'abc', 'status' => 'bogus', 'category' => 'T6 Cat'])]));
        $this->assertSame([0, 0, 0], $this->counts());
        $this->assertSame(['Row 2 (SKU T6D): status "bogus" is not valid (use active or draft) — product skipped.'], $this->issues());
        $this->assertSame('Import complete: 0 created, 1 skipped, 1 issues', session('success'));
    }

    public function test_t6_the_warning_has_the_exact_wording_for_every_kind_of_invalid_price(): void
    {
        $raws = ['abc', '-5', '₹599', '0,500'];
        $this->import($this->csv(array_map(fn ($raw, $i) => $this->simple("T6W{$i}", ['selling_price' => $raw]), $raws, array_keys($raws))));
        $expected = [];
        foreach ($raws as $i => $raw) {
            $this->assertSame(['draft', null], [$this->product("T6W{$i}")->status, $this->product("T6W{$i}")->selling_price], $raw);
            $expected[] = 'Row ' . ($i + 2) . " (SKU T6W{$i}): selling_price \"{$raw}\" is not a valid amount (e.g. 1499.50 or 1,499.50) — imported as Draft without selling_price. Enter the selling price and make the product Active before selling it.";
        }
        $this->assertSame($expected, $this->issues());
    }

    public function test_t6_the_existing_order_code_keeps_the_draft_product_off_orders(): void
    {
        $this->import($this->csv([$this->simple('T6O', ['name' => 'Unpriced Kurta', 'selling_price' => 'abc', 'stock_qty' => '10'])]));
        $product = $this->product('T6O');
        $customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Test Customer', 'whatsapp' => '919999999999']);

        $pickable = array_column($this->props($this->get(self::S . '/orders/create')->assertOk())['products'], 'name');
        $this->assertNotContains('Unpriced Kurta', $pickable, 'not offered on the order screen');

        $this->getJson(self::S . '/products/lookup?code=T6O')->assertOk()->assertJson(['found' => false, 'message' => 'No active product with code T6O']);

        $this->post(self::S . '/orders', [
            'customer_id' => $customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 0]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered',
        ])->assertSessionHasErrors(['items.0.product_id' => 'Unpriced Kurta is a draft product. Make it Active before adding it to an order.']);
        $this->assertSame(0, Order::count());
        $this->assertSame(10, (int) $product->fresh()->stock_qty);
    }

    public function test_t6_does_not_apply_to_a_blank_selling_price_or_to_variable_products(): void
    {
        $this->import($this->csv([
            $this->simple('T6E', ['selling_price' => '', 'status' => 'active']),
            $this->variant('T6F', 'Size:S', ['selling_price' => 'abc', 'status' => 'active']),
        ]));
        $this->assertSame(['active', null], [$this->product('T6E')->status, $this->product('T6E')->selling_price], 'blank: unchanged behaviour');
        $this->assertSame('active', $this->product('T6F')->status, 'variable: selling_price is not used');
        $this->assertSame([], $this->issues());
    }

    public function test_t7_grouped_numbers_starting_with_0_are_invalid(): void
    {
        $this->import($this->csv([
            $this->simple('T7A', ['cost_price' => '0,500', 'stock_qty' => '01,200']),
            $this->simple('T7B', ['cost_price' => '0.500']),
        ]));
        $this->assertSame([null, 0], [$this->product('T7A')->cost_price, (int) $this->product('T7A')->stock_qty]);
        $this->assertSame('0.50', $this->product('T7B')->cost_price);
        $this->assertSame([
            'Row 2 (SKU T7A): cost_price "0,500" ' . self::AMOUNT . ' — imported without cost_price.',
            'Row 2 (SKU T7A): stock_qty "01,200" ' . self::WHOLE . ' — imported with stock_qty 0.',
        ], $this->issues());
    }
}
