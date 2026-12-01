<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders N1: the order form's totals preview equals what the server saves, to the paisa.
 *
 * tests/fixtures/order_totals_parity.json is SHARED with tests/js/orderTotals.test.mjs. For each case this test builds the
 * order's history through the app (create / edit, with GST rates and the store's "prices include tax" setting changing in
 * between), checks that the edit (or create) page sends exactly the case's "page" data - the tax mode the form previews
 * with, the saved lines with their saved GST rates, the products' current rates - and that saving the case's form rows
 * stores exactly its "expected" totals. The JS test feeds the same "page" data and form rows to
 * resources/js/lib/orderTotals.js and expects the same totals, so the preview and the saved order can only drift apart if
 * one of the two tests fails. The server's tax logic itself (store / update / M2) is not changed by N1.
 */
class OrderEditTotalsTest extends TestCase
{
    use StockLedgerFixtures;

    private const FIXTURE = __DIR__ . '/../fixtures/order_totals_parity.json';

    /** sku => [product id, variant id or null] */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->buildCatalog(self::fixture());
    }

    public static function fixture(): array
    {
        return json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function parityCases(): array
    {
        $cases = [];
        foreach (self::fixture()['cases'] as $case) {
            $cases[$case['name']] = [$case['name']];
        }

        return $cases;
    }

    // ------------------------------------------------------------------------------------------------ the shared cases

    #[DataProvider('parityCases')]
    public function test_the_page_data_and_the_saved_totals_match_the_shared_fixture(string $name): void
    {
        $case = collect(self::fixture()['cases'])->firstWhere('name', $name);
        $order = $this->runSteps($case['steps']);
        $before = $order ? $this->saved($order) : null;

        if ($case['final'] === 'create') {
            $this->assertSame($case['page'], $this->pageData($this->props('/orders/create'), false), 'the create page data');
            $order = $this->createFrom($case['form']);
        } else {
            $this->assertSame($case['page'], $this->pageData($this->props("/orders/{$order->id}/edit"), true), 'the edit page data');
            $this->put("{$this->s()}/orders/{$order->id}", $this->payload($case['form'], 'saved again'))->assertSessionHasNoErrors()->assertRedirect();
        }

        $expected = $case['expected'];
        $expected['line_rates'] = array_map('floatval', $expected['line_rates']); // JSON writes 18.0 as 18
        $this->assertSame($expected, $this->saved($order), 'the saved line rates and totals');
        if (!empty($case['unchanged'])) {
            $this->assertSame($before, $this->saved($order), 'an edit without changes keeps the saved totals');
        }
    }

    // ------------------------------------------------------------------------------------------------ the edit page itself

    public function test_the_edit_page_sends_the_orders_saved_tax_mode_and_its_lines_in_id_order(): void
    {
        $this->store->setSetting('prices_include_tax', '0');
        $order = $this->createFrom($this->form([['SHIRT', 2], ['CAP', 1], ['SAREE-RED', 1]]));
        $this->store->setSetting('prices_include_tax', '1');

        $edit = $this->props("/orders/{$order->id}/edit");
        $this->assertFalse($edit['settings']['prices_include_tax'], 'saved exclusive: the edit form previews exclusive');
        $ids = array_column($edit['order']['items'], 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'lines in id order, the order update() matches them in');
        $this->assertCount(3, $ids);

        // a new order's form still gets the store's CURRENT setting
        $this->assertTrue($this->props('/orders/create')['settings']['prices_include_tax']);

        // and the other way round: saved inclusive, store now exclusive
        $incl = $this->createFrom($this->form([['CAP', 1]]));
        $this->store->setSetting('prices_include_tax', '0');
        $this->assertTrue($this->props("/orders/{$incl->id}/edit")['settings']['prices_include_tax']);
        $this->assertFalse($this->props('/orders/create')['settings']['prices_include_tax']);
    }

    public function test_php_rounds_exactly_like_the_shared_fixture(): void
    {
        // resources/js/lib/orderTotals.js round2() ports PHP 8.4's round(); if PHP's rounding ever changes, this fails
        foreach (self::fixture()['round2'] as [$value, $expected]) {
            $this->assertSame((float) $expected, round((float) $value, 2), "round({$value}, 2)");
        }
    }

    // ------------------------------------------------------------------------------------------------ helpers

    private function buildCatalog(array $fixture): void
    {
        $existing = ['SHIRT' => $this->shirt, 'CAP' => $this->cap, 'SAREE' => $this->saree];
        foreach ($fixture['catalog'] as $sku => $item) {
            $product = $existing[$sku] ?? $this->product(['name' => ucfirst(strtolower($sku)), 'sku' => $sku]);
            if (isset($item['variants'])) {
                $product->update(['type' => 'variable', 'selling_price' => null, 'stock_qty' => 0]);
                foreach ($item['variants'] as $variantSku => $price) {
                    $variant = ProductVariant::where('sku', $variantSku)->first() ?? $this->variant($product, $variantSku, ['Option' => $variantSku]);
                    $variant->update(['price' => $price, 'stock_qty' => 100000]);
                    $this->ids[$variantSku] = [$product->id, $variant->id];
                }
            } else {
                $product->update(['selling_price' => $item['price'], 'stock_qty' => 100000]);
            }
            $this->ids[$sku] = [$product->id, null];
        }
        foreach ($fixture['coupons'] as $code => $coupon) {
            Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $coupon['type'],
                'discount_value' => $coupon['value'], 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        }
    }

    /** A form for helper tests: [[sku, qty], ...] at each catalog price, no discounts. */
    private function form(array $lines): array
    {
        $price = fn (string $sku) => (string) ($this->ids[$sku][1] ? ProductVariant::find($this->ids[$sku][1])->price : Product::find($this->ids[$sku][0])->selling_price);

        return ['rows' => array_map(fn ($l) => ['sku' => $l[0], 'qty' => $l[1], 'unit_price' => $price($l[0]), 'line_discount_type' => 'flat', 'line_discount_value' => 0], $lines),
            'discount_type' => 'flat', 'discount_value' => 0, 'shipping_cost' => 0, 'coupon_code' => ''];
    }

    /** Each step: set GST rates and / or the store setting, then optionally create the order or save an edit of it. */
    private function runSteps(array $steps): ?Order
    {
        $order = null;
        foreach ($steps as $step) {
            foreach ($step['rates'] ?? [] as $sku => $rate) {
                Product::whereKey($this->ids[$sku][0])->update(['tax_rate' => $rate]);
            }
            if (array_key_exists('incl', $step)) {
                $this->store->setSetting('prices_include_tax', $step['incl'] ? '1' : '0');
            }
            if (isset($step['create'])) {
                $order = $this->createFrom($step['create']);
            }
            if (isset($step['edit'])) {
                $this->put("{$this->s()}/orders/{$order->id}", $this->payload($step['edit'], 'edited'))->assertSessionHasNoErrors();
            }
        }

        return $order;
    }

    private function createFrom(array $form): Order
    {
        if (!empty($form['coupon_code'])) {
            CouponIssuance::create(['coupon_id' => Coupon::where('code', $form['coupon_code'])->value('id'), 'customer_id' => $this->customer->id,
                'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        }
        $before = (int) Order::max('id');
        $this->post("{$this->s()}/orders", $this->payload($form, 'created'))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    /** What Form.jsx handleSubmit sends for these form rows (cleanOrderLine) and order fields. */
    private function payload(array $form, string $notes): array
    {
        $lines = array_map(function (array $row) {
            [$productId, $variantId] = $this->ids[$row['sku']];
            $discount = (float) $row['line_discount_value'];

            return ['product_id' => $productId, 'variant_id' => $variantId, 'qty' => ((int) $row['qty']) ?: 1, 'unit_price' => (float) $row['unit_price'],
                'line_discount_type' => $discount > 0 ? $row['line_discount_type'] : null, 'line_discount_value' => $discount ?: 0];
        }, $form['rows']);
        $discount = (float) $form['discount_value'];

        return $this->orderPayload($lines, [
            'status' => 'confirmed', 'notes' => $notes,
            'discount_type' => $discount > 0 ? $form['discount_type'] : null, 'discount_value' => $discount ?: 0,
            'shipping_cost' => ((float) $form['shipping_cost']) ?: 0, 'coupon_code' => $form['coupon_code'] ?: null,
        ]);
    }

    /** The page props exactly as the browser receives them (JSON). */
    private function props(string $path): array
    {
        return json_decode(json_encode($this->get($this->s() . $path)->assertOk()->viewData('page')['props']), true);
    }

    /** The part of the page the form's totals preview reads, by SKU (ids differ between the PHP and JS tests). */
    private function pageData(array $props, bool $edit): array
    {
        $productSku = $variantSku = [];
        foreach ($this->ids as $sku => [$productId, $variantId]) {
            $variantId ? $variantSku[$variantId] = $sku : $productSku[$productId] = $sku;
        }
        $rates = [];
        foreach ($props['products'] as $product) {
            if (isset($productSku[$product['id']])) {
                $rates[$productSku[$product['id']]] = $product['tax_rate'];
            }
        }
        ksort($rates);

        return [
            'prices_include_tax' => $props['settings']['prices_include_tax'],
            'items' => array_map(fn ($i) => [
                'sku' => $i['variant_id'] ? $variantSku[$i['variant_id']] : $productSku[$i['product_id']],
                'qty' => $i['qty'], 'unit_price' => $i['unit_price'], 'line_discount_type' => $i['line_discount_type'],
                'line_discount_value' => $i['line_discount_value'], 'tax_rate' => $i['tax_rate'],
            ], $edit ? $props['order']['items'] : []),
            'rates' => $rates,
        ];
    }

    private function saved(Order $order): array
    {
        $order = $order->fresh();

        return [
            'line_rates' => $order->items()->orderBy('id')->pluck('tax_rate')->map(fn ($rate) => (float) $rate)->all(),
            'subtotal' => (string) $order->subtotal,
            'tax_total' => (string) $order->tax_total,
            'discount_amount' => (string) $order->discount_amount,
            'total' => (string) $order->total,
        ];
    }
}
