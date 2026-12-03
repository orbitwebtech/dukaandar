<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\OrderOfferPricing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 8 (Q15): how an order's offers are shown.
 *  - The order page (OrderController::show()): each line's offer label (OrderOffer::lineLabel()) and the order's offers
 *    (order.order_offers) - never their terms, tier or special price, never a cost.
 *  - The invoice (resources/views/invoices/pdf.blade.php, also behind the public link): the label under the product, the line's
 *    discount = its manual discount + its offer discount, an "Offer: <name>" row after Subtotal, "You saved ₹X with offers" -
 *    and an order without offers renders exactly as before (compared with the template as it was at a8156e7, embedded below)
 *    with no offer query.
 * Scenario D: Buy 2 Get 1 on Kurtas, ₹50 off each Dupatta, ₹300 off from ₹3,000, a Blue Lehenga (₹2,999) for ₹1,999 from
 * ₹1,500. Kurta A × 2, Kurta C × 1, Dupatta × 2, a Saree, the Blue Lehenga as a reward: Kurta C free (399), Dupatta 499 less
 * 100 = 399, order value 1,198 + 0 + 399 + 1,999 = 3,596 -> 300 off, the Lehenga 1,000 off. Subtotal 1,198 + 0 + 399 + 1,999 +
 * 1,999 = 5,595; total 5,295; the offers saved 399 + 100 + 300 + 1,000 = 1,799.
 */
class OrderOfferDisplayTest extends TestCase
{
    use StockLedgerFixtures;

