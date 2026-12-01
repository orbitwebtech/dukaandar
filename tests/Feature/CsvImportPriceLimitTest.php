<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Support\ProductPriceLimits as Limits;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Product price limits (follow-up of Orders L3), CSV import:
 *  - a simple product's selling_price over ₹10,00,000 (the highest price an order can take) imports the product as
 *    Draft without selling_price, with a warning - the same outcome as an unreadable selling_price (T6);
 *  - a variant_price over ₹10,00,000 skips that variant only, with a warning (the existing variant rule); when every
 *    variant is skipped the product is skipped, as before;
 *  - cost_price and variant_cost keep their column limit (₹9,99,99,999.99); valid prices import exactly as before.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class CsvImportPriceLimitTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const S = '/store/store-a';
    private const HEADER = ['type', 'name', 'sku', 'cost_price', 'selling_price', 'stock_qty', 'status', 'variant_attributes', 'variant_cost',
        'variant_price', 'variant_stock'];

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $org = Organization::create(['name' => 'Org', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->actingAs($owner);
    }

    // ------------------------------------------------------------------ helpers

    private function csv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, self::HEADER, ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($h, array_map(fn ($col) => $row[$col] ?? '', self::HEADER), ',', '"', '\\');
        }
        rewind($h);
        $text = stream_get_contents($h);
        fclose($h);
        return $text;
    }

    private function import(array $rows): TestResponse
    {
        return $this->post(self::S . '/products/import', ['file' => UploadedFile::fake()->createWithContent('products.csv', $this->csv($rows))])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function simple(string $sku, array $over = []): array
    {
        return $over + ['type' => 'simple', 'name' => "Item {$sku}", 'sku' => $sku, 'selling_price' => '100', 'stock_qty' => '5', 'status' => 'active'];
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

    // ------------------------------------------------------------------ simple products

    public function test_a_simple_selling_price_up_to_ten_lakh_imports_as_before(): void
    {
        $cases = ['10,00,000' => '1000000.00', '1000000' => '1000000.00', '1,000,000.00' => '1000000.00', '9,99,999.99' => '999999.99',
            '1000000.004' => '1000000.00']; // rounded to 2 decimals first, then checked (as the column maximum always was)
        $rows = [];
        foreach (array_keys($cases) as $i => $raw) {
            $rows[] = $this->simple("OK{$i}", ['selling_price' => (string) $raw]);
        }
        $this->import($rows);

        foreach (array_values($cases) as $i => $saved) {
            $raw = (string) array_keys($cases)[$i];
            $this->assertSame([$saved, 'active'], [$this->product("OK{$i}")->selling_price, $this->product("OK{$i}")->status], $raw);
        }
        $this->assertSame([], $this->issues());
        $this->assertSame('Import complete: 5 created, 0 skipped', session('success'));
    }

    public function test_a_simple_selling_price_over_ten_lakh_imports_the_product_as_draft_without_it(): void
    {
        $cases = ['10,00,000.01', '1000000.01', '12,00,000', '1,00,00,000', '99,999,999.99',
            '100000000']; // over the column maximum too: the same limit warning
        $rows = [];
        $expected = [];
        foreach ($cases as $i => $raw) {
            $rows[] = $this->simple("BIG{$i}", ['selling_price' => $raw, 'cost_price' => '50,00,000']);
            $expected[] = Limits::csvSellingWarning('Row ' . ($i + 2) . " (SKU BIG{$i})", $raw);
        }
        $this->import($rows);

        foreach ($cases as $i => $raw) {
            $p = $this->product("BIG{$i}");
            $this->assertNotNull($p, "{$raw}: still imported");
            $this->assertSame([null, 'draft', 5, '5000000.00'], [$p->selling_price, $p->status, (int) $p->stock_qty, $p->cost_price], "{$raw}: Draft without selling_price; the rest as in the file");
        }
        $this->assertSame($expected, $this->issues());
        $this->assertSame('Row 2 (SKU BIG0): selling_price "10,00,000.01" is more than ₹10,00,000 (the highest price an order can take) — imported as Draft without selling_price. Enter a selling price of at most ₹10,00,000 and make the product Active before selling it.',
            $this->issues()[0], 'the exact warning');
        $this->assertSame('Import complete: 6 created, 0 skipped, 6 issues', session('success'));
    }

    public function test_an_unreadable_selling_price_keeps_its_own_warning(): void
    {
        $this->import([$this->simple('BAD', ['selling_price' => 'abc'])]);
        $this->assertSame([null, 'draft'], [$this->product('BAD')->selling_price, $this->product('BAD')->status]);
        $this->assertSame(['Row 2 (SKU BAD): selling_price "abc" is not a valid amount (e.g. 1499.50 or 1,499.50) — imported as Draft without selling_price. Enter the selling price and make the product Active before selling it.'],
            $this->issues());
    }

    // ------------------------------------------------------------------ variable products

    public function test_a_variant_price_over_ten_lakh_skips_only_that_variant(): void
    {
        $this->import([
            $this->variant('VAR', 'Size:L', ['variant_price' => '15,00,000', 'status' => 'active']),
            $this->variant('VAR', 'Size:M', ['variant_price' => '10,00,000']),
            $this->variant('VAR', 'Size:S', ['variant_price' => '100000000']), // over the column maximum too
        ]);

        $p = $this->product('VAR');
        $this->assertSame('active', $p->status, 'the product keeps its status');
        $this->assertSame([['Size' => 'M'], '1000000.00'], [$p->variants()->sole()->attributes, $p->variants()->sole()->price]);
        $this->assertSame([
            Limits::csvVariantWarning('Row 2 (SKU VAR)', '15,00,000'),
            Limits::csvVariantWarning('Row 4 (SKU VAR)', '100000000'),
        ], $this->issues());
        $this->assertSame('Row 2 (SKU VAR): variant_price "15,00,000" is more than ₹10,00,000 (the highest price an order can take) — variant skipped.', $this->issues()[0]);
        $this->assertSame('Import complete: 1 created, 0 skipped, 2 issues', session('success'));
    }

    public function test_when_every_variant_is_over_the_limit_the_product_is_skipped(): void
    {
        $this->import([
            $this->variant('ALL', 'Size:L', ['variant_price' => '15,00,000']),
            $this->variant('ALL', 'Size:M', ['variant_price' => '10,00,000.01']),
            $this->simple('NEXT'),
        ]);

        $this->assertNull($this->product('ALL'));
        $this->assertSame(0, ProductVariant::count());
        $this->assertSame('active', $this->product('NEXT')->status, 'the rest of the file imports');
        $this->assertSame([
            Limits::csvVariantWarning('Row 2 (SKU ALL)', '15,00,000'),
            Limits::csvVariantWarning('Row 3 (SKU ALL)', '10,00,000.01'),
            'Rows 2, 3 (SKU ALL): no valid variant rows — product skipped.',
        ], $this->issues());
        $this->assertSame('Import complete: 1 created, 1 skipped, 3 issues', session('success'));
    }

    // ------------------------------------------------------------------ costs

    public function test_costs_keep_their_column_limit(): void
    {
        $this->import([
            $this->simple('COST', ['cost_price' => '50,00,000']),
            $this->variant('VCOST', 'Size:M', ['cost_price' => '9,99,99,999.99', 'variant_cost' => '50,00,000']),
        ]);

        $this->assertSame(['5000000.00', 'active'], [$this->product('COST')->cost_price, $this->product('COST')->status]);
        $this->assertSame('99999999.99', $this->product('VCOST')->cost_price);
        $this->assertSame('5000000.00', $this->product('VCOST')->variants()->sole()->cost_price);
        $this->assertSame([], $this->issues());
    }
}
