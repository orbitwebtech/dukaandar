<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use App\Models\Store;
use App\Support\BusinessTime;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers P6: the Offer Report's orders page per offer (/reports/offers/{offerId}, 25 a page, newest first, the period kept) and
 * its CSV (/reports/offers/export). Same counted orders as the report: Confirmed / Delivered, not deleted, order date in the period.
 */
class OfferReportOrdersTest extends TestCase
{
    use StockLedgerFixtures;

    private const NOVEMBER = 'period=custom&from=2026-11-01&to=2026-11-30';

    private int $orderNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    /** What the page receives: $value through JSON, as the props are (a whole 300.0 arrives as 300). */
    private function viaJson($value)
    {
        return json_decode(json_encode($value), true);
    }

    private function offer(string $name, string $type = 'percent_off', array $over = [], ?Store $store = null): Offer
    {
        return Offer::create($over + ['store_id' => ($store ?? $this->store)->id, 'name' => $name, 'type' => $type, 'applies_to' => 'products',
            'discount_value' => 10, 'active' => true, 'priority' => 0]);
    }

    /** An order of the Shirt (qty x 500) with $offer's item discount on it; total = 500 x qty - discount. */
    private function order(Offer|int $offer, string $status, string $date, int $qty, float $discount, string $savedName = '', ?Store $store = null): Order
    {
        $store ??= $this->store;
        $total = round(500 * $qty - $discount, 2);
        $order = Order::create(['store_id' => $store->id, 'order_number' => 'ORD-' . str_pad((string) (++$this->orderNo), 4, '0', STR_PAD_LEFT),
            'customer_id' => $this->customer->id, 'sales_user_id' => $this->owner->id, 'order_date' => $date, 'subtotal' => $total,
            'discount_amount' => 0, 'tax_total' => 0, 'shipping_cost' => 0, 'total' => $total, 'payment_method' => 'cash', 'payment_status' => 'paid',
            'status' => $status]);
        $row = OrderOffer::create(['order_id' => $order->id, 'offer_id' => is_int($offer) ? $offer : $offer->id, 'kind' => 'item', 'position' => 0,
            'name' => $savedName ?: $offer->name, 'type' => 'percent_off', 'terms' => ['v' => 1], 'discount_amount' => $discount]);
        OrderItem::create(['order_id' => $order->id, 'store_id' => $store->id, 'product_id' => $this->shirt->id, 'qty' => $qty, 'unit_price' => 500,
            'line_discount_value' => 0, 'line_discount_amount' => 0, 'line_total' => $total, 'tax_rate' => 0, 'tax_amount' => 0,
            'order_offer_id' => $row->id, 'offer_discount_amount' => $discount, 'offer_units' => $qty]);

        return $order;
    }

    // ================================================================== the orders page

    public function test_the_orders_page_lists_the_offers_counted_orders_newest_first(): void
    {
        $offer = $this->offer('Shirt 10%');
        $a = $this->order($offer, 'confirmed', '2026-11-05', 2, 100);
        $b = $this->order($offer, 'delivered', '2026-11-20', 1, 50);
        $c = $this->order($offer, 'confirmed', '2026-11-20', 3, 150);
        $this->order($offer, 'draft', '2026-11-21', 1, 50);
        $this->order($offer, 'cancelled', '2026-11-21', 1, 50);
        $this->order($offer, 'confirmed', '2026-11-21', 1, 50)->delete();
        $this->order($offer, 'confirmed', '2026-12-01', 1, 50);
        $this->customer->delete(); // a deleted customer still shows by name

        $props = $this->props($this->get("{$this->s()}/reports/offers/{$offer->id}?" . self::NOVEMBER)->assertOk());

        $this->assertSame(['offer_id' => $offer->id, 'name' => 'Shirt 10%', 'type' => 'percent_off', 'status' => 'active'], $props['offer']);
        $this->assertSame($this->viaJson(['orders' => 3, 'discount' => 300.0, 'order_value' => 2700.0]), $props['totals']);
        $this->assertSame($this->viaJson([
            ['order_id' => $c->id, 'order_number' => $c->order_number, 'order_date' => '2026-11-20', 'customer' => 'Asha', 'status' => 'confirmed', 'discount' => 150.0, 'total' => 1350.0],
            ['order_id' => $b->id, 'order_number' => $b->order_number, 'order_date' => '2026-11-20', 'customer' => 'Asha', 'status' => 'delivered', 'discount' => 50.0, 'total' => 450.0],
            ['order_id' => $a->id, 'order_number' => $a->order_number, 'order_date' => '2026-11-05', 'customer' => 'Asha', 'status' => 'confirmed', 'discount' => 100.0, 'total' => 900.0],
        ]), $props['orders']['data']);
        $this->assertSame([1, 1, 25, 3, 1, 3, null, null], [$props['orders']['current_page'], $props['orders']['last_page'], $props['orders']['per_page'],
            $props['orders']['total'], $props['orders']['from'], $props['orders']['to'], $props['orders']['prev_page_url'], $props['orders']['next_page_url']]);
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-30'], $props['dateRange']);
    }