    private Category $kurtaCat;
    private Product $a;
    private Product $c;
    private Product $sareeP;
    private Product $dupatta;
    private Product $lehenga;
    private ProductVariant $lehBlue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->kurtaCat = Category::create(['store_id' => $this->store->id, 'name' => 'Kurta']);
        $p = fn (string $name, $price, array $over = []) => $this->product($over + ['name' => $name, 'sku' => strtoupper(str_replace(' ', '', $name)),
            'selling_price' => $price, 'stock_qty' => 100]);
        $this->a = $p('Kurta A', 599, ['category_id' => $this->kurtaCat->id]);
        $this->c = $p('Kurta C', 399, ['category_id' => $this->kurtaCat->id]);
        $this->sareeP = $p('Saree One', 1999);
        $this->dupatta = $p('Dupatta One', 249.50);
        $this->lehenga = $p('Lehenga', null, ['type' => 'variable']);
        $this->lehBlue = $this->variant($this->lehenga, 'LEH-BLUE', ['Color' => 'Blue'], 100);
        $this->lehBlue->update(['price' => 2999]);
        $this->store->setSetting('shop_name', 'Ledger Store');
        $this->store->setSetting('address', '12 MG Road');
        $this->store->setSetting('gst_number', '24ABCDE1234F1Z5');
    }

    // ------------------------------------------------------------------ helpers

    private function offer(array $attrs, array $targets = [], array $tiers = []): Offer
    {
        $offer = Offer::create($attrs + ['store_id' => $this->store->id, 'applies_to' => 'order', 'active' => true, 'priority' => 0]);
        foreach ($targets as $t) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target'] + $t);
        }
        foreach ($tiers as $i => $t) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i] + $t);
        }

        return $offer->fresh();
    }

    private function item(Product $p, int $qty, ?ProductVariant $v = null, array $over = []): array
    {
        return $over + ['product_id' => $p->id, 'variant_id' => $v?->id, 'qty' => $qty, 'unit_price' => (float) ($v?->price ?? $p->selling_price)];
    }

    /** An order created through the order form (with its preview's fingerprint), delivered. */
    private function created(array $items, array $over = []): Order
    {
        $fingerprint = app(OrderOfferPricing::class)->price($this->store, $items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null, [],
            now())['fingerprint'];
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($items, $over + ['offers_fingerprint' => $fingerprint]))->assertSessionHasNoErrors();

        return Order::where('id', '>', $before)->sole();
    }

    /** Scenario D (see the class doc): its offers and its order. */
    private function scenarioD(): Order
    {
        $this->offer(['name' => 'B2G1', 'type' => 'buy_x_get_y', 'applies_to' => 'categories', 'buy_qty' => 2, 'get_qty' => 1, 'get_applies_to' => 'same',
            'get_discount_percent' => 100], [['category_id' => $this->kurtaCat->id]]);
        $this->offer(['name' => 'Dupatta deal', 'type' => 'amount_off', 'applies_to' => 'products', 'discount_value' => 50], [['product_id' => $this->dupatta->id]]);
        $this->offer(['name' => '300 off', 'type' => 'amount_off'], [], [['min_order_value' => 3000, 'discount_value' => 300]]);
        $this->offer(['name' => 'Blue for 1999', 'type' => 'order_reward'], [], [['min_order_value' => 1500, 'reward_product_id' => $this->lehenga->id,
            'reward_variant_id' => $this->lehBlue->id, 'reward_price' => 1999, 'reward_qty' => 1]]);

        return $this->created([$this->item($this->a, 2), $this->item($this->c, 1), $this->item($this->dupatta, 2), $this->item($this->sareeP, 1),
            $this->item($this->lehenga, 1, $this->lehBlue, ['reward' => true])]);
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    /** The view data an invoice is rendered with - loaded as OrderController::invoicePdf() loads it. */
    private function invoiceData(Order $order): array
    {
        return ['order' => Order::with('customer', 'items.product', 'items.variant')->findOrFail($order->id),
            'settings' => collect($this->store->fresh()->settings)->pluck('value', 'key')];
    }

    /** The SQL statements $run executes. */
    private function statementsOf(callable $run): array
    {
        $statements = [];
        $recording = true;
        DB::listen(function (QueryExecuted $q) use (&$statements, &$recording) {
            if ($recording) {
                $statements[] = $q->sql;
            }
        });
        try {
            $run();
        } finally {
            $recording = false;
        }

        return $statements;
    }

    /** [#, product cell text, qty, price, discount, total] of each line of a rendered invoice. */
    private function invoiceLines(string $html): array
    {
        preg_match('/<tbody>(.*?)<\/tbody>/s', $html, $body);
        preg_match_all('/<tr>(.*?)<\/tr>/s', $body[1], $rows);

        return array_map(function (string $row) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);

            return array_map(fn (string $cell) => trim(preg_replace('/\s+/', ' ', strip_tags($cell))), $cells[1]);
        }, $rows[1]);
    }

    // ================================================================== the order page

    public function test_the_order_page_shows_each_lines_offer_and_the_orders_offers_without_their_terms_or_costs(): void
    {
        $order = $this->scenarioD();
        $this->assertSame(['5595.00', '300.00', '5295.00'], [$order->subtotal, $order->offer_discount_amount, $order->total]);

        $props = $this->props($this->get($this->s() . "/orders/{$order->id}")->assertOk());
        $items = $props['order']['items'];
        // Kurta A: bought for B2G1 (its name); Kurta C: the free unit; Dupatta: the amount off; the Saree: none; the reward line
        $this->assertSame(['B2G1', 'B2G1: 1 free', 'Dupatta deal', null, 'Blue for 1999: 1 at ₹1,999'], array_column($items, 'offer_label'));
        $this->assertSame([['0.00', '0.00', 0, false], ['0.00', '399.00', 1, false], ['0.00', '100.00', 0, false], ['0.00', '0.00', 0, false],
            ['0.00', '1000.00', 1, true]], array_map(fn (array $i) => [$i['line_discount_amount'], $i['offer_discount_amount'], $i['offer_units'], $i['is_reward']], $items));
        // the order's offers: name, kind and saving - never their terms, tier or special price
        $offers = $props['order']['order_offers'];
        $this->assertSame([['B2G1', 'item', 'buy_x_get_y', '399.00'], ['Dupatta deal', 'item', 'amount_off', '100.00'], ['300 off', 'order', 'amount_off', '300.00'],
            ['Blue for 1999', 'reward', 'order_reward', '1000.00']], array_map(fn (array $o) => [$o['name'], $o['kind'], $o['type'], $o['discount_amount']], $offers));
        $this->assertSame(['id', 'order_id', 'offer_id', 'kind', 'position', 'name', 'type', 'discount_amount', 'created_at', 'updated_at'], array_keys($offers[0]));
        $json = json_encode($props);
        foreach (['"terms"', '"tier_min"', '"special_price"', 'cost_price', 'unit_cost'] as $never) {
            $this->assertStringNotContainsString($never, $json, "{$never} never reaches the page");
        }

        // an order without offers: no label, no offers
        $plain = $this->created([$this->item($this->sareeP, 1)]);
        $props = $this->props($this->get($this->s() . "/orders/{$plain->id}")->assertOk());
        $this->assertSame([null], array_column($props['order']['items'], 'offer_label'));
        $this->assertSame([], $props['order']['order_offers']);
    }

    // ================================================================== the invoice

    public function test_the_invoice_shows_the_offer_labels_the_offer_row_and_what_the_offers_saved(): void
    {
        $order = $this->scenarioD();
        $html = view('invoices.pdf', $this->invoiceData($order))->render();

        // each line: product (with its label), qty, price, discount (manual + offer), total
        $this->assertSame([
            ['1', 'Kurta A (SKU: KURTAA) B2G1', '2', '₹599.00', '-', '₹1,198.00'],
            ['2', 'Kurta C (SKU: KURTAC) B2G1: 1 free', '1', '₹399.00', '-₹399.00', '₹0.00'],
            ['3', 'Dupatta One (SKU: DUPATTAONE) Dupatta deal', '2', '₹249.50', '-₹100.00', '₹399.00'],
            ['4', 'Saree One (SKU: SAREEONE)', '1', '₹1,999.00', '-', '₹1,999.00'],
            ['5', 'Lehenga (SKU: LEHENGA) Color: Blue (SKU: LEH-BLUE) Blue for 1999: 1 at ₹1,999', '1', '₹2,999.00', '-₹1,000.00', '₹1,999.00'],
        ], $this->invoiceLines($html));
        // the labels are the small green text under the product
        $this->assertStringContainsString('<br><small style="color: #047857;">B2G1: 1 free</small>', $html);
        // the discount cells add up: Σ qty × price 7,094 less Σ discounts 1,499 = the subtotal 5,595
        $gross = $discounts = 0;
        foreach ($this->invoiceLines($html) as $line) {
            $gross += (int) $line[2] * (float) str_replace(['₹', ','], '', $line[3]);
            $discounts += $line[4] === '-' ? 0 : (float) str_replace(['-₹', ','], '', $line[4]);
        }
        $this->assertEqualsWithDelta(7094.0, $gross, 0.001);
        $this->assertEqualsWithDelta(1499.0, $discounts, 0.001);
        $this->assertEqualsWithDelta(5595.0, $gross - $discounts, 0.001);

        // totals: Subtotal, then the order-discount offer, then the total; no Discount row (no coupon / manual discount)
        preg_match('/<table class="totals">(.*?)<\/table>/s', $html, $totals);
        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', $totals[1], $rows);
        $this->assertSame([['Subtotal', '₹5,595.00'], ['Offer: 300 off', '-₹300.00'], ['Total', '₹5,295.00'], ['Payment', 'cash']], array_map(function (string $row) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);

            return array_map(fn (string $cell) => trim(preg_replace('/\s+/', ' ', strip_tags($cell))), $cells[1]);
        }, $rows[1]));
        // after the totals: what the offers saved in all
        $this->assertStringContainsString("</table>\n    <div style=\"text-align: right; font-size: 13px; color: #047857;\">You saved ₹1,799.00 with offers</div>", $html);
        $this->assertSame(1, substr_count($html, 'with offers'));
    }

    public function test_an_order_without_offers_renders_its_invoice_exactly_as_before_and_reads_no_offer(): void
    {
        $g18 = $this->product(['name' => 'GST 18', 'sku' => 'G18', 'tax_rate' => 18, 'selling_price' => 1000, 'stock_qty' => 100]);
        $exclusive = $this->created([
            $this->item($g18, 2, null, ['line_discount_type' => 'flat', 'line_discount_value' => 150]),
            $this->item($this->sareeP, 1, null, ['line_discount_type' => 'percent', 'line_discount_value' => 12.5]),
            $this->item($this->lehenga, 1, $this->lehBlue),
        ], ['discount_type' => 'flat', 'discount_value' => 100, 'shipping_cost' => 50]);
        $this->store->setSetting('prices_include_tax', '1');
        $inclusive = $this->created([$this->item($g18, 1)], ['status' => 'confirmed']);
        $this->store->setSetting('invoice_footer', 'Visit again!');

        foreach (['prices exclude tax, discounts, shipping, a variant' => $exclusive, 'prices include tax' => $inclusive] as $label => $order) {
            $data = $this->invoiceData($order);
            $statements = $this->statementsOf(function () use ($data, &$now) {
                $now = view('invoices.pdf', $data)->render();
            });
            $before = Blade::render(self::INVOICE_TEMPLATE_A8156E7, $data, true);
            $this->assertSame($before, $now, "{$label}: byte for byte the invoice it was before offers");
            $this->assertSame([], $statements, "{$label}: no query (no order_offers read)");
            $this->assertStringNotContainsString('Offer', $now);
            $this->assertStringNotContainsString('You saved', $now);
        }
        // the figures OrderGstAfterDiscountTest reads stay where they were
        $html = view('invoices.pdf', $this->invoiceData($exclusive))->render();
        foreach (['-₹150.00', '-₹249.88', '-₹100.00', '+₹50.00'] as $figure) {
            $this->assertStringContainsString($figure, $html);
        }

        // the PDF route reads no offer row for such an order either
        $statements = $this->statementsOf(fn () => $this->get($this->s() . "/orders/{$exclusive->id}/invoice-pdf")->assertOk());
        $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => str_contains($sql, '"order_offers"'))));
    }

    public function test_the_public_invoice_link_renders_the_same_invoice_as_the_order_page_link(): void
    {
        $order = $this->scenarioD();
        $captured = [];
        View::composer('invoices.pdf', function ($view) use (&$captured) {
            $captured[] = $view->getData();
        });

        $statements = $this->statementsOf(fn () => $this->get($this->s() . "/orders/{$order->id}/invoice-pdf")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf'));
        // the invoice reads the order's offer rows once (it has offer data)
        $this->assertCount(1, array_filter($statements, fn (string $sql) => str_starts_with($sql, 'select * from "order_offers"')));
        $this->get(URL::signedRoute('public.invoice', ['order' => $order->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertCount(2, $captured);

        $html = array_map(fn (array $data) => view('invoices.pdf', $data)->render(), $captured);
        $this->assertSame($html[0], $html[1], 'the public link: the same invoice');
        foreach (['B2G1: 1 free', 'Dupatta deal', 'Blue for 1999: 1 at ₹1,999', 'Offer: 300 off', 'You saved ₹1,799.00 with offers'] as $text) {
            $this->assertStringContainsString($text, $html[1]);
        }
    }

    /** resources/views/invoices/pdf.blade.php as it was at a8156e7 (before offers), byte for byte. */
    private const INVOICE_TEMPLATE_A8156E7 = <<<'ORIGINAL_INVOICE_TEMPLATE'
@php $primaryColor = \App\Support\ThemePalette::normalize($settings['primary_color'] ?? null); @endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Invoice {{ $order->order_number }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 14px; color: #333; margin: 0; padding: 40px; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 40px; border-bottom: 3px solid {{ $primaryColor }}; padding-bottom: 20px; }
        .header-left { display: flex; align-items: flex-start; gap: 16px; }
        .shop-logo { max-height: 70px; max-width: 120px; object-fit: contain; }
        .shop-name { font-size: 24px; font-weight: bold; color: {{ $primaryColor }}; }
        .shop-info { font-size: 12px; color: #666; margin-top: 4px; }
        .invoice-title { font-size: 28px; font-weight: bold; color: {{ $primaryColor }}; text-align: right; }
        .invoice-meta { text-align: right; font-size: 12px; color: #666; margin-top: 4px; }
        .customer-section { margin-bottom: 30px; }
        .section-title { font-size: 12px; font-weight: bold; color: #999; text-transform: uppercase; margin-bottom: 8px; }
        .customer-name { font-size: 16px; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
        th { background: #f8f9fa; padding: 10px 12px; text-align: left; font-size: 12px; text-transform: uppercase; color: #666; border-bottom: 2px solid #e9ecef; }
        td { padding: 10px 12px; border-bottom: 1px solid #f0f0f0; }
        .totals { width: 300px; margin-left: auto; }
        .totals td { padding: 6px 12px; }
        .totals .total-row { font-size: 18px; font-weight: bold; border-top: 2px solid #333; }
        .footer { margin-top: 40px; padding-top: 20px; border-top: 1px solid #eee; text-align: center; font-size: 12px; color: #999; }
        .text-right { text-align: right; }
    </style>
</head>
<body>
    @php
        $logoData = null;
        if (!empty($settings['logo'])) {
            $logoPath = storage_path('app/public/' . ltrim(str_replace('/storage/', '', $settings['logo']), '/'));
            if (is_file($logoPath)) {
                $mime = function_exists('mime_content_type') ? mime_content_type($logoPath) : 'image/png';
                $logoData = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($logoPath));
            }
        }
    @endphp

    <div class="header">
        <div class="header-left">
            @if($logoData)
                <img src="{{ $logoData }}" alt="Logo" class="shop-logo">
            @endif
            <div>
                <div class="shop-name">{{ $settings['shop_name'] ?? 'Shop' }}</div>
                <div class="shop-info">
                    @if($settings['address'] ?? false){{ $settings['address'] }}<br>@endif
                    @if($settings['city'] ?? false){{ $settings['city'] }}<br>@endif
                    @if($settings['whatsapp_number'] ?? false)WhatsApp: {{ $settings['whatsapp_number'] }}<br>@endif
                    @if($settings['gst_number'] ?? false)GST: {{ $settings['gst_number'] }}@endif
                </div>
            </div>
        </div>
        <div>
            <div class="invoice-title">INVOICE</div>
            <div class="invoice-meta">
                #{{ $order->order_number }}<br>
                Date: {{ $order->order_date->format('d M Y') }}
            </div>
        </div>
    </div>

    <div class="customer-section">
        <div class="section-title">Bill To</div>
        <div class="customer-name">{{ $order->customer->name }}</div>
        <div style="color: #666;">{{ $order->customer->whatsapp }}</div>
        @if($order->customer->city)<div style="color: #666;">{{ $order->customer->city }}</div>@endif
    </div>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Product</th>
                <th class="text-right">Qty</th>
                <th class="text-right">Price</th>
                <th class="text-right">Discount</th>
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $i => $item)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>
                    {{ $item->product->name }}
                    @if($item->product->sku)
                        <small style="color: #999;">(SKU: {{ $item->product->sku }})</small>
                    @endif
                    @if($item->variant)
                        <br><small style="color: #999;">{{ collect($item->variant->attributes)->map(fn($v, $k) => "$k: $v")->implode(', ') }}@if($item->variant->sku) (SKU: {{ $item->variant->sku }})@endif</small>
                    @endif
                </td>
                <td class="text-right">{{ $item->qty }}</td>
                <td class="text-right">₹{{ number_format($item->unit_price, 2) }}</td>
                <td class="text-right">
                    @if($item->line_discount_amount > 0)
                        -₹{{ number_format($item->line_discount_amount, 2) }}
                    @else
                        -
                    @endif
                </td>
                <td class="text-right">₹{{ number_format($item->line_total, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td>Subtotal</td>
            <td class="text-right">₹{{ number_format($order->subtotal, 2) }}</td>
        </tr>
        @if($order->discount_amount > 0)
        <tr>
            <td>Discount</td>
            <td class="text-right">-₹{{ number_format($order->discount_amount, 2) }}</td>
        </tr>
        @endif
        @if($order->tax_total > 0)
        <tr>
            <td>GST {{ $order->prices_include_tax ? '(included)' : '' }}</td>
            <td class="text-right">{{ $order->prices_include_tax ? '' : '+' }}₹{{ number_format($order->tax_total, 2) }}</td>
        </tr>
        @endif
        @if($order->shipping_cost > 0)
        <tr>
            <td>Shipping</td>
            <td class="text-right">+₹{{ number_format($order->shipping_cost, 2) }}</td>
        </tr>
        @endif
        <tr class="total-row">
            <td>Total</td>
            <td class="text-right">₹{{ number_format($order->total, 2) }}</td>
        </tr>
        <tr>
            <td>Payment</td>
            <td class="text-right" style="text-transform: uppercase;">{{ $order->payment_method }}</td>
        </tr>
    </table>

    <div class="footer">
        {{ $settings['invoice_footer'] ?? 'Thank you for shopping with us!' }}
    </div>
</body>
</html>

ORIGINAL_INVOICE_TEMPLATE;
}
