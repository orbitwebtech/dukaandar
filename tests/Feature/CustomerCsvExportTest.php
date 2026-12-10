<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Support\ProductCsvExport;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M3: the customers CSV was written with no UTF-8 BOM (Excel showed Gujarati / Hindi names as
 * garbage) and no formula protection (a name like =HYPERLINK(...) became a live formula; "+919876543210" was read as a
 * number and shown as 9.19877E+11). It now reuses the Products export's rules (ProductCsvExport): the file starts with
 * the BOM, and a text cell (name, WhatsApp, city) starting with = + - @ tab or carriage return gets a leading
 * apostrophe, so the spreadsheet keeps it as text - every WhatsApp number therefore stays text. Number and date
 * columns are never changed. Cells are written as RFC 4180 (a quote is doubled), which spreadsheets read exactly.
 * Columns, order, file name, scope (active customers of this store) and permission are unchanged.
 */
class CustomerCsvExportTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private const HEADER = ['Name', 'WhatsApp', 'City', 'Birthdate', 'Anniversary', 'Type', 'Total Orders', 'Total Spent', 'Last Order', 'Added On'];

    /** X1 */
    public function test_the_file_starts_with_the_bom_and_keeps_its_header_name_and_type(): void
    {
        $this->setUpCustomerSection();
        $this->customer('Asha', '9876543210');

        $response = $this->get(self::A . '/customers-export')->assertOk();
        $csv = $response->streamedContent();

        $this->assertSame(ProductCsvExport::BOM, substr($csv, 0, 3), 'UTF-8 BOM first');
        $this->assertSame(1, substr_count($csv, ProductCsvExport::BOM), 'exactly one BOM');
        $this->assertSame(self::HEADER, $this->rows($csv)[0]);
        $this->assertStringContainsString('attachment; filename=customers-' . now()->toDateString() . '.csv', $response->headers->get('content-disposition'));
    }

    /** X2 */
    public function test_unicode_names_and_cities_are_written_exactly(): void
    {
        $this->setUpCustomerSection();
        $this->customer('ભાવના પટેલ', '9876543210', ['city' => 'અમદાવાદ']);
        $this->customer('राहुल शर्मा', '9833333333', ['city' => 'दिल्ली']);
        $this->customer('Zoë D’Souza', '9811111111', ['city' => 'Panaji']);

        $rows = $this->rows($this->get(self::A . '/customers-export')->streamedContent());
        $this->assertSame([['Zoë D’Souza', 'Panaji'], ['राहुल शर्मा', 'दिल्ली'], ['ભાવના પટેલ', 'અમદાવાદ']],
            array_map(fn ($r) => [$r[0], $r[2]], array_slice($rows, 1)), 'by name, as before; bytes unchanged');
    }

    /** X3 */
    public function test_text_cells_that_could_start_a_formula_are_kept_as_text(): void
    {
        $this->setUpCustomerSection();
        $cases = [
            ['=HYPERLINK("http://evil.example","Click")', "'=HYPERLINK(\"http://evil.example\",\"Click\")"],
            ['+Plus Name', "'+Plus Name"],
            ['-1+1', "'-1+1"],
            ['@SUM(A1:A9)', "'@SUM(A1:A9)"],
            ["\tTabbed", "'\tTabbed"],
            ['Normal Name', 'Normal Name'],
            ['Name = fine in the middle', 'Name = fine in the middle'],
        ];
        foreach ($cases as $i => [$name]) {
            $this->customer($name, '98765000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), ['city' => $i === 0 ? '=1+2' : 'Surat']);
        }

        $byName = $this->byName($this->get(self::A . '/customers-export')->streamedContent());
        foreach ($cases as [$name, $written]) {
            $this->assertArrayHasKey($written, $byName, json_encode($name));
        }
        $this->assertSame("'=1+2", $byName[$cases[0][1]][2], 'city protected too');
        $this->assertSame('Surat', $byName['Normal Name'][2]);
    }

    /** X4 */
    public function test_whatsapp_numbers_stay_text_and_numbers_and_dates_are_unchanged(): void
    {
        $this->setUpCustomerSection();
        $asha = $this->customer('Asha', '9876543210', ['birthdate' => '1990-05-17', 'anniversary' => '2015-11-02']);
        $this->placeOrder($asha, 2, 'delivered', ['order_date' => '2026-11-30']);
        $this->placeOrder($asha, 3, 'confirmed', ['order_date' => '2026-12-01']);
        Customer::create(['store_id' => $this->store->id, 'name' => 'Abroad', 'whatsapp' => '+447911123456']);

        $byName = $this->byName($this->get(self::A . '/customers-export')->streamedContent());
        $this->assertSame(["'+919876543210", '', '1990-05-17', '2015-11-02', 'regular', '2', '500.00', '2026-12-01', $asha->created_at->format('Y-m-d')],
            array_slice($byName['Asha'], 1));
        $this->assertSame("'+447911123456", $byName['Abroad'][1]);
        $this->assertSame(['new', '0', '0.00', ''], [$byName['Abroad'][5], $byName['Abroad'][6], $byName['Abroad'][7], $byName['Abroad'][8]]);
    }

    /** X5 */
    public function test_quotes_commas_and_backslashes_survive_exactly(): void
    {
        $this->setUpCustomerSection();
        foreach (['Patel, Asha', 'Ravi "Raju" Kumar', 'Back\\slash', 'Quote after backslash \\"x', 'Ends with backslash \\'] as $i => $name) {
            $this->customer($name, '98760000' . $i . '0');
        }

        $names = array_column(array_slice($this->rows($this->get(self::A . '/customers-export')->streamedContent()), 1), 0);
        sort($names);
        $expected = ['Back\\slash', 'Ends with backslash \\', 'Patel, Asha', 'Quote after backslash \\"x', 'Ravi "Raju" Kumar'];
        $this->assertSame($expected, $names, 'read back as a spreadsheet reads it (RFC 4180)');
    }

    /** X6 */
    public function test_scope_and_permission_are_unchanged(): void
    {
        $this->setUpCustomerSection();
        $this->customer('Active', '9876543210');
        $this->customer('Gone', '9833333333')->delete();
        $this->customer('Other Store', '9811111111', [], $this->otherStore);

        $this->assertSame(['Active'], array_keys($this->byName($this->get(self::A . '/customers-export')->streamedContent())));

        $this->actingAs($this->member('employee', ['customers.create'], 'no-read@test.local'));
        $this->get(self::A . '/customers-export')->assertForbidden();
        $this->actingAs($this->member('employee', ['customers.read'], 'read@test.local'));
        $this->get(self::A . '/customers-export')->assertOk();
    }

    // ------------------------------------------------------------------ helpers

    /** The CSV read as a spreadsheet reads it: BOM removed, RFC 4180 (no escape character). */
    private function rows(string $csv): array
    {
        $this->assertSame(ProductCsvExport::BOM, substr($csv, 0, 3));
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, substr($csv, 3));
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /** Data rows keyed by the written Name cell. */
    private function byName(string $csv): array
    {
        $rows = $this->rows($csv);
        $this->assertSame(self::HEADER, array_shift($rows));

        return collect($rows)->keyBy(0)->all();
    }
}