    public function test_25_orders_a_page_and_the_period_is_kept_from_page_to_page(): void
    {
        $offer = $this->offer('Shirt 10%');
        for ($day = 1; $day <= 30; $day++) {
            $this->order($offer, 'confirmed', sprintf('2026-11-%02d', $day), 1, 50);
        }

        $first = $this->props($this->get("{$this->s()}/reports/offers/{$offer->id}?" . self::NOVEMBER)->assertOk())['orders'];
        $this->assertCount(25, $first['data']);
        $this->assertSame(['2026-11-30', '2026-11-06'], [$first['data'][0]['order_date'], $first['data'][24]['order_date']]);
        $this->assertSame([1, 2, 30, 1, 25], [$first['current_page'], $first['last_page'], $first['total'], $first['from'], $first['to']]);
        $this->assertNull($first['prev_page_url']);
        foreach (['period=custom', 'from=2026-11-01', 'to=2026-11-30', 'page=2'] as $part) {
            $this->assertStringContainsString($part, $first['next_page_url']);
        }

        $second = $this->props($this->get("{$this->s()}/reports/offers/{$offer->id}?" . self::NOVEMBER . '&page=2')->assertOk())['orders'];
        $this->assertCount(5, $second['data']);
        $this->assertSame(['2026-11-05', '2026-11-01'], [$second['data'][0]['order_date'], $second['data'][4]['order_date']]);
        $this->assertSame([2, 26, 30], [$second['current_page'], $second['from'], $second['to']]);
        $this->assertNull($second['next_page_url']);
        $this->assertSame($this->viaJson(['orders' => 30, 'discount' => 1500.0, 'order_value' => 13500.0]), $this->props($this->get("{$this->s()}/reports/offers/{$offer->id}?" . self::NOVEMBER))['totals']);
        foreach (['period=custom', 'from=2026-11-01', 'to=2026-11-30', 'page=2'] as $part) {
            $this->assertStringContainsString($part, $first['last_page_url']);
        }
    }

    public function test_a_page_past_the_end_shows_no_orders_and_links_to_the_last_page(): void
    {
        // e.g. a bookmarked page 3, or orders cancelled since the page links were made: no orders on it, nothing to count from
        // or to, and a link to the last page that keeps the period (the page shows "past the end" and that link)
        $offer = $this->offer('Shirt 10%');
        foreach (['2026-11-05', '2026-11-06', '2026-11-07'] as $date) {
            $this->order($offer, 'confirmed', $date, 1, 50);
        }

        $page = $this->props($this->get("{$this->s()}/reports/offers/{$offer->id}?" . self::NOVEMBER . '&page=3')->assertOk())['orders'];
        $this->assertSame([[], 3, 1, 3, null, null], [$page['data'], $page['current_page'], $page['last_page'], $page['total'], $page['from'], $page['to']]);
        $this->assertNull($page['next_page_url']);
        foreach (['period=custom', 'from=2026-11-01', 'to=2026-11-30', 'page=1'] as $part) {
            $this->assertStringContainsString($part, $page['last_page_url']);
        }
    }

