<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Support\OfferSnapshot;
use App\Support\OfferUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5 Quantity Tiers on orders: the order form's offers preview and the save apply the tier reached; the order_offers row
 * keeps the offer's terms as VERSION 2 (its tiers with their quantities) and the quantity reached (tier_min); every other
 * offer keeps version 1 exactly. An unchanged edit keeps the saved discounts; an edit that re-checks the offers picks the tier
 * again from the SAVED tier table with the new quantity (Q-T9). Labels: "Kurti Bulk: 15% off (5+ items)" / "Socks Bulk: ₹100
 * off each (6+ items)" on the order page and the invoice; the preview carries the "Add N more items" hints.
 * Runs on the isolated in-memory SQLite schema.
 */
class OrderOfferQuantityTierTest extends TestCase
{
    use StockLedgerFixtures;

    private Category $kurti;
    private Product $a;
    private Product $b;
    private Product $socks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->kurti = Category::create(['store_id' => $this->store->id, 'name' => 'Kurti']);
        $socksCat = Category::create(['store_id' => $this->store->id, 'name' => 'Socks']);
        $this->a = $this->product(['name' => 'Kurti A', 'sku' => 'KURTIA', 'selling_price' => 1000, 'category_id' => $this->kurti->id, 'stock_qty' => 100]);
        $this->b = $this->product(['name' => 'Kurti B', 'sku' => 'KURTIB', 'selling_price' => 800, 'category_id' => $this->kurti->id, 'stock_qty' => 100]);
        $this->socks = $this->product(['name' => 'Socks', 'sku' => 'SOCKS', 'selling_price' => 120, 'category_id' => $socksCat->id, 'stock_qty' => 100]);
    }

    // ------------------------------------------------------------------ helpers

    private function qtyOffer(string $name, string $type, int $categoryId, array $tiers): Offer
    {
        $offer = Offer::create(['store_id' => $this->store->id, 'name' => $name, 'type' => $type, 'applies_to' => 'categories',
            'discount_value' => null, 'active' => true, 'priority' => 0]);
        OfferItem::create(['offer_id' => $offer->id, 'role' => 'target', 'category_id' => $categoryId]);
        foreach ($tiers as $i => [$qty, $value]) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i, 'min_order_value' => null, 'min_qty' => $qty, 'discount_value' => $value]);
        }

        return $offer->fresh();
    }

    private function kurtiBulk(): Offer
    {
        return $this->qtyOffer('Kurti Bulk', 'percent_off', $this->kurti->id, [[3, 10], [5, 15]]);
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function body(array $items, string $status = 'confirmed'): array
    {
        return ['items' => array_map(fn ($l, $k) => $l + ['key' => "k{$k}"], $items, array_keys($items)), 'status' => $status];
    }

    private function preview(array $items): array
    {
        return $this->postJson("{$this->s()}/orders/offers-preview", $this->body($items))->assertOk()->json();
    }

    private function save(array $items): Order
    {
        return $this->createOrder($items, ['status' => 'confirmed', 'payment_status' => 'pending', 'offers_fingerprint' => $this->preview($items)['fingerprint']]);
    }

    private function edit(Order $order, array $items): TestResponse
    {
        $page = $this->props($this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk());
        $fingerprint = $this->postJson("{$this->s()}/orders/{$order->id}/offers-preview", $this->body($items))->assertOk()->json('fingerprint');

        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload($items, ['status' => 'confirmed', 'payment_status' => 'pending',
            'order_version' => $page['orderVersion'], 'offers_fingerprint' => $fingerprint]));
    }

    private function row(Order $order): OrderOffer
    {
        return OrderOffer::where('order_id', $order->id)->sole();
    }

    private function labels(Order $order): array
    {
        $items = $this->props($this->get("{$this->s()}/orders/{$order->id}")->assertOk())['order']['items'];

        return array_column($items, 'offer_label');
    }

    // ------------------------------------------------------------------ saving

    public function test_an_order_saves_the_tier_reached_its_terms_as_version_2_and_labels_its_lines(): void
    {
        $offer = $this->kurtiBulk();
        $order = $this->save([$this->line($this->a, 2), $this->line($this->b, 1)]);

        $row = $this->row($order);
        $this->assertSame([OrderOffer::KIND_ITEM, $offer->id, '3.00', '280.00'], [$row->kind, $row->offer_id, $row->tier_min, $row->discount_amount]);
        $this->assertSame(2, $row->terms['v']);
        $this->assertSame([[3, '10.00'], [5, '15.00']], array_map(fn ($t) => [$t['min_qty'], $t['discount_value']], $row->terms['tiers']));
        $this->assertSame([200.0, 80.0], DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->pluck('offer_discount_amount')->map(fn ($v) => (float) $v)->all());
        $this->assertSame(['2520.00', '2520.00'], [$order->fresh()->subtotal, $order->fresh()->total]);
        $this->assertSame(['Kurti Bulk: 10% off (3+ items)', 'Kurti Bulk: 10% off (3+ items)'], $this->labels($order));
    }

    public function test_the_invoice_shows_the_quantity_tier_label(): void
    {
        $this->kurtiBulk();
        $order = $this->save([$this->line($this->a, 2), $this->line($this->b, 3)]);

        $html = view('invoices.pdf', ['order' => Order::with('customer', 'items.product', 'items.variant')->findOrFail($order->id),
            'settings' => collect($this->store->fresh()->settings)->pluck('value', 'key')])->render();
        $this->assertSame(2, substr_count($html, 'Kurti Bulk: 15% off (5+ items)'));
    }

    public function test_a_fixed_amount_tier_is_labelled_per_unit(): void
    {
        $socksCat = $this->socks->category_id;
        $this->qtyOffer('Socks Bulk', 'amount_off', $socksCat, [[3, 50], [6, 100]]);
        $order = $this->save([$this->line($this->socks, 6)]);

        $this->assertSame(['6.00', '600.00'], [$this->row($order)->tier_min, $this->row($order)->discount_amount]);
        $this->assertSame(['Socks Bulk: ₹100 off each (6+ items)'], $this->labels($order));
    }

    public function test_every_other_offer_keeps_its_terms_as_version_1_exactly(): void
    {
        $offer = Offer::create(['store_id' => $this->store->id, 'name' => 'Kurti 10%', 'type' => 'percent_off', 'applies_to' => 'categories',
            'discount_value' => 10, 'active' => true, 'priority' => 0]);
        OfferItem::create(['offer_id' => $offer->id, 'role' => 'target', 'category_id' => $this->kurti->id]);
        $order = $this->save([$this->line($this->a, 1)]);

        $row = $this->row($order);
        $this->assertSame([1, [], null], [$row->terms['v'], $row->terms['tiers'], $row->tier_min]);
        $this->assertSame(['Kurti 10%'], $this->labels($order));
    }

    // ------------------------------------------------------------------ the preview

    public function test_the_preview_takes_the_tier_off_and_hints_at_the_next_one(): void
    {
        $offer = $this->kurtiBulk();

        $two = $this->preview([$this->line($this->a, 2)]);
        $this->assertSame([], $two['item_offers']);
        $this->assertSame(['Add 1 more item for 10% off ("Kurti Bulk").'], array_column($two['suggestions'], 'message'));

        $three = $this->preview([$this->line($this->a, 2), $this->line($this->b, 1)]);
        $this->assertSame([$offer->id, 280.0], [$three['item_offers'][0]['offer_id'], (float) $three['item_offers'][0]['discount']]);
        $this->assertSame([200.0, 80.0], [(float) $three['lines']['0']['discount'], (float) $three['lines']['1']['discount']]);
        $this->assertSame(['Add 2 more items for 15% off ("Kurti Bulk").'], array_column($three['suggestions'], 'message'));
    }

    // ------------------------------------------------------------------ editing

    public function test_an_unchanged_edit_keeps_the_saved_rows_as_they_are(): void
    {
        $this->kurtiBulk();
        $items = [$this->line($this->a, 2), $this->line($this->b, 3)];
        $order = $this->save($items);
        $before = DB::table('order_offers')->where('order_id', $order->id)->get()->map(fn ($r) => (array) $r)->all();

        $this->edit($order, $items)->assertSessionHasNoErrors();

        $this->assertSame($before, DB::table('order_offers')->where('order_id', $order->id)->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_a_recheck_picks_the_tier_again_from_the_saved_tier_table(): void
    {
        $offer = $this->kurtiBulk();
        $order = $this->save([$this->line($this->a, 2), $this->line($this->b, 3)]); // 5 units: 15 %
        $this->assertSame('5.00', $this->row($order)->tier_min);

        // the live offer changes its tiers afterwards; the order keeps its saved table
        OfferTier::where('offer_id', $offer->id)->delete();
        OfferTier::create(['offer_id' => $offer->id, 'position' => 0, 'min_order_value' => null, 'min_qty' => 3, 'discount_value' => 20]);
        OfferTier::create(['offer_id' => $offer->id, 'position' => 1, 'min_order_value' => null, 'min_qty' => 5, 'discount_value' => 25]);

        $this->edit($order, [$this->line($this->a, 2), $this->line($this->b, 2)])->assertSessionHasNoErrors(); // 4 units

        $row = $this->row($order);
        $this->assertSame(['3.00', '360.00', 2], [$row->tier_min, $row->discount_amount, $row->terms['v']], '10 % of 2000 + 1600, the saved 3+ tier');
        $this->assertSame([[3, '10.00'], [5, '15.00']], array_map(fn ($t) => [$t['min_qty'], $t['discount_value']], $row->terms['tiers']), 'the saved table');
        $this->assertSame(['Kurti Bulk: 10% off (3+ items)', 'Kurti Bulk: 10% off (3+ items)'], $this->labels($order));
    }

    // ------------------------------------------------------------------ saved terms, usage

    public function test_saved_terms_of_version_1_and_2_are_read_back_and_any_other_version_is_not(): void
    {
        $this->kurtiBulk();
        $order = $this->save([$this->line($this->a, 3)]);
        $terms = $this->row($order)->terms;

        $snapshot = OfferSnapshot::hydrate($this->store, $terms);
        $this->assertSame([[3, '10.00'], [5, '15.00']], $snapshot->tiers->map(fn ($t) => [$t->min_qty, $t->discount_value])->all());
        $v1 = $terms;
        $v1['v'] = 1;
        foreach ($v1['tiers'] as &$tier) {
            unset($tier['min_qty']);
        }
        unset($tier);
        $this->assertNotNull(OfferSnapshot::hydrate($this->store, $v1), 'version 1 still reads');
        $this->assertNull(OfferSnapshot::hydrate($this->store, ['v' => 3] + $terms), 'an unknown version does not');
    }

    public function test_an_order_with_a_quantity_tier_counts_as_a_use(): void
    {
        $offer = $this->kurtiBulk();
        $this->save([$this->line($this->a, 3)]);

        $this->assertSame(1, OfferUsage::counts($this->store, [$offer->id])[$offer->id] ?? 0);
    }
}
