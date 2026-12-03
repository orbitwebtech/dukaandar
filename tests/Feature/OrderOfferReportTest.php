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
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 8: report revenue with offers (ReportController::netLineRevenueSql()). A line's revenue is its line_total
 * - item offers and special prices are already inside it - less its share of the order-level discounts: the coupon / manual
 * discount_amount AND the order-discount offer (orders.offer_discount_amount), shared by line_total. So the margin report's
 * revenue adds up to the orders' totals (the cash P&L), and a reward given free shows as a negative margin on the reward
 * product's line while the order's margin is right.
 * SQLite stores whole decimals as integers and would integer-divide (as OrderCostSnapshotTest notes), so every order here has
 * a subtotal or discount that is not a whole number of rupees.
 * Order R (confirmed): Kurta 20 %, ₹300 off from ₹3,000, the Belt free from ₹999 - Kurta A × 2 (958.40), Saree × 2 (3,998), the
 * Belt (0.00), a Red Lehenga (2,499): subtotal 7,455.40, ₹300 order offer, total 7,155.40; each line × 7,155.40 / 7,455.40.
 * Order S (delivered): Kurta A × 1 (479.20), a Dupatta (249.50), ₹27.50 off (manual): subtotal 728.70, total 701.20; each
 * line × 701.20 / 728.70. Costs (the saved snapshots): ₹40.25 a unit, the Red Lehenga ₹150.25.
 */
class OrderOfferReportTest extends TestCase
{
    use StockLedgerFixtures;

    private Product $a;
    private Product $sareeP;
    private Product $dupatta;
    private Product $belt;
    private Product $lehenga;
    private ProductVariant $lehRed;
    private Category $kurtaCat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $cat = fn (string $name) => Category::create(['store_id' => $this->store->id, 'name' => $name]);
        $this->kurtaCat = $cat('Kurta');
        $p = fn (string $name, $price, ?Category $c, array $over = []) => $this->product($over + ['name' => $name, 'sku' => strtoupper(str_replace(' ', '', $name)),
            'selling_price' => $price, 'category_id' => $c?->id, 'stock_qty' => 100]);
        $this->a = $p('Kurta A', 599, $this->kurtaCat);
        $this->sareeP = $p('Saree One', 1999, $cat('Saree'));
        $this->dupatta = $p('Dupatta One', 249.50, $cat('Dupatta'));
        $this->belt = $p('Belt', 99.50, null);
        $this->lehenga = $p('Lehenga', null, $cat('Lehenga'), ['type' => 'variable']);
        $this->lehRed = $this->variant($this->lehenga, 'LEH-RED', ['Color' => 'Red'], 100);
        $this->lehRed->update(['price' => 2499]);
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

