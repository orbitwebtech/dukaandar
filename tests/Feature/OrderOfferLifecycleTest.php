<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderOffer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\OrderOfferPricing;
use App\Support\OfferUsage;
use App\Support\OrderAmountLimits;
use App\Support\OrderStatusTransitions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 6: an order's offers through its life after it is saved.
 *  - Status changes from the order page (quickUpdate) never touch an order's money or its offers (order_offers rows, the lines'
 *    offer columns), for every change M5 allows.
 *  - Usage ("Used in N orders", App\Support\OfferUsage) follows the order: only Confirmed / Delivered and not deleted orders
 *    count - through confirming, cancelling, reactivating, deleting and editing.
 *  - U1 / C1: offers applied while the order was a draft or cancelled (orders.offers_provisional) must still be running when it
 *    is confirmed or delivered from the order page - refused with nothing written otherwise; when they all run, the flag is
 *    cleared in the status UPDATE itself. An order without the flag runs no offer query at all.
 *  - duplicate() (Q10 / C7): an order without offers is copied exactly as before (and its first save re-checks offers); one
 *    with offers is copied without them - prices before offers, reward lines left out, its order discount taken again, no order
 *    offer - refused when the copy wouldn't fit (L3) or has no normal line; the copy's first form save re-checks its offers.
 *  - Hard-deleting an offer keeps the orders' snapshots; the Offers list shows each offer's usage.
 * Every expected amount is worked out by hand (₹; paise rounded half up once per discount).
 * Catalogue (as OrderOfferCreateTest): Kurta A ₹599, Kurta B ₹499, Kurta C ₹399 (category Kurta), Saree ₹1,999 (Saree),
 * Dupatta ₹249.50 (Dupatta), Belt ₹99.50 (no category), Lehenga (variable, Lehenga): Red ₹2,499, Blue ₹2,999; no GST.
 */
class OrderOfferLifecycleTest extends TestCase
{
    use StockLedgerFixtures;

