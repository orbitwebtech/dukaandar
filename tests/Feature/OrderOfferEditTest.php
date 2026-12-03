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
use App\Models\ProductVariant;
use App\Models\SnapshotOffer;
use App\Models\Store;
use App\Services\OfferCalculator;
use App\Services\OrderOfferPricing;
use App\Services\OrderOfferWriter;
use App\Support\DiscountLimits;
use App\Support\OfferSnapshot;
use App\Support\OrderLineMatch;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 3 (edit side, no controller wiring yet): App\Services\OrderOfferPricing on an order being edited -
 * the KEPT / RE-CHECK decision, the frozen result, saved terms (U2), the provisional re-check (U1 / C1), removed offers,
 * notRunningOffers() - and App\Services\OrderOfferWriter (rows() / sync()), plus App\Support\OrderLineMatch. The saved
 * orders of those tests are built directly (saveOrder(): the way store() saves them). Step 5 (the "HTTP" tests at the end):
 * OrderController::edit() / update() through GET .../edit and PUT /store/{store}/orders/{order}, on orders created through
 * POST /store/{store}/orders - KEPT and RE-CHECK saves, removed offers, Re-check, coupons, U1, M3, Q9 and Q10.
 * Every expected amount is worked out by hand (₹; paise rounded half up once per discount).
 * Catalogue (as OfferCalculatorTest): Kurta A ₹599, Kurta B ₹499, Kurta C ₹399 (category Kurta), Saree ₹1,999 (Saree),
 * Dupatta ₹249.50 (Dupatta), Belt ₹99.50 (no category), Lehenga (variable, Lehenga): Red ₹2,499, Blue ₹2,999.
 */