        return $offer;
    }

    private function item(Product $p, int $qty, ?ProductVariant $v = null, array $over = []): array
    {
        return $over + ['product_id' => $p->id, 'variant_id' => $v?->id, 'qty' => $qty, 'unit_price' => (float) ($v?->price ?? $p->selling_price)];
    }

    /** An order created through the order form, with its preview's fingerprint. */
    private function created(array $items, array $over = []): Order
    {
        $fingerprint = app(OrderOfferPricing::class)->price($this->store, $items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null, [],
            now())['fingerprint'];
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($items, $over + ['offers_fingerprint' => $fingerprint]))->assertSessionHasNoErrors();

        return Order::where('id', '>', $before)->sole();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function allTime(): string
    {
        return 'period=custom&from=2000-01-01&to=2100-12-31';
    }

    /** Orders R and S (see the class doc), plus a draft and a cancelled order with offers that no report counts. */
    private function ordersRandS(): array
    {
        $this->offer(['name' => 'Kurta 20%', 'type' => 'percent_off', 'applies_to' => 'categories', 'discount_value' => 20], [['category_id' => $this->kurtaCat->id]]);
        $this->offer(['name' => '300 off', 'type' => 'amount_off'], [], [['min_order_value' => 3000, 'discount_value' => 300]]);
        $this->offer(['name' => 'Free belt', 'type' => 'order_reward'], [], [['min_order_value' => 999, 'reward_product_id' => $this->belt->id,
            'reward_price' => 0, 'reward_qty' => 1]]);
        $rLines = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->item($this->belt, 1, null, ['reward' => true]),
            $this->item($this->lehenga, 1, $this->lehRed)];
        $r = $this->created($rLines, ['status' => 'confirmed']);
        $s = $this->created([$this->item($this->a, 1), $this->item($this->dupatta, 1)], ['status' => 'delivered', 'discount_type' => 'flat',
            'discount_value' => 27.50]);
        $this->created($rLines, ['status' => 'draft']);
        $this->created($rLines, ['status' => 'cancelled']);

        return [$r, $s];
    }

    // ================================================================== the margin report, the cash P&L, the sales report, the CSV

    public function test_report_revenue_takes_off_the_order_discount_offer_like_any_order_discount(): void
    {
        [$r, $s] = $this->ordersRandS();
        $this->assertSame(['7455.40', '0.00', '300.00', '7155.40'], [$r->subtotal, $r->discount_amount, $r->offer_discount_amount, $r->total]);
        $this->assertSame(['728.70', '27.50', '0.00', '701.20'], [$s->subtotal, $s->discount_amount, $s->offer_discount_amount, $s->total]);

        $report = $this->props($this->get($this->s() . '/reports/profit-loss?' . $this->allTime())->assertOk());
        $margin = $report['margin'];
        // revenue = the orders' totals: 7,155.40 + 701.20 = 7,856.60 (it was 8,156.60 before - the ₹300 offer not taken off)
        $this->assertEquals(7856.60, $margin['totals']['revenue']);
        $this->assertEquals(7856.60, $report['profit']['totals']['revenue'], 'the cash P&L (orders.total) agrees');
        // costs: R 80.50 + 80.50 + 40.25 (the free Belt) + 150.25; S 40.25 + 40.25 = 432.00; margin 7,424.60 = 94.5 %
        $this->assertEquals(432.00, $margin['totals']['cogs']);
        $this->assertEquals(7424.60, $margin['totals']['gross_margin']);
        $this->assertEquals(94.5, $margin['totals']['margin_pct']);
        $this->assertSame(0, $margin['totals']['missing_cost_count']);
        $this->assertEqualsWithDelta(7856.60, collect($margin['daily'])->sum('revenue'), 0.0001);

        // by product (by margin): Saree 3,998 × 7,155.40 / 7,455.40 = 3,837.12; Lehenga 2,499 × ... = 2,398.44; Kurta A 958.40 × ... +
        // 479.20 × 701.20 / 728.70 = 919.83 + 461.12 = 1,380.95; Dupatta 249.50 × 701.20 / 728.70 = 240.08; the Belt: no revenue,
        // its cost - a negative margin on the reward line
        $rows = array_map(fn (array $p) => [$p['name'], $p['qty'], $p['revenue'], $p['cost'], $p['margin'], $p['margin_pct']], $margin['top_products']);
        $this->assertEquals([
            ['Saree One', 2, 3837.12, 80.50, 3756.62, 97.9],
            ['Lehenga', 1, 2398.44, 150.25, 2248.19, 93.7],
            ['Kurta A', 3, 1380.95, 120.75, 1260.20, 91.3],
            ['Dupatta One', 1, 240.08, 40.25, 199.83, 83.2],
            ['Belt', 1, 0, 40.25, -40.25, 0],
        ], $rows);
        $byCategory = collect($margin['by_category'])->keyBy('name');
        $this->assertEquals([0, 40.25, -40.25], [$byCategory['Uncategorised']['revenue'], $byCategory['Uncategorised']['cost'], $byCategory['Uncategorised']['margin']]);
        $this->assertEquals(1380.95, $byCategory['Kurta']['revenue']);

        // the sales report's top products and categories use the same revenue
        $sales = $this->props($this->get($this->s() . '/reports/sales?' . $this->allTime())->assertOk());
        $top = collect($sales['topProducts'])->keyBy('name');
        $this->assertEqualsWithDelta(3837.1233, (float) $top['Saree One']['revenue'], 0.0001);
        $this->assertEqualsWithDelta(2398.4420, (float) $top['Lehenga']['revenue'], 0.0001);
        $this->assertEqualsWithDelta(1380.9504, (float) $top['Kurta A']['revenue'], 0.0001);
        $this->assertEqualsWithDelta(240.0843, (float) $top['Dupatta One']['revenue'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $top['Belt']['revenue'], 0.0001);
        $this->assertEqualsWithDelta(7856.60, collect($sales['salesByCategory'])->sum(fn ($c) => (float) $c['revenue']), 0.0001);
        $this->assertEqualsWithDelta(1380.9504, (float) collect($sales['salesByCategory'])->firstWhere('name', 'Kurta')['revenue'], 0.0001);

        // the margin CSV, one row per line: R's lines × 0.95976..., S's × 0.96226...
        $csv = $this->get($this->s() . '/reports/export/margin?' . $this->allTime())->assertOk()->streamedContent();
        foreach ([
            '"Kurta A",KURTAA,Kurta,2,919.83,80.50,839.33,91.2',
            '"Saree One",SAREEONE,Saree,2,3837.12,80.50,3756.62,97.9',
            'Belt,BELT,Uncategorised,1,0.00,40.25,-40.25,0',
            'Lehenga,LEHENGA,Lehenga,1,2398.44,150.25,2248.19,93.7',
            '"Kurta A",KURTAA,Kurta,1,461.12,40.25,420.87,91.3',
            '"Dupatta One",DUPATTAONE,Dupatta,1,240.08,40.25,199.83,83.2',
        ] as $row) {
            $this->assertStringContainsString($row . "\n", $csv);
        }
        $this->assertSame(7, substr_count($csv, "\n"), 'a header and the six lines of R and S (the draft and the cancelled order are left out)');
    }

    public function test_an_order_without_offers_is_reported_exactly_as_before(): void
    {
        // no offers: a Red Lehenga (2,499) and a Dupatta (249.50) less ₹27.50 - subtotal 2,748.50, total 2,721.00
        $order = $this->created([$this->item($this->lehenga, 1, $this->lehRed), $this->item($this->dupatta, 1)],
            ['status' => 'confirmed', 'discount_type' => 'flat', 'discount_value' => 27.50]);
        $this->assertSame(['2748.50', '27.50', '0.00', '2721.00'], [$order->subtotal, $order->discount_amount, $order->offer_discount_amount, $order->total]);

        // the expression as it was before offers (a8156e7), on the same rows
        $before = (float) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.id', $order->id)
            ->sum(DB::raw('order_items.line_total * (CASE WHEN orders.subtotal > 0 THEN (orders.subtotal - COALESCE(orders.discount_amount, 0)) / orders.subtotal ELSE 1 END)'));
        $this->assertEqualsWithDelta(2721.00, $before, 0.0001);

        $margin = $this->props($this->get($this->s() . '/reports/profit-loss?' . $this->allTime())->assertOk())['margin'];
        $this->assertEquals(round($before, 2), $margin['totals']['revenue']);
        $this->assertEqualsWithDelta($before, collect($margin['daily'])->sum('revenue'), 0.000001, 'the same figure, to the last digit');
        $this->assertEquals(190.50, $margin['totals']['cogs']);
    }
}
