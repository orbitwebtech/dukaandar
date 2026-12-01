<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use App\Support\ProductCsvExport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P6 Product CSV export: the products of the current list view in the CSV import template's format (columns, order,
 * variant grouping, value formats), UTF-8 with a BOM the unchanged importer accepts, the sample CSV's "\n" line
 * endings, formula protection on the eight approved text columns only, read-only, store-scoped.
 * P6 corrections: the importer's quoting convention (backslash escape; a quote after an even run of backslashes
 * doubled, as the importer's reader needs) with the odd-trailing-backslash guard; the
 * complete file built in a read-only snapshot before it is sent with its Content-Length, a failure redirecting to the
 * list with a message; products.read AND products.create required; the file name's time in Asia/Kolkata.
 */
class ProductCsvExportTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    protected function tearDown(): void
    {
        Product::flushEventListeners();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function export(array $query = [], ?Store $store = null): TestResponse
    {
        $slug = ($store ?? $this->store)->slug;

        return $this->get("/store/{$slug}/products/export" . ($query ? '?' . http_build_query($query) : ''));
    }

    /** Rows of an exported file, keyed by the header, read the way the importer reads it (backslash escape; not trimmed). */
    private function parse(string $csv): array
    {
        $this->assertStringStartsWith(ProductCsvExport::BOM, $csv, 'UTF-8 byte-order mark first');
        $h = fopen('php://memory', 'w+');
        fwrite($h, substr($csv, 3));
        rewind($h);
        $rows = [];
        while (($row = fgetcsv($h, null, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($h);
        $header = array_shift($rows);
        $this->assertSame(ProductCsvExport::HEADER, $header);

        return array_map(fn ($r) => array_combine($header, $r), $rows);
    }

    /** Every record of an exported file (the header too) as plain arrays, read the way the importer reads it. */
    private function readRaw(string $csv): array
    {
        $h = fopen('php://memory', 'w+');
        fwrite($h, substr($csv, 3));
        rewind($h);
        $rows = [];
        while (($row = fgetcsv($h, null, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($h);

        return $rows;
    }

    private function rows(array $query = [], ?Store $store = null): array
    {
        return $this->parse($this->export($query, $store)->assertOk()->streamedContent());
    }

    private function bySku(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['sku']][] = $r;
        }

        return $out;
    }

    private function member(string $role, ?array $permissions, string $email): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => ucfirst($role) . ' Member', 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    private function sibling(string $slug): Store
    {
        return Store::create(['organization_id' => $this->store->organization_id, 'name' => ucfirst($slug), 'slug' => $slug, 'status' => 'active']);
    }

    private function category(string $name, ?Store $store = null): Category
    {
        return ($store ?? $this->store)->categories()->create(['name' => $name]);
    }

    // ------------------------------------------------------------------ format

    public function test_the_header_bom_and_line_endings_match_the_import_template(): void
    {
        $sample = $this->get($this->s() . '/products/sample-csv')->assertOk()->streamedContent();
        $sampleHeader = substr($sample, 0, strpos($sample, "\n") + 1);

        $csv = $this->export()->assertOk()->streamedContent();

        $this->assertSame(ProductCsvExport::BOM . $sampleHeader, substr($csv, 0, 3 + strlen($sampleHeader)), 'byte for byte the template header');
        $this->assertSame(str_getcsv(trim($sampleHeader), ',', '"', ''), ProductCsvExport::HEADER);
        $this->assertStringNotContainsString("\r\n", $sample, 'the sample CSV uses \n');
        $this->assertStringNotContainsString("\r\n", $csv, 'so does the export');
        $this->assertTrue(mb_check_encoding($csv, 'UTF-8'));
    }

    public function test_the_response_is_a_named_utf8_csv_download_with_its_exact_length(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 03:35:00', 'UTC')); // 09:05 in India

        $response = $this->export()->assertOk();
        $body = $response->streamedContent();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/^attachment; filename="?products-ledger-store-2026-11-25-0905\.csv"?$/', $response->headers->get('Content-Disposition'));
        $this->assertSame((string) strlen($body), $response->headers->get('Content-Length'), 'the declared length is the body\'s');
        $this->assertGreaterThan(strlen(ProductCsvExport::BOM) + 200, strlen($body));
        $this->assertNull($response->headers->get('Transfer-Encoding'), 'not chunked');
    }

    public function test_the_file_name_uses_india_standard_time_and_leaves_the_application_timezone_alone(): void
    {
        $cases = [
            '2026-11-25 05:15:00' => 'products-ledger-store-2026-11-25-1045.csv',
            '2026-11-25 18:29:00' => 'products-ledger-store-2026-11-25-2359.csv',
            '2026-11-25 18:30:00' => 'products-ledger-store-2026-11-26-0000.csv', // the date rolls over at 18:30 UTC
            '2026-12-31 18:31:00' => 'products-ledger-store-2027-01-01-0001.csv', // and the year
            '2026-02-28 20:00:00' => 'products-ledger-store-2026-03-01-0130.csv', // and the month
        ];
        foreach ($cases as $utc => $name) {
            $this->travelTo(Carbon::parse($utc, 'UTC'));
            $this->assertSame($name, ProductCsvExport::filename($this->store), "UTC {$utc}");
            $this->assertMatchesRegularExpression('/^attachment; filename="?' . preg_quote($name, '/') . '"?$/', $this->export()->assertOk()->headers->get('Content-Disposition'));
            $this->assertSame('UTC', config('app.timezone'));
            $this->assertSame('UTC', date_default_timezone_get());
            $this->assertSame('UTC', now()->tzName, 'other dates and times keep the application timezone');
            $this->assertSame($utc, now()->format('Y-m-d H:i:s'));
        }
        $this->assertSame('products-second-shop-2026-03-01-0130.csv', ProductCsvExport::filename($this->sibling('second-shop')), 'the store\'s own slug');
    }

    public function test_a_simple_product_row_has_its_exact_values(): void
    {
        $this->shirt->update(['barcode' => '8901234567890', 'description' => 'Soft cotton', 'category_id' => $this->category('Shirts')->id, 'tax_rate' => 5]);

        $row = $this->bySku($this->rows())['SHIRT'];

        $this->assertCount(1, $row);
        $this->assertSame([
            'type' => 'simple', 'name' => 'Cotton Shirt', 'sku' => 'SHIRT', 'barcode' => '8901234567890', 'category' => 'Shirts',
            'description' => 'Soft cotton', 'cost_price' => '40.25', 'selling_price' => '99.50', 'tax_rate' => '5.00', 'stock_qty' => '50',
            'low_stock_threshold' => '5', 'status' => 'active', 'variant_attributes' => '', 'variant_sku' => '', 'variant_barcode' => '',
            'variant_cost' => '', 'variant_price' => '', 'variant_stock' => '', 'variant_low_stock_threshold' => '',
        ], $row[0]);
    }

    public function test_a_variable_product_has_one_row_per_variant_default_first_with_its_columns_repeated(): void
    {
        $this->saree->update(['category_id' => $this->category('Sarees')->id, 'tax_rate' => 12, 'description' => 'Silk', 'barcode' => 'SAREE-BC']);
        $this->blue->update(['is_default' => true, 'barcode' => 'B-1', 'low_stock_threshold' => null]);

        $rows = $this->bySku($this->rows())['SAREE'];

        $this->assertSame(['SAREE-BLUE', 'SAREE-RED', 'SAREE-GREEN'], array_column($rows, 'variant_sku'), 'default variant first, then by id');
        foreach ($rows as $r) {
            $this->assertSame(['variable', 'Silk Saree', 'SAREE', 'SAREE-BC', 'Sarees', 'Silk', '40.25', '', '12.00', '', '', 'active'],
                array_values(array_slice($r, 0, 12)), 'product columns repeated; selling price, stock and threshold blank as in the template');
        }
        $this->assertSame(['Color:Blue|Size:M', 'SAREE-BLUE', 'B-1', '150.25', '300.50', '20', ''], array_values(array_slice($rows[0], 12)));
        $this->assertSame(['Color:Red|Size:M', 'SAREE-RED', '', '150.25', '300.50', '20', '5'], array_values(array_slice($rows[1], 12)));
    }

    public function test_a_variable_product_without_variants_is_one_row_with_blank_variant_columns(): void
    {
        $this->product(['name' => 'Empty Variable', 'sku' => 'EMPTY-VAR', 'type' => 'variable', 'selling_price' => null]);

        $rows = $this->bySku($this->rows())['EMPTY-VAR'];

        $this->assertCount(1, $rows);
        $this->assertSame(array_fill(0, 7, ''), array_values(array_slice($rows[0], 12)));
    }

    public function test_numbers_are_written_exactly_as_stored_and_never_protected(): void
    {
        $this->product(['name' => 'Numbers', 'sku' => 'NUM-1', 'stock_qty' => -3, 'low_stock_threshold' => null, 'tax_rate' => 12.5,
            'cost_price' => null, 'selling_price' => 0]);
        $this->product(['name' => 'Big', 'sku' => 'NUM-2', 'cost_price' => 99999999.99, 'selling_price' => 1234567.5, 'stock_qty' => 0]);

        $rows = $this->bySku($this->rows());

        $this->assertSame(['', '0.00', '12.50', '-3', ''], [$rows['NUM-1'][0]['cost_price'], $rows['NUM-1'][0]['selling_price'],
            $rows['NUM-1'][0]['tax_rate'], $rows['NUM-1'][0]['stock_qty'], $rows['NUM-1'][0]['low_stock_threshold']], 'negative stock stays -3, no apostrophe');
        $this->assertSame(['99999999.99', '1234567.50', '0'], [$rows['NUM-2'][0]['cost_price'], $rows['NUM-2'][0]['selling_price'], $rows['NUM-2'][0]['stock_qty']]);
    }

    // ------------------------------------------------------------------ CSV safety

    public function test_formula_protection_covers_the_eight_text_columns_for_every_dangerous_first_character(): void
    {
        $triggers = ['=', '+', '-', '@', "\t", "\r"];
        $expected = [];
        foreach ($triggers as $i => $t) {
            $simple = $this->product(['name' => "{$t}SUM(A1)", 'sku' => "{$t}SKU{$i}", 'barcode' => "{$t}BC{$i}", 'description' => "{$t}cmd|calc",
                'category_id' => $this->category("{$t}Cat{$i}")->id, 'stock_qty' => -$i]);
            $variable = $this->product(['name' => "Variable {$i}", 'sku' => "VAR-{$i}", 'type' => 'variable', 'selling_price' => null]);
            ProductVariant::create(['product_id' => $variable->id, 'store_id' => $this->store->id, 'sku' => "{$t}VSKU{$i}", 'barcode' => "{$t}VBC{$i}",
                'attributes' => ["{$t}Color" => 'Red'], 'price' => 10, 'cost_price' => 5, 'stock_qty' => 1, 'low_stock_threshold' => null]);
            $expected[$simple->sku] = ['name' => "'{$t}SUM(A1)", 'sku' => "'{$t}SKU{$i}", 'barcode' => "'{$t}BC{$i}", 'description' => "'{$t}cmd|calc",
                'category' => "'{$t}Cat{$i}", 'stock_qty' => (string) -$i];
            $expected[$variable->sku] = ['variant_attributes' => "'{$t}Color:Red", 'variant_sku' => "'{$t}VSKU{$i}", 'variant_barcode' => "'{$t}VBC{$i}"];
        }

        $rows = $this->rows();
        $byName = [];
        foreach ($rows as $r) {
            $byName[$r['type'] === 'simple' ? substr($r['sku'], 1) : $r['sku']] = $r; // a protected SKU starts with the apostrophe
        }

        $protectedCells = 0;
        foreach ($expected as $sku => $cells) {
            $row = $byName[$sku] ?? null;
            $this->assertNotNull($row, 'row for SKU ' . json_encode($sku));
            foreach ($cells as $column => $value) {
                $this->assertSame($value, $row[$column], json_encode([$sku, $column]));
                $protectedCells += in_array($column, ProductCsvExport::PROTECTED_COLUMNS, true) ? 1 : 0;
            }
        }
        $this->assertSame(count($triggers) * 8, $protectedCells, 'every dangerous first character in each of the 8 columns');
    }

    public function test_safe_text_and_dangerous_characters_inside_a_value_are_left_alone(): void
    {
        $this->product(['name' => 'Kurta = Fine + Good - 10% @ shop', 'sku' => 'SAFE-1', 'description' => "Line one\n=not at the start", 'barcode' => '0012']);

        $row = $this->bySku($this->rows())['SAFE-1'][0];

        $this->assertSame('Kurta = Fine + Good - 10% @ shop', $row['name']);
        $this->assertSame("Line one\n=not at the start", $row['description']);
        $this->assertSame('0012', $row['barcode'], 'leading zeros kept as text');
        $this->assertSame("'=x", ProductCsvExport::protect('=x'));
        $this->assertSame("'=x", ProductCsvExport::protect("'=x"), 'an apostrophe already first is safe');
        $this->assertSame('', ProductCsvExport::protect(''));
    }

    public function test_quotes_commas_line_breaks_and_unicode_are_kept_exactly(): void
    {
        $name = 'Kurta, "Royal" ₹ हिन्दी ગુજરાતી 😀';
        // backslashes too: read the way the importer reads them, 12\" and a trailing \ come back exactly (the trailing
        // one carries the guard's space, which the importer trims)
        $description = "Pure silk, \"hand-made\"\nSecond line; ₹1,499 — tab\there; 12\\\" screen; path C:\\temp\\";
        $this->product(['name' => $name, 'sku' => 'UTF-1', 'description' => $description, 'barcode' => 'BC 01',
            'category_id' => $this->category('भारतीय परिधान')->id]);

        $csv = $this->export()->streamedContent();
        $row = $this->bySku($this->parse($csv))['UTF-1'][0];

        $this->assertTrue(mb_check_encoding($csv, 'UTF-8'));
        $this->assertSame($name, $row['name']);
        $this->assertSame($description . ' ', $row['description'], 'the guard\'s one space after the odd trailing backslash');
        $this->assertSame($description, trim($row['description']), 'what the importer keeps (it trims every cell)');
        $this->assertSame('BC 01', $row['barcode']);
        $this->assertSame('भारतीय परिधान', $row['category']);
        $this->assertStringContainsString('"Kurta, ""Royal"" ₹', $csv, 'quoted, quotes doubled');
    }

    public function test_quoting_follows_the_importers_backslash_convention_with_the_odd_trailing_backslash_guard(): void
    {
        $bs = '\\';
        $this->product(['name' => "Monitor 24{$bs}\"", 'sku' => 'OPT-1', 'description' => "C:{$bs}temp{$bs}", 'barcode' => "share{$bs}{$bs}"]);
        $this->product(['name' => "Three {$bs}{$bs}{$bs}", 'sku' => 'OPT-2', 'description' => "Size 12{$bs}\" screen", 'barcode' => null]);

        $csv = $this->export(['search' => 'OPT-'])->streamedContent();
        $lines = explode("\n", substr($csv, 3));

        // the backslash escapes the quote after it (not doubled); an odd trailing run gets one space; an even run none
        $this->assertSame("simple,\"Monitor 24{$bs}\"\",OPT-1,\"share{$bs}{$bs}\",,\"C:{$bs}temp{$bs} \",40.25,99.50,0.00,0,5,active,,,,,,,", $lines[1]);
        $this->assertSame("simple,\"Three {$bs}{$bs}{$bs} \",OPT-2,,,\"Size 12{$bs}\" screen\",40.25,99.50,0.00,0,5,active,,,,,,,", $lines[2]);
        // what the importer reads (fgetcsv with "\\", then trim): every value exactly
        $rows = $this->bySku($this->parse($csv));
        $this->assertSame(["Monitor 24{$bs}\"", "share{$bs}{$bs}", "C:{$bs}temp{$bs}"], array_map('trim', [$rows['OPT-1'][0]['name'], $rows['OPT-1'][0]['barcode'], $rows['OPT-1'][0]['description']]));
        $this->assertSame(["Three {$bs}{$bs}{$bs}", "Size 12{$bs}\" screen"], array_map('trim', [$rows['OPT-2'][0]['name'], $rows['OPT-2'][0]['description']]));

        foreach (['' => '', 'a' => 'a', "a{$bs}" => "a{$bs} ", "a{$bs}{$bs}" => "a{$bs}{$bs}", "a{$bs}{$bs}{$bs}" => "a{$bs}{$bs}{$bs} ", $bs => "{$bs} ",
            "{$bs}{$bs}{$bs}{$bs}{$bs}" => "{$bs}{$bs}{$bs}{$bs}{$bs} ", "a{$bs}b" => "a{$bs}b", "a{$bs} " => "a{$bs} "] as $in => $out) {
            $this->assertSame($out, ProductCsvExport::guard($in), json_encode($in));
        }
    }

    public function test_a_quote_after_an_even_run_of_backslashes_is_doubled_so_the_importer_reads_it_exactly(): void
    {
        // the importer's reader pairs backslashes (a backslash takes the next character literally): after an EVEN run
        // a quote is not escaped, so it must be doubled - PHP's fputcsv left it single (the root cause); after an ODD
        // run the quote is escaped and stays single
        $bs = '\\';
        $this->product(['name' => "a{$bs}{$bs}\"b", 'sku' => 'EVN-1', 'description' => "Ends 2{$bs}{$bs}\""]);
        $this->product(['name' => "x{$bs}{$bs}{$bs}{$bs}\"y", 'sku' => 'EVN-2', 'description' => "end {$bs}{$bs}{$bs}{$bs}\""]);
        $this->product(['name' => "Odd {$bs}\"one {$bs}{$bs}{$bs}\"three", 'sku' => 'EVN-3', 'description' => "Mix {$bs}\" {$bs}{$bs}\" {$bs}{$bs}{$bs}\" {$bs}{$bs}{$bs}{$bs}\""]);
        $this->product(['name' => "{$bs}{$bs}\"\"", 'sku' => 'EVN-4', 'description' => "\"{$bs}{$bs}\""]);

        $csv = $this->export(['search' => 'EVN-'])->streamedContent();
        $lines = explode("\n", substr($csv, 3));

        $tail = '40.25,99.50,0.00,0,5,active,,,,,,,';
        $this->assertSame("simple,\"a{$bs}{$bs}\"\"b\",EVN-1,,,\"Ends 2{$bs}{$bs}\"\"\",{$tail}", $lines[1], 'even run of 2: middle, end');
        $this->assertSame("simple,\"x{$bs}{$bs}{$bs}{$bs}\"\"y\",EVN-2,,,\"end {$bs}{$bs}{$bs}{$bs}\"\"\",{$tail}", $lines[2], 'even run of 4: middle, end');
        $this->assertSame("simple,\"Odd {$bs}\"one {$bs}{$bs}{$bs}\"three\",EVN-3,,,\"Mix {$bs}\" {$bs}{$bs}\"\" {$bs}{$bs}{$bs}\" {$bs}{$bs}{$bs}{$bs}\"\"\",{$tail}", $lines[3], 'odd runs unchanged; mixed');
        $this->assertSame("simple,\"{$bs}{$bs}\"\"\"\"\",EVN-4,,,\"\"\"{$bs}{$bs}\"\"\",{$tail}", $lines[4], 'an even run, then a doubled quote; quotes around an even run');
        $this->assertSame('', $lines[5], 'nothing merged into a following line');

        // what the importer reads (fgetcsv with "\\", then trim): every value exactly
        $rows = $this->bySku($this->parse($csv));
        $this->assertSame(["a{$bs}{$bs}\"b", "Ends 2{$bs}{$bs}\""], [$rows['EVN-1'][0]['name'], $rows['EVN-1'][0]['description']]);
        $this->assertSame(["x{$bs}{$bs}{$bs}{$bs}\"y", "end {$bs}{$bs}{$bs}{$bs}\""], [$rows['EVN-2'][0]['name'], $rows['EVN-2'][0]['description']]);
        $this->assertSame(["Odd {$bs}\"one {$bs}{$bs}{$bs}\"three", "Mix {$bs}\" {$bs}{$bs}\" {$bs}{$bs}{$bs}\" {$bs}{$bs}{$bs}{$bs}\""], [$rows['EVN-3'][0]['name'], $rows['EVN-3'][0]['description']]);
        $this->assertSame(["{$bs}{$bs}\"\"", "\"{$bs}{$bs}\""], [$rows['EVN-4'][0]['name'], $rows['EVN-4'][0]['description']]);
    }

    public function test_values_with_backslashes_but_no_even_run_before_a_quote_are_byte_identical_to_the_fputcsv_output(): void
    {
        // the even-run fix changes bytes only where fputcsv was wrong: odd runs before quotes, trailing runs (odd with
        // the guard, and even), backslashes elsewhere, quotes, commas, line breaks, tabs - and no even run before a quote
        $bs = '\\';
        $this->product(['name' => "Monitor 24{$bs}\"", 'sku' => 'ID-1', 'description' => "C:{$bs}temp{$bs}", 'barcode' => "share{$bs}{$bs}"]);
        $this->product(['name' => "Three {$bs}{$bs}{$bs}\" in, \"quoted\"", 'sku' => 'ID-2', 'description' => "line one{$bs}\nline two {$bs}{$bs} x\ttab"]);
        $this->product(['name' => "=a{$bs}b", 'sku' => "ID-3{$bs}", 'description' => "{$bs}\"{$bs}\"\"x"]);
        $variable = $this->product(['name' => 'Variable ID', 'sku' => 'ID-V', 'type' => 'variable', 'selling_price' => null]);
        ProductVariant::create(['product_id' => $variable->id, 'store_id' => $this->store->id, 'sku' => "ID-V-1{$bs}{$bs}", 'barcode' => "V{$bs}\"1",
            'attributes' => ['Size' => "24{$bs}\"", 'Note' => "x{$bs}y"], 'price' => 10, 'stock_qty' => 1]);

        $csv = $this->export(['search' => 'ID-'])->streamedContent();

        $this->assertStringContainsString($bs, $csv);
        // the same cells written by PHP's fputcsv with the importer's escape character (the P6 output before this fix)
        $h = fopen('php://memory', 'w+');
        fwrite($h, ProductCsvExport::BOM);
        foreach ($this->readRaw($csv) as $cells) {
            fputcsv($h, $cells, ',', '"', '\\', "\n");
        }
        rewind($h);
        $this->assertSame(stream_get_contents($h), $csv);
        fclose($h);
    }

    public function test_a_file_without_backslashes_is_byte_identical_to_the_rfc_4180_output(): void
    {
        $this->product(['name' => 'Kurta, "Royal" ₹ हिन्दी', 'sku' => 'RFC-1', 'description' => "Line one\nLine \"two\"\ttab, comma", 'barcode' => '0012']);
        $this->product(['name' => '=SUM(A1)', 'sku' => '-RFC-2', 'description' => '@cmd', 'stock_qty' => -3, 'tax_rate' => 12.5]);
        $this->saree->update(['description' => 'Silk, "pure"']);

        $csv = $this->export()->streamedContent();

        $this->assertStringNotContainsString('\\', $csv);
        // the same cells written the way P6 first wrote them (RFC 4180: no escape character)
        $h = fopen('php://memory', 'w+');
        fwrite($h, ProductCsvExport::BOM);
        foreach ($this->readRaw($csv) as $cells) {
            fputcsv($h, $cells, ',', '"', '', "\n");
        }
        rewind($h);
        $this->assertSame(stream_get_contents($h), $csv);
        fclose($h);
    }

    public function test_every_short_value_reads_back_exactly_through_the_importers_reader(): void
    {
        // every value of up to 5 characters over a, \, ", space and comma (plus line breaks), as name and description
        $bs = '\\';
        $values = [''];
        $all = [];
        for ($len = 1; $len <= 5; $len++) {
            $next = [];
            foreach ($values as $prefix) {
                foreach (['a', $bs, '"', ' ', ','] as $c) {
                    $next[] = $prefix . $c;
                }
            }
            $all = array_merge($all, $values = $next);
        }
        $all = array_merge($all, ["a{$bs}\nb", "a{$bs}{$bs}\nb", "a\"\nb", "{$bs}\"\n{$bs}"]);
        // values trim would change are not stored data (forms and the importer trim); everything else is kept - including
        // every even run of backslashes before a quote (e.g. a\\"b), which must read back exactly too
        $all = array_values(array_filter($all, fn ($v) => $v !== '' && $v === trim($v)));
        $this->assertNotEmpty(array_filter($all, fn ($v) => preg_match('/(?<!\\\\)(?:\\\\\\\\)+"/', $v)), 'even runs before a quote are part of the set');
        $store = $this->sibling('matrix');
        $now = now()->toDateTimeString();
        foreach (array_chunk($all, 400, true) as $chunk) {
            DB::table('products')->insert(array_map(fn ($i) => ['store_id' => $store->id, 'name' => $all[$i], 'description' => $all[$i], 'sku' => "M-{$i}",
                'type' => 'simple', 'tax_rate' => 0, 'stock_qty' => 0, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now], array_keys($chunk)));
        }

        $rows = $this->bySku($this->parse($this->export([], $store)->streamedContent()));

        $this->assertGreaterThan(2400, count($all));
        $this->assertCount(count($all), $rows, 'one record per product: nothing merged into a neighbour');
        foreach ($all as $i => $value) {
            $this->assertSame([$value, $value], [trim($rows["M-{$i}"][0]['name']), trim($rows["M-{$i}"][0]['description'])], json_encode($value));
        }
    }

    // ------------------------------------------------------------------ which products

    public function test_the_export_holds_exactly_the_products_of_the_list_view_for_every_filter(): void
    {
        $kurtas = $this->category('Kurtas');
        $this->product(['name' => 'Draft Kurta', 'sku' => 'KURTA-D', 'status' => 'draft', 'category_id' => $kurtas->id]);
        $this->product(['name' => 'Active Kurta', 'sku' => 'KURTA-A', 'category_id' => $kurtas->id]);
        $archived = $this->product(['name' => 'Old Kurta', 'sku' => 'KURTA-OLD', 'category_id' => $kurtas->id]);
        $archived->delete();
        $this->product(['name' => 'Old Shirt Archived', 'sku' => 'SHIRT-OLD'])->delete();

        $filters = [[], ['status' => 'active'], ['status' => 'draft'], ['status' => 'archived'], ['search' => 'kurta'], ['search' => 'SHIRT'],
            ['category_id' => $kurtas->id], ['status' => 'archived', 'search' => 'Kurta'], ['status' => 'archived', 'category_id' => $kurtas->id],
            ['search' => 'no such product'], ['status' => 'draft', 'category_id' => $kurtas->id]];
        foreach ($filters as $filter) {
            $page = json_decode(json_encode($this->get($this->s() . '/products?' . http_build_query($filter + ['per_page' => 1000]))->viewData('page')), true);
            $listed = array_column($page['props']['products']['data'], 'sku');
            sort($listed);
            $exported = array_keys($this->bySku($this->rows($filter)));
            sort($exported);
            $this->assertSame($listed, $exported, 'filter ' . json_encode($filter));
        }

        $normal = array_keys($this->bySku($this->rows()));
        $this->assertContains('KURTA-D', $normal, 'drafts are in the normal view');
        $this->assertNotContains('KURTA-OLD', $normal, 'archived products are not');
        $archivedRows = $this->bySku($this->rows(['status' => 'archived']));
        $this->assertSame(['KURTA-OLD', 'SHIRT-OLD'], array_values(array_intersect(['KURTA-OLD', 'SHIRT-OLD'], array_keys($archivedRows))));
        $this->assertSame('active', $archivedRows['KURTA-OLD'][0]['status'], 'an archived product keeps its own status');
    }

    public function test_no_result_downloads_a_header_only_file(): void
    {
        $headerOnly = ProductCsvExport::BOM . implode(',', ProductCsvExport::HEADER) . "\n";

        $this->assertSame($headerOnly, $this->export(['search' => 'nothing matches this'])->assertOk()->streamedContent());
        $this->assertSame($headerOnly, $this->export(['status' => 'archived'])->assertOk()->streamedContent(), 'no archived products yet');
        $this->assertSame($headerOnly, $this->export([], $this->sibling('empty-store'))->assertOk()->streamedContent(), 'a store without products');
    }

    // ------------------------------------------------------------------ permissions and isolation

    public function test_products_read_and_products_create_are_both_required_including_direct_requests(): void
    {
        $cases = [
            'owner' => [null, 200],
            'manager' => [$this->member('manager', null, 'manager@test.local'), 200],
            'custom: read + create' => [$this->member('employee', ['products.read', 'products.create'], 'both@test.local'), 200],
            'custom: create only' => [$this->member('employee', ['products.create'], 'creator@test.local'), 403],
            'custom: read only' => [$this->member('employee', ['products.read'], 'reader@test.local'), 403],
            'custom: read, update, delete' => [$this->member('employee', ['products.read', 'products.update', 'products.delete'], 'editor@test.local'), 403],
            'custom: neither' => [$this->member('employee', [], 'nothing@test.local'), 403],
            'employee (role defaults)' => [$this->member('employee', null, 'employee@test.local'), 403],
            'sales (role defaults)' => [$this->member('employee', Permissions::defaultsFor('sales'), 'sales@test.local'), 403],
        ];
        foreach ($cases as $who => [$user, $status]) {
            $this->actingAs($user ?? $this->owner);
            // the direct URL, with and without filters
            $this->assertSame($status, $this->export()->getStatusCode(), $who);
            $this->assertSame($status, $this->export(['status' => 'archived', 'search' => 'x'])->getStatusCode(), "{$who}, filtered");
            if ($status === 403) {
                $this->assertStringNotContainsString(implode(',', ProductCsvExport::HEADER), $this->export()->getContent(), "{$who}: no CSV");
            }
            // the list page (when the user may open it) gives the browser exactly the permissions the button checks
            $permissions = ($user ?? $this->owner)->fresh()->permissionsIn($this->store);
            $this->assertSame($status === 200, in_array('products.read', $permissions, true) && in_array('products.create', $permissions, true), "{$who}: button condition");
            if (in_array('products.read', $permissions, true)) {
                $shared = json_decode(json_encode($this->get($this->s() . '/products')->assertOk()->viewData('page')), true)['props']['auth']['currentStore']['permissions'];
                $this->assertEqualsCanonicalizing($permissions, $shared, "{$who}: shared permissions");
            }
        }

        Auth::logout();
        $this->export()->assertRedirect('/login');
    }

    public function test_only_the_current_stores_products_are_ever_exported(): void
    {
        $sibling = $this->sibling('second-store');
        $this->product(['name' => 'Elsewhere', 'sku' => 'ELSEWHERE'], $sibling);
        $otherOrg = Organization::create(['name' => 'Other Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $foreign = Store::create(['organization_id' => $otherOrg->id, 'name' => 'Foreign', 'slug' => 'foreign-store', 'status' => 'active']);
        $this->product(['name' => 'Foreign', 'sku' => 'FOREIGN'], $foreign);

        $mine = array_keys($this->bySku($this->rows()));
        $this->assertEqualsCanonicalizing(['SHIRT', 'CAP', 'SAREE'], $mine);
        $this->assertSame(['ELSEWHERE'], array_keys($this->bySku($this->rows([], $sibling))), 'the sibling store exports only its own');
        $this->export([], $foreign)->assertForbidden();
        $this->assertNotContains('FOREIGN', $mine);
    }

    // ------------------------------------------------------------------ read-only, snapshot, errors

    public function test_the_export_writes_nothing(): void
    {
        $state = fn () => collect(['products', 'product_variants', 'stock_movements', 'categories', 'orders', 'purchases'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
        $before = $state();

        $this->export()->assertOk()->streamedContent();
        $this->export(['status' => 'archived'])->assertOk()->streamedContent();

        $this->assertSame($before, $state());
        $this->assertSame(0, DB::transactionLevel(), 'its read-only transaction is closed again');
    }

    public function test_inside_an_open_transaction_it_reads_that_transaction_and_leaves_it_open(): void
    {
        DB::beginTransaction();
        $this->product(['name' => 'Uncommitted', 'sku' => 'UNCOMMITTED']);
        $out = fopen('php://memory', 'w+');

        ProductCsvExport::write(ProductCsvExport::query($this->store, []), $this->store, $out);

        $this->assertSame(1, DB::transactionLevel(), 'the caller\'s transaction is neither committed nor rolled back');
        rewind($out);
        $this->assertStringContainsString('UNCOMMITTED', stream_get_contents($out));
        DB::rollBack();
        $this->assertNull(Product::where('sku', 'UNCOMMITTED')->first());
    }

    public function test_a_failure_while_building_sends_no_csv_and_returns_to_the_list_with_its_filters_and_a_message(): void
    {
        Log::spy();
        $kurtas = $this->category('Kurtas');
        foreach (range(1, 3) as $i) {
            $this->product(['name' => "Kurta {$i}", 'sku' => "KURTA-{$i}", 'category_id' => $kurtas->id]);
        }
        // fails on the LAST product: two rows are already in the file being built - none of it may be sent
        Product::retrieved(function (Product $p) {
            if ($p->sku === 'KURTA-3') {
                throw new RuntimeException('simulated read failure: SQLSTATE[HY000] in D:/secret/path.php');
            }
        });
        $filters = ['search' => 'Kurta', 'status' => 'active', 'category_id' => (string) $kurtas->id];
        $streams = count(get_resources('stream'));

        $response = $this->export($filters + ['per_page' => '50']);

        $response->assertRedirect($this->s() . '/products?' . http_build_query($filters));
        $response->assertSessionHas('error', ProductCsvExport::FAILED_MESSAGE);
        $this->assertNull($response->headers->get('Content-Disposition'), 'no download');
        $this->assertStringNotContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('KURTA-1', $response->getContent(), 'not one row');
        $this->assertStringNotContainsString(implode(',', ProductCsvExport::HEADER), $response->getContent(), 'not even the header');
        $this->assertSame(0, DB::transactionLevel(), 'the read-only snapshot is rolled back');
        $this->assertSame($streams, count(get_resources('stream')), 'the temporary file is closed');
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'simulated read failure'))->once();
        foreach (['SQLSTATE', 'secret', 'simulated', 'Exception', '.php'] as $detail) {
            $this->assertStringNotContainsString($detail, ProductCsvExport::FAILED_MESSAGE, 'no technical detail for the user');
        }

        // the list shows the message with the same filters; the user is still signed in; the next export works
        Product::flushEventListeners();
        $props = json_decode(json_encode($this->get($response->headers->get('Location'))->assertOk()->viewData('page')), true)['props'];
        $this->assertSame(ProductCsvExport::FAILED_MESSAGE, $props['flash']['error']);
        $this->assertSame($filters, $props['filters']);
        $this->assertStringContainsString('KURTA-3', $this->export($filters)->assertOk()->streamedContent());
    }

    public function test_a_failure_in_the_archived_view_without_filters_returns_to_that_view(): void
    {
        Log::spy();
        $this->cap->delete();
        Product::retrieved(fn () => throw new RuntimeException('simulated'));

        $this->export(['status' => 'archived'])->assertRedirect($this->s() . '/products?status=archived')->assertSessionHas('error', ProductCsvExport::FAILED_MESSAGE);
        $this->export()->assertRedirect($this->s() . '/products')->assertSessionHas('error', ProductCsvExport::FAILED_MESSAGE);
        $this->export(['search' => '', 'category_id' => ''])->assertRedirect($this->s() . '/products');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_the_file_is_complete_and_the_snapshot_closed_before_anything_is_sent(): void
    {
        $streams = count(get_resources('stream'));
        $response = ProductCsvExport::download($this->store, []);

        $this->assertSame(0, DB::transactionLevel(), 'the read-only snapshot is closed when the response is returned');
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
        Product::query()->update(['name' => 'Changed after the build']); // after the build: not in the file
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        ob_start();
        $response->sendContent();
        $body = ob_get_clean();

        $this->assertSame(0, $queries, 'sending reads nothing from the database');
        $this->assertStringContainsString('Cotton Shirt', $body);
        $this->assertStringNotContainsString('Changed after the build', $body);
        $this->assertSame((string) strlen($body), $response->headers->get('Content-Length'));
        $this->assertSame($streams, count(get_resources('stream')), 'the temporary file is closed after sending');

        // the same through HTTP: the user stays signed in (the session is untouched by the export)
        $before = count(get_resources('stream'));
        $this->export()->assertOk()->streamedContent();
        $this->assertSame($before, count(get_resources('stream')));
        $this->get($this->s() . '/products')->assertOk();
        $this->assertAuthenticatedAs($this->owner);
    }

    // ------------------------------------------------------------------ size

    /** Inserts $n products (every tenth one variable with two variants) straight into a new store. */
    private function bulkStore(string $slug, int $n, int $descriptionLength = 0): Store
    {
        $store = $this->sibling($slug);
        $now = now()->toDateTimeString();
        foreach (array_chunk(range(1, $n), 500) as $chunk) {
            DB::table('products')->insert(array_map(fn ($i) => ['store_id' => $store->id, 'name' => "Bulk {$i}", 'sku' => "{$slug}-{$i}",
                'type' => $i % 10 === 0 ? 'variable' : 'simple', 'tax_rate' => 0, 'cost_price' => 10, 'selling_price' => $i % 10 === 0 ? null : 20,
                'stock_qty' => $i % 10 === 0 ? 0 : 3, 'status' => 'active', 'description' => $descriptionLength ? str_repeat('d', $descriptionLength) : null,
                'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        $variable = DB::table('products')->where('store_id', $store->id)->where('type', 'variable')->pluck('id');
        foreach ($variable->chunk(250) as $ids) {
            $rows = [];
            foreach ($ids as $id) {
                foreach (['S', 'M'] as $size) {
                    $rows[] = ['product_id' => $id, 'store_id' => $store->id, 'sku' => "{$slug}-v{$id}-{$size}", 'attributes' => json_encode(['Size' => $size]),
                        'price' => 30, 'stock_qty' => 2, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            DB::table('product_variants')->insert($rows);
        }

        return $store;
    }

    /** Peak memory, query count, line count and size of one complete build (the real path: build() into its temporary stream). */
    private function measure(Store $store): array
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $file = ProductCsvExport::build($store, []);
        $peak = memory_get_peak_usage() - $base;
        $size = fstat($file)['size'];
        $lines = 0;
        while (fgets($file) !== false) {
            $lines++;
        }
        fclose($file);

        return ['peak' => $peak, 'queries' => $queries, 'lines' => $lines, 'size' => $size];
    }

    public function test_a_large_catalogue_is_built_in_chunks_with_flat_memory_and_no_per_product_queries(): void
    {
        // 2,000-character descriptions: the large file (about 6.5 MB) is far bigger than the in-memory part of the
        // temporary stream (SPOOL_MEMORY), so the build spills to its temporary file
        $small = $this->measure($this->bulkStore('bulk-small', 600, 2000));
        $large = $this->measure($this->bulkStore('bulk-large', 3000, 2000));

        $this->assertSame(1 + 540 + 60 * 2, $small['lines'], 'header + 540 simple rows + 60 variable products x 2 variants');
        $this->assertSame(1 + 2700 + 300 * 2, $large['lines']);
        $this->assertGreaterThan(3 * ProductCsvExport::SPOOL_MEMORY, $large['size'], "large file: {$large['size']} B");
        // at most 3 queries per chunk of CHUNK products (products, categories, variants) - never one per product
        $chunks = (int) ceil(3000 / ProductCsvExport::CHUNK);
        $this->assertLessThanOrEqual(3 * $chunks + 3, $large['queries'], "queries for 3000 products: {$large['queries']}");
        // memory: one chunk of products plus at most SPOOL_MEMORY of the file - 5x the products and a file 5x larger
        // must not mean 5x the memory (the rest of the file is on disk)
        $numbers = "600 products: peak {$small['peak']} B, file {$small['size']} B; 3000 products: peak {$large['peak']} B, file {$large['size']} B";
        $this->assertLessThan($small['peak'] + ProductCsvExport::SPOOL_MEMORY + 1048576, $large['peak'], $numbers);
        // the file grew by about 5.5 MB; memory by far less - the file's growth went to the temporary file on disk
        $this->assertLessThan(($large['size'] - $small['size']) / 2, $large['peak'] - $small['peak'], $numbers);
    }

    // ------------------------------------------------------------------ round trip through the unchanged importer

    public function test_an_export_imports_back_unchanged_through_the_existing_importer(): void
    {
        // a rich store A: categories, barcodes, descriptions with commas / quotes / a line break, Indian text,
        // drafts, a GST rate with decimals, a variable product whose default variant is not the first by id
        $wear = $this->category('Ethnic Wear');
        $this->product(['name' => 'Kurta, "Royal" ₹ हिन्दी', 'sku' => 'RT-1', 'barcode' => '8901234567890', 'category_id' => $wear->id,
            'description' => "Hand-made, pure cotton\nSecond line", 'tax_rate' => 12.5, 'cost_price' => 350, 'selling_price' => 599.99,
            'stock_qty' => 7, 'low_stock_threshold' => 2]);
        $this->product(['name' => 'Draft Dupatta', 'sku' => 'RT-2', 'status' => 'draft', 'cost_price' => null, 'selling_price' => 199,
            'stock_qty' => 0, 'low_stock_threshold' => null, 'tax_rate' => 5]);
        $lehenga = $this->product(['name' => 'Designer Lehenga', 'sku' => 'RT-3', 'type' => 'variable', 'selling_price' => null, 'cost_price' => 1500,
            'low_stock_threshold' => null, 'category_id' => $wear->id, 'tax_rate' => 12, 'description' => 'Embroidered']);
        foreach ([['Red', 'M', 5, 2, false], ['Red', 'L', 3, null, true], ['Blue', 'M', 0, 1, false]] as $n => [$colour, $size, $stock, $threshold, $default]) {
            ProductVariant::create(['product_id' => $lehenga->id, 'store_id' => $this->store->id, 'sku' => "RT-3-{$n}", 'barcode' => $n === 1 ? null : "89011110000{$n}",
                'attributes' => ['Color' => $colour, 'Size' => $size], 'price' => 2499 + 100 * $n, 'cost_price' => $n === 2 ? null : 1500,
                'stock_qty' => $stock, 'low_stock_threshold' => $threshold, 'is_default' => $default]);
        }
        $skus = ['RT-1', 'RT-2', 'RT-3'];
        $csv = $this->export(['search' => 'RT-'])->streamedContent();

        $b = $this->sibling('import-target');
        $this->post("/store/{$b->slug}/products/import", ['file' => UploadedFile::fake()->createWithContent('export.csv', $csv)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Import complete: 3 created, 0 skipped')
            ->assertSessionHas('importErrors', []);

        $fields = ['type', 'name', 'barcode', 'description', 'cost_price', 'selling_price', 'tax_rate', 'stock_qty', 'low_stock_threshold', 'status'];
        foreach ($skus as $sku) {
            $a = Product::where('store_id', $this->store->id)->where('sku', $sku)->with('category', 'variants')->sole();
            $imported = Product::where('store_id', $b->id)->where('sku', $sku)->with('category', 'variants')->sole();
            $compare = $a->type === 'variable' ? array_diff($fields, ['selling_price', 'stock_qty', 'low_stock_threshold']) : $fields;
            foreach ($compare as $field) {
                $this->assertSame((string) $a->{$field}, (string) $imported->{$field}, "{$sku}.{$field}");
            }
            $this->assertSame($a->category?->name, $imported->category?->name, "{$sku}.category");
            $variants = fn (Product $p) => $p->variants->mapWithKeys(fn ($v) => [$v->sku => [$v->barcode, $v->getAttribute('attributes'), $v->price,
                $v->cost_price, (int) $v->stock_qty, $v->low_stock_threshold === null ? null : (int) $v->low_stock_threshold, (bool) $v->is_default]])->sortKeys()->all();
            $this->assertSame($variants($a), $variants($imported), "{$sku} variants");
        }
        $this->assertTrue((bool) Product::where('store_id', $b->id)->where('sku', 'RT-3')->sole()->variants->firstWhere('sku', 'RT-3-1')->is_default,
            'the default variant is still the default after the re-import');
    }

    public function test_backslashes_quotes_formulas_and_negative_stock_import_back_through_the_existing_importer(): void
    {
        // each risky product is followed by a plain one, so a value read into its neighbour would show
        $bs = '\\';
        $src = $this->sibling('bs-source');
        $wear = $this->category('Ethnic Wear', $src);
        $risky = [
            ['sku' => 'BS-1', 'name' => "Monitor 24{$bs}\"", 'description' => "Size 12{$bs}\" screen, \"Royal\" kurta"],      // \" at the end / in the middle
            ['sku' => 'BS-2', 'name' => 'One trailing', 'description' => "C:{$bs}temp{$bs}", 'barcode' => "BC{$bs}\"9"],      // 1 trailing; \" in a barcode
            ['sku' => 'BS-3', 'name' => "Three {$bs}{$bs}{$bs}", 'description' => "Line one{$bs}\nline two{$bs}{$bs}{$bs}"], // 3 trailing; \ before a line break
            ['sku' => 'BS-4', 'name' => "Five {$bs}{$bs}{$bs}{$bs}{$bs}", 'description' => "Seven {$bs}{$bs}{$bs}{$bs}{$bs}{$bs}{$bs}"],
            ['sku' => 'BS-5', 'name' => "Two {$bs}{$bs}", 'description' => "Four {$bs}{$bs}{$bs}{$bs}"],                   // even counts
            ['sku' => 'BS-6', 'name' => "Mid {$bs} slash, {$bs}{$bs}{$bs}\" three before a quote", 'description' => "A, \"quoted\", comma\nnew line\ttab ₹ हिन्दी"],
            ['sku' => 'BS-7', 'name' => "=cmd|' /C calc'!A0", 'description' => "@SUM(1){$bs}", 'barcode' => "+91{$bs}"],    // formula-like text (+ trailing)
            ['sku' => 'BS-8', 'name' => 'Negative stock', 'description' => "-5 left{$bs}{$bs}{$bs}", 'stock_qty' => -4],
            ['sku' => "BS-9{$bs}", 'name' => 'SKU ending in a backslash', 'description' => 'plain'],
            // even runs of backslashes before a quote - in the middle and at the end, in every text column
            ['sku' => 'BS-10', 'name' => "Size 2{$bs}{$bs}\" wide", 'description' => "Four {$bs}{$bs}{$bs}{$bs}\" mid, two at the end {$bs}{$bs}\""],
            ['sku' => "BS-11{$bs}{$bs}\"", 'name' => "Mix {$bs}\" {$bs}{$bs}\" {$bs}{$bs}{$bs}\" {$bs}{$bs}{$bs}{$bs}\"", 'barcode' => "BC{$bs}{$bs}\"9",
                'description' => "{$bs}{$bs}\"\"{$bs}{$bs}\" and a line{$bs}{$bs}\"\nbreak"],
            ['sku' => 'BS-12', 'name' => "=2{$bs}{$bs}\" formula", 'description' => "@x{$bs}{$bs}\"{$bs}", 'barcode' => "-{$bs}{$bs}\""],   // formula-like + even + odd trailing
        ];
        foreach ($risky as $n => $attributes) {
            $this->product($attributes + ['category_id' => $wear->id, 'tax_rate' => 12.5, 'stock_qty' => 3], $src);
            $this->product(['name' => "Plain after {$n}", 'sku' => "PLAIN-{$n}", 'description' => 'plain, "safe"'], $src);
        }
        $lehenga = $this->product(['name' => "Lehenga {$bs}\" set", 'sku' => 'BS-V', 'type' => 'variable', 'selling_price' => null, 'low_stock_threshold' => null], $src);
        foreach ([["24{$bs}\"", "BS-V-1{$bs}", "V{$bs}\"1", true], ["M{$bs}{$bs}", 'BS-V-2', null, false],
            ["2{$bs}{$bs}\"", "BS-V-3{$bs}{$bs}\"", "VB{$bs}{$bs}\"", false]] as [$size, $vsku, $vbarcode, $default]) {
            ProductVariant::create(['product_id' => $lehenga->id, 'store_id' => $src->id, 'sku' => $vsku, 'barcode' => $vbarcode,
                'attributes' => ['Size' => $size, 'Note' => "x{$bs}y"], 'price' => 2499, 'cost_price' => 1500, 'stock_qty' => 2, 'low_stock_threshold' => 1, 'is_default' => $default]);
        }
        $this->product(['name' => 'Last product', 'sku' => 'LAST'], $src);
        $total = Product::where('store_id', $src->id)->count();

        $csv = $this->export([], $src)->assertOk()->streamedContent();
        $dst = $this->sibling('bs-target');
        $this->post("/store/{$dst->slug}/products/import", ['file' => UploadedFile::fake()->createWithContent('export.csv', $csv)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Import complete: {$total} created, 0 skipped, 1 issues")
            ->assertSessionHas('importErrors', fn ($errors) => count($errors) === 1 && str_contains($errors[0], 'BS-8') && str_contains($errors[0], 'stock_qty'));

        $formula = fn (?string $v) => $v !== null && $v !== '' && in_array($v[0], ProductCsvExport::FORMULA_START, true) ? "'" . $v : $v; // D-P6-4
        foreach (Product::where('store_id', $src->id)->with('category', 'variants')->orderBy('id')->get() as $a) {
            $b = Product::where('store_id', $dst->id)->where('sku', $a->sku)->with('category', 'variants')->sole();
            $this->assertSame([$formula($a->name), $formula($a->barcode), $formula($a->description)], [$b->name, $b->barcode, $b->description], "{$a->sku} text");
            $this->assertSame([$a->type, (string) $a->cost_price, (string) $a->tax_rate, $a->status, $a->category?->name],
                [$b->type, (string) $b->cost_price, (string) $b->tax_rate, $b->status, $b->category?->name], "{$a->sku} fields");
            if ($a->type === 'simple') {
                // existing importer rule: negative stock is imported as 0 with a warning
                $this->assertSame([(string) $a->selling_price, max(0, (int) $a->stock_qty), $a->low_stock_threshold],
                    [(string) $b->selling_price, (int) $b->stock_qty, $b->low_stock_threshold], "{$a->sku} numbers");
            }
            $variants = fn (Product $p) => $p->variants->sortBy('id')->map(fn ($v) => [$v->sku, $v->barcode, $v->getAttribute('attributes'), (string) $v->price,
                (string) $v->cost_price, (int) $v->stock_qty, $v->low_stock_threshold, (bool) $v->is_default])->values()->all();
            $this->assertSame($variants($a), $variants($b), "{$a->sku} variants");
        }
        $this->assertSame($total, Product::where('store_id', $dst->id)->count(), 'no product lost, none extra');
    }
}