class OrderOfferEditTest extends TestCase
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
    private int $orders = 0;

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

    // ------------------------------------------------------------------ helpers (offers as OfferCalculatorTest)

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

    private function bxgy(string $scope, array $ids, int $x, int $y, string $getScope = 'same', array $getIds = [], $pct = 100, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'buy_x_get_y', 'applies_to' => $scope, 'buy_qty' => $x, 'get_qty' => $y, 'get_applies_to' => $getScope,
            'get_discount_percent' => $pct], $this->targets($scope, $ids), $this->targets($getScope, $getIds));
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

    private function pricing(?OfferCalculator $engine = null): OrderOfferPricing
    {
        return $engine ? new OrderOfferPricing($engine) : app(OrderOfferPricing::class);
    }

    /** An engine that records the options of every calculate() call. */
    private function spyEngine(): OfferCalculator
    {
        return new class extends OfferCalculator {
            public array $calls = [];

            public function calculate(Store $store, array $lines, array $options = []): array
            {
                $this->calls[] = $options;

                return parent::calculate($store, $lines, $options);
            }
        };
    }

    /**
     * An order saved the way store() will save it in step 4 (no controller wiring yet): priced as a new order now, its
     * order_offers rows written by OrderOfferWriter, its lines with the offer columns, the order's offer fields set.
     */
    private function saveOrder(array $items, array $over = [], array $removed = []): Order
    {
        $coupon = $over['coupon_code'] ?? null;
        $discountValue = $over['discount_value'] ?? 0;
        $status = $over['status'] ?? 'confirmed';
        $priced = $this->pricing()->price($this->store, $items, $coupon, $discountValue, $removed, now());
        $this->assertSame([], $priced['errors'], 'a fixture order the save accepts');
        $result = $priced['result'];
        $order = Order::create([
            'store_id' => $this->store->id, 'order_number' => 'ORD-' . str_pad((string) ++$this->orders, 4, '0', STR_PAD_LEFT),
            'customer_id' => $this->customer->id, 'order_date' => '2026-12-02', 'status' => $status, 'coupon_code' => $coupon,
            'discount_type' => $over['discount_type'] ?? null, 'discount_value' => $discountValue,
            'offer_discount_amount' => OrderOfferPricing::orderDiscountTaken($coupon, $discountValue) ? 0 : ($result['order_offer']['discount'] ?? 0),
            'removed_offer_ids' => $priced['removed'] ?: null,
            'offers_check_pending' => $over['offers_check_pending'] ?? false,
            'offers_provisional' => OrderOfferPricing::provisionalAfterSave($status, false, false,
                $result['item_offers'] || $result['order_offer'] || $result['reward']),
        ]);
        $writer = new OrderOfferWriter();
        $rowIds = $writer->sync($order, $priced['saved'], $writer->rows($result, $priced['models'], $priced['saved']));
        $subtotal = 0;
        foreach ($items as $i => $item) {
            $out = $result['lines'][$i];
            $manual = OrderOfferPricing::manualLineDiscount($item);
            $lineTotal = DiscountLimits::money($item['qty'] * $item['unit_price'] - $manual - $out['discount']);
            $subtotal += $lineTotal;
            OrderItem::create([
                'order_id' => $order->id, 'store_id' => $this->store->id, 'product_id' => $item['product_id'], 'variant_id' => $item['variant_id'] ?? null,
                'qty' => $item['qty'], 'unit_price' => $item['unit_price'], 'line_discount_type' => $item['line_discount_type'] ?? null,
                'line_discount_value' => $item['line_discount_value'] ?? 0, 'line_discount_amount' => round($manual, 2), 'line_total' => $lineTotal,
                'order_offer_id' => $out['offer_id'] === null ? null : $rowIds[$out['offer_id']], 'offer_discount_amount' => $out['discount'],
                'offer_units' => $this->unitsOf($result, $i), 'is_reward' => $out['reward'],
            ]);
        }
        $order->update(['subtotal' => DiscountLimits::money($subtotal), 'total' => DiscountLimits::money($subtotal - (float) $order->offer_discount_amount)]);

        return Order::findOrFail($order->id);
    }

    /** order_items.offer_units: a reward line's units, a Buy X Get Y line's discounted units, else 0. */
    private function unitsOf(array $result, $key): int
    {
        if ($result['lines'][$key]['reward']) {
            return $result['lines'][$key]['reward_units'];
        }
        foreach ($result['item_offers'] as $offer) {
            if (isset($offer['units'][$key])) {
                return $offer['units'][$key];
            }
        }

        return 0;
    }

    /** The order's lines as the edit form submits them again: in id order, reward lines marked. */
    private function resubmit(Order $order): array
    {
        return $order->items()->orderBy('id')->get()->map(fn (OrderItem $l) => [
            'product_id' => $l->product_id, 'variant_id' => $l->variant_id, 'qty' => $l->qty, 'unit_price' => $l->unit_price,
            'line_discount_type' => $l->line_discount_type, 'line_discount_value' => $l->line_discount_value,
        ] + ($l->is_reward ? ['reward' => true] : []))->all();
    }

    /** The order as update() re-reads it (nothing loaded), with $set as it is now (not saved). */
    private function fresh(Order $order, array $set = []): Order
    {
        return Order::findOrFail($order->id)->forceFill($set);
    }

    /** price() for an edit: by default the removed offers the order saved and its current status, at now. */
    private function priceEdit(Order $order, array $items, array $o = []): array
    {
        return $this->pricing($o['engine'] ?? null)->price($this->store, $items, $o['coupon'] ?? null, $o['discount'] ?? null,
            $o['removed'] ?? ($order->removed_offer_ids ?? []), $o['at'] ?? now(), $order, $o['recheck'] ?? false,
            array_key_exists('status', $o) ? $o['status'] : $order->status);
    }

    /**
     * Scenario M: Kurta 20 % (Offer 1), ₹300 off from ₹3,000 (Offer 2), a Belt free from ₹999 (Offer 3); lines Kurta A × 2,
     * Saree × 2, a Belt (reward), a Red Lehenga. Kurta A 1,198 × 20 % = 239.60; order value 958.40 + 3,998 + 2,499 =
     * 7,455.40 -> 300.00; the Belt 99.50.
     */
    private function scenarioM(array $over = []): array
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $tiers = $this->amountTiers([[3000, 300]]);
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt), $this->item($this->lehenga, 1, null, $this->lehRed)];

        return [$this->saveOrder($items, $over), $items, $kurta, $tiers, $belt];
    }

    /** [the SQL statements, the locks the queries asked for, the transactions begun] while $run runs (see OrderOfferCreateTest). */
    private function watch(callable $run): array
    {
        $connection = DB::connection();
        $grammar = new class($connection) extends SQLiteGrammar {
            public array $locks = [];

            protected function compileLock(Builder $query, $value)
            {
                $this->locks[] = $query->from . ':' . ($value === true ? 'for update' : ($value === false ? 'shared' : (string) $value));

                return parent::compileLock($query, $value);
            }
        };
        $original = $connection->getQueryGrammar();
        $statements = [];
        $transactions = 0;
        DB::listen(function (QueryExecuted $q) use (&$statements) {
            $statements[] = $q->sql;
        });
        $connection->getEventDispatcher()->listen(TransactionBeginning::class, function () use (&$transactions) {
            $transactions++;
        });
        $connection->setQueryGrammar($grammar);
        try {
            $run();
        } finally {
            $connection->setQueryGrammar($original);
        }

        return [$statements, $grammar->locks, $transactions];
    }

    private function sorted(array $map): array
    {
        ksort($map);

        return $map;
    }

    // ================================================================== KEPT

    public function test_an_unchanged_edit_keeps_the_saved_offers_as_saved_without_running_the_engine(): void
    {
        [$order, $items, $kurta, $tiers, $belt] = $this->scenarioM();
        $created = $this->pricing()->price($this->store, $items, null, null, [], now());
        // since the order was saved: the Kurta offer switched off, the tier offer deleted, the reward made harder - no matter
        $kurta->update(['active' => false]);
        $tiers->delete();
        OfferTier::where('offer_id', $belt->id)->update(['min_order_value' => 50000]);
        $spy = $this->spyEngine();
        $priced = $this->priceEdit($this->fresh($order), $this->resubmit($order), ['engine' => $spy]);

        $this->assertTrue($priced['kept']);
        $this->assertSame([], $spy->calls, 'the engine does not run');
        $this->assertSame([
            'lines' => [
                0 => ['offer_id' => $kurta->id, 'discount' => 239.6, 'reward' => false, 'reward_units' => 0],
                1 => ['offer_id' => null, 'discount' => 0.0, 'reward' => false, 'reward_units' => 0],
                2 => ['offer_id' => $belt->id, 'discount' => 99.5, 'reward' => true, 'reward_units' => 1],
                3 => ['offer_id' => null, 'discount' => 0.0, 'reward' => false, 'reward_units' => 0],
            ],
            'item_offers' => [
                ['offer_id' => $kurta->id, 'name' => 'Offer 1', 'type' => 'percent_off', 'discount' => 239.6, 'lines' => [0 => 239.6], 'units' => [], 'saved' => true],
            ],
            'order_offer' => ['offer_id' => $tiers->id, 'name' => 'Offer 2', 'type' => 'amount_off', 'discount' => 300.0, 'tier_min' => 3000.0, 'saved' => true],
            'reward' => ['offer_id' => $belt->id, 'name' => 'Offer 3', 'type' => 'order_reward', 'discount' => 99.5, 'tier_min' => 999.0, 'special_price' => 0.0,
                'lines' => [2 => ['units' => 1, 'discount' => 99.5]], 'saved' => true],
            'suggestions' => [],
            'not_applied' => [],
            'saved_not_applied' => [],
            'ignored_lines' => [],
            'warnings' => [],
            // gross 1,198 + 3,998 + 99.50 + 2,499 = 7,794.50; offers 239.60 + 300 + 99.50 = 639.10
            'totals' => ['gross' => 7794.5, 'manual_discount' => 0.0, 'item_discount' => 239.6, 'order_value' => 7455.4, 'order_discount' => 300.0,
                'reward_discount' => 99.5, 'offer_discount' => 639.1, 'net' => 7155.4],
        ], $priced['result']);
        $this->assertSame($created['fingerprint'], $priced['fingerprint'], 'the fingerprint the order was saved with');
        $this->assertSame([], $priced['errors']);
        $this->assertSame([], $priced['removed']);
        $this->assertCount(0, $priced['models']);
        $this->assertSame([$kurta->id, $tiers->id, $belt->id], $priced['saved']->pluck('offer_id')->all());
    }

    public function test_the_kept_decision_matrix(): void
    {
        [$order] = $this->scenarioM();
        $other = $this->percentOn('products', [$this->dupatta->id], 10);   // offers that apply nowhere here
        $another = $this->percentOn('products', [$this->b->id], 10);
        $sent = $this->resubmit($order);
        $with = fn (int $i, array $set) => array_replace($sent, [$i => array_replace($sent[$i], $set)]);
        $draft = ['status' => 'draft'];
        $cases = [
            // [what, the lines sent, options, the order as it is now, KEPT?]
            ['unchanged', $sent, [], [], true],
            ['"Re-check offers"', $sent, ['recheck' => true], [], false],
            ["a duplicated draft's first save", $sent, [], $draft + ['offers_check_pending' => true], false],
            ['check pending, but not a draft', $sent, [], ['offers_check_pending' => true], true],
            ['provisional, being confirmed', $sent, ['status' => 'confirmed'], $draft + ['offers_provisional' => true], false],
            ['provisional, being delivered', $sent, ['status' => 'delivered'], $draft + ['offers_provisional' => true], false],
            ['provisional, staying a draft', $sent, ['status' => 'draft'], $draft + ['offers_provisional' => true], true],
            ['provisional, being cancelled', $sent, ['status' => 'cancelled'], $draft + ['offers_provisional' => true], true],
            ['provisional, no status given', $sent, ['status' => null], $draft + ['offers_provisional' => true], true],
            ['not provisional, being confirmed', $sent, ['status' => 'confirmed'], $draft, true],
            ['a line added', [...$sent, $this->item($this->c, 1)], [], [], false],
            ['a line removed', array_slice($sent, 0, 3), [], [], false],
            ['two lines swapped', [$sent[1], $sent[0], $sent[2], $sent[3]], [], [], false],
            ['another product', $with(0, ['product_id' => $this->b->id]), [], [], false],
            ['another variant', $with(3, ['variant_id' => $this->lehBlue->id]), [], [], false],
            ['no variant', $with(3, ['variant_id' => null]), [], [], false],
            ['a quantity', $with(1, ['qty' => 3]), [], [], false],
            ['the quantity as text', $with(1, ['qty' => '2']), [], [], true],
            ['a unit price', $with(1, ['unit_price' => 1998.99]), [], [], false],
            ['the price written differently', $with(1, ['unit_price' => 1999]), [], [], true],
            ['a price equal at 2 decimals', $with(1, ['unit_price' => '1999.001']), [], [], true],
            ['a line discount', $with(1, ['line_discount_type' => 'flat', 'line_discount_value' => 10]), [], [], false],
            ['a zero percent discount (none)', $with(1, ['line_discount_type' => 'percent', 'line_discount_value' => 0]), [], [], true],
            ['the reward mark taken off', array_replace($sent, [2 => array_diff_key($sent[2], ['reward' => 0])]), [], [], false],
            ['a reward mark added', $with(1, ['reward' => true]), [], [], false],
            ['the reward mark as "true"', $with(2, ['reward' => 'true']), [], [], true],
            ['a coupon', $sent, ['coupon' => 'SAVE10'], [], false],
            ['the coupon code "0" (no coupon)', $sent, ['coupon' => '0'], [], true],
            ['a manual order discount', $sent, ['discount' => 50], [], false],
            ['a zero manual discount', $sent, ['discount' => '0.00'], [], true],
            ['the saved coupon left off', $sent, [], ['coupon_code' => 'OLD10'], false],
            ['an offer removed', $sent, ['removed' => [$other->id]], [], false],
            ['the same removed offers in another order', $sent, ['removed' => [$another->id, $other->id, (string) $other->id]],
                ['removed_offer_ids' => [$other->id, $another->id]], true],
            ['a removed offer restored', $sent, ['removed' => [$other->id]], ['removed_offer_ids' => [$other->id, $another->id]], false],
        ];
        foreach ($cases as [$what, $lines, $options, $now, $kept]) {
            $spy = $this->spyEngine();
            $priced = $this->priceEdit($this->fresh($order, $now), $lines, $options + ['engine' => $spy]);
            $this->assertSame($kept, $priced['kept'], $what);
            $this->assertCount($kept ? 0 : 1, $spy->calls, "{$what}: the engine runs only off the KEPT path");
            if ($kept) {
                $this->assertSame([], $priced['errors'], "{$what}: the KEPT path never refuses");
            }
        }
    }

    public function test_the_frozen_result_equals_the_engine_on_the_same_saved_offers_and_cart(): void
    {
        $b2g1 = $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);                    // Offer 1
        $saree = $this->percentOn('products', [$this->sareeP->id], 10);                     // Offer 2
        $tiers = $this->amountTiers([[2500, 250]]);                                         // Offer 3
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                            // Offer 4
        // Buy 2 Get 1 on Kurta A × 2 and Kurta C: the cheapest unit (Kurta C) free, 399.00 - the Kurta A line is bought (0.00);
        // Saree 10 % = 199.90; order value 1,198 + 0 + 1,799.10 = 2,997.10 -> 250.00; the Belt free 99.50
        $items = [$this->item($this->a, 2), $this->item($this->c, 1), $this->item($this->sareeP, 1), $this->rewardItem($this->belt)];
        $created = $this->pricing()->price($this->store, $items, null, null, [], now());
        $order = $this->saveOrder($items);
        $sent = $this->resubmit($order);
        $kept = $this->priceEdit($this->fresh($order), $sent);
        $engine = $this->priceEdit($this->fresh($order), $sent, ['recheck' => true]);
        $this->assertTrue($kept['kept']);
        $this->assertFalse($engine['kept']);

        $money = fn (array $priced) => [
            'lines' => $priced['result']['lines'],
            'item_offers' => array_map(fn ($o) => [$o['offer_id'], $o['name'], $o['type'], $o['discount'], $this->sorted($o['lines']), $this->sorted($o['units'])],
                $priced['result']['item_offers']),
            'order_offer' => array_intersect_key($priced['result']['order_offer'], array_flip(['offer_id', 'name', 'type', 'discount', 'tier_min'])),
            'reward' => array_intersect_key($priced['result']['reward'], array_flip(['offer_id', 'name', 'type', 'discount', 'tier_min', 'special_price']))
                + ['lines' => $this->sorted($priced['result']['reward']['lines'])],
            'totals' => $priced['result']['totals'],
            'fingerprint' => $priced['fingerprint'],
        ];
        $expected = [
            'lines' => [
                0 => ['offer_id' => $b2g1->id, 'discount' => 0.0, 'reward' => false, 'reward_units' => 0],
                1 => ['offer_id' => $b2g1->id, 'discount' => 399.0, 'reward' => false, 'reward_units' => 0],
                2 => ['offer_id' => $saree->id, 'discount' => 199.9, 'reward' => false, 'reward_units' => 0],
                3 => ['offer_id' => $belt->id, 'discount' => 99.5, 'reward' => true, 'reward_units' => 1],
            ],
            'item_offers' => [
                [$b2g1->id, 'Offer 1', 'buy_x_get_y', 399.0, [0 => 0.0, 1 => 399.0], [1 => 1]],
                [$saree->id, 'Offer 2', 'percent_off', 199.9, [2 => 199.9], []],
            ],
            'order_offer' => ['offer_id' => $tiers->id, 'name' => 'Offer 3', 'type' => 'amount_off', 'discount' => 250.0, 'tier_min' => 2500.0],
            'reward' => ['offer_id' => $belt->id, 'name' => 'Offer 4', 'type' => 'order_reward', 'discount' => 99.5, 'tier_min' => 999.0, 'special_price' => 0.0,
                'lines' => [3 => ['units' => 1, 'discount' => 99.5]]],
            // gross 1,198 + 399 + 1,999 + 99.50 = 3,695.50; offers 399 + 199.90 + 250 + 99.50 = 948.40
            'totals' => ['gross' => 3695.5, 'manual_discount' => 0.0, 'item_discount' => 598.9, 'order_value' => 2997.1, 'order_discount' => 250.0,
                'reward_discount' => 99.5, 'offer_discount' => 948.4, 'net' => 2747.1],
            'fingerprint' => $created['fingerprint'],
        ];
        $this->assertSame($expected, $money($kept), 'KEPT (frozen)');
        $this->assertSame($expected, $money($engine), 'RE-CHECK (the engine on the saved offers)');
        $this->assertSame($expected, $money($created), 'as created');
        $flags = fn (array $priced) => [...array_column($priced['result']['item_offers'], 'saved'), $priced['result']['order_offer']['saved'], $priced['result']['reward']['saved']];
        $this->assertSame([true, true, true, true], $flags($kept));
        $this->assertSame([true, true, true, true], $flags($engine));
        $this->assertSame([false, false, false, false], $flags($created));
        $this->assertSame([[], [], []], [$engine['result']['not_applied'], $engine['result']['saved_not_applied'], $engine['errors']]);
    }

    // ================================================================== RE-CHECK

    public function test_a_recheck_gives_the_engine_the_saved_offers_first_in_their_saved_order(): void
    {
        [$order, , $kurta, $tiers, $belt] = $this->scenarioM();
        $spy = $this->spyEngine();
        $at = Carbon::parse('2026-12-10 12:00:00');
        $priced = $this->priceEdit($this->fresh($order), $this->resubmit($order), ['recheck' => true, 'engine' => $spy, 'at' => $at, 'removed' => [$tiers->id]]);

        $this->assertCount(1, $spy->calls);
        $options = $spy->calls[0];
        $this->assertSame(['at', 'live_offers', 'exclude_offer_ids', 'order_discount_taken', 'reward_by_reward_line', 'saved_offers'], array_keys($options));
        $this->assertSame($at, $options['at']);
        $this->assertSame([$kurta->id, $tiers->id, $belt->id], $options['live_offers']->pluck('id')->all());
        $this->assertSame([$tiers->id], $options['exclude_offer_ids']);
        $this->assertFalse($options['order_discount_taken']);
        $this->assertTrue($options['reward_by_reward_line']);
        // the saved offers (the removed one left out), rebuilt from their terms, with the tier each was saved with
        $this->assertSame([[$kurta->id, null], [$belt->id, 999.0]], array_map(fn ($s) => [$s['offer']->id, $s['tier_min']], $options['saved_offers']));
        foreach ($options['saved_offers'] as $s) {
            $this->assertInstanceOf(SnapshotOffer::class, $s['offer']);
        }
        $this->assertSame([$tiers->id], $priced['removed']);
        $this->assertNull($priced['result']['order_offer'], 'removed: not applied');
        $this->assertSame([], $priced['result']['saved_not_applied'], 'removed: not reported');
    }

    public function test_a_recheck_keeps_the_saved_terms_after_the_offer_was_edited_switched_off_ended_or_deleted(): void
    {
        $changes = [
            'edited' => fn (Offer $o) => $o->update(['discount_value' => 50]),
            'switched off' => fn (Offer $o) => $o->update(['active' => false]),
            'ended' => fn (Offer $o) => $o->update(['ends_at' => now()->subMinute()]),
            'deleted' => fn (Offer $o) => $o->delete(),
        ];
        foreach ($changes as $what => $change) {
            Offer::query()->delete(); // each case on its own: no offer of an earlier case is left running
            $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
            $name = $kurta->name;
            $order = $this->saveOrder([$this->item($this->a, 2)]);
            $change($kurta);
            // a Kurta C added: still a confirmed order - the saved 20 % covers it too (Q4d): 239.60 + 79.80 = 319.40
            $priced = $this->priceEdit($this->fresh($order), [...$this->resubmit($order), $this->item($this->c, 1)]);
            $this->assertFalse($priced['kept'], $what);
            $this->assertSame([['offer_id' => $kurta->id, 'name' => $name, 'type' => 'percent_off', 'discount' => 319.4,
                'lines' => [0 => 239.6, 1 => 79.8], 'units' => [], 'saved' => true]], $priced['result']['item_offers'], $what);
            $this->assertSame([[], []], [$priced['result']['saved_not_applied'], $priced['result']['not_applied']], $what);
        }
    }

    public function test_confirming_a_provisional_order_drops_the_saved_offers_that_are_no_longer_running(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);                // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                          // Offer 2
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                             // Offer 3
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt)];
        $order = $this->saveOrder($items, ['status' => 'draft']);
        $this->assertTrue($order->offers_provisional, 'offers applied while a draft');
        $sent = $this->resubmit($order);
        $kurta->update(['active' => false]);
        $tiers->delete();
        $belt->update(['name' => 'Belt gift']);                                              // edited, still running

        foreach (['confirmed', 'delivered'] as $status) {
            $priced = $this->priceEdit($this->fresh($order), $sent, ['status' => $status]);
            $this->assertFalse($priced['kept'], "{$status}: checked again although nothing changed");
            $this->assertSame([$kurta->id => 'offer_not_running', $tiers->id => 'offer_not_running'], $priced['result']['saved_not_applied'], $status);
            $this->assertSame([], $priced['result']['item_offers']);
            $this->assertNull($priced['result']['order_offer']);
            $this->assertSame(['offer_id' => null, 'discount' => 0.0, 'reward' => false, 'reward_units' => 0], $priced['result']['lines'][0]);
            // the running reward stays, on its saved terms (and name)
            $reward = $priced['result']['reward'];
            $this->assertSame([$belt->id, 'Offer 3', 99.5, true], [$reward['offer_id'], $reward['name'], $reward['discount'], $reward['saved']]);
            $this->assertSame([], $priced['errors']);
        }

        // staying a draft (or cancelled): nothing is dropped - unchanged it is KEPT, changed it keeps the saved terms
        $this->assertTrue($this->priceEdit($this->fresh($order), $sent, ['status' => 'draft'])['kept']);
        $this->assertTrue($this->priceEdit($this->fresh($order), $sent, ['status' => 'cancelled'])['kept']);
        $changed = $this->priceEdit($this->fresh($order), [...$sent, $this->item($this->c, 1)], ['status' => 'draft']);
        $this->assertFalse($changed['kept']);
        $this->assertSame([], $changed['result']['saved_not_applied']);
        $this->assertSame([$kurta->id, $tiers->id, $belt->id], [$changed['result']['item_offers'][0]['offer_id'], $changed['result']['order_offer']['offer_id'],
            $changed['result']['reward']['offer_id']]);
        // not provisional: confirming re-checks nothing
        $this->assertTrue($this->priceEdit($this->fresh($order, ['offers_provisional' => false]), $sent, ['status' => 'confirmed'])['kept']);

        // the reward ended too: dropped, and its line is refused (Q6)
        $belt->update(['ends_at' => now()]);
        $priced = $this->priceEdit($this->fresh($order), $sent, ['status' => 'confirmed']);
        $this->assertSame([$kurta->id => 'offer_not_running', $tiers->id => 'offer_not_running', $belt->id => 'offer_not_running'],
            $priced['result']['saved_not_applied']);
        $this->assertSame(['items.2.reward' => OrderOfferPricing::REWARD_NOT_EARNED], $priced['errors']);

        // an offer that starts later is not running either; removed offers are neither checked nor reported
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50);                // Offer 4: 50.00
        $kurtaB = $this->percentOn('products', [$this->b->id], 10);                          // Offer 5: 49.90
        $second = $this->saveOrder([$this->item($this->dupatta, 1), $this->item($this->b, 1)], ['status' => 'cancelled']);
        $this->assertTrue($second->offers_provisional);
        $kurtaB->update(['starts_at' => now()->addSecond()]);
        $dupatta->update(['active' => false]);
        $priced = $this->priceEdit($this->fresh($second), $this->resubmit($second), ['status' => 'confirmed']);
        $this->assertSame([$dupatta->id => 'offer_not_running', $kurtaB->id => 'offer_not_running'], $priced['result']['saved_not_applied']);
        $priced = $this->priceEdit($this->fresh($second), $this->resubmit($second), ['status' => 'confirmed', 'removed' => [$dupatta->id]]);
        $this->assertSame([$kurtaB->id => 'offer_not_running'], $priced['result']['saved_not_applied']);
    }

    public function test_u2_a_saved_offer_dropped_on_its_saved_terms_lets_its_live_version_apply(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['min_order_value' => 2000]);   // Offer 1
        // saved: 1,198 + 1,999 = 3,197 reaches the ₹2,000 minimum -> 20 % of 1,198 = 239.60
        $order = $this->saveOrder([$this->item($this->a, 2), $this->item($this->sareeP, 1)]);
        $savedRow = OrderOffer::where('order_id', $order->id)->sole();
        $this->assertSame('239.60', $savedRow->discount_amount);
        $kurta->update(['min_order_value' => null, 'discount_value' => 10]);              // since: no minimum, 10 %

        // the Saree taken out: 1,198 misses the saved ₹2,000 minimum (₹802 short) - dropped; its live version applies: 119.80
        $priced = $this->priceEdit($this->fresh($order), [$this->item($this->a, 2)]);
        $this->assertFalse($priced['kept']);
        $this->assertSame([$kurta->id => 'minimum_not_reached'], $priced['result']['saved_not_applied']);
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Offer 1', 'type' => 'percent_off', 'discount' => 119.8, 'lines' => [0 => 119.8], 'units' => [],
            'saved' => false]], $priced['result']['item_offers']);
        $this->assertSame([['type' => 'reach_minimum', 'offer_id' => $kurta->id, 'missing' => 802.0, 'message' => 'Add ₹802 more to the order for "Offer 1".',
            'saved' => true]], $priced['result']['suggestions']);
        $this->assertSame([], $priced['result']['not_applied']);
        $this->assertNotInstanceOf(SnapshotOffer::class, $priced['models'][$kurta->id], "today's offer: the new terms come from it");

        // written: the same row, by its id, with today's terms and amount
        $writer = new OrderOfferWriter();
        $rows = $writer->rows($priced['result'], $priced['models'], $priced['saved']);
        $this->assertSame(['10.00', null], [$rows[$kurta->id]['terms']['offer']['discount_value'], $rows[$kurta->id]['terms']['offer']['min_order_value']]);
        $this->assertSame(['20.00', '2000.00'], [$savedRow->terms['offer']['discount_value'], $savedRow->terms['offer']['min_order_value']]);
        [$statements] = $this->watch(fn () => $writer->sync($order, $priced['saved'], $rows));
        $this->assertSame(['update "order_offers" set "terms" = ?, "discount_amount" = ?, "updated_at" = ? where "id" = ?'], $statements);
        $this->assertSame([$savedRow->id, '119.80', '10.00'], [OrderOffer::where('order_id', $order->id)->sole()->id,
            OrderOffer::findOrFail($savedRow->id)->discount_amount, OrderOffer::findOrFail($savedRow->id)->terms['offer']['discount_value']]);
    }

    public function test_the_kept_path_never_refuses_a_reward_line_and_a_recheck_refuses_an_unearned_one(): void
    {
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                              // Offer 1
        $order = $this->saveOrder([$this->item($this->sareeP, 1), $this->rewardItem($this->belt)]);
        $belt->delete();
        $sent = $this->resubmit($order);

        $kept = $this->priceEdit($this->fresh($order), $sent);
        $this->assertTrue($kept['kept']);
        $this->assertSame([], $kept['errors']);
        $this->assertSame([$belt->id, 99.5, true], [$kept['result']['reward']['offer_id'], $kept['result']['reward']['discount'], $kept['result']['reward']['saved']]);
        // re-checked as it is: the saved terms still apply - the offer's deletion is not looked at
        $again = $this->priceEdit($this->fresh($order), $sent, ['recheck' => true]);
        $this->assertSame([[], $belt->id, true], [$again['errors'], $again['result']['reward']['offer_id'], $again['result']['reward']['saved']]);
        // changed so that it no longer reaches ₹999 (Kurta C, 399): the reward line is refused
        $changed = $this->priceEdit($this->fresh($order), [$this->item($this->c, 1), $sent[1]]);
        $this->assertSame(['items.1.reward' => OrderOfferPricing::REWARD_NOT_EARNED], $changed['errors']);
        $this->assertSame([$belt->id => 'no_tier_reached'], $changed['result']['saved_not_applied']);
    }

    public function test_a_legacy_order_stays_without_offers_until_its_lines_change(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        // saved before Phase 3: none of the offer columns written
        $orderId = DB::table('orders')->insertGetId(['store_id' => $this->store->id, 'order_number' => 'ORD-0900', 'customer_id' => $this->customer->id,
            'order_date' => '2026-12-02', 'subtotal' => 1198, 'total' => 1198, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert(['order_id' => $orderId, 'store_id' => $this->store->id, 'product_id' => $this->a->id, 'qty' => 2, 'unit_price' => 599,
            'line_total' => 1198, 'created_at' => now(), 'updated_at' => now()]);
        $order = Order::findOrFail($orderId);
        $sent = $this->resubmit($order);

        $spy = $this->spyEngine();
        $kept = $this->priceEdit($this->fresh($order), $sent, ['engine' => $spy]);
        $this->assertTrue($kept['kept'], 'unchanged: no offers after the fact');
        $this->assertSame([], $spy->calls);
        $this->assertSame([0 => ['offer_id' => null, 'discount' => 0.0, 'reward' => false, 'reward_units' => 0]], $kept['result']['lines']);
        $this->assertSame([[], null, null], [$kept['result']['item_offers'], $kept['result']['order_offer'], $kept['result']['reward']]);
        $this->assertSame([1198.0, 1198.0], [$kept['result']['totals']['gross'], $kept['result']['totals']['net']]);
        $this->assertSame('none', $kept['fingerprint']);
        $this->assertCount(0, $kept['saved']);

        // the lines changed (Q4b): today's offers apply - 3 × 599 = 1,797 × 20 % = 359.40
        $changed = $this->priceEdit($this->fresh($order), [array_replace($sent[0], ['qty' => 3])]);
        $this->assertFalse($changed['kept']);
        $this->assertSame([[$kurta->id, 359.4, false]], array_map(fn ($o) => [$o['offer_id'], $o['discount'], $o['saved']], $changed['result']['item_offers']));
        $this->assertSame([], $changed['result']['saved_not_applied']);
    }

    public function test_removed_offers_are_kept_by_saved_row_or_by_store_and_compared_as_a_set(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);               // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                         // Offer 2
        $saree = $this->percentOn('products', [$this->sareeP->id], 5);                     // Offer 3
        // saved with the Saree offer removed: Kurta 239.60; order value 958.40 + 3,998 = 4,956.40 -> 300.00
        $order = $this->saveOrder([$this->item($this->a, 2), $this->item($this->sareeP, 2)], [], [$saree->id]);
        $this->assertSame([$saree->id], $order->removed_offer_ids);
        $sent = $this->resubmit($order);
        $this->assertTrue($this->priceEdit($this->fresh($order), $sent)['kept'], 'the same removed offers');
        $this->assertTrue($this->priceEdit($this->fresh($order), $sent, ['removed' => [(string) $saree->id, $saree->id]])['kept'], 'written differently');

        // Restore: a re-check; the Saree offer applies now (5 % of 3,998 = 199.90) next to the saved Kurta offer
        $restored = $this->priceEdit($this->fresh($order), $sent, ['removed' => []]);
        $this->assertFalse($restored['kept']);
        $this->assertSame([], $restored['removed']);
        $this->assertSame([[$kurta->id, 239.6, true], [$saree->id, 199.9, false]],
            array_map(fn ($o) => [$o['offer_id'], $o['discount'], $o['saved']], $restored['result']['item_offers']));

        // the saved Kurta offer removed too: neither applied nor reported; order value 1,198 + 3,998 = 5,196 keeps the ₹300 off
        $both = $this->priceEdit($this->fresh($order), $sent, ['removed' => [$saree->id, $kurta->id]]);
        $this->assertSame([$kurta->id, $saree->id], $both['removed']);
        $this->assertSame([[], [], []], [$both['result']['item_offers'], $both['result']['saved_not_applied'], $both['result']['not_applied']]);
        $this->assertSame([$tiers->id, 300.0, true], [$both['result']['order_offer']['offer_id'], $both['result']['order_offer']['discount'],
            $both['result']['order_offer']['saved']]);

        // deleted from the store since: still kept as removed (one of this order's saved offers); another store's id is not
        $kurta->delete();
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $theirs = Offer::create(['store_id' => $sibling->id, 'name' => 'Theirs', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 90]);
        $deleted = $this->priceEdit($this->fresh($order), $sent, ['removed' => [$saree->id, $kurta->id, $theirs->id, 999999]]);
        $this->assertSame([$kurta->id, $saree->id], $deleted['removed']);
    }

    public function test_not_running_offers_names_the_saved_offers_that_ended_were_switched_off_or_deleted(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurtaA = $this->percentOn('products', [$this->a->id], 10);                         // Offer 1: 59.90, keeps running
        $saree = $this->percentOn('products', [$this->sareeP->id], 10);                     // Offer 2: 199.90, switched off
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50);                // Offer 3: 50.00, ends
        $belt = $this->percentOn('products', [$this->belt->id], 10);                       // Offer 4: 9.95, starts again later
        $kurtaC = $this->percentOn('products', [$this->c->id], 10);                        // Offer 5: 39.90, deleted
        $order = $this->saveOrder([$this->item($this->a, 1), $this->item($this->sareeP, 1), $this->item($this->dupatta, 1), $this->item($this->belt, 1),
            $this->item($this->c, 1)], ['status' => 'draft']);
        // saved in the engine's order - the biggest saving first
        $this->assertSame([$saree->id, $kurtaA->id, $dupatta->id, $kurtaC->id, $belt->id],
            OrderOffer::where('order_id', $order->id)->orderBy('position')->pluck('offer_id')->all());
        $pricing = $this->pricing();
        $this->assertSame([], $pricing->notRunningOffers($this->store, $this->fresh($order), now()));

        $saree->update(['active' => false]);
        $dupatta->update(['ends_at' => now()]);
        $belt->update(['starts_at' => now()->addSecond()]);
        $kurtaC->delete();
        // in their saved order, by the name the order saved
        $this->assertSame(['Offer 2', 'Offer 3', 'Offer 5', 'Offer 4'], $pricing->notRunningOffers($this->store, $this->fresh($order), now()));
        // judged at the time given: two seconds later the Belt offer has started
        $this->assertSame(['Offer 2', 'Offer 3', 'Offer 5'], $pricing->notRunningOffers($this->store, $this->fresh($order), now()->addSeconds(2)));

        // plain reads: the order's rows, then those offers
        $o = $this->fresh($order);
        [$statements, $locks, $transactions] = $this->watch(fn () => $pricing->notRunningOffers($this->store, $o, now()));
        $this->assertCount(2, $statements);
        $this->assertStringContainsString('from "order_offers"', $statements[0]);
        $this->assertStringContainsString('from "offers"', $statements[1]);
        $this->assertSame([[], 0], [$locks, $transactions]);
        // an order without offers: only its rows are read - none when they are already loaded
        $plain = Order::findOrFail($this->saveOrder([$this->item($this->lehenga, 1, null, $this->lehRed)])->id);
        [$statements] = $this->watch(fn () => $this->assertSame([], $pricing->notRunningOffers($this->store, $plain, now())));
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('from "order_offers"', $statements[0]);
        $plain->load('orderOffers');
        [$statements] = $this->watch(fn () => $this->assertSame([], $pricing->notRunningOffers($this->store, $plain, now())));
        $this->assertSame([], $statements);
    }

    public function test_pricing_an_edit_never_opens_a_transaction_locks_or_writes(): void
    {
        [$order, , $kurta] = $this->scenarioM(['status' => 'draft']);
        $sent = $this->resubmit($order);
        $o = $this->fresh($order);
        $this->assertTrue($o->offers_provisional);
        $kurta->update(['active' => false]);
        $runs = [
            'KEPT' => fn () => $this->priceEdit($o, $sent),
            'RE-CHECK' => fn () => $this->priceEdit($o, $sent, ['recheck' => true]),
            'forced RE-CHECK' => fn () => $this->priceEdit($o, [...$sent, $this->item($this->c, 1)], ['status' => 'confirmed', 'removed' => [999]]),
            'notRunningOffers' => fn () => $this->pricing()->notRunningOffers($this->store, $o, now()),
        ];
        foreach ($runs as $what => $run) {
            [$statements, $locks, $transactions] = $this->watch($run);
            $this->assertNotEmpty($statements, $what);
            $this->assertSame([], $locks, "{$what}: plain reads only");
            $this->assertSame(0, $transactions, $what);
            $this->assertSame([], array_values(array_filter($statements, fn ($sql) => !preg_match('/^\s*select\b/i', $sql))), "{$what}: reads only");
        }
    }

    public function test_the_preview_names_saved_offers_as_applied_and_removed_ones_by_todays_name(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $saree = $this->percentOn('products', [$this->sareeP->id], 10, ['name' => 'Saree 10%']);
        $order = $this->saveOrder([$this->item($this->a, 2), $this->item($this->sareeP, 1)]);
        $kurta->update(['name' => 'Kurta festive']);
        $saree->update(['name' => 'Saree sale']);
        $sent = $this->resubmit($order);

        // KEPT and a re-check that keeps them: the names the order saved them with
        foreach ([[], ['recheck' => true]] as $options) {
            $payload = OrderOfferPricing::previewPayload($this->priceEdit($this->fresh($order), $sent, $options), []);
            $this->assertSame($options === [], $payload['kept']);
            $this->assertEquals((object) [$kurta->id => 'Kurta 20%', $saree->id => 'Saree 10%'], $payload['offer_names']);
            $this->assertSame(['Kurta 20%', 'Saree 10%'], array_column($payload['item_offers'], 'name'));
            $this->assertStringContainsString('"saved_not_applied":{}', json_encode($payload));
        }
        // the Saree offer removed by the staff: listed by today's name; deleted since: by the name the order saved
        $payload = OrderOfferPricing::previewPayload($this->priceEdit($this->fresh($order), $sent, ['removed' => [$saree->id]]), []);
        $this->assertSame([['offer_id' => $saree->id, 'name' => 'Saree sale']], $payload['removed_offers']);
        $saree->delete();
        $payload = OrderOfferPricing::previewPayload($this->priceEdit($this->fresh($order), $sent, ['removed' => [$saree->id]]), []);
        $this->assertSame([['offer_id' => $saree->id, 'name' => 'Saree 10%']], $payload['removed_offers']);
        $this->assertStringNotContainsString('"terms"', json_encode($payload));
    }

    // ================================================================== OrderOfferWriter

    public function test_the_writer_writes_nothing_when_nothing_differs(): void
    {
        [$order] = $this->scenarioM();
        $writer = new OrderOfferWriter();
        foreach (['KEPT' => [], 'RE-CHECK' => ['recheck' => true]] as $what => $options) {
            $priced = $this->priceEdit($this->fresh($order), $this->resubmit($order), $options);
            $rows = $writer->rows($priced['result'], $priced['models'], $priced['saved']);
            $ids = null;
            [$statements, , $transactions] = $this->watch(function () use ($writer, $order, $priced, $rows, &$ids) {
                $ids = $writer->sync($order, $priced['saved'], $rows);
            });
            $this->assertSame([], $statements, "{$what}: no query at all");
            $this->assertSame(0, $transactions);
            $this->assertSame($priced['saved']->mapWithKeys(fn (OrderOffer $row) => [$row->offer_id => $row->id])->all(), $ids, $what);
        }
        // no saved rows and none to write (an order without offers): no query
        [$statements] = $this->watch(fn () => $this->assertSame([], $writer->sync($order, collect(), [])));
        $this->assertSame([], $statements);
    }

    public function test_the_writer_updates_by_primary_key_deletes_by_key_and_inserts_never_by_order(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);               // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                         // Offer 2
        $order = $this->saveOrder([$this->item($this->a, 2), $this->item($this->sareeP, 2)]);
        $saved = OrderOffer::where('order_id', $order->id)->orderBy('position')->get();
        $this->assertSame([[$kurta->id, 'item', 0, '239.60'], [$tiers->id, 'order', 1, '300.00']],
            $saved->map(fn (OrderOffer $r) => [$r->offer_id, $r->kind, $r->position, $r->discount_amount])->all());
        $dupatta = $this->bxgy('products', [$this->dupatta->id], 1, 1);                    // Offer 3: started after the order was saved

        // Kurta A × 3 (1,797 × 20 % = 359.40), the Saree out, Dupatta × 2 (one free: 249.50): order value 1,437.60 + 249.50 =
        // 1,687.10 misses the saved ₹3,000 tier
        $priced = $this->priceEdit($this->fresh($order), [$this->item($this->a, 3), $this->item($this->dupatta, 2)]);
        $this->assertSame([[$kurta->id, 359.4, true], [$dupatta->id, 249.5, false]],
            array_map(fn ($o) => [$o['offer_id'], $o['discount'], $o['saved']], $priced['result']['item_offers']));
        $this->assertSame([$tiers->id => 'no_tier_reached'], $priced['result']['saved_not_applied']);

        $writer = new OrderOfferWriter();
        $rows = $writer->rows($priced['result'], $priced['models'], $priced['saved']);
        $ids = null;
        [$statements, , $transactions] = $this->watch(function () use ($writer, $order, $priced, $rows, &$ids) {
            $ids = $writer->sync($order, $priced['saved'], $rows);
        });
        $this->assertSame(0, $transactions, 'no transaction of its own');
        $this->assertCount(3, $statements);
        // (Eloquent writes an integer key list inline: whereKey() -> whereIntegerInRaw)
        $this->assertSame('delete from "order_offers" where "order_offers"."id" in (' . $saved[1]->id . ')', $statements[0]);
        $this->assertSame('update "order_offers" set "discount_amount" = ?, "updated_at" = ? where "id" = ?', $statements[1]);
        $this->assertStringStartsWith('insert into "order_offers" ', $statements[2]);
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^delete\b.*order_id/i', $sql, 'never a delete by order');
            $this->assertDoesNotMatchRegularExpression('/on conflict|on duplicate|upsert/i', $sql);
        }

        $after = OrderOffer::where('order_id', $order->id)->orderBy('position')->get();
        $this->assertSame([[$kurta->id, $saved[0]->id, 'item', 0, '359.40'], [$dupatta->id, $ids[$dupatta->id], 'item', 1, '249.50']],
            $after->map(fn (OrderOffer $r) => [$r->offer_id, $r->id, $r->kind, $r->position, $r->discount_amount])->all());
        $this->assertSame([$kurta->id => $saved[0]->id, $dupatta->id => $after[1]->id], $ids);
        $this->assertNull(OrderOffer::find($saved[1]->id), 'the tier offer\'s row is gone');
        $this->assertSame($saved[0]->terms, $after[0]->terms, 'a kept offer keeps its saved terms');
        $this->assertSame(OfferSnapshot::terms(Offer::with(['targets', 'getTargets', 'tiers.rewardProduct', 'tiers.rewardVariant'])->findOrFail($dupatta->id)),
            $after[1]->terms);
    }

    public function test_rows_copy_a_kept_offers_saved_terms_and_snapshot_a_new_one(): void
    {
        $b2g1 = $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);                    // Offer 1
        $saree = $this->percentOn('products', [$this->sareeP->id], 10);                     // Offer 2
        $tiers = $this->amountTiers([[2500, 250]]);                                         // Offer 3
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                            // Offer 4
        $order = $this->saveOrder([$this->item($this->a, 2), $this->item($this->c, 1), $this->item($this->sareeP, 1), $this->rewardItem($this->belt)]);
        $saved = OrderOffer::where('order_id', $order->id)->orderBy('position')->get()->keyBy('offer_id');
        // what the order saved: the item offers in the engine's order, then the order offer, then the reward
        $this->assertSame([
            [$b2g1->id, 'item', 0, 'Offer 1', 'buy_x_get_y', null, null, '399.00'],
            [$saree->id, 'item', 1, 'Offer 2', 'percent_off', null, null, '199.90'],
            [$tiers->id, 'order', 2, 'Offer 3', 'amount_off', '2500.00', null, '250.00'],
            [$belt->id, 'reward', 3, 'Offer 4', 'order_reward', '999.00', '0.00', '99.50'],
        ], $saved->values()->map(fn (OrderOffer $r) => [$r->offer_id, $r->kind, $r->position, $r->name, $r->type, $r->tier_min, $r->special_price,
            $r->discount_amount])->all());
        // the lines point at their rows (a bought Buy X Get Y line too, at 0.00)
        $this->assertSame([[$saved[$b2g1->id]->id, '0.00', 0, false], [$saved[$b2g1->id]->id, '399.00', 1, false], [$saved[$saree->id]->id, '199.90', 0, false],
            [$saved[$belt->id]->id, '99.50', 1, true]], $order->items()->orderBy('id')->get()->map(fn (OrderItem $l) => [$l->order_offer_id, $l->offer_discount_amount,
            $l->offer_units, $l->is_reward])->all());

        // since then the Buy 2 Get 1 offer was renamed and made Buy 1 Get 1; a new Dupatta offer runs
        $b2g1->update(['name' => 'Kurta bonanza', 'buy_qty' => 1]);
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50, ['name' => 'Dupatta deal']);
        $priced = $this->priceEdit($this->fresh($order), [...$this->resubmit($order), $this->item($this->dupatta, 1)]);
        $rows = (new OrderOfferWriter())->rows($priced['result'], $priced['models'], $priced['saved']);

        $this->assertSame([$b2g1->id, $saree->id, $dupatta->id, $tiers->id, $belt->id], array_keys($rows));
        $this->assertSame(['offer_id', 'kind', 'position', 'name', 'type', 'terms', 'tier_min', 'special_price', 'discount_amount'], array_keys($rows[$b2g1->id]));
        // kept: the saved name, type and terms, unchanged (Buy 2 Get 1: the same 399.00)
        foreach ([$b2g1->id, $saree->id, $tiers->id, $belt->id] as $id) {
            $this->assertSame([$saved[$id]->name, $saved[$id]->type, $saved[$id]->terms], [$rows[$id]['name'], $rows[$id]['type'], $rows[$id]['terms']]);
        }
        $this->assertSame(['Offer 1', 2], [$rows[$b2g1->id]['terms']['offer']['name'], $rows[$b2g1->id]['terms']['offer']['buy_qty']]);
        // new: today's offer as evaluated
        $this->assertSame(['Dupatta deal', 'amount_off', OfferSnapshot::terms($priced['models'][$dupatta->id])],
            [$rows[$dupatta->id]['name'], $rows[$dupatta->id]['type'], $rows[$dupatta->id]['terms']]);
        // amounts per kind; order value 1,198 + 0 + 1,799.10 + 199.50 = 3,196.60 -> 250.00
        $this->assertSame([
            [OrderOffer::KIND_ITEM, 0, null, null, 399.0],
            [OrderOffer::KIND_ITEM, 1, null, null, 199.9],
            [OrderOffer::KIND_ITEM, 2, null, null, 50.0],
            [OrderOffer::KIND_ORDER, 3, 2500.0, null, 250.0],
            [OrderOffer::KIND_REWARD, 4, 999.0, 0.0, 99.5],
        ], array_values(array_map(fn (array $r) => [$r['kind'], $r['position'], $r['tier_min'], $r['special_price'], $r['discount_amount']], $rows)));
    }

    public function test_an_offer_applied_twice_or_without_its_source_is_a_logic_exception(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $order = $this->saveOrder([$this->item($this->a, 2)]);
        $writer = new OrderOfferWriter();
        $priced = $this->priceEdit($this->fresh($order), $this->resubmit($order), ['recheck' => true]);
        $result = $priced['result'];
        $live = collect([$kurta->id => Offer::with(['targets', 'getTargets', 'tiers.rewardProduct', 'tiers.rewardVariant'])->findOrFail($kurta->id)]);
        $twice = $result;
        $twice['item_offers'][] = $result['item_offers'][0];
        $asOrderToo = $result;
        $asOrderToo['order_offer'] = ['offer_id' => $kurta->id, 'name' => 'x', 'type' => 'percent_off', 'discount' => 1.0, 'tier_min' => null, 'saved' => false];
        $newWithoutModel = $result;
        $newWithoutModel['item_offers'][0]['saved'] = false;
        $row = $priced['saved'][0];
        $copy = fn (array $set) => (new OrderOffer())->forceFill($set + $row->getAttributes());

        $refusals = [
            'applied twice' => fn () => $writer->rows($twice, $live, $priced['saved']),
            'an item offer and the order offer' => fn () => $writer->rows($asOrderToo, $live, $priced['saved']),
            'kept without a saved row' => fn () => $writer->rows($result, $live, collect()),
            'new without the offer judged' => fn () => $writer->rows($newWithoutModel, collect(), $priced['saved']),
            'saved twice' => fn () => $writer->sync($order, collect([$row, $copy(['id' => 999])]), []),
            'a row named for another offer' => fn () => $writer->sync($order, $priced['saved'], [$kurta->id + 1 => ['offer_id' => $kurta->id] + $writer->rows($result, $live, $priced['saved'])[$kurta->id]]),
            "another order's row" => fn () => $writer->sync($order, collect([$copy(['order_id' => $order->id + 1])]), []),
        ];
        foreach ($refusals as $what => $call) {
            [$statements] = $this->watch(function () use ($call, $what) {
                try {
                    $call();
                    $this->fail("{$what}: no LogicException");
                } catch (LogicException $e) {
                    $this->assertNotSame('', $e->getMessage(), $what);
                }
            });
            $this->assertSame([], $statements, "{$what}: refused before any write");
        }
        $this->assertSame(1, OrderOffer::where('order_id', $order->id)->count());
    }

    public function test_the_offer_rows_add_up_to_the_lines_and_the_order_offer(): void
    {
        $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);
        $this->percentOn('products', [$this->sareeP->id], 10);
        $this->amountTiers([[2500, 250]]);
        $this->reward([[999, $this->belt, null, 0, 1]]);
        $orders = [
            $this->saveOrder([$this->item($this->a, 2), $this->item($this->c, 1), $this->item($this->sareeP, 1), $this->rewardItem($this->belt)]),
            $this->saveOrder([$this->item($this->a, 5), $this->item($this->b, 1), $this->item($this->sareeP, 3), $this->rewardItem($this->belt)]),
            $this->saveOrder([$this->item($this->sareeP, 1)], ['coupon_code' => 'SAVE10']),  // the slot taken: no order offer
        ];
        $paise = fn ($amounts) => (int) round(collect($amounts)->sum(fn ($v) => (int) round((float) $v * 100)));
        foreach ($orders as $order) {
            $rows = $paise(OrderOffer::where('order_id', $order->id)->pluck('discount_amount'));
            $lines = $paise(OrderItem::where('order_id', $order->id)->pluck('offer_discount_amount'));
            $this->assertSame($rows, $lines + $paise([$order->offer_discount_amount]), $order->order_number);
            $this->assertGreaterThan(0, $rows);
        }
        // the first order by hand: 399.00 + 199.90 + 250.00 + 99.50 = 948.40 = lines 0 + 399 + 199.90 + 99.50 + order 250
        $this->assertSame(94840, $paise(OrderOffer::where('order_id', $orders[0]->id)->pluck('discount_amount')));
        $this->assertSame('0.00', $orders[2]->offer_discount_amount);
    }

    // ================================================================== OrderLineMatch

    public function test_order_line_match_is_the_rule_for_an_unchanged_line(): void
    {
        $old = new OrderItem(['product_id' => $this->a->id, 'variant_id' => null, 'qty' => 2, 'unit_price' => 599, 'line_discount_type' => null,
            'line_discount_value' => 0]);
        $line = ['product_id' => $this->a->id, 'qty' => 2, 'unit_price' => 599];
        foreach ([[], ['variant_id' => null], ['variant_id' => 0], ['unit_price' => '599.00'], ['unit_price' => 599.004], ['qty' => '2'],
            ['line_discount_type' => 'percent', 'line_discount_value' => 0], ['line_discount_type' => 'flat', 'line_discount_value' => '0.00'],
            ['line_discount_type' => null, 'line_discount_value' => null]] as $same) {
            $this->assertTrue(OrderLineMatch::same($old, $same + $line), json_encode($same));
        }
        foreach ([['qty' => 3], ['unit_price' => 599.01], ['variant_id' => $this->lehRed->id], ['product_id' => $this->b->id],
            ['line_discount_type' => 'flat', 'line_discount_value' => 5], ['line_discount_type' => 'percent', 'line_discount_value' => 5]] as $differs) {
            $this->assertFalse(OrderLineMatch::same($old, $differs + $line), json_encode($differs));
        }
        // a saved discount with no type is flat
        $flat = new OrderItem(['product_id' => $this->a->id, 'qty' => 2, 'unit_price' => 599, 'line_discount_type' => null, 'line_discount_value' => 10]);
        $this->assertTrue(OrderLineMatch::same($flat, $line + ['line_discount_type' => 'flat', 'line_discount_value' => '10.00']));
        $this->assertTrue(OrderLineMatch::same($flat, $line + ['line_discount_value' => 10]));
        $this->assertFalse(OrderLineMatch::same($flat, $line + ['line_discount_type' => 'percent', 'line_discount_value' => 10]));
    }

    // ================================================================== HTTP: OrderController::edit() / update() (step 5)

    private const OFFERS_CHANGED = 'The offers on this order changed after its totals were shown (an offer started, ended, was changed, switched off or removed). '
        . 'Nothing was saved. Check the updated offers and totals, then save again.';

    private const STALE = 'This order was changed by someone else after you opened this page (for example its status or payment). '
        . 'Nothing was saved. Reload the page to see the latest version, then try again.';

    /** Every simple product and variant of the store in stock (100, written without touching updated_at), so M6's check passes. */
    private function stockUp(): void
    {
        DB::table('products')->where('store_id', $this->store->id)->where('type', 'simple')->update(['stock_qty' => 100]);
        DB::table('product_variants')->where('store_id', $this->store->id)->update(['stock_qty' => 100]);
    }

    /** A coupon issued to the fixture customer. */
    private function coupon(string $code, string $type, $value): Coupon
    {
        $coupon = Coupon::create(['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type, 'discount_value' => $value,
            'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $coupon->increment('times_issued');

        return $coupon;
    }

    /** An order created through the order form (POST, with the fingerprint its preview gives), accepted. Confirmed by default. */
    private function createdVia(array $items, array $over = []): Order
    {
        $this->stockUp();
        $fingerprint = $this->pricing()->price($this->store, $items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null,
            $over['removed_offer_ids'] ?? [], now())['fingerprint'];
        $before = (int) Order::max('id');
        $this->post($this->s() . '/orders', $this->orderPayload($items, $over + ['status' => 'confirmed', 'payment_status' => 'pending',
            'offers_fingerprint' => $fingerprint]))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
    }

    /** Scenario M (scenarioM()) created through the order form: [order, items, Kurta 20 %, ₹300 from ₹3,000, the Belt free from ₹999]. */
    private function scenarioMVia(array $over = []): array
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $tiers = $this->amountTiers([[3000, 300]]);
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt), $this->item($this->lehenga, 1, null, $this->lehRed)];

        return [$this->createdVia($items, $over), $items, $kurta, $tiers, $belt];
    }

    /** The edit page's props. */
    private function editProps(Order $order): array
    {
        return json_decode(json_encode($this->get($this->s() . "/orders/{$order->id}/edit")->assertOk()->viewData('page')), true)['props'];
    }

    /**
     * What the edit form submits for the order as it is now: its fields, its lines in id order (reward lines marked), and the
     * version, offers fingerprint and removed offers the edit page gave - then $over.
     */
    private function editForm(Order $order, array $over = []): array
    {
        $o = Order::findOrFail($order->id);
        $props = $this->editProps($o);

        return $over + ['customer_id' => $o->customer_id, 'sales_user_id' => $this->owner->id, 'order_date' => $o->order_date->toDateString(),
            'items' => $this->resubmit($o), 'payment_method' => $o->payment_method, 'payment_status' => $o->payment_status, 'status' => $o->status,
            'notes' => $o->notes, 'discount_type' => $o->discount_type, 'discount_value' => (float) $o->discount_value,
            'shipping_cost' => (float) $o->shipping_cost, 'coupon_code' => $o->coupon_code, 'order_version' => $props['orderVersion'],
            'offers_fingerprint' => $props['offersFingerprint'], 'removed_offer_ids' => array_column($props['removedOffers'], 'offer_id')];
    }

    /** The fingerprint the edit form's preview gives for $form: price() for the order as it is now, with what the form sends. */
    private function previewOf(Order $order, array $form): string
    {
        return $this->pricing()->price($this->store, $form['items'], $form['coupon_code'] ?? null, $form['discount_value'] ?? null,
            $form['removed_offer_ids'] ?? [], now(), Order::findOrFail($order->id), (bool) ($form['recheck_offers'] ?? false), $form['status'])['fingerprint'];
    }

    /** Saves the edit form after its preview: with the fingerprint the preview gives for it. */
    private function saveEdit(Order $order, array $form): TestResponse
    {
        return $this->put($this->s() . "/orders/{$order->id}", ['offers_fingerprint' => $this->previewOf($order, $form)] + $form);
    }

    /** [subtotal, discount_amount, offer_discount_amount, tax_total, shipping_cost, total] as saved. */
    private function header(Order $order): array
    {
        $o = $order->fresh();

        return [$o->subtotal, $o->discount_amount, $o->offer_discount_amount, $o->tax_total, $o->shipping_cost, $o->total];
    }

    /** The order's order_offers rows by position: [kind, offer_id, position, name, type, tier_min, special_price, discount_amount]. */
    private function offerRows(Order $order): array
    {
        return OrderOffer::where('order_id', $order->id)->orderBy('position')->get()
            ->map(fn (OrderOffer $r) => [$r->kind, $r->offer_id, $r->position, $r->name, $r->type, $r->tier_min, $r->special_price, $r->discount_amount])->all();
    }

    /** Its order_offers rows exactly as stored (timestamps included). */
    private function rawOfferRows(Order $order): array
    {
        return DB::table('order_offers')->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Its lines in id order: [line_total, line_discount_amount, tax_amount, the offer (by its row), offer_discount_amount, offer_units, is_reward]. */
    private function lineOffers(Order $order): array
    {
        $rows = OrderOffer::where('order_id', $order->id)->pluck('offer_id', 'id');

        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn (OrderItem $l) => [$l->line_total, $l->line_discount_amount,
            $l->tax_amount, $l->order_offer_id === null ? null : $rows[$l->order_offer_id], $l->offer_discount_amount, $l->offer_units, $l->is_reward])->all();
    }

    /** The invariant: what the order_offers rows took off = the lines' offer discounts + the order's offer discount (in paise). */
    private function assertOfferSums(Order $order): void
    {
        $paise = fn ($amounts) => collect($amounts)->sum(fn ($v) => (int) round((float) $v * 100));
        $this->assertSame($paise(OrderOffer::where('order_id', $order->id)->pluck('discount_amount')),
            $paise(OrderItem::where('order_id', $order->id)->pluck('offer_discount_amount')) + $paise([$order->fresh()->offer_discount_amount]),
            "{$order->order_number}: the offer rows add up to the lines and the order offer");
    }

    /** Every table an order save can write, row by row. */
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

    /** A refused save: exactly these field errors, this top banner (null: none) and nothing written. */
    private function assertRefused(callable $send, array $errors, ?string $banner, string $label): void
    {
        $before = $this->tables();
        $send()->assertRedirect();
        ksort($errors);
        $this->assertSame($errors, $this->fieldErrors(), "{$label}: the field errors");
        $this->assertSame($banner, session('error'), "{$label}: the banner");
        $this->assertSame($before, $this->tables(), "{$label}: nothing written");
    }

    // ------------------------------------------------------------------ the edit page

    public function test_http_the_edit_page_sends_the_offers_of_the_order(): void
    {
        [$order, $items, $kurta, $tiers, $belt] = $this->scenarioMVia();
        $props = $this->editProps($order);

        $this->assertTrue($props['offersActive']);
        $this->assertSame([], $props['removedOffers']);
        // the fingerprint the order was saved with: what the form sends back while nothing the offers depend on changes
        $this->assertSame($this->pricing()->price($this->store, $items, null, null, [], now())['fingerprint'], $props['offersFingerprint']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $props['offersFingerprint']);
        // the order's offers go out without their terms, tier or special price; its lines carry their offer columns
        $this->assertSame([$kurta->id, $tiers->id, $belt->id], array_column($props['order']['order_offers'], 'offer_id'));
        foreach ($props['order']['order_offers'] as $row) {
            $this->assertSame([], array_intersect(['terms', 'tier_min', 'special_price'], array_keys($row)));
        }
        $this->assertSame(['239.60', 0, false], [$props['order']['items'][0]['offer_discount_amount'], $props['order']['items'][0]['offer_units'],
            $props['order']['items'][0]['is_reward']]);
        $this->assertSame(['99.50', 1, true, $props['order']['order_offers'][2]['id']], [$props['order']['items'][2]['offer_discount_amount'],
            $props['order']['items'][2]['offer_units'], $props['order']['items'][2]['is_reward'], $props['order']['items'][2]['order_offer_id']]);
        $this->assertStringNotContainsString('"terms"', json_encode($props));

        // an order without offers in a store that runs none: nothing to check
        Offer::query()->delete();
        $plain = $this->createdVia([$this->item($this->sareeP, 1)]);
        $props = $this->editProps($plain);
        $this->assertSame([false, [], OrderOfferPricing::NO_OFFERS], [$props['offersActive'], $props['removedOffers'], $props['offersFingerprint']]);
        // an order's own saved offers - or removed ones - make the form check offers even so; a removed offer that is gone
        // from the store (and was never saved on the order) is named "Deleted offer"
        $this->assertTrue($this->editProps($order)['offersActive'], 'its saved offers, though the store runs none now');
        DB::table('orders')->where('id', $plain->id)->update(['removed_offer_ids' => json_encode([987654])]);
        $props = $this->editProps($plain);
        $this->assertSame([true, [['offer_id' => 987654, 'name' => 'Deleted offer']], OrderOfferPricing::NO_OFFERS],
            [$props['offersActive'], $props['removedOffers'], $props['offersFingerprint']]);
        DB::table('orders')->where('id', $plain->id)->update(['removed_offer_ids' => null]);
        // a store with an offer that has not ended: checked (a scheduled one too); an ended or switched-off one: not
        foreach ([[['ends_at' => now()->subMinute()], false], [['active' => false], false], [['starts_at' => now()->addDay()], true], [[], true]] as [$set, $active]) {
            Offer::query()->delete();
            $this->percentOn('products', [$this->dupatta->id], 10, $set);
            $this->assertSame($active, $this->editProps($plain)['offersActive'], json_encode($set));
        }
    }

    // ------------------------------------------------------------------ KEPT

    public function test_http_an_edit_that_keeps_the_lines_keeps_the_offers_byte_for_byte(): void
    {
        [$order] = $this->scenarioMVia();
        $offerColumns = fn () => OrderItem::where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn (OrderItem $l) => [$l->order_offer_id, $l->offer_discount_amount, $l->offer_units, $l->is_reward, $l->line_total])->all();
        $rowsBefore = $this->rawOfferRows($order);
        $linesBefore = $offerColumns();
        $this->travel(5)->minutes();
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^(insert into|update|delete from) "order_offers"/', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        // notes, payment and the status changed - nothing the offers depend on: the form sends the page's fingerprint back
        $form = $this->editForm($order, ['notes' => 'Deliver after 5 pm', 'payment_status' => 'paid', 'status' => 'delivered']);
        $this->assertSame($form['offers_fingerprint'], $this->previewOf($order, $form), 'the preview agrees with the page');
        $this->put($this->s() . "/orders/{$order->id}", $form)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([], $writes, 'no order_offers statement at all');
        $this->assertSame($rowsBefore, $this->rawOfferRows($order), 'the rows byte for byte, updated_at included');
        $this->assertSame($linesBefore, $offerColumns(), 'the re-created lines carry the saved offer columns');
        $this->assertSame(['7455.40', '0.00', '300.00', '0.00', '0.00', '7155.40'], $this->header($order));
        $o = $order->fresh();
        $this->assertSame(['delivered', 'paid', 'Deliver after 5 pm', false, false, null],
            [$o->status, $o->payment_status, $o->notes, $o->offers_provisional, $o->offers_check_pending, $o->removed_offer_ids]);
    }

    public function test_http_a_kept_edit_still_swaps_the_coupon_and_changes_shipping_as_before(): void
    {
        $this->stockUp();
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->amountTiers([[2000, 300]]);                       // never applies here: the coupon holds the slot
        $pct = $this->coupon('PCT10', 'percent', 10);
        $flat = $this->coupon('FLAT50', 'flat', 50);
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 1)], ['coupon_code' => 'PCT10']);
        // 958.40 + 1,999 = 2,957.40; 10 % = 295.74; total 2,661.66
        $this->assertSame(['2957.40', '295.74', '0.00', '0.00', '0.00', '2661.66'], $this->header($order));
        $rowsBefore = $this->rawOfferRows($order);

        // the coupon swapped (as OrderCouponOriginalTermsTest 12): the slot stays taken, the lines are the same - KEPT; the old
        // copy released, the new one redeemed on its terms, on the same subtotal after offers: 2,957.40 - 50 = 2,907.40
        $this->put($this->s() . "/orders/{$order->id}", $this->editForm($order, ['coupon_code' => 'FLAT50', 'discount_type' => 'flat', 'discount_value' => 50]))
            ->assertSessionHasNoErrors();
        $this->assertSame(['2957.40', '50.00', '0.00', '0.00', '0.00', '2907.40'], $this->header($order));
        $this->assertSame([null, $order->id], [CouponIssuance::where('coupon_id', $pct->id)->sole()->used_order_id,
            (int) CouponIssuance::where('coupon_id', $flat->id)->sole()->used_order_id]);
        $this->assertSame([0, 1], [(int) $pct->fresh()->times_redeemed, (int) $flat->fresh()->times_redeemed]);
        $this->assertSame($rowsBefore, $this->rawOfferRows($order));

        // shipping: 2,907.40 + 75 = 2,982.40
        $this->put($this->s() . "/orders/{$order->id}", $this->editForm($order, ['shipping_cost' => 75]))->assertSessionHasNoErrors();
        $this->assertSame(['2957.40', '50.00', '0.00', '0.00', '75.00', '2982.40'], $this->header($order));
        $this->assertSame($rowsBefore, $this->rawOfferRows($order));
    }

    public function test_http_an_unchanged_save_works_the_gst_out_again_with_the_order_offers_share(): void
    {
        $p18 = $this->product(['name' => 'Silk 18', 'sku' => 'SILK18', 'tax_rate' => 18, 'selling_price' => 1250]);
        $p5 = $this->product(['name' => 'Cotton 5', 'sku' => 'COTTON5', 'tax_rate' => 5, 'selling_price' => 500]);
        $gift = $this->product(['name' => 'Gift 18', 'sku' => 'GIFT18', 'tax_rate' => 18, 'selling_price' => 150]);
        $this->percentOn('products', [$p18->id], 20);              // 1,250 -> 1,000
        $this->amountTiers([[1000, 300]]);                          // order value 1,500 -> 300
        $this->reward([[1000, $gift, null, 100, 1]]);              // the Gift for 100
        $this->store->setSetting('prices_include_tax', '0');
        $order = $this->createdVia([$this->item($p18, 1), $this->item($p5, 1), $this->rewardItem($gift)]);
        $taxes = fn () => OrderItem::where('order_id', $order->id)->orderBy('id')->pluck('tax_amount')->all();
        // (worked out in OrderOfferCreateTest: shares 187.50 / 93.75 / 18.75 -> GST 146.25 + 20.3125 + 14.625)
        $this->assertSame(['1600.00', '0.00', '300.00', '181.19', '0.00', '1481.19'], $this->header($order));

        // saved with other GST figures (as an order from before H2 would be): an unchanged save works them out again (as
        // OrderGstAfterDiscountTest 192-206) - on the KEPT path, with the order offer's share
        DB::table('orders')->where('id', $order->id)->update(['tax_total' => 288, 'total' => 1588]);
        DB::table('order_items')->where('order_id', $order->id)->update(['tax_amount' => 96]);
        $form = $this->editForm($order);
        $this->assertSame($form['offers_fingerprint'], $this->previewOf($order, $form));
        $this->put($this->s() . "/orders/{$order->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame(['1600.00', '0.00', '300.00', '181.19', '0.00', '1481.19'], $this->header($order));
        $this->assertSame(['146.25', '20.31', '14.63'], $taxes());
    }

    public function test_http_a_kept_edit_keeps_offers_that_were_edited_switched_off_or_deleted_since(): void
    {
        [$order, $items, $kurta, $tiers, $belt] = $this->scenarioMVia();
        $created = $this->pricing()->price($this->store, $items, null, null, [], now())['fingerprint'];
        $rowsBefore = $this->rawOfferRows($order);
        $kurta->update(['discount_value' => 50]);
        $tiers->delete();
        $belt->update(['active' => false]);

        $form = $this->editForm($order, ['notes' => 'still the same order']);
        $this->assertSame($created, $form['offers_fingerprint'], 'the fingerprint it was saved with');
        $this->put($this->s() . "/orders/{$order->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame($rowsBefore, $this->rawOfferRows($order));
        $this->assertSame(['7455.40', '0.00', '300.00', '0.00', '0.00', '7155.40'], $this->header($order));
        $this->assertSame('still the same order', $order->fresh()->notes);
    }

    // ------------------------------------------------------------------ RE-CHECK

    public function test_http_a_recheck_keeps_the_saved_terms_and_they_cover_added_items_q4(): void
    {
        [$order, , $kurta, $tiers, $belt] = $this->scenarioMVia();
        $ids = OrderOffer::where('order_id', $order->id)->orderBy('position')->pluck('id')->all();
        $terms = OrderOffer::where('order_id', $order->id)->orderBy('position')->pluck('terms')->all();
        $kurta->update(['discount_value' => 50]);                                   // since: 50 % - the order keeps its 20 %

        // a Kurta C added: the saved 20 % covers it too - 239.60 + 79.80 = 319.40; order value 958.40 + 3,998 + 2,499 + 319.20 =
        // 7,774.60 -> the saved ₹300; the Belt still free. Subtotal 7,774.60, total 7,474.60.
        $form = $this->editForm($order);
        $form['items'][] = $this->item($this->c, 1);
        $this->saveEdit($order, $form)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(['7774.60', '0.00', '300.00', '0.00', '0.00', '7474.60'], $this->header($order));
        $this->assertSame([
            ['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '319.40'],
            ['order', $tiers->id, 1, 'Offer 2', 'amount_off', '3000.00', null, '300.00'],
            ['reward', $belt->id, 2, 'Offer 3', 'order_reward', '999.00', '0.00', '99.50'],
        ], $this->offerRows($order));
        $this->assertSame($ids, OrderOffer::where('order_id', $order->id)->orderBy('position')->pluck('id')->all(), 'the same rows');
        $this->assertSame($terms, OrderOffer::where('order_id', $order->id)->orderBy('position')->pluck('terms')->all(), 'their saved terms');
        $this->assertSame([
            ['958.40', '0.00', '0.00', $kurta->id, '239.60', 0, false],
            ['3998.00', '0.00', '0.00', null, '0.00', 0, false],
            ['0.00', '0.00', '0.00', $belt->id, '99.50', 1, true],
            ['2499.00', '0.00', '0.00', null, '0.00', 0, false],
            ['319.20', '0.00', '0.00', $kurta->id, '79.80', 0, false],
        ], $this->lineOffers($order));
        $this->assertOfferSums($order);
        $this->assertFalse($order->fresh()->offers_provisional);
    }

    public function test_http_a_saved_offer_that_no_longer_qualifies_gives_way_to_its_current_version_u2(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['min_order_value' => 2000]);  // Offer 1
        // 1,198 + 1,999 = 3,197 reaches the ₹2,000 minimum: 239.60
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 1)]);
        $row = OrderOffer::where('order_id', $order->id)->sole();
        $this->assertSame('239.60', $row->discount_amount);
        $kurta->update(['min_order_value' => null, 'discount_value' => 10]);

        // the Saree taken out: 1,198 misses the saved ₹2,000 minimum - dropped; today's version (10 %, no minimum) applies: 119.80
        $this->saveEdit($order, $this->editForm($order, ['items' => [$this->item($this->a, 2)]]))->assertSessionHasNoErrors();
        $this->assertSame(['1078.20', '0.00', '0.00', '0.00', '0.00', '1078.20'], $this->header($order));
        $after = OrderOffer::where('order_id', $order->id)->sole();
        $this->assertSame([$row->id, '119.80', '10.00', null], [$after->id, $after->discount_amount, $after->terms['offer']['discount_value'],
            $after->terms['offer']['min_order_value']]);
        $this->assertSame([['1078.20', '0.00', '0.00', $kurta->id, '119.80', 0, false]], $this->lineOffers($order));
    }

    public function test_http_a_recheck_lets_running_offers_fill_the_free_slots(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);                // Offer 1
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 1)]);   // 239.60; no other offer then
        $saree = $this->percentOn('products', [$this->sareeP->id], 5);                     // Offer 2: started since
        $tiers = $this->amountTiers([[1000, 200]]);                                          // Offer 3: started since

        // Kurta A × 3: the saved 20 % - 1,797 × 20 % = 359.40; the Saree's line was free: today's 5 % - 99.95; order value
        // 1,437.60 + 1,899.05 = 3,336.65 -> today's ₹200. Subtotal 3,336.65, total 3,136.65.
        $form = $this->editForm($order);
        $form['items'][0]['qty'] = 3;
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['3336.65', '0.00', '200.00', '0.00', '0.00', '3136.65'], $this->header($order));
        $this->assertSame([
            ['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '359.40'],
            ['item', $saree->id, 1, 'Offer 2', 'percent_off', null, null, '99.95'],
            ['order', $tiers->id, 2, 'Offer 3', 'amount_off', '1000.00', null, '200.00'],
        ], $this->offerRows($order));
        $this->assertOfferSums($order);
    }

    public function test_http_a_recheck_reads_the_products_categories_as_they_are_now(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $order = $this->createdVia([$this->item($this->a, 1), $this->item($this->sareeP, 1)]);   // 119.80 on Kurta A; a Saree is no Kurta
        $this->sareeP->update(['category_id' => $this->kurtaCat->id]);                          // since: the Saree moved into Kurta

        // Kurta A × 2 (a re-check): the saved terms say "category Kurta" - and the Saree is in it now: 1,198 × 20 % = 239.60 +
        // 1,999 × 20 % = 399.80 = 639.40; subtotal 958.40 + 1,599.20 = 2,557.60
        $form = $this->editForm($order);
        $form['items'][0]['qty'] = 2;
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['2557.60', '0.00', '0.00', '0.00', '0.00', '2557.60'], $this->header($order));
        $this->assertSame([['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '639.40']], $this->offerRows($order));
    }

    public function test_http_a_better_running_offer_does_not_replace_a_saved_one_that_still_applies(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);                         // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                          // Offer 2
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 2)]);   // 958.40 + 3,998 = 4,956.40 -> 300
        $better = $this->amountTiers([[3000, 500]]);                                         // Offer 3: started since, ₹500

        $form = $this->editForm($order);
        $form['items'][1]['qty'] = 3;                                                        // order value 958.40 + 5,997 = 6,955.40
        $priced = $this->pricing()->price($this->store, $form['items'], null, 0.0, [], now(), Order::findOrFail($order->id), false, 'confirmed');
        $this->assertSame([$better->id => 'kept_saved_offer'], $priced['result']['not_applied']);
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        // the saved ₹300 holds the slot: 6,955.40 - 300 = 6,655.40
        $this->assertSame(['6955.40', '0.00', '300.00', '0.00', '0.00', '6655.40'], $this->header($order));
        $this->assertSame($tiers->id, OrderOffer::where('order_id', $order->id)->where('kind', 'order')->sole()->offer_id);
    }

    public function test_http_a_removed_offer_stays_out_of_later_edits_until_it_is_restored_c3(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);               // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                         // Offer 2
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 2)]);

        // removed by the staff: its row goes, Kurta A at full price; 1,198 + 3,998 = 5,196 keeps the ₹300 -> 4,896
        $this->saveEdit($order, $this->editForm($order, ['removed_offer_ids' => [$kurta->id]]))->assertSessionHasNoErrors();
        $this->assertSame(['5196.00', '0.00', '300.00', '0.00', '0.00', '4896.00'], $this->header($order));
        $this->assertSame([$kurta->id], $order->fresh()->removed_offer_ids);
        $this->assertSame([['order', $tiers->id, 0, 'Offer 2', 'amount_off', '3000.00', null, '300.00']], $this->offerRows($order));

        // the edit page lists it by name; a later edit (Saree × 3) keeps it out: 1,198 + 5,997 = 7,195 - 300 = 6,895
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Offer 1']], $this->editProps($order)['removedOffers']);
        $form = $this->editForm($order);
        $this->assertSame([$kurta->id], $form['removed_offer_ids']);
        $form['items'][1]['qty'] = 3;
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['7195.00', '0.00', '300.00', '0.00', '0.00', '6895.00'], $this->header($order));
        $this->assertSame([$kurta->id], $order->fresh()->removed_offer_ids);
        $this->assertCount(1, $this->offerRows($order));

        // renamed since: listed by today's name; Restore (none removed): it applies again, on today's terms - 239.60; 958.40 +
        // 5,997 = 6,955.40 - 300 = 6,655.40
        $kurta->update(['name' => 'Kurta festive']);
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Kurta festive']], $this->editProps($order)['removedOffers']);
        $this->saveEdit($order, $this->editForm($order, ['removed_offer_ids' => []]))->assertSessionHasNoErrors();
        $this->assertSame(['6955.40', '0.00', '300.00', '0.00', '0.00', '6655.40'], $this->header($order));
        $this->assertNull($order->fresh()->removed_offer_ids);
        $this->assertSame([
            ['item', $kurta->id, 0, 'Kurta festive', 'percent_off', null, null, '239.60'],
            ['order', $tiers->id, 1, 'Offer 2', 'amount_off', '3000.00', null, '300.00'],
        ], $this->offerRows($order));

        // a removed offer deleted from the store since: "Deleted offer"
        $this->saveEdit($order, $this->editForm($order, ['removed_offer_ids' => [$tiers->id]]))->assertSessionHasNoErrors();
        $tiers->delete();
        $this->assertSame([['offer_id' => $tiers->id, 'name' => 'Deleted offer']], $this->editProps($order)['removedOffers']);
    }

    public function test_http_re_check_offers_judges_an_unchanged_order_again(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 2)]);   // 4,956.40; no order offer then
        $tiers = $this->amountTiers([[3000, 300]]);                                               // started since

        // an unchanged save keeps the order as saved (KEPT): no order offer
        $this->put($this->s() . "/orders/{$order->id}", $this->editForm($order))->assertSessionHasNoErrors();
        $this->assertSame(['4956.40', '0.00', '0.00', '0.00', '0.00', '4956.40'], $this->header($order));

        // "Re-check offers": judged again - the saved 20 % stays, today's ₹300 fills the free slot. The page's fingerprint is
        // the KEPT one: refused; the preview's is needed.
        $form = $this->editForm($order, ['recheck_offers' => true]);
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", $form), ['offers' => self::OFFERS_CHANGED], self::OFFERS_CHANGED,
            'a re-check with the fingerprint of the saved offers');
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['4956.40', '0.00', '300.00', '0.00', '0.00', '4656.40'], $this->header($order));
        $this->assertSame([
            ['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60'],
            ['order', $tiers->id, 1, 'Offer 2', 'amount_off', '3000.00', null, '300.00'],
        ], $this->offerRows($order));
    }

    public function test_http_a_kept_coupon_and_m1_work_with_offers(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $pct = $this->coupon('PCT10', 'percent', 10);
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 1)], ['coupon_code' => 'PCT10']);
        $issuance = CouponIssuance::where('coupon_id', $pct->id)->sole();
        $this->assertSame(['2957.40', '295.74', '0.00', '0.00', '0.00', '2661.66'], $this->header($order));
        $pct->update(['discount_value' => 15]);                   // since: 15 % - the order keeps its 10 % (N10)

        // the Saree × 2 (a re-check) with the kept coupon (its code and saved terms, as the form sends them): 958.40 + 3,998 =
        // 4,956.40; 10 % = 495.64; total 4,460.76
        $form = $this->editForm($order);
        $this->assertSame(['PCT10', 'percent', 10.0], [$form['coupon_code'], $form['discount_type'], $form['discount_value']]);
        $form['items'][1]['qty'] = 2;
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['4956.40', '495.64', '0.00', '0.00', '0.00', '4460.76'], $this->header($order));
        $this->assertSame(['PCT10', 'percent', '10.00'], [$order->fresh()->coupon_code, $order->fresh()->discount_type, $order->fresh()->discount_value]);
        $this->assertSame([$order->id, 1], [(int) $issuance->fresh()->used_order_id, (int) $pct->fresh()->times_redeemed]);
        $this->assertSame([['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60']], $this->offerRows($order));

        // M1: cancelled through the form - the copy is released; the order keeps its code, discount and offers (KEPT)
        $this->put($this->s() . "/orders/{$order->id}", $this->editForm($order, ['status' => 'cancelled']))->assertSessionHasNoErrors();
        $this->assertSame([null, 0], [$issuance->fresh()->used_at, (int) $pct->fresh()->times_redeemed]);
        $this->assertSame(['4956.40', '495.64', '0.00', '0.00', '0.00', '4460.76'], $this->header($order));
        $this->assertSame([['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60']], $this->offerRows($order));
        $this->assertFalse($order->fresh()->offers_provisional, 'KEPT: unchanged - the offers were applied during a sale');

        // made active again: the copy is taken back, the offers stay
        $this->put($this->s() . "/orders/{$order->id}", $this->editForm($order, ['status' => 'confirmed']))->assertSessionHasNoErrors();
        $this->assertSame([$order->id, 1], [(int) $issuance->fresh()->used_order_id, (int) $pct->fresh()->times_redeemed]);
        $this->assertSame(['4956.40', '495.64', '0.00', '0.00', '0.00', '4460.76'], $this->header($order));
        $this->assertOfferSums($order);
    }

    // ------------------------------------------------------------------ U1

    public function test_http_confirming_a_provisional_draft_drops_offers_that_stopped_running_and_clears_the_flag_u1(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);       // Offer 1: switched off later
        $tiers = $this->amountTiers([[3000, 300]]);                                 // Offer 2: deleted later
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50);        // Offer 3: ends later
        $saree = $this->percentOn('products', [$this->sareeP->id], 10);           // Offer 4: edited later, still running
        $order = $this->createdVia([$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->item($this->dupatta, 1)], ['status' => 'draft']);
        // as a draft: Saree 399.80, Kurta 239.60, Dupatta 50.00 (the biggest saving first); order value 958.40 + 3,598.20 + 199.50
        // = 4,756.10 -> 300; total 4,456.10 - offers applied while a draft: provisional
        $this->assertSame(['4756.10', '0.00', '300.00', '0.00', '0.00', '4456.10'], $this->header($order));
        $this->assertSame([$saree->id, $kurta->id, $dupatta->id, $tiers->id], array_column($this->offerRows($order), 1));
        $this->assertTrue($order->offers_provisional);
        $sareeRow = OrderOffer::where('order_id', $order->id)->where('offer_id', $saree->id)->sole();
        Carbon::setTestNow('2026-12-10 12:30:00');                                   // later (a write would show in updated_at)
        $kurta->update(['active' => false]);
        $tiers->delete();
        $dupatta->update(['ends_at' => now()->subMinute()]);
        $saree->update(['discount_value' => 50]);

        // confirmed, nothing else changed: judged again on the way - the three that stopped running are dropped, the Saree offer
        // stays on its saved 10 %: 1,198 + 3,598.20 + 249.50 = 5,045.70, no order offer
        $form = $this->editForm($order, ['status' => 'confirmed']);
        $this->assertNotSame($form['offers_fingerprint'], $this->previewOf($order, $form), "the page's draft fingerprint is not the confirmation's");
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['5045.70', '0.00', '0.00', '0.00', '0.00', '5045.70'], $this->header($order));
        $this->assertSame([['item', $saree->id, 0, 'Offer 4', 'percent_off', null, null, '399.80']], $this->offerRows($order));
        $kept = OrderOffer::where('order_id', $order->id)->sole();
        $this->assertSame([$sareeRow->id, $sareeRow->terms, $sareeRow->updated_at->toDateTimeString()], [$kept->id, $kept->terms, $kept->updated_at->toDateTimeString()]);
        $this->assertSame(['confirmed', false], [$order->fresh()->status, $order->fresh()->offers_provisional]);
        $this->assertOfferSums($order);
    }

    public function test_http_a_draft_judged_again_while_it_stays_a_draft_is_provisional_by_its_offers_u1(): void
    {
        $order = $this->createdVia([$this->item($this->a, 2)], ['status' => 'draft']);      // no offers then: not provisional
        $this->assertFalse($order->offers_provisional);
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);                 // started since

        // changed (Kurta A × 3), still a draft: today's offer applies (1,797 × 20 % = 359.40) - provisional now
        $form = $this->editForm($order);
        $form['items'][0]['qty'] = 3;
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['1437.60', true], [$order->fresh()->subtotal, $order->fresh()->offers_provisional]);
        // changed again (× 4: 479.20 off): still provisional
        $form = $this->editForm($order);
        $form['items'][0]['qty'] = 4;
        $this->saveEdit($order, $form)->assertSessionHasNoErrors();
        $this->assertSame(['1916.80', true], [$order->fresh()->subtotal, $order->fresh()->offers_provisional]);
        // the offer removed (a re-check that applies nothing): not provisional any more
        $this->saveEdit($order, $this->editForm($order, ['removed_offer_ids' => [$kurta->id]]))->assertSessionHasNoErrors();
        $this->assertSame(['2396.00', false], [$order->fresh()->subtotal, $order->fresh()->offers_provisional]);
    }

    public function test_http_a_kept_draft_edit_leaves_the_flag_as_it_was_u1(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $provisional = $this->createdVia([$this->item($this->a, 2)], ['status' => 'draft']);
        $this->assertTrue($provisional->offers_provisional);
        $this->put($this->s() . "/orders/{$provisional->id}", $this->editForm($provisional, ['notes' => 'call first']))->assertSessionHasNoErrors();
        $this->assertTrue($provisional->fresh()->offers_provisional, 'a notes-only save: still provisional');

        // a draft saved while the offer was off stays without it, and not provisional, on an unchanged save
        $kurta->update(['active' => false]);
        $plain = $this->createdVia([$this->item($this->a, 2)], ['status' => 'draft']);
        $kurta->update(['active' => true]);
        $this->put($this->s() . "/orders/{$plain->id}", $this->editForm($plain, ['notes' => 'call first']))->assertSessionHasNoErrors();
        $this->assertSame([false, [], '1198.00'], [$plain->fresh()->offers_provisional, $this->offerRows($plain), $plain->fresh()->subtotal]);

        // cancelled through the form, nothing else changed (KEPT): still provisional (it is not confirmed)
        $this->put($this->s() . "/orders/{$provisional->id}", $this->editForm($provisional, ['status' => 'cancelled']))->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', true], [$provisional->fresh()->status, $provisional->fresh()->offers_provisional]);
    }

    // ------------------------------------------------------------------ refusals, Q10

    public function test_http_a_stale_edit_page_is_refused_before_its_offers_are_looked_at_m3(): void
    {
        [$order] = $this->scenarioMVia();
        $form = $this->editForm($order, ['notes' => 'from the old page']);
        // meanwhile someone else marks it paid from the order page
        $this->patch($this->s() . "/orders/{$order->id}/quick", ['status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors();
        $form['offers_fingerprint'] = str_repeat('0', 64);     // its offers would be refused as well
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", $form), ['order_version' => self::STALE], self::STALE, 'a stale page');
    }

    public function test_http_a_form_without_a_fingerprint_is_refused_on_an_order_with_offers_q9(): void
    {
        [$order] = $this->scenarioMVia();
        // a tab opened before offers existed: no fingerprint, no removed offers, no reward marks
        $form = array_diff_key($this->editForm($order, ['notes' => 'old tab']), ['offers_fingerprint' => 0, 'removed_offer_ids' => 0]);
        $form['items'] = array_map(fn (array $line) => array_diff_key($line, ['reward' => 0]), $form['items']);
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", $form), ['offers' => self::OFFERS_CHANGED], self::OFFERS_CHANGED, 'an old tab');
        // the reward marks kept but no fingerprint: refused too
        $form = array_diff_key($this->editForm($order, ['notes' => 'old tab']), ['offers_fingerprint' => 0]);
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", $form), ['offers' => self::OFFERS_CHANGED], self::OFFERS_CHANGED, 'no fingerprint');

        // an order without offers saves without one, as before
        $plain = $this->createdVia([$this->item($this->sareeP, 1)]);
        $form = array_diff_key($this->editForm($plain, ['notes' => 'old tab']), ['offers_fingerprint' => 0, 'removed_offer_ids' => 0]);
        $this->put($this->s() . "/orders/{$plain->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame('old tab', $plain->fresh()->notes);
    }

    public function test_http_update_refuses_like_store_r4_q22a_and_its_own_fields(): void
    {
        [$order] = $this->scenarioMVia();
        $form = $this->editForm($order);
        // R4: a reward line (the Belt) with a line discount - a field error before the order is locked or read
        $r4 = $form;
        $r4['items'][2] = ['line_discount_type' => 'flat', 'line_discount_value' => 10] + $r4['items'][2];
        $transactions = 0;
        DB::connection()->getEventDispatcher()->listen(TransactionBeginning::class, function () use (&$transactions) {
            $transactions++;
        });
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", $r4),
            ['items.2.line_discount_value' => OrderOfferPricing::REWARD_WITH_LINE_DISCOUNT], null, 'R4');
        $this->assertSame(0, $transactions, 'refused before the transaction');
        // at most 1,000 lines; recheck_offers a boolean; at most 100 removed offers, whole numbers, no repeats
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", ['items' => array_fill(0, 1001, $form['items'][1])] + $form),
            ['items' => 'The items field must not have more than 1000 items.'], null, '1,001 lines');
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", ['recheck_offers' => 'yes'] + $form),
            ['recheck_offers' => 'The recheck offers field must be true or false.'], null, 'recheck_offers');
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", ['removed_offer_ids' => range(1, 101)] + $form),
            ['removed_offer_ids' => 'The removed offer ids field must not have more than 100 items.'], null, '101 removed offers');
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$order->id}", ['removed_offer_ids' => [3, 3]] + $form),
            ['removed_offer_ids.0' => 'The removed_offer_ids.0 field has a duplicate value.', 'removed_offer_ids.1' => 'The removed_offer_ids.1 field has a duplicate value.'],
            null, 'a repeated removed offer');
        $this->assertSame(0, $transactions);
    }

    public function test_http_any_successful_save_clears_offers_check_pending_q10(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['active' => false]);
        $draft = $this->createdVia([$this->item($this->a, 2)], ['status' => 'draft']);
        DB::table('orders')->where('id', $draft->id)->update(['offers_check_pending' => true]);   // as duplicate() leaves its copy
        $kurta->update(['active' => true]);

        // the edit page gives no fingerprint: the first save judges the offers again, unchanged lines and all, so the form
        // asks its preview first - without it the save is refused
        $this->assertNull($this->editProps($draft)['offersFingerprint']);
        $form = $this->editForm($draft);
        $this->assertRefused(fn () => $this->put($this->s() . "/orders/{$draft->id}", $form), ['offers' => self::OFFERS_CHANGED], self::OFFERS_CHANGED,
            'no fingerprint on the first save');
        // with the preview's: today's 20 % applies (958.40), the flag is cleared
        $this->saveEdit($draft, $form)->assertSessionHasNoErrors();
        $this->assertSame(['958.40', '0.00', '0.00', '0.00', '0.00', '958.40'], $this->header($draft));
        $this->assertSame([false, true], [$draft->fresh()->offers_check_pending, $draft->fresh()->offers_provisional]);
        // then the page gives a fingerprint again
        $this->assertNotNull($this->editProps($draft)['offersFingerprint']);

        // not a draft: the flag doesn't force a re-check, and any save clears it
        $confirmed = $this->createdVia([$this->item($this->sareeP, 1)]);
        DB::table('orders')->where('id', $confirmed->id)->update(['offers_check_pending' => true]);
        $this->assertSame(OrderOfferPricing::NO_OFFERS, $this->editProps($confirmed)['offersFingerprint']);
        $this->put($this->s() . "/orders/{$confirmed->id}", $this->editForm($confirmed, ['notes' => 'checked']))->assertSessionHasNoErrors();
        $this->assertFalse($confirmed->fresh()->offers_check_pending);
    }
}