    private Category $kurtaCat;
    private Category $sareeCat;
    private Category $dupattaCat;
    private Product $a;
    private Product $b;
    private Product $c;
    private Product $sareeP;
    private Product $dupatta;
    private Product $belt;
    private Product $lehenga;
    private ProductVariant $lehRed;
    private ProductVariant $lehBlue;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $cat = fn (string $name) => Category::create(['store_id' => $this->store->id, 'name' => $name]);
        $this->kurtaCat = $cat('Kurta');
        $this->sareeCat = $cat('Saree');
        $this->dupattaCat = $cat('Dupatta');
        $lehengaCat = $cat('Lehenga');
        $p = fn (string $name, $price, ?Category $c, array $over = []) => $this->product($over + ['name' => $name, 'sku' => strtoupper(str_replace(' ', '', $name)),
            'selling_price' => $price, 'category_id' => $c?->id]);
        $this->a = $p('Kurta A', 599, $this->kurtaCat);
        $this->b = $p('Kurta B', 499, $this->kurtaCat);
        $this->c = $p('Kurta C', 399, $this->kurtaCat);
        $this->sareeP = $p('Saree One', 1999, $this->sareeCat);
        $this->dupatta = $p('Dupatta One', 249.50, $this->dupattaCat);
        $this->belt = $p('Belt', 99.50, null);
        $this->lehenga = $p('Lehenga', null, $lehengaCat, ['type' => 'variable']);
        $this->lehRed = $this->variant($this->lehenga, 'LEH-RED', ['Color' => 'Red']);
        $this->lehRed->update(['price' => 2499]);
        $this->lehBlue = $this->variant($this->lehenga, 'LEH-BLUE', ['Color' => 'Blue']);
        $this->lehBlue->update(['price' => 2999]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers (offers as OrderOfferCreateTest)

    private function offer(array $attrs, array $targets = [], array $get = [], array $tiers = []): Offer
    {
        $offer = Offer::create($attrs + ['store_id' => $this->store->id, 'name' => 'Offer ' . (++$this->n), 'applies_to' => 'order', 'active' => true, 'priority' => 0]);
        foreach ($targets as $t) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target'] + $t);
        }
        foreach ($get as $t) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'get'] + $t);
        }
        foreach ($tiers as $i => $t) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i] + $t);
        }

        return $offer->fresh();
    }

    private function percentOn(string $scope, array $ids, $pct, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'percent_off', 'applies_to' => $scope, 'discount_value' => $pct], $this->targets($scope, $ids));
    }

    private function amountTiers(array $tiers, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'amount_off', 'applies_to' => 'order'], [], [],
            array_map(fn ($t) => ['min_order_value' => $t[0], 'discount_value' => $t[1]], $tiers));
    }

    private function amountEach(string $scope, array $ids, $amount, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'amount_off', 'applies_to' => $scope, 'discount_value' => $amount], $this->targets($scope, $ids));
    }

    /** Tiers: [min order value, product, variant or null, special price, quantity]. */
    private function reward(array $tiers, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'order_reward', 'applies_to' => 'order'], [], [], array_map(fn ($t) => ['min_order_value' => $t[0],
            'reward_product_id' => $t[1]?->id, 'reward_variant_id' => $t[2]?->id, 'reward_price' => $t[3], 'reward_qty' => $t[4] ?? 1], $tiers));
    }

    private function targets(string $scope, array $ids): array
    {
        $column = ['products' => 'product_id', 'categories' => 'category_id'][$scope] ?? null;

        return $column ? array_map(fn ($id) => [$column => $id], $ids) : [];
    }

    /** An order line as the order form submits it. */
    private function item(Product $p, int $qty, $price = null, ?ProductVariant $v = null, array $over = []): array
    {
        return $over + ['product_id' => $p->id, 'variant_id' => $v?->id, 'qty' => $qty, 'unit_price' => $price ?? (float) ($v?->price ?? $p->selling_price)];
    }

    private function rewardItem(Product $p, int $qty = 1): array
    {
        return $this->item($p, $qty, null, null, ['reward' => true]);
    }

    private function pricing(): OrderOfferPricing
    {
        return app(OrderOfferPricing::class);
    }

    /** Every simple product and variant of the store in stock (100, written without touching updated_at), so M6's check passes. */
    private function stockUp(): void
    {
        DB::table('products')->where('store_id', $this->store->id)->where('type', 'simple')->update(['stock_qty' => 100]);
        DB::table('product_variants')->where('store_id', $this->store->id)->update(['stock_qty' => 100]);
    }

    /** A coupon issued $copies times to $customer (the fixture customer by default). */
    private function coupon(string $code, string $type, $value, int $copies = 1, ?Customer $customer = null): Coupon
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type, 'discount_value' => $value,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        for ($i = 0; $i < $copies; $i++) {
            CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => ($customer ?? $this->customer)->id, 'issued_at' => now(),
                'expires_at' => now()->addDays(30)]);
            $coupon->increment('times_issued');
        }

        return $coupon;
    }

    /** The order form's payload: $items, the fingerprint its offers preview gives for them now and $over (a new order). */
    private function form(array $items, array $over = []): array
    {
        $fingerprint = $this->pricing()->price($this->store, $items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null,
            $over['removed_offer_ids'] ?? [], now())['fingerprint'];

        return $this->orderPayload($items, $over + ['status' => 'confirmed', 'payment_status' => 'pending', 'offers_fingerprint' => $fingerprint]);
    }

    /** An order created through the order form, accepted. Confirmed by default. */
    private function created(array $items, array $over = []): Order
    {
        $this->stockUp();
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->form($items, $over))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    /**
     * Scenario M (as OrderOfferEditTest): Kurta 20 %, ₹300 off from ₹3,000, a Belt free from ₹999; Kurta A × 2, Saree × 2, a Belt
     * (reward), a Red Lehenga. Kurta A 1,198 × 20 % = 239.60; order value 958.40 + 3,998 + 2,499 = 7,455.40 -> 300.00; the Belt
     * 99.50. Returns [order, Kurta 20 %, ₹300 off, the Belt offer].
     */
    private function scenarioM(array $over = []): array
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $tiers = $this->amountTiers([[3000, 300]], ['name' => '300 off']);
        $belt = $this->reward([[999, $this->belt, null, 0, 1]], ['name' => 'Free belt']);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt), $this->item($this->lehenga, 1, null, $this->lehRed)];

        return [$this->created($items, $over), $kurta, $tiers, $belt];
    }

    /** [subtotal, discount_amount, offer_discount_amount, tax_total, shipping_cost, total] as saved. */
    private function header(Order $order): array
    {
        $o = $order->fresh();

        return [$o->subtotal, $o->discount_amount, $o->offer_discount_amount, $o->tax_total, $o->shipping_cost, $o->total];
    }

    /** The order's order_offers rows by position: [kind, offer_id, name, discount_amount]. */
    private function offerRows(Order $order): array
    {
        return OrderOffer::where('order_id', $order->id)->orderBy('position')->get()
            ->map(fn (OrderOffer $r) => [$r->kind, $r->offer_id, $r->name, $r->discount_amount])->all();
    }

    /**
     * Its lines in id order: [product, qty, line_total, line_discount_amount, tax_rate, tax_amount, order_offer_id,
     * offer_discount_amount, offer_units, is_reward].
     */
    private function lines(Order $order): array
    {
        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn (OrderItem $l) => [$l->product_id, $l->qty, $l->line_total,
            $l->line_discount_amount, $l->tax_rate, $l->tax_amount, $l->order_offer_id, $l->offer_discount_amount, $l->offer_units, $l->is_reward])->all();
    }

    /** What a status change must never touch: the order's money and offer fields, its lines and its order_offers rows, as stored. */
    private function moneyAndOffers(Order $order): array
    {
        $row = (array) DB::table('orders')->where('id', $order->id)->first();

        return [
            'order' => array_intersect_key($row, array_flip(['subtotal', 'discount_type', 'discount_value', 'discount_amount', 'tax_total', 'shipping_cost',
                'total', 'coupon_code', 'prices_include_tax', 'offer_discount_amount', 'removed_offer_ids', 'offers_check_pending'])),
            'lines' => DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'offers' => DB::table('order_offers')->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** Every table an order flow can write, row by row. */
    private function tables(): array
    {
        $out = [];
        foreach (['orders', 'order_items', 'order_offers', 'products', 'product_variants', 'stock_movements', 'customers', 'coupons', 'coupon_issuances'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    /** field => first message of the last response (the session may hold the error bag serialized, as an array). */
    private function fieldErrors(): array
    {
        $bag = session('errors');
        $all = is_object($bag) ? $bag->getBag('default')->toArray() : (is_array($bag) ? ($bag['default']['messages'] ?? []) : []);
        ksort($all);

        return array_map(fn (array $messages) => $messages[0], $all);
    }

    /** A status change from the order page: the new status with the order's own payment and notes (so only the status changes). */
    private function quickTo(Order $order, string $status): TestResponse
    {
        $o = Order::findOrFail($order->id);

        return $this->patch($this->s() . "/orders/{$order->id}/quick", ['status' => $status, 'payment_status' => $o->payment_status,
            'payment_method' => $o->payment_method, 'notes' => $o->notes]);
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

    /** U1's invariant: no confirmed or delivered order is provisional. */
    private function assertNoProvisionalSale(): void
    {
        $this->assertSame(0, Order::withTrashed()->whereIn('status', ['confirmed', 'delivered'])->where('offers_provisional', true)->count(),
            'offers_provisional is only ever true on a draft or cancelled order');
    }

    /** The message U1 refuses a status change from the order page with. */
    private static function notRunningMessage(string $status, string $offer): string
    {
        return "This order can't be " . ($status === 'delivered' ? 'marked as delivered' : 'confirmed') . " from here: the offer \"{$offer}\" has ended, "
            . 'been switched off or been deleted since it was added. Open the order, re-check offers and save.';
    }

    // ------------------------------------------------------------------ edit form helpers (as OrderOfferEditTest)

    /** The order's lines as the edit form submits them again: in id order, reward lines marked. */
    private function resubmit(Order $order): array
    {
        return $order->items()->orderBy('id')->get()->map(fn (OrderItem $l) => [
            'product_id' => $l->product_id, 'variant_id' => $l->variant_id, 'qty' => $l->qty, 'unit_price' => $l->unit_price,
            'line_discount_type' => $l->line_discount_type, 'line_discount_value' => $l->line_discount_value,
        ] + ($l->is_reward ? ['reward' => true] : []))->all();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    /** What the edit form submits for the order as it is now (the edit page's version, offers fingerprint and removed offers), then $over. */
    private function editForm(Order $order, array $over = []): array
    {
        $o = Order::findOrFail($order->id);
        $props = $this->props($this->get($this->s() . "/orders/{$order->id}/edit")->assertOk());

        return $over + ['customer_id' => $o->customer_id, 'sales_user_id' => $this->owner->id, 'order_date' => $o->order_date->toDateString(),
            'items' => $this->resubmit($o), 'payment_method' => $o->payment_method, 'payment_status' => $o->payment_status, 'status' => $o->status,
            'notes' => $o->notes, 'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value,
            'shipping_cost' => (float) $o->shipping_cost, 'coupon_code' => $o->coupon_code, 'order_version' => $props['orderVersion'],
            'offers_fingerprint' => $props['offersFingerprint'], 'removed_offer_ids' => array_column($props['removedOffers'], 'offer_id')];
    }

    /** price() for the order as it is now, with what $form sends - the edit form's preview. */
    private function priceEdit(Order $order, array $form): array
    {
        return $this->pricing()->price($this->store, $form['items'], $form['coupon_code'] ?? null, $form['discount_value'] ?? null,
            $form['removed_offer_ids'] ?? [], now(), Order::findOrFail($order->id), (bool) ($form['recheck_offers'] ?? false), $form['status']);
    }

    /** Saves the edit form with the fingerprint its preview gives for it. */
    private function saveEdit(Order $order, array $form): TestResponse
    {
        return $this->put($this->s() . "/orders/{$order->id}", ['offers_fingerprint' => $this->priceEdit($order, $form)['fingerprint']] + $form);
    }

    /** The copy duplicate() makes of $order (accepted). */
    private function duplicated(Order $order): Order
    {
        $before = (int) Order::max('id');
        $this->post($this->s() . "/orders/{$order->id}/duplicate")->assertRedirect();
        $this->assertNull(session('error'), 'duplicated');

        return Order::where('id', '>', $before)->sole();
    }

    // ================================================================== status changes never touch money or offers

    public function test_every_status_change_from_the_order_page_leaves_the_money_and_the_offers_unchanged(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        [$order] = $this->scenarioM(['status' => 'draft']);
        $this->assertSame(['7455.40', '0.00', '300.00', '0.00', '0.00', '7155.40'], $this->header($order));
        $this->assertSame(3, OrderOffer::where('order_id', $order->id)->count());
        $this->assertTrue($order->offers_provisional);
        $saved = $this->moneyAndOffers($order);

        // every change M5 allows, once each: confirmed, back to draft, delivered, back to confirmed, delivered again, cancelled,
        // reactivated as a draft, cancelled again, reactivated as confirmed, cancelled
        $from = 'draft';
        $seen = [];
        foreach (['confirmed', 'draft', 'delivered', 'confirmed', 'delivered', 'cancelled', 'draft', 'cancelled', 'confirmed', 'cancelled'] as $to) {
            Carbon::setTestNow(now()->addMinute()); // a write would show in updated_at
            $this->quickTo($order, $to)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNull(session('error'), "{$from} -> {$to}");
            $this->assertSame($to, $order->fresh()->status, "{$from} -> {$to}");
            // the offers were all running when it was first confirmed: the flag was cleared then, never set again
            $this->assertFalse($order->fresh()->offers_provisional, "{$from} -> {$to}");
            $this->assertSame($saved, $this->moneyAndOffers($order), "{$from} -> {$to}: the money, the lines and the offers as saved");
            $this->assertNoProvisionalSale();
            $seen[] = "{$from} -> {$to}";
            $from = $to;
        }
        $allowed = [];
        foreach (OrderStatusTransitions::STATUSES as $old) {
            foreach (OrderStatusTransitions::STATUSES as $new) {
                if ($old !== $new && OrderStatusTransitions::refusal($old, $new) === null) {
                    $allowed[] = "{$old} -> {$new}";
                }
            }
        }
        sort($allowed);
        sort($seen);
        $this->assertSame($allowed, $seen, 'all 10 changes M5 allows');
        $this->assertCount(10, $seen);

        // the two M5 refuses (cancelled -> delivered, delivered -> draft) change nothing either
        foreach ([['cancelled', 'delivered'], ['delivered', 'draft']] as [$old, $new]) {
            if ($order->fresh()->status !== $old) {
                $this->quickTo($order, 'confirmed')->assertSessionHasNoErrors();
                $this->quickTo($order, $old)->assertSessionHasNoErrors();
            }
            $before = $this->tables();
            $this->quickTo($order, $new)->assertRedirect();
            $this->assertSame(OrderStatusTransitions::refusal($old, $new), session('error'));
            $this->assertSame($before, $this->tables(), "{$old} -> {$new}: refused, nothing written");
        }
        $this->assertSame($saved, $this->moneyAndOffers($order));
    }

    // ================================================================== usage follows the order

    public function test_usage_counts_follow_the_order_through_its_statuses_its_deletion_and_its_edits(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $belt = $this->reward([[999, $this->belt, null, 0, 1]], ['name' => 'Free belt']);
        $counts = function () use ($kurta, $belt) {
            $counts = OfferUsage::counts($this->store, [$kurta->id, $belt->id]);
            ksort($counts);

            return $counts;
        };
        $uses = fn (int $kurtaUses, int $beltUses) => array_filter([$kurta->id => $kurtaUses, $belt->id => $beltUses]);

        // Kurta A × 2 (239.60 off), a Saree, the Belt free: order value 958.40 + 1,999 = 2,957.40
        $order = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 1), $this->rewardItem($this->belt)], ['status' => 'draft']);
        $this->assertSame([['item', $kurta->id, 'Kurta 20%', '239.60'], ['reward', $belt->id, 'Free belt', '99.50']], $this->offerRows($order));
        $this->assertSame([], $counts(), 'a draft is not a sale');
        $steps = [
            ['confirmed', 1, 1],
            ['cancelled', 0, 0],
            ['draft', 0, 0],          // reactivated as a draft: still not a sale
            ['confirmed', 1, 1],
            ['cancelled', 0, 0],
            ['confirmed', 1, 1],      // reactivated straight to confirmed
            ['delivered', 1, 1],
        ];
        foreach ($steps as $n => [$status, $k, $b]) {
            $this->quickTo($order, $status)->assertSessionHasNoErrors();
            $this->assertNull(session('error'), "step {$n}: {$status}");
            $this->assertSame($uses($k, $b), $counts(), "step {$n}: {$status}");
        }

        // a second sale with the Kurta offer: Kurta A × 1 (119.80 off), delivered
        $second = $this->created([$this->item($this->a, 1)], ['status' => 'delivered']);
        $this->assertSame($uses(2, 1), $counts());

        // edits: the Kurta offer removed from the first order (judged again without it) - it no longer uses it - then restored
        $this->saveEdit($order, $this->editForm($order, ['removed_offer_ids' => [$kurta->id]]))->assertSessionHasNoErrors();
        $this->assertSame([['reward', $belt->id, 'Free belt', '99.50']], $this->offerRows($order));
        $this->assertSame($uses(1, 1), $counts(), 'removed by an edit');
        $this->saveEdit($order, $this->editForm($order, ['removed_offer_ids' => []]))->assertSessionHasNoErrors();
        $this->assertSame($uses(2, 1), $counts(), 'restored by an edit');

        // a deleted order (M4: soft-deleted, its rows stay) never counts
        $this->delete($this->s() . "/orders/{$second->id}")->assertSessionHas('success');
        $this->assertSame(1, OrderOffer::where('order_id', $second->id)->count(), 'its offer rows stay with it');
        $this->assertSame($uses(1, 1), $counts(), 'deleted');

        // the Offers list shows the same numbers
        $rows = collect($this->props($this->get($this->s() . '/offers')->assertOk())['offers']['data'])->keyBy('name');
        $this->assertSame([1, 1], [$rows['Kurta 20%']['uses'], $rows['Free belt']['uses']]);
    }

    // ================================================================== U1 / C1: confirming a provisional order from the order page

    public static function notRunning(): array
    {
        return ['ended' => ['ended'], 'switched off' => ['switched off'], 'deleted' => ['deleted']];
    }

    private function stopRunning(Offer $offer, string $how): void
    {
        match ($how) {
            'ended' => $offer->update(['ends_at' => now()->subMinute()]),
            'switched off' => $offer->update(['active' => false]),
            'deleted' => $this->delete($this->s() . "/offers/{$offer->id}")->assertSessionHas('success', 'Offer deleted.'),
        };
    }

    #[DataProvider('notRunning')]
    public function test_u1_a_provisional_draft_is_refused_from_the_order_page_once_one_of_its_offers_stopped_running(string $how): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $saree = $this->percentOn('products', [$this->sareeP->id], 10, ['name' => 'Saree 10%']);
        $this->coupon('FLAT50', 'flat', 50);
        // Kurta A × 2 (239.60 off) and a Saree (199.90 off) - saved biggest saving first - and a ₹50 coupon (held: not cancelled)
        $order = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 1)], ['status' => 'draft', 'coupon_code' => 'FLAT50']);
        $this->assertSame([['item', $kurta->id, 'Kurta 20%', '239.60'], ['item', $saree->id, 'Saree 10%', '199.90']], $this->offerRows($order));
        $this->assertSame(['2757.50', '50.00', '0.00', '0.00', '0.00', '2707.50'], $this->header($order));
        $this->assertTrue($order->offers_provisional);

        Carbon::setTestNow('2026-12-10 12:30:00');
        $this->stopRunning($kurta, $how);
        foreach (['confirmed', 'delivered'] as $status) {
            $before = $this->tables();
            $this->quickTo($order, $status)->assertRedirect();
            $this->assertSame(self::notRunningMessage($status, 'Kurta 20%'), session('error'), "{$how}: to {$status}");
            $this->assertSame([], $this->fieldErrors(), 'the top banner only');
            // nothing written: status, flag, money, offers, stock, ledger, coupon and customer as they were
            $this->assertSame($before, $this->tables(), "{$how}: to {$status}, nothing written");
        }
        $this->assertSame(['draft', true], [$order->fresh()->status, $order->fresh()->offers_provisional]);

        // both stopped: the first one in the order's saved order is named
        $saree->update(['active' => false]);
        $this->quickTo($order, 'confirmed')->assertRedirect();
        $this->assertSame(self::notRunningMessage('confirmed', 'Kurta 20%'), session('error'));
        $this->assertNoProvisionalSale();
    }

    public function test_u1_a_provisional_order_whose_offers_all_run_is_confirmed_and_the_flag_is_cleared_in_the_status_update(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        foreach (['confirmed', 'delivered'] as $status) {
            $order = $this->created([$this->item($this->a, 2)], ['status' => 'draft']);
            $this->assertTrue($order->offers_provisional);
            $saved = $this->moneyAndOffers($order);

            $statements = $this->statementsOf(fn () => $this->quickTo($order, $status)->assertRedirect()->assertSessionHasNoErrors());
            $this->assertNull(session('error'));
            $this->assertSame([$status, false], [$order->fresh()->status, $order->fresh()->offers_provisional]);
            $this->assertSame($saved, $this->moneyAndOffers($order), "{$status}: the money and the offers as saved (958.40)");
            $this->assertSame('958.40', $order->fresh()->subtotal);
            // one UPDATE of the order: the status and the flag together, no statement of its own for the flag
            $updates = array_values(array_filter($statements, fn (string $sql) => str_starts_with($sql, 'update "orders"')));
            $this->assertCount(1, $updates, implode("\n", $statements));
            $this->assertMatchesRegularExpression('/"status" = \?/', $updates[0]);
            $this->assertMatchesRegularExpression('/"offers_provisional" = \?/', $updates[0]);
            // the offers were read (plain reads): the order's rows, then their offers
            $this->assertCount(1, array_filter($statements, fn (string $sql) => str_starts_with($sql, 'select * from "order_offers"')));
            $this->assertCount(1, array_filter($statements, fn (string $sql) => preg_match('/^select .* from "offers" where "store_id" = \?/', $sql)));
        }
        $this->assertSame([$kurta->id => 2], OfferUsage::counts($this->store, [$kurta->id]));
        $this->assertNoProvisionalSale();
    }

    public function test_u1_the_check_follows_a_provisional_order_through_cancelled(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $coupon = $this->coupon('FLAT50', 'flat', 50, 2);
        $lines = [$this->item($this->a, 2), $this->item($this->sareeP, 1)];
        // a draft (holds a coupon copy) cancelled from the order page (M1: the copy is released) - still provisional
        $viaCancelled = $this->created($lines, ['status' => 'draft', 'coupon_code' => 'FLAT50']);
        $this->quickTo($viaCancelled, 'cancelled')->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', true], [$viaCancelled->fresh()->status, $viaCancelled->fresh()->offers_provisional]);
        // an order created as cancelled with the offer (M1: it holds no coupon) - provisional
        $createdCancelled = $this->created($lines, ['status' => 'cancelled', 'coupon_code' => 'FLAT50']);
        $this->assertTrue($createdCancelled->offers_provisional);
        $this->assertSame(0, (int) $coupon->fresh()->times_redeemed);

        Carbon::setTestNow('2026-12-10 12:30:00');
        $kurta->update(['ends_at' => now()->subMinute()]);
        foreach (['draft -> cancelled -> confirmed' => $viaCancelled, 'created cancelled -> confirmed' => $createdCancelled] as $label => $order) {
            $before = $this->tables();
            $this->quickTo($order, 'confirmed')->assertRedirect();
            $this->assertSame(self::notRunningMessage('confirmed', 'Kurta 20%'), session('error'), $label);
            // refused before the coupon is taken back (M1): no coupon copy used, nothing else written
            $this->assertSame($before, $this->tables(), "{$label}: nothing written");
        }

        // made a draft again (not a sale): no check - allowed, takes its coupon back (M1) and stays provisional
        $this->quickTo($viaCancelled, 'draft')->assertSessionHasNoErrors();
        $this->assertNull(session('error'));
        $this->assertSame(['draft', true, 1], [$viaCancelled->fresh()->status, $viaCancelled->fresh()->offers_provisional, (int) $coupon->fresh()->times_redeemed]);
        $this->assertNoProvisionalSale();
    }

    public function test_u1_an_order_confirmed_before_comes_back_from_cancelled_or_draft_with_its_offers_and_no_offer_query(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $order = $this->created([$this->item($this->a, 2)], ['status' => 'confirmed']);
        $this->assertFalse($order->offers_provisional, 'confirmed when its offer applied: not provisional');
        $saved = $this->moneyAndOffers($order);

        Carbon::setTestNow('2026-12-10 12:30:00');
        $kurta->update(['ends_at' => now()->subMinute()]);
        // confirmed -> cancelled -> confirmed and confirmed -> draft -> confirmed: allowed, the ended offer kept (958.40)
        foreach (['cancelled', 'confirmed', 'draft', 'confirmed', 'delivered'] as $status) {
            $statements = $this->statementsOf(fn () => $this->quickTo($order, $status)->assertRedirect()->assertSessionHasNoErrors());
            $this->assertNull(session('error'), $status);
            $this->assertSame([$status, false], [$order->fresh()->status, $order->fresh()->offers_provisional]);
            $this->assertSame($saved, $this->moneyAndOffers($order), $status);
            // an order without the flag: no offer query, the flag not in its UPDATE
            $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => (bool) preg_match('/"(offers|order_offers)"|"offers_provisional"/', $sql))),
                "{$status}: no offer query");
        }

        // a provisional order changed to a status that is not a sale (draft -> cancelled -> draft): no offer query either
        $kurta->update(['ends_at' => null]);
        $draft = $this->created([$this->item($this->a, 1)], ['status' => 'draft']);
        $this->assertTrue($draft->offers_provisional);
        foreach (['cancelled', 'draft'] as $status) {
            $statements = $this->statementsOf(fn () => $this->quickTo($draft, $status)->assertSessionHasNoErrors());
            $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => (bool) preg_match('/"(offers|order_offers)"|"offers_provisional"/', $sql))),
                "draft -> {$status}");
            $this->assertTrue($draft->fresh()->offers_provisional);
        }
        $this->assertNoProvisionalSale();
    }

    // ================================================================== duplicate()

    public function test_an_order_without_offers_is_duplicated_as_before_and_its_first_save_re_checks_offers(): void
    {
        // the store runs an offer, but not on these products
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $g18 = $this->product(['name' => 'GST 18', 'sku' => 'G18', 'tax_rate' => 18, 'selling_price' => 1000]);
        $g5 = $this->product(['name' => 'GST 5', 'sku' => 'G5', 'tax_rate' => 5, 'selling_price' => 500]);
        $g0 = $this->product(['name' => 'GST 0', 'sku' => 'G0', 'tax_rate' => 0, 'selling_price' => 200]);
        $order = $this->created([$this->item($g18, 1), $this->item($g5, 1), $this->item($g0, 1)],
            ['discount_type' => 'percent', 'discount_value' => 10, 'shipping_cost' => 50, 'notes' => 'gift wrap']);
        // 1,700 less 10 % = 170; GST 18 % of 900 = 162 + 5 % of 450 = 22.50; total 1,700 + 184.50 - 170 + 50 = 1,764.50
        $this->assertSame(['1700.00', '170.00', '0.00', '184.50', '50.00', '1764.50'], $this->header($order));
        $this->assertSame([], $this->offerRows($order));

        $copy = $this->duplicated($order);
        $this->assertSame('Order duplicated as draft. Edit and save to confirm.', session('success'));
        // today's values: the same money as the original (same GST rates and setting), the copied discount and shipping
        $this->assertSame(['1700.00', '170.00', '0.00', '184.50', '50.00', '1764.50'], $this->header($copy));
        $c = $copy->fresh();
        $this->assertSame(['draft', 'pending', null, null, 'percent', '10.00', 'gift wrap', null], [$c->status, $c->payment_status, $c->coupon_code,
            $c->sales_user_id, $c->discount_type, $c->discount_value, $c->notes, $c->removed_offer_ids]);
        // ... plus the flag that makes its first save through the form judge its offers again (Q10), never provisional (U1)
        $this->assertSame([true, false], [$c->offers_check_pending, $c->offers_provisional]);
        $this->assertSame([
            [$g18->id, 1, '1000.00', '0.00', '18.00', '162.00', null, '0.00', 0, false],
            [$g5->id, 1, '500.00', '0.00', '5.00', '22.50', null, '0.00', 0, false],
            [$g0->id, 1, '200.00', '0.00', '0.00', '0.00', null, '0.00', 0, false],
        ], $this->lines($copy));
        $this->assertSame([], $this->offerRows($copy));
        $this->assertNull($this->props($this->get($this->s() . "/orders/{$copy->id}/edit")->assertOk())['offersFingerprint'], 'the first save judges the offers again');
    }

    public function test_an_order_with_offers_is_duplicated_without_them_its_percentage_discount_taken_again(): void
    {
        $silk = $this->product(['name' => 'Silk 18', 'sku' => 'SILK18', 'tax_rate' => 18, 'selling_price' => 1250]);
        $silkOffer = $this->percentOn('products', [$silk->id], 20, ['name' => 'Silk 20%']);
        $belt = $this->reward([[999, $this->belt, null, 0, 1]], ['name' => 'Free belt']);
        // Silk 1,250 less 20 % = 1,000, a Saree 1,999, the Belt free (99.50 off): subtotal 2,999; 10 % = 299.90; GST 18 % of the
        // Silk line's 1,000 less its share 299.90 × 1,000 / 2,999 = 100 -> 162; total 2,999 + 162 - 299.90 = 2,861.10
        $order = $this->created([$this->item($silk, 1), $this->item($this->sareeP, 1), $this->rewardItem($this->belt)],
            ['discount_type' => 'percent', 'discount_value' => 10]);
        $this->assertSame(['2999.00', '299.90', '0.00', '162.00', '0.00', '2861.10'], $this->header($order));
        $this->assertSame([['item', $silkOffer->id, 'Silk 20%', '250.00'], ['reward', $belt->id, 'Free belt', '99.50']], $this->offerRows($order));
        $original = [$this->header($order), $this->lines($order), $this->offerRows($order)];

        $copy = $this->duplicated($order);
        $this->assertSame('Order duplicated as draft without its offers. Offers are checked again when you save it. Reward items were not copied.',
            session('success'));
        // the Silk line back at 1,250 (its 250 added back), the Saree, no Belt: subtotal 3,249; 10 % taken again = 324.90; GST
        // 18 % of 1,250 less 324.90 × 1,250 / 3,249 = 125 -> 1,125 × 18 % = 202.50; total 3,249 + 202.50 - 324.90 = 3,126.60
        $this->assertSame(['3249.00', '324.90', '0.00', '202.50', '0.00', '3126.60'], $this->header($copy));
        $c = $copy->fresh();
        $this->assertSame(['percent', '10.00', null, null, true, false], [$c->discount_type, $c->discount_value, $c->coupon_code, $c->removed_offer_ids,
            $c->offers_check_pending, $c->offers_provisional]);
        $this->assertSame([
            [$silk->id, 1, '1250.00', '0.00', '18.00', '202.50', null, '0.00', 0, false],
            [$this->sareeP->id, 1, '1999.00', '0.00', '0.00', '0.00', null, '0.00', 0, false],
        ], $this->lines($copy));
        $this->assertSame([], $this->offerRows($copy), 'no offer is copied');
        $this->assertSame($original, [$this->header($order), $this->lines($order), $this->offerRows($order)], 'the original is untouched');
    }

    public static function flatTypes(): array
    {
        return ['a flat discount' => ['flat'], 'a discount saved without a type' => [null]];
    }

    #[DataProvider('flatTypes')]
    public function test_a_fixed_order_discount_is_capped_at_the_copys_new_subtotal(?string $type): void
    {
        $blue = $this->reward([[1500, $this->lehenga, $this->lehBlue, 1999, 1]], ['name' => 'Blue for 1999']);
        // a Saree 1,999 and the Blue Lehenga (2,999) for 1,999 as a reward (1,000 off): subtotal 3,998; ₹2,500 off; total 1,498
        $order = $this->created([$this->item($this->sareeP, 1), $this->item($this->lehenga, 1, null, $this->lehBlue, ['reward' => true])],
            ['discount_type' => $type, 'discount_value' => 2500]);
        $this->assertSame(['3998.00', '2500.00', '0.00', '0.00', '0.00', '1498.00'], $this->header($order));
        $this->assertSame([['reward', $blue->id, 'Blue for 1999', '1000.00']], $this->offerRows($order));

        $copy = $this->duplicated($order);
        $this->assertSame('Order duplicated as draft without its offers. Offers are checked again when you save it. Reward items were not copied.',
            session('success'));
        // the reward line isn't copied: subtotal 1,999 - the ₹2,500 off is capped at it: 1,999, total 0
        $this->assertSame(['1999.00', '1999.00', '0.00', '0.00', '0.00', '0.00'], $this->header($copy));
        $this->assertSame([$type, '2500.00'], [$copy->fresh()->discount_type, $copy->fresh()->discount_value], 'the type and value as on the original');
        $this->assertSame([[$this->sareeP->id, 1, '1999.00', '0.00', '0.00', '0.00', null, '0.00', 0, false]], $this->lines($copy));
    }

    public function test_a_discount_saved_without_a_type_is_kept_as_an_amount_on_the_copy(): void
    {
        $dupattaDeal = $this->amountEach('products', [$this->dupatta->id], 50, ['name' => 'Dupatta deal']);
        // Dupatta 2 × 249.50 = 499 less 2 × 50 = 399; ₹100 off with no type (an amount); total 299
        $order = $this->created([$this->item($this->dupatta, 2)], ['discount_type' => null, 'discount_value' => 100]);
        $this->assertSame(['399.00', '100.00', '0.00', '0.00', '0.00', '299.00'], $this->header($order));
        $this->assertSame([['item', $dupattaDeal->id, 'Dupatta deal', '100.00']], $this->offerRows($order));
        $this->assertNull($order->fresh()->discount_type);

        $copy = $this->duplicated($order);
        $this->assertSame('Order duplicated as draft without its offers. Offers are checked again when you save it.', session('success'), 'no reward line');
        // 499 (the 100 added back); the ₹100 amount stays (under the subtotal); total 399
        $this->assertSame(['499.00', '100.00', '0.00', '0.00', '0.00', '399.00'], $this->header($copy));
        $this->assertSame([null, '100.00'], [$copy->fresh()->discount_type, $copy->fresh()->discount_value]);
        $this->assertSame([[$this->dupatta->id, 2, '499.00', '0.00', '0.00', '0.00', null, '0.00', 0, false]], $this->lines($copy));
    }

    public function test_an_order_discount_offer_is_not_copied(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $tiers = $this->amountTiers([[3000, 300]], ['name' => '300 off']);
        // Kurta A × 2 (958.40) and Saree × 2 (3,998): 4,956.40, ₹300 off; shipping 75.50; total 4,731.90
        $order = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 2)], ['shipping_cost' => 75.50]);
        $this->assertSame(['4956.40', '0.00', '300.00', '0.00', '75.50', '4731.90'], $this->header($order));
        $this->assertSame([['item', $kurta->id, 'Kurta 20%', '239.60'], ['order', $tiers->id, '300 off', '300.00']], $this->offerRows($order));

        $copy = $this->duplicated($order);
        $this->assertSame('Order duplicated as draft without its offers. Offers are checked again when you save it.', session('success'));
        // 1,198 + 3,998 = 5,196; no order discount of any kind; total 5,196 + 75.50 = 5,271.50
        $this->assertSame(['5196.00', '0.00', '0.00', '0.00', '75.50', '5271.50'], $this->header($copy));
        $this->assertSame([null, '0.00'], [$copy->fresh()->discount_type, $copy->fresh()->discount_value]);
        $this->assertSame([
            [$this->a->id, 2, '1198.00', '0.00', '0.00', '0.00', null, '0.00', 0, false],
            [$this->sareeP->id, 2, '3998.00', '0.00', '0.00', '0.00', null, '0.00', 0, false],
        ], $this->lines($copy));
        $this->assertSame([], $this->offerRows($copy));
    }

    public function test_a_copy_that_does_not_fit_without_its_offers_is_refused_and_nothing_is_written(): void
    {
        $big = $this->product(['name' => 'Big Lot', 'sku' => 'BIGLOT', 'selling_price' => 1000000]);
        $this->percentOn('products', [$big->id], 50, ['name' => 'Half price']);
        // 10,000 × ₹10,00,000 = ₹10,00,00,00,000 less 50 % = ₹5,00,00,00,000: fits DECIMAL(12,2) only with its offer
        $this->stockUp();
        DB::table('products')->where('id', $big->id)->update(['stock_qty' => 10000]);
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->form([$this->item($big, 10000)]))->assertSessionHasNoErrors()->assertRedirect();
        $order = Order::where('id', '>', $before)->sole();
        $this->assertSame(['5000000000.00', '0.00', '0.00', '0.00', '0.00', '5000000000.00'], $this->header($order));

        $tables = $this->tables();
        $this->post($this->s() . "/orders/{$order->id}/duplicate")->assertRedirect();
        $this->assertSame('Item 1: ' . OrderAmountLimits::lineTooLarge('total'), session('error'));
        $this->assertSame(['items.0.qty' => OrderAmountLimits::lineTooLarge('total'), 'order_total' => OrderAmountLimits::orderTooLarge('subtotal')],
            $this->fieldErrors());
        $this->assertSame($tables, $this->tables(), 'nothing written');
    }

    public function test_an_order_with_only_reward_lines_cannot_be_duplicated(): void
    {
        $this->reward([[999, $this->belt, null, 0, 1]], ['name' => 'Free belt']);
        $order = $this->created([$this->item($this->sareeP, 1), $this->rewardItem($this->belt)]);
        // only its reward line is left (an order the form can't make today: its normal line removed directly)
        DB::table('order_items')->where('order_id', $order->id)->where('is_reward', false)->delete();

        $tables = $this->tables();
        $this->post($this->s() . "/orders/{$order->id}/duplicate")->assertRedirect();
        $this->assertSame("This order can't be duplicated: it only has reward items.", session('error'));
        $this->assertSame($tables, $this->tables(), 'nothing written');
    }

    public function test_a_copys_first_save_through_the_form_judges_its_offers_again_and_clears_the_flag(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $this->reward([[999, $this->belt, null, 0, 1]], ['name' => 'Free belt']);
        $order = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 1), $this->rewardItem($this->belt)]);
        $copy = $this->duplicated($order);
        $this->assertSame(['3197.00', '0.00', '0.00', '0.00', '0.00', '3197.00'], $this->header($copy), 'without offers: 1,198 + 1,999');

        // its edit page gives no fingerprint: an unchanged save is judged again (RE-CHECK), not kept
        $form = $this->editForm($copy);
        $this->assertNull($form['offers_fingerprint']);
        $this->assertFalse($this->priceEdit($copy, $form)['kept']);
        $this->saveEdit($copy, $form)->assertSessionHasNoErrors();
        // today's Kurta offer applies again (958.40); the Belt was not copied, so no reward
        $this->assertSame(['2957.40', '0.00', '0.00', '0.00', '0.00', '2957.40'], $this->header($copy));
        $this->assertSame([['item', $kurta->id, 'Kurta 20%', '239.60']], $this->offerRows($copy));
        $this->assertSame([false, true], [$copy->fresh()->offers_check_pending, $copy->fresh()->offers_provisional], 'checked; provisional (a draft with an offer)');
        // the next unchanged save keeps the offers as saved
        $this->assertTrue($this->priceEdit($copy, $this->editForm($copy))['kept']);
    }

    public function test_a_copy_confirmed_from_the_order_page_stays_an_order_without_offers_c7(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $order = $this->created([$this->item($this->a, 2)]);
        $copy = $this->duplicated($order);
        $saved = $this->moneyAndOffers($copy);

        $this->quickTo($copy, 'confirmed')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(session('error'));
        $this->assertSame(['confirmed', false], [$copy->fresh()->status, $copy->fresh()->offers_provisional]);
        $this->assertSame($saved, $this->moneyAndOffers($copy), 'the copy as it was: no offers, 1,198');
        $this->assertSame(['1198.00', '0.00', '0.00', '0.00', '0.00', '1198.00'], $this->header($copy));
        $this->assertNoProvisionalSale();
    }

    // ================================================================== deleting an offer, the Offers list

    public function test_hard_deleting_an_offer_keeps_the_orders_snapshots(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $order = $this->created([$this->item($this->a, 2), $this->item($this->sareeP, 1)]);
        $rows = DB::table('order_offers')->where('order_id', $order->id)->get()->map(fn ($r) => (array) $r)->all();
        $lines = $this->lines($order);

        $this->delete($this->s() . "/offers/{$kurta->id}")->assertSessionHas('success', 'Offer deleted.');
        $this->assertNull(Offer::find($kurta->id));
        $this->assertSame(0, OfferItem::where('offer_id', $kurta->id)->count());

        // the order keeps its snapshot (name, terms, amount), its lines their offer columns
        $this->assertSame($rows, DB::table('order_offers')->where('order_id', $order->id)->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($lines, $this->lines($order));
        $this->assertSame('Kurta 20%', OrderOffer::where('order_id', $order->id)->sole()->terms['offer']['name']);
        // the order page still names it on its line and in its offers
        $props = $this->props($this->get($this->s() . "/orders/{$order->id}")->assertOk());
        $this->assertSame(['Kurta 20%', null], array_column($props['order']['items'], 'offer_label'));
        $this->assertSame([['Kurta 20%', 'item', '239.60']], array_map(fn ($r) => [$r['name'], $r['kind'], $r['discount_amount']], $props['order']['order_offers']));
        // it still counts as used, and a later unchanged edit keeps it as saved
        $this->assertSame([$kurta->id => 1], OfferUsage::counts($this->store, [$kurta->id]));
        $this->put($this->s() . "/orders/{$order->id}", $this->editForm($order, ['notes' => 'kept']))->assertSessionHasNoErrors();
        $this->assertSame([['item', $kurta->id, 'Kurta 20%', '239.60']], $this->offerRows($order));
        $this->assertSame('2957.40', $order->fresh()->subtotal);
    }

    public function test_the_offers_list_shows_how_many_orders_used_each_offer(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $saree = $this->percentOn('products', [$this->sareeP->id], 10, ['name' => 'Saree 10%']);
        $this->percentOn('products', [$this->dupatta->id], 5, ['name' => 'Unused']);
        $kurtaLine = [$this->item($this->a, 1)];
        $both = [$this->item($this->a, 1), $this->item($this->sareeP, 1)];
        $this->created($kurtaLine, ['status' => 'confirmed']);                       // counts: Kurta
        $this->created($both, ['status' => 'delivered']);                            // counts: Kurta, Saree
        $this->created($kurtaLine, ['status' => 'draft']);                           // not a sale
        $this->created($both, ['status' => 'cancelled']);                            // not a sale
        $deleted = $this->created($kurtaLine, ['status' => 'confirmed']);
        $this->delete($this->s() . "/orders/{$deleted->id}")->assertSessionHas('success'); // deleted: never counted
        // another store's order holding a row with this offer's id (it can't happen through the app) is not counted
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $siblingCustomer = Customer::create(['store_id' => $sibling->id, 'name' => 'Meera', 'whatsapp' => '919999999993']);
        $theirs = Order::create(['store_id' => $sibling->id, 'order_number' => 'ORD-0001', 'customer_id' => $siblingCustomer->id,
            'order_date' => now()->toDateString(), 'status' => 'confirmed', 'subtotal' => 10, 'total' => 10]);
        OrderOffer::create(['order_id' => $theirs->id, 'offer_id' => $kurta->id, 'kind' => 'item', 'name' => 'Kurta 20%', 'type' => 'percent_off',
            'terms' => ['v' => 1], 'discount_amount' => 1]);

        $response = null;
        $statements = $this->statementsOf(function () use (&$response) {
            $response = $this->get($this->s() . '/offers')->assertOk();
        });
        $rows = collect($this->props($response)['offers']['data'])->keyBy('name');
        $this->assertSame([2, 1, 0], [$rows['Kurta 20%']['uses'], $rows['Saree 10%']['uses'], $rows['Unused']['uses']]);
        // one query for the page's counts
        $this->assertCount(1, array_filter($statements, fn (string $sql) => str_contains($sql, 'from "order_offers" inner join "orders"')));
        $counts = OfferUsage::counts($this->store, [$saree->id, $kurta->id, $kurta->id, 999999]);
        ksort($counts);
        $this->assertSame([$kurta->id => 2, $saree->id => 1], $counts);
        $this->assertSame([], OfferUsage::counts($this->store, []));
    }
}