    public function test_a_deleted_offer_shows_under_its_last_saved_name_and_a_renamed_one_under_its_current_name(): void
    {
        $gone = $this->offer('Old sale');
        $this->order($gone, 'confirmed', '2026-11-02', 1, 50, 'Old sale');
        $this->order($gone, 'confirmed', '2026-11-03', 1, 50, 'Old sale renamed');
        $goneId = $gone->id;
        $gone->delete();
        $renamed = $this->offer('Diwali 10%');
        $this->order($renamed, 'confirmed', '2026-11-04', 1, 50, 'Navratri 10%');

        $deleted = $this->props($this->get("{$this->s()}/reports/offers/{$goneId}?" . self::NOVEMBER)->assertOk());
        $this->assertSame(['offer_id' => $goneId, 'name' => 'Old sale renamed', 'type' => 'percent_off', 'status' => 'deleted'], $deleted['offer']);
        $this->assertSame(2, $deleted['totals']['orders']);
        $this->assertSame('Diwali 10%', $this->props($this->get("{$this->s()}/reports/offers/{$renamed->id}?" . self::NOVEMBER))['offer']['name']);
    }

    public function test_an_offer_of_this_store_without_orders_in_the_period_shows_an_empty_page(): void
    {
        $offer = $this->offer('Quiet offer', 'amount_off', ['active' => false]);
        $this->order($offer, 'confirmed', '2026-10-15', 1, 50);

        $props = $this->props($this->get("{$this->s()}/reports/offers/{$offer->id}?" . self::NOVEMBER)->assertOk());
        $this->assertSame(['offer_id' => $offer->id, 'name' => 'Quiet offer', 'type' => 'amount_off', 'status' => 'inactive'], $props['offer']);
        $this->assertSame($this->viaJson(['orders' => 0, 'discount' => 0.0, 'order_value' => 0.0]), $props['totals']);
        $this->assertSame([], $props['orders']['data']);
    }

    public function test_an_unknown_or_another_stores_offer_is_not_found(): void
    {
        $other = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Other', 'slug' => 'other', 'status' => 'active']);
        $foreign = $this->offer('Theirs', 'percent_off', [], $other);
        $this->order($foreign, 'confirmed', '2026-11-05', 1, 50, '', $other);
        $foreignDeleted = $this->offer('Theirs gone', 'percent_off', [], $other);
        $this->order($foreignDeleted, 'confirmed', '2026-11-05', 1, 50, '', $other);
        $foreignDeletedId = $foreignDeleted->id;
        $foreignDeleted->delete();

        foreach ([$foreign->id, $foreignDeletedId, 999999] as $id) {
            $this->get("{$this->s()}/reports/offers/{$id}?" . self::NOVEMBER)->assertNotFound();
        }
        $this->get("{$this->s()}/reports/offers/abc")->assertNotFound();
    }

    // ================================================================== the CSV

    public function test_the_csv_has_one_row_per_offer_in_the_reports_order(): void
    {
        $big = $this->offer('Shirt 10%');
        $small = $this->offer('=HYPERLINK("x")', 'amount_off', ['active' => false]);
        $this->order($big, 'confirmed', '2026-11-05', 2, 100);
        $this->order($big, 'delivered', '2026-11-06', 1, 50);
        $this->order($small, 'confirmed', '2026-11-07', 1, 20.5);
        $gone = $this->offer('Gone');
        $this->order($gone, 'confirmed', '2026-11-08', 1, 10);
        $gone->delete();
        $this->order($big, 'draft', '2026-11-09', 1, 999);

        $response = $this->get("{$this->s()}/reports/offers/export?" . self::NOVEMBER)->assertOk();
        $this->assertStringContainsString('offers-' . BusinessTime::today() . '.csv', (string) $response->headers->get('content-disposition'));
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->streamedContent()))));

        $this->assertSame([
            ['Offer', 'Type', 'Status', 'Orders', 'Units discounted', 'Discount given', 'Order value', 'Avg discount per order'],
            ['Shirt 10%', 'Percentage discount', 'Active', '2', '3', '150.00', '1350.00', '75.00'],
            ["'=HYPERLINK(\"x\")", 'Fixed amount off', 'Inactive', '1', '1', '20.50', '479.50', '20.50'],
            ['Gone', 'Percentage discount', 'Deleted', '1', '1', '10.00', '490.00', '10.00'],
        ], $rows);
    }

    public function test_the_csv_of_an_empty_period_has_only_its_header(): void
    {
        $response = $this->get("{$this->s()}/reports/offers/export?" . self::NOVEMBER)->assertOk();
        $this->assertSame("Offer,Type,Status,Orders,\"Units discounted\",\"Discount given\",\"Order value\",\"Avg discount per order\"\n", $response->streamedContent());
    }
}
