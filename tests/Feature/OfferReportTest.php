<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Models\Store;
use App\Services\OrderOfferPricing;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers P6: the Offer Report (/reports/offers) - the summary, the discount breakdown and one row per offer.
 * Counted orders: this store's Confirmed / Delivered orders, not deleted, by order date in the period (the Sales report's rules).
 * Every rupee of discount is read from the ONE column that holds it: item / reward / order offers from order_offers (by kind),
 * coupon and manual order discounts from orders.discount_amount (split by coupon_code), manual line discounts from
 * order_items.line_discount_amount. Sales per offer = the full total of the orders that used it (R-2); the summary counts an
 * order once however many offers it used.
 *
 * The hand-made orders of November 2026 (no GST, so total = subtotal - order discounts):
 *  A confirmed 05-11: Kurta 2 x 1,000 less "Kurta 20%" 400 = 1,600 (2 units); Belt reward 99.50 free = 0 (1 unit); Saree 1,999.50
 *    less a manual line discount 100 = 1,899.50. Subtotal 3,499.50, "300 off" order offer 300: total 3,199.50.
 *  B delivered 30-11 (the period's last day): Kurti 5 x 800 less "Kurti Bulk" (saved as "Kurti Bulk old") 15 % = 600 -> 3,400
 *    (5 units, the 5+ tier); coupon SAVE10 340: total 3,060.
 *  C confirmed 10-11: Kurti 3 x 800 less "Kurti Bulk" 10 % = 240 -> 2,160 (3 units, the 3+ tier); Kurta 1,000 less "Kurta 20%" 200
 *    -> 800 (1 unit). Subtotal 2,960, manual order discount 60.25: total 2,899.75.
 *  D delivered 15-11: no offer. Shirt 2 x 500 less a manual line discount 50 = 950; coupon_code '' with a manual discount 10: 940.
 *  Never counted (each Kurta 2 x 1,000 less 7 manual and a "Kurta 20%" row of 999, less 5 manual = 989): a draft, a cancelled order, a deleted order, 01-12, 31-10, another store's.
 * Expected: 4 sales orders, 10,099.25; 3 with offers, 9,159.25 (75 %). Item offers 1,440, rewards 99.50, order offers 300, coupons
 * 340, manual order 70.25, manual line 150: 2,399.75 in all; offers 1,839.50, 613.17 per order with an offer.
 */
class OfferReportTest extends TestCase
{
    use StockLedgerFixtures;

    private const NOVEMBER = 'period=custom&from=2026-11-01&to=2026-11-30';

    private Offer $kurta20;
    private Offer $off300;
    private Offer $kurtiBulk;
    private int $freeBeltId;
    private Product $kurta;
    private Product $kurti;
    private Product $belt;
    private Product $sareeOne;
    private int $orderNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    /** What the page receives: $value through JSON, as the props are (a whole 300.0 arrives as 300). */
    private function viaJson($value)
    {
        return json_decode(json_encode($value), true);
    }

    private function offer(array $attrs, array $targets = [], array $tiers = [], ?Store $store = null): Offer
    {
        $offer = Offer::create($attrs + ['store_id' => ($store ?? $this->store)->id, 'applies_to' => 'order', 'active' => true, 'priority' => 0]);
        foreach ($targets as $t) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target'] + $t);
        }
        foreach ($tiers as $i => $t) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i] + $t);
        }

        return $offer;
    }

    /** A saved order as the order form writes it: $lines [product, qty, unit price, line discount, offer key, offer discount, units, reward]. */
    private function order(string $status, string $date, array $lines, array $offers, array $over = [], ?Store $store = null): Order
    {
        $store ??= $this->store;
        $names = $over['names'] ?? [];
        unset($over['names']);
        $subtotal = 0.0;
        foreach ($lines as $l) {
            $subtotal += $l[1] * $l[2] - ($l[3] ?? 0) - ($l[5] ?? 0);
        }
        $orderDiscount = (float) ($over['discount_amount'] ?? 0);
        $offerDiscount = (float) ($over['offer_discount_amount'] ?? 0);
        $order = Order::create($over + [
            'store_id' => $store->id, 'order_number' => 'RPT-' . (++$this->orderNo), 'customer_id' => $this->customer->id,
            'sales_user_id' => $this->owner->id, 'order_date' => $date, 'subtotal' => round($subtotal, 2), 'discount_amount' => 0,
            'tax_total' => 0, 'shipping_cost' => 0, 'total' => round($subtotal - $orderDiscount - $offerDiscount, 2),
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
        ]);
        $rows = [];
        foreach ($offers as $key => [$offer, $kind, $amount, $tierMin]) {
            $rows[$key] = OrderOffer::create(['order_id' => $order->id, 'offer_id' => is_int($offer) ? $offer : $offer->id, 'kind' => $kind,
                'position' => count($rows), 'name' => $names[$key] ?? (is_int($offer) ? 'Free belt' : $offer->name),
                'type' => is_int($offer) ? 'order_reward' : $offer->type, 'terms' => ['v' => 1], 'tier_min' => $tierMin, 'discount_amount' => $amount]);
        }
        foreach ($lines as $l) {
            [$product, $qty, $price] = $l;
            OrderItem::create(['order_id' => $order->id, 'store_id' => $store->id, 'product_id' => $product->id, 'qty' => $qty,
                'unit_price' => $price, 'line_discount_type' => ($l[3] ?? 0) > 0 ? 'flat' : null, 'line_discount_value' => $l[3] ?? 0,
                'line_discount_amount' => $l[3] ?? 0, 'line_total' => round($qty * $price - ($l[3] ?? 0) - ($l[5] ?? 0), 2), 'tax_rate' => 0,
                'tax_amount' => 0, 'order_offer_id' => isset($l[4]) ? $rows[$l[4]]->id : null, 'offer_discount_amount' => $l[5] ?? 0,
                'offer_units' => $l[6] ?? 0, 'is_reward' => $l[7] ?? false]);
        }

        return $order;
    }

    /** The class doc's November orders A-D and the orders no report counts. */
    private function november(): array
    {
        $cat = fn (string $name) => Category::create(['store_id' => $this->store->id, 'name' => $name]);
        $p = fn (string $name, $price) => $this->product(['name' => $name, 'sku' => strtoupper(str_replace(' ', '', $name)), 'selling_price' => $price]);
        $this->kurta = $p('Kurta', 1000);
        $this->kurti = $p('Kurti', 800);
        $this->belt = $p('Belt', 99.50);
        $this->sareeOne = $p('Saree One', 1999.50);
        $kurtaCat = $cat('Kurta');
        $kurtiCat = $cat('Kurti');

        $this->kurta20 = $this->offer(['name' => 'Kurta 20%', 'type' => 'percent_off', 'applies_to' => 'categories', 'discount_value' => 20],
            [['category_id' => $kurtaCat->id]]);
        $this->off300 = $this->offer(['name' => '300 off', 'type' => 'amount_off', 'active' => false], [], [['min_order_value' => 3000, 'discount_value' => 300]]);
        $belt = $this->offer(['name' => 'Free belt', 'type' => 'order_reward'], [], [['min_order_value' => 999, 'reward_product_id' => $this->belt->id,
            'reward_price' => 0, 'reward_qty' => 1]]);
        $this->freeBeltId = $belt->id;
        $this->kurtiBulk = $this->offer(['name' => 'Kurti Bulk', 'type' => 'percent_off', 'applies_to' => 'categories', 'discount_value' => null],
            [['category_id' => $kurtiCat->id]], [['min_order_value' => null, 'min_qty' => 3, 'discount_value' => 10], ['min_order_value' => null, 'min_qty' => 5, 'discount_value' => 15]]);

        $a = $this->order('confirmed', '2026-11-05', [
            [$this->kurta, 2, 1000, 0, 'k', 400, 2],
            [$this->belt, 1, 99.50, 0, 'b', 99.50, 1, true],
            [$this->sareeOne, 1, 1999.50, 100],
        ], ['k' => [$this->kurta20, 'item', 400, null], 'b' => [$this->freeBeltId, 'reward', 99.50, 999], 'o' => [$this->off300, 'order', 300, 3000]],
            ['offer_discount_amount' => 300]);
        $b = $this->order('delivered', '2026-11-30', [[$this->kurti, 5, 800, 0, 'q', 600, 5]],
            ['q' => [$this->kurtiBulk, 'item', 600, 5]],
            ['coupon_code' => 'SAVE10', 'discount_type' => 'percent', 'discount_value' => 10, 'discount_amount' => 340, 'names' => ['q' => 'Kurti Bulk old']]);
        $c = $this->order('confirmed', '2026-11-10', [[$this->kurti, 3, 800, 0, 'q', 240, 3], [$this->kurta, 1, 1000, 0, 'k', 200, 1]],
            ['q' => [$this->kurtiBulk, 'item', 240, 3], 'k' => [$this->kurta20, 'item', 200, null]],
            ['discount_type' => 'flat', 'discount_value' => 60.25, 'discount_amount' => 60.25, 'names' => ['q' => 'Kurti Bulk old']]);
        $d = $this->order('delivered', '2026-11-15', [[$this->shirt, 2, 500, 50]], [],
            ['coupon_code' => '', 'discount_type' => 'flat', 'discount_value' => 10, 'discount_amount' => 10]);

        // never counted: each Kurta 2 x 1,000 less a manual line discount of 7 and a "Kurta 20%" row of 999 = 994, less a manual 5
        $never = fn (string $status, string $date, ?Store $store = null) => $this->order($status, $date, [[$this->kurta, 2, 1000, 7, 'k', 999, 2]],
            ['k' => [$this->kurta20, 'item', 999, null]], ['discount_amount' => 5, 'discount_type' => 'flat', 'discount_value' => 5], $store);
        $never('draft', '2026-11-12');
        $never('cancelled', '2026-11-12');
        $never('confirmed', '2026-11-12')->delete();
        $never('confirmed', '2026-12-01');
        $never('delivered', '2026-10-31');
        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Other', 'slug' => 'other', 'status' => 'active']);
        $never('confirmed', '2026-11-12', $other);

        $belt->delete(); // a deleted offer keeps its row, under its saved name

        return [$a, $b, $c, $d];
    }

    private function report(string $query = self::NOVEMBER): array
    {
        return $this->props($this->get("{$this->s()}/reports/offers?{$query}")->assertOk());
    }

    // ================================================================== the summary and the breakdown

    public function test_the_summary_counts_each_order_once_and_matches_the_sales_report(): void
    {
        $this->november();
        $props = $this->report();

        $this->assertSame($this->viaJson(['salesOrders' => 4, 'salesTotal' => 10099.25, 'offerOrders' => 3, 'offerOrdersTotal' => 9159.25, 'offerShare' => 75.0,
            'offerDiscount' => 1839.5, 'avgOfferDiscount' => 613.17]), $props['summary']);
        $this->assertSame('custom', $props['period']);
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-30'], $props['dateRange']);

        // the Sales report counts exactly the same orders
        $sales = $this->props($this->get("{$this->s()}/reports/sales?" . self::NOVEMBER)->assertOk());
        $this->assertSame((float) $sales['stats']['totalRevenue'], (float) $props['summary']['salesTotal']);
        $this->assertSame($sales['stats']['totalOrders'], $props['summary']['salesOrders']);
    }

    public function test_the_discount_breakdown_reads_every_rupee_from_the_one_column_that_holds_it(): void
    {
        $this->november();
        $this->assertSame($this->viaJson([
            'item_offers' => 1440.0, 'rewards' => 99.5, 'order_offers' => 300.0, 'coupons' => 340.0, 'manual_order' => 70.25, 'manual_line' => 150.0,
            'total' => 2399.75,
        ]), $this->report()['breakdown']);
    }

    public function test_one_row_per_offer_biggest_discount_first(): void
    {
        $this->november();
        $rows = $this->report()['rows'];

        $this->assertSame($this->viaJson([
            ['offer_id' => $this->kurtiBulk->id, 'name' => 'Kurti Bulk', 'type' => 'percent_off', 'status' => 'active', 'orders' => 2, 'units' => 8,
                'discount' => 840.0, 'order_value' => 5959.75, 'avg_discount' => 420.0, 'tiers' => [['min_qty' => 3, 'orders' => 1], ['min_qty' => 5, 'orders' => 1]]],
            ['offer_id' => $this->kurta20->id, 'name' => 'Kurta 20%', 'type' => 'percent_off', 'status' => 'active', 'orders' => 2, 'units' => 3,
                'discount' => 600.0, 'order_value' => 6099.25, 'avg_discount' => 300.0, 'tiers' => []],
            ['offer_id' => $this->off300->id, 'name' => '300 off', 'type' => 'amount_off', 'status' => 'inactive', 'orders' => 1, 'units' => null,
                'discount' => 300.0, 'order_value' => 3199.5, 'avg_discount' => 300.0, 'tiers' => []],
            ['offer_id' => $this->freeBeltId, 'name' => 'Free belt', 'type' => 'order_reward', 'status' => 'deleted', 'orders' => 1, 'units' => 1,
                'discount' => 99.5, 'order_value' => 3199.5, 'avg_discount' => 99.5, 'tiers' => []],
        ]), $rows);
    }

    public function test_the_rows_never_carry_the_offers_settings(): void
    {
        $this->november();
        foreach ($this->report()['rows'] as $row) {
            $this->assertSame(['offer_id', 'name', 'type', 'status', 'orders', 'units', 'discount', 'order_value', 'avg_discount', 'tiers'], array_keys($row));
        }
    }

    public function test_the_offer_rows_add_up_to_the_offer_discounts_and_the_saved_line_and_order_amounts(): void
    {
        $this->november();
        $props = $this->report();
        $rows = collect($props['rows']);

        $this->assertSame(1839.5, round($rows->sum('discount'), 2));
        $this->assertSame($props['summary']['offerDiscount'], round($props['breakdown']['item_offers'] + $props['breakdown']['rewards'] + $props['breakdown']['order_offers'], 2));
        // the saved orders' own columns: the lines' offer amounts + the order offer amounts
        $counted = Order::whereIn('status', ['confirmed', 'delivered'])->where('store_id', $this->store->id)->whereBetween('order_date', ['2026-11-01 00:00:00', '2026-11-30 23:59:59']);
        $lines = (float) OrderItem::whereIn('order_id', (clone $counted)->select('id'))->sum('offer_discount_amount');
        $this->assertSame(1839.5, round($lines + (float) (clone $counted)->sum('offer_discount_amount'), 2));
    }

    public function test_orders_outside_the_counted_set_never_show(): void
    {
        $this->november();
        Order::whereIn('status', ['confirmed', 'delivered'])->where('store_id', $this->store->id)->whereBetween('order_date', ['2026-11-01 00:00:00', '2026-11-30 23:59:59'])
            ->each(fn (Order $o) => $o->delete());

        $props = $this->report();
        $this->assertSame($this->viaJson(['salesOrders' => 0, 'salesTotal' => 0.0, 'offerOrders' => 0, 'offerOrdersTotal' => 0.0, 'offerShare' => 0.0,
            'offerDiscount' => 0.0, 'avgOfferDiscount' => 0.0]), $props['summary']);
        $this->assertSame($this->viaJson(['item_offers' => 0.0, 'rewards' => 0.0, 'order_offers' => 0.0, 'coupons' => 0.0, 'manual_order' => 0.0, 'manual_line' => 0.0,
            'total' => 0.0]), $props['breakdown']);
        $this->assertSame([], $props['rows']);
    }

    public function test_an_empty_store_shows_an_empty_report_for_this_month(): void
    {
        $props = $this->props($this->get("{$this->s()}/reports/offers")->assertOk());
        $this->assertSame('this_month', $props['period']);
        $this->assertSame(0, $props['summary']['salesOrders']);
        $this->assertSame([], $props['rows']);
        $this->assertSame($this->viaJson(0.0), $props['breakdown']['total']);
    }

    public function test_the_period_is_the_shops_calendar(): void
    {
        $this->november();
        // 30 Nov 20:00 UTC is already 1 Dec 01:30 in the shop (IST): "today" is 1 Dec - the never-counted 01-12 order is
        // counted now, the 30-11 order B is not
        $this->travelTo(Carbon::parse('2026-11-30 20:00:00', 'UTC'));
        $today = $this->report('period=today');
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-01'], $today['dateRange']);
        $this->assertSame(1, $today['summary']['salesOrders']);
        $this->assertSame($this->viaJson(989.0), $today['summary']['salesTotal']); // 994 less the manual 5
        $this->assertSame($this->viaJson(999.0), $today['summary']['offerDiscount']);

        // "this month" in the shop is December; at 18:00 UTC it is still November there
        $this->assertSame(1, $this->report('period=this_month')['summary']['salesOrders']);
        $this->travelTo(Carbon::parse('2026-11-30 18:00:00', 'UTC'));
        $this->assertSame(4, $this->report('period=this_month')['summary']['salesOrders']);

        // a custom range's last day counts whole (order B is dated 30-11)
        $this->assertSame(1, $this->report('period=custom&from=2026-11-30&to=2026-11-30')['summary']['salesOrders']);
    }

    // ================================================================== orders saved through the real order form

    public function test_orders_saved_by_the_order_form_are_reported_from_their_saved_columns(): void
    {
        $kurtaCat = Category::create(['store_id' => $this->store->id, 'name' => 'Kurta']);
        $kurta = $this->product(['name' => 'Kurta A', 'sku' => 'KURTAA', 'selling_price' => 599, 'category_id' => $kurtaCat->id, 'stock_qty' => 100]);
        $saree = $this->product(['name' => 'Saree One', 'sku' => 'SAREEONE', 'selling_price' => 1999, 'stock_qty' => 100]);
        $belt = $this->product(['name' => 'Belt', 'sku' => 'BELT', 'selling_price' => 99.50, 'stock_qty' => 100]);
        $pct = $this->offer(['name' => 'Kurta 20%', 'type' => 'percent_off', 'applies_to' => 'categories', 'discount_value' => 20], [['category_id' => $kurtaCat->id]]);
        $off = $this->offer(['name' => '300 off', 'type' => 'amount_off'], [], [['min_order_value' => 3000, 'discount_value' => 300]]);
        $free = $this->offer(['name' => 'Free belt', 'type' => 'order_reward'], [], [['min_order_value' => 999, 'reward_product_id' => $belt->id,
            'reward_price' => 0, 'reward_qty' => 1]]);
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'PCT10', 'code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);

        $save = function (array $items, array $over) {
            $fingerprint = app(OrderOfferPricing::class)->price($this->store, $items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null, [], now())['fingerprint'];
            $before = (int) Order::max('id');
            $this->post($this->s() . '/orders', $this->orderPayload($items, $over + ['offers_fingerprint' => $fingerprint]))->assertSessionHasNoErrors();

            return Order::where('id', '>', $before)->sole();
        };
        $line = fn (Product $p, int $qty, array $over = []) => $over + ['product_id' => $p->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => (float) $p->selling_price];

        // R: Kurta A x 2 (20 %: 239.60 off), Saree x 2 with a manual line discount of 98.50, the free Belt; 300 off the order
        $r = $save([$line($kurta, 2), $line($saree, 2, ['line_discount_type' => 'flat', 'line_discount_value' => 98.50]), $line($belt, 1, ['reward' => true])],
            ['status' => 'confirmed']);
        // S: Kurta A x 1 (20 %: 119.80 off) with coupon PCT10 (10 % of 479.20 = 47.92)
        $s = $save([$line($kurta, 1)], ['status' => 'delivered', 'coupon_code' => 'PCT10', 'discount_type' => 'percent', 'discount_value' => 10]);
        // T: Saree x 1 with a manual order discount of 27.50 (no offer: 1,999 is under 3,000; no Kurta)
        $t = $save([$line($saree, 1)], ['status' => 'delivered', 'discount_type' => 'flat', 'discount_value' => 27.50]);

        $this->assertSame([239.60, 300.0, 99.50], array_map(fn ($id) => (float) OrderOffer::where('order_id', $r->id)->where('offer_id', $id)->value('discount_amount'), [$pct->id, $off->id, $free->id]));
        $this->assertSame('PCT10', $s->coupon_code);
        $this->assertSame(47.92, (float) $s->discount_amount);

        $props = $this->props($this->get("{$this->s()}/reports/offers?period=custom&from=2000-01-01&to=2100-12-31")->assertOk());
        $this->assertSame($this->viaJson(['item_offers' => 359.4, 'rewards' => 99.5, 'order_offers' => 300.0, 'coupons' => 47.92, 'manual_order' => 27.5,
            'manual_line' => 98.5, 'total' => 932.82]), $props['breakdown']);
        $totals = [(float) $r->total, (float) $s->total, (float) $t->total];
        $this->assertSame($this->viaJson(['salesOrders' => 3, 'salesTotal' => round(array_sum($totals), 2), 'offerOrders' => 2, 'offerOrdersTotal' => round($totals[0] + $totals[1], 2),
            'offerShare' => 66.67, 'offerDiscount' => 758.9, 'avgOfferDiscount' => 379.45]), $props['summary']);
        $this->assertSame($this->viaJson([[$pct->id, 2, 3, 359.4], [$off->id, 1, null, 300.0], [$free->id, 1, 1, 99.5]]),
            array_map(fn ($row) => [$row['offer_id'], $row['orders'], $row['units'], $row['discount']], $props['rows']));

        // the saved columns agree: every order's offer rows = its lines' offer amounts + its order offer amount
        foreach ([$r, $s, $t] as $order) {
            $this->assertSame(round((float) OrderOffer::where('order_id', $order->id)->sum('discount_amount'), 2),
                round((float) $order->items()->sum('offer_discount_amount') + (float) $order->offer_discount_amount, 2));
        }
    }

    // ================================================================== units discounted, and the orders' full totals

    public function test_units_discounted_follow_the_kind_of_offer(): void
    {
        // the order form saves offer_units only for Buy X Get Y (the units given at a discount) and reward lines (the units at
        // the special price); a percentage / fixed-amount item offer discounts every unit of its lines and saves offer_units 0
        $socks = $this->product(['name' => 'Socks', 'sku' => 'SOCKS', 'selling_price' => 120]);
        $shirt = $this->product(['name' => 'Tee', 'sku' => 'TEE', 'selling_price' => 300]);
        $belt = $this->product(['name' => 'Belt', 'sku' => 'BELT', 'selling_price' => 100]);
        $each = $this->offer(['name' => '50 off each sock', 'type' => 'amount_off', 'applies_to' => 'products', 'discount_value' => 50]);
        $b2g1 = $this->offer(['name' => 'Tee buy 2 get 1', 'type' => 'buy_x_get_y', 'applies_to' => 'products', 'buy_qty' => 2, 'get_qty' => 1,
            'get_applies_to' => 'same', 'get_discount_percent' => 100]);
        $reward = $this->offer(['name' => 'Belt at 1', 'type' => 'order_reward']);
        // Socks 4 x 120 less 50 each (offer_units 0 as saved) = 280; Tee 3 x 300, one free (offer_units 1) = 600; Belt 2 x 100,
        // one at the special price 1 (offer_units 1, 99 off) = 101
        $this->order('confirmed', '2026-11-20', [
            [$socks, 4, 120, 0, 'e', 200, 0],
            [$shirt, 3, 300, 0, 'g', 300, 1],
            [$belt, 2, 100, 0, 'r', 99, 1, true],
        ], ['e' => [$each, 'item', 200, null], 'g' => [$b2g1, 'item', 300, null], 'r' => [$reward, 'reward', 99, 1000]]);

        $units = array_column($this->report()['rows'], 'units', 'name');
        $this->assertSame(['Tee buy 2 get 1' => 1, '50 off each sock' => 4, 'Belt at 1' => 1], $units);
    }

    public function test_the_order_value_and_the_sales_total_are_the_orders_full_totals_gst_and_shipping_included(): void
    {
        // Kurta 2 x 1,000 less 20 % = 1,600, GST 5 % on top 80, shipping 50: total 1,730 - what the Sales report counts
        $kurta = $this->product(['name' => 'Kurta', 'sku' => 'KURTA', 'selling_price' => 1000, 'tax_rate' => 5]);
        $pct = $this->offer(['name' => 'Kurta 20%', 'type' => 'percent_off', 'applies_to' => 'products', 'discount_value' => 20]);
        $this->order('delivered', '2026-11-10', [[$kurta, 2, 1000, 0, 'k', 400, 2]], ['k' => [$pct, 'item', 400, null]],
            ['tax_total' => 80, 'shipping_cost' => 50, 'total' => 1730]);

        $props = $this->report();
        $this->assertSame($this->viaJson([1730.0, 1730.0, 1730.0]), [$props['summary']['salesTotal'], $props['summary']['offerOrdersTotal'], $props['rows'][0]['order_value']]);
        $sales = $this->props($this->get("{$this->s()}/reports/sales?" . self::NOVEMBER)->assertOk());
        $this->assertSame(1730.0, (float) $sales['stats']['totalRevenue']);
    }

    // ================================================================== the existing reports still open

    public function test_the_existing_reports_still_open_with_offer_data_present(): void
    {
        $this->november();
        foreach (['sales', 'sales-persons', 'profit-loss', 'inventory'] as $report) {
            $this->get("{$this->s()}/reports/{$report}?" . self::NOVEMBER)->assertOk();
        }
    }
}
