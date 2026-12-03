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
use App\Models\StoreUser;
use App\Models\User;
use App\Services\OfferCalculator;
use App\Services\OrderOfferPricing;
use App\Support\DiscountLimits;
use App\Support\OfferSnapshot;
use App\Support\OrderAmountLimits as Limits;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 3 (create side, no controller wiring yet): App\Services\OrderOfferPricing's static helpers, its
 * price() for a new order, fingerprint() and previewPayload(), provisionalAfterSave(); DiscountLimits::
 * orderDiscountOverSubtotal() and OrderAmountLimits::capacityRefusal()'s offer checks. Step 4 (the "HTTP" tests at the
 * end): OrderController::store() through POST /store/{store}/orders - every offer kind saved, GST, coupons, the order
 * discount slot, R4 / Q6 / Q9 refusals, U1's flag, the H1 re-check, L3, the 1,000-line cap, Q22c, legacy orders.
 * Every expected amount is worked out by hand (₹; paise rounded half up once per discount).
 * Catalogue (as OfferCalculatorTest): Kurta A ₹599, Kurta B ₹499, Kurta C ₹399 (category Kurta), Saree ₹1,999 (Saree),
 * Dupatta ₹249.50 (Dupatta), Belt ₹99.50 (no category), Lehenga (variable, Lehenga): Red ₹2,499, Blue ₹2,999.
 */
class OrderOfferCreateTest extends TestCase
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

    private function percentOrder($pct, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => $pct]);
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

    private function rewardItem(Product $p, int $qty = 1, array $over = []): array
    {
        return $this->item($p, $qty, null, null, $over + ['reward' => true]);
    }

    private function pricing(?OfferCalculator $engine = null): OrderOfferPricing
    {
        return $engine ? new OrderOfferPricing($engine) : app(OrderOfferPricing::class);
    }

    private function price(array $items, ?string $coupon = null, $discountValue = null, array $removed = [], ?OfferCalculator $engine = null): array
    {
        return $this->pricing($engine)->price($this->store, $items, $coupon, $discountValue, $removed, now());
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
     * Runs $run and returns [the SQL statements, the locks the queries asked for, the transactions begun]. SQLite compiles
     * no lock clause, so its log can't show one: the query grammar records them instead.
     */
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

    // ================================================================== static helpers

    public function test_the_manual_line_discount_is_store_and_updates_arithmetic(): void
    {
        $line = fn (array $over) => $over + ['qty' => 3, 'unit_price' => 33.33];
        // percent: qty × unit price × (value / 100), in that order - exactly the save's float: 99.99 × 0.125 = 12.49875
        $this->assertSame(3 * 33.33 * (12.5 / 100), OrderOfferPricing::manualLineDiscount($line(['line_discount_type' => 'percent', 'line_discount_value' => 12.5])));
        $this->assertEqualsWithDelta(12.49875, OrderOfferPricing::manualLineDiscount($line(['line_discount_type' => 'percent', 'line_discount_value' => 12.5])), 1e-9);
        // validated input arrives as strings: the same float
        $this->assertSame(3 * 33.33 * (12.5 / 100), OrderOfferPricing::manualLineDiscount(['qty' => '3', 'unit_price' => '33.33',
            'line_discount_type' => 'percent', 'line_discount_value' => '12.5']));
        // flat: the amount itself (not × qty)
        $this->assertSame(49.5, OrderOfferPricing::manualLineDiscount($line(['line_discount_type' => 'flat', 'line_discount_value' => '49.50'])));
        // Q22c: no type (missing or null) counts as flat - 10.00, not 10 % of 99.99
        $this->assertSame(10.0, OrderOfferPricing::manualLineDiscount($line(['line_discount_value' => 10])));
        $this->assertSame(10.0, OrderOfferPricing::manualLineDiscount($line(['line_discount_type' => null, 'line_discount_value' => '10'])));
        // zero, empty, missing (and what validation refuses) are no discount, for either type
        foreach (['percent', 'flat', null] as $type) {
            foreach ([0, '0', '0.00', 0.0, '', null, -5, 'abc'] as $value) {
                $this->assertSame(0.0, OrderOfferPricing::manualLineDiscount($line(['line_discount_type' => $type, 'line_discount_value' => $value])),
                    json_encode([$type, $value]));
            }
            $this->assertSame(0.0, OrderOfferPricing::manualLineDiscount($line(['line_discount_type' => $type])));
        }
        // a percent line without a numeric quantity / price (a preview row being typed): none, no error
        $this->assertSame(0.0, OrderOfferPricing::manualLineDiscount(['qty' => '', 'unit_price' => 10, 'line_discount_type' => 'percent', 'line_discount_value' => 10]));
    }

    public function test_engine_lines_give_the_engine_the_saved_line_total_to_the_paisa(): void
    {
        // [qty, unit price, type, value, the manual discount the engine gets, the line_total the save writes] - by hand:
        //  3 × 33.33 = 99.99 at 12.5 % = 12.49875 -> line_total money(87.49125) = 87.49 -> 99.99 - 87.49 = 12.50
        //  7 × 99.99 = 699.93 at 33.33 % = 233.286669 -> money(466.643331) = 466.64 -> 233.29
        //  3 × 0.70 = 2.0999999999999996 (float) flat 0.10 -> money(1.9999999999999996) = 2.00 -> 0.10
        //  9,999 × 19.99 = 1,99,880.01 at 7.5 % = 14,991.00075 -> money(1,84,889.00925) = 1,84,889.01 -> 14,991.00
        //  1 × 249.50 at 10 % = 24.95 -> 224.55 -> 24.95
        //  3 × 0.70 no discount -> 2.10 -> 0.00 (never -0.0)
        $cases = [
            [3, 33.33, 'percent', 12.5, 12.5, 87.49],
            [7, 99.99, 'percent', 33.33, 233.29, 466.64],
            [3, 0.7, 'flat', 0.1, 0.1, 2.0],
            [9999, 19.99, 'percent', 7.5, 14991.0, 184889.01],
            [1, 249.5, 'percent', 10, 24.95, 224.55],
            [3, 0.7, null, null, 0.0, 2.1],
        ];
        foreach ($cases as [$qty, $price, $type, $value, $manualDiscount, $lineTotal]) {
            $item = ['product_id' => $this->belt->id, 'qty' => $qty, 'unit_price' => $price, 'line_discount_type' => $type, 'line_discount_value' => $value];
            $label = json_encode($item);
            $line = OrderOfferPricing::engineLines([$item])[0];
            $gross = $qty * $price;
            $manual = OrderOfferPricing::manualLineDiscount($item);

            $this->assertSame($manualDiscount, $line['manual_discount'], $label);
            $this->assertNotSame('-0', (string) $line['manual_discount'], "{$label}: never -0.0 (2.0999999999999996 - 2.10 rounds to it)");
            $this->assertSame(DiscountLimits::money($gross - $manual), $lineTotal, "{$label}: the saved line_total");
            $this->assertSame(DiscountLimits::paise(DiscountLimits::money($gross - $manual)), DiscountLimits::paise($gross - $line['manual_discount']), $label);
            // the engine's own whole paise: qty × unit price less the manual discount = the saved line_total (no offers here)
            $r = app(OfferCalculator::class)->calculate($this->store, [$line]);
            $this->assertSame($lineTotal, $r['totals']['net'], "{$label}: the engine's line amount");
        }
    }

    public function test_engine_lines_are_keyed_by_the_submitted_index_and_read_the_reward_mark(): void
    {
        $lines = OrderOfferPricing::engineLines([
            3 => ['product_id' => $this->a->id, 'variant_id' => null, 'qty' => '2', 'unit_price' => '599.00', 'key' => 'row-a'],
            7 => ['product_id' => $this->lehenga->id, 'variant_id' => $this->lehRed->id, 'qty' => 1, 'unit_price' => 2499, 'reward' => 'true'],
            9 => 'not a line',
            11 => ['qty' => 1],
        ]);
        $this->assertSame([3, 7, 9, 11], array_keys($lines));
        // the client's own key is ignored: positions count
        $this->assertSame(['key' => 3, 'product_id' => $this->a->id, 'variant_id' => null, 'qty' => '2', 'unit_price' => '599.00', 'manual_discount' => 0.0,
            'reward' => false], $lines[3]);
        $this->assertSame(['key' => 7, 'product_id' => $this->lehenga->id, 'variant_id' => $this->lehRed->id, 'qty' => 1, 'unit_price' => 2499,
            'manual_discount' => 0.0, 'reward' => true], $lines[7]);
        $this->assertSame(['key' => 9], $lines[9]);
        $this->assertSame(['key' => 11, 'product_id' => null, 'variant_id' => null, 'qty' => 1, 'unit_price' => null, 'manual_discount' => 0.0, 'reward' => false],
            $lines[11]);

        foreach ([true, 1, '1', 'true'] as $value) {
            $this->assertTrue(OrderOfferPricing::engineLines([['reward' => $value]])[0]['reward'], json_encode($value));
        }
        foreach ([false, 0, '0', 'false', 'yes', 'on', 2, null, 'TRUE'] as $value) {
            $this->assertFalse(OrderOfferPricing::engineLines([['reward' => $value]])[0]['reward'], json_encode($value));
        }
        $this->assertFalse(OrderOfferPricing::engineLines([[]])[0]['reward'], 'no mark');
    }

    public function test_the_order_discount_slot_is_taken_exactly_as_store_and_update_decide(): void
    {
        // !empty($coupon_code) || (!empty($discount_value) && $discount_value > 0)
        $cases = [
            [null, null, false], ['', 0, false], [null, 0, false], [null, '0', false], [null, '0.00', false], [null, -5, false],
            ['SAVE10', null, true], ['', '10', true], [null, 5, true], [null, '0.01', true], ['X', 0, true],
            ['0', null, false],   // the code '0' is empty() in PHP: store() applies no coupon, so the slot stays free
            ['0.00', null, true], // a non-empty code: store() looks the coupon up (and refuses it if there is none)
            ['0', '25', true],
        ];
        foreach ($cases as [$coupon, $value, $taken]) {
            $this->assertSame($taken, OrderOfferPricing::orderDiscountTaken($coupon, $value), json_encode([$coupon, $value]));
        }
    }

    public function test_a_reward_line_with_a_line_discount_is_refused_r4(): void
    {
        $msg = OrderOfferPricing::REWARD_WITH_LINE_DISCOUNT;
        $this->assertSame("A reward item can't also have a line discount. Remove the line discount, or remove the reward.", $msg);
        $items = [
            2 => $this->rewardItem($this->belt, 1, ['line_discount_type' => 'flat', 'line_discount_value' => 10]),
            5 => $this->rewardItem($this->belt, 2, ['line_discount_type' => 'percent', 'line_discount_value' => '10']),
            6 => $this->rewardItem($this->belt, 1, ['line_discount_type' => 'flat', 'line_discount_value' => 0]),
            7 => $this->item($this->a, 1, null, null, ['line_discount_type' => 'flat', 'line_discount_value' => 50]),   // not a reward line
            8 => $this->item($this->belt, 1, null, null, ['reward' => 'true', 'line_discount_value' => '0.00']),
            9 => $this->item($this->belt, 1, null, null, ['reward' => '1', 'line_discount_value' => '5']),           // no type: flat
            10 => $this->rewardItem($this->belt, 1, ['unit_price' => 0, 'line_discount_type' => 'percent', 'line_discount_value' => 10]), // 10 % of 0
        ];
        $this->assertSame(['items.2.line_discount_value' => $msg, 'items.5.line_discount_value' => $msg, 'items.9.line_discount_value' => $msg],
            OrderOfferPricing::rewardManualDiscountErrors($items));
        $this->assertSame([], OrderOfferPricing::rewardManualDiscountErrors([$this->item($this->a, 1), $this->rewardItem($this->belt)]));
        $this->assertSame([], OrderOfferPricing::rewardManualDiscountErrors([]));
    }

    // ================================================================== price() for a new order

    public function test_a_new_order_is_priced_with_todays_running_offers(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);                // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                          // Offer 2
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                             // Offer 3
        $off = $this->percentOrder(50, ['active' => false]);                                 // switched off: not judged
        // Kurta A 2 × 599 = 1,198 × 20 % = 239.60; order value 1,198 - 239.60 + 2 × 1,999 = 4,956.40 (the reward line does
        // not count) -> the ₹3,000 tier: 300.00; the Belt free: 99.50. Gross 1,198 + 3,998 + 99.50 = 5,295.50.
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt)];
        $priced = $this->price($items);

        $this->assertSame(['result', 'models', 'kept', 'removed', 'fingerprint', 'errors', 'saved'], array_keys($priced));
        $this->assertSame([
            'lines' => [
                0 => ['offer_id' => $kurta->id, 'discount' => 239.6, 'reward' => false, 'reward_units' => 0],
                1 => ['offer_id' => null, 'discount' => 0.0, 'reward' => false, 'reward_units' => 0],
                2 => ['offer_id' => $belt->id, 'discount' => 99.5, 'reward' => true, 'reward_units' => 1],
            ],
            'item_offers' => [
                ['offer_id' => $kurta->id, 'name' => 'Offer 1', 'type' => 'percent_off', 'discount' => 239.6, 'lines' => [0 => 239.6], 'units' => [], 'saved' => false],
            ],
            'order_offer' => ['offer_id' => $tiers->id, 'name' => 'Offer 2', 'type' => 'amount_off', 'discount' => 300.0, 'tier_min' => 3000.0, 'saved' => false],
            'reward' => ['offer_id' => $belt->id, 'name' => 'Offer 3', 'type' => 'order_reward', 'discount' => 99.5, 'tier_min' => 999.0, 'special_price' => 0.0,
                'lines' => [2 => ['units' => 1, 'discount' => 99.5]], 'saved' => false],
            'suggestions' => [],
            'not_applied' => [],
            'saved_not_applied' => [],
            'ignored_lines' => [],
            'warnings' => [],
            'totals' => ['gross' => 5295.5, 'manual_discount' => 0.0, 'item_discount' => 239.6, 'order_value' => 4956.4, 'order_discount' => 300.0,
                'reward_discount' => 99.5, 'offer_discount' => 639.1, 'net' => 4656.4],
        ], $priced['result']);
        $this->assertFalse($priced['kept']);
        $this->assertSame([], $priced['removed']);
        $this->assertSame([], $priced['errors']);
        $this->assertInstanceOf(EloquentCollection::class, $priced['saved']);
        $this->assertCount(0, $priced['saved']);
        // models: today's running offers by id (the switched-off one is not running), as loaded - never snapshots
        $this->assertSame([$kurta->id, $tiers->id, $belt->id], $priced['models']->keys()->sort()->values()->all());
        $this->assertNotContains($off->id, $priced['models']->keys()->all());
        foreach ($priced['models'] as $id => $model) {
            $this->assertInstanceOf(Offer::class, $model);
            $this->assertNotInstanceOf(SnapshotOffer::class, $model);
            $this->assertSame($id, $model->id);
            $this->assertTrue($model->relationLoaded('tiers'));
        }
        // the fingerprint, built by hand from the formula: [product, variant, qty, price, manual, reward, offer, discount, units]
        $this->assertSame(hash('sha256', json_encode(['v' => 1, 'taken' => false, 'removed' => [], 'lines' => [
            [$this->a->id, null, 2, 59900, 0, false, $kurta->id, 23960, 0],
            [$this->sareeP->id, null, 2, 199900, 0, false, null, 0, 0],
            [$this->belt->id, null, 1, 9950, 0, true, $belt->id, 9950, 1],
        ], 'order' => [$tiers->id, 30000, 300000], 'reward' => [$belt->id, 9950, 99900, 0]])), $priced['fingerprint']);
    }

    public function test_every_engine_call_gets_the_running_offers_the_removed_ones_the_slot_the_reward_rule_and_the_time(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $tiers = $this->amountTiers([[3000, 300]]);
        $this->percentOrder(50, ['active' => false]);
        $spy = $this->spyEngine();
        $at = Carbon::parse('2026-12-10 12:00:00');
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2)];

        $priced = $this->pricing($spy)->price($this->store, $items, 'SAVE10', null, [$kurta->id], $at);
        $this->assertCount(1, $spy->calls);
        $options = $spy->calls[0];
        $this->assertSame(['at', 'live_offers', 'exclude_offer_ids', 'order_discount_taken', 'reward_by_reward_line'], array_keys($options));
        $this->assertSame($at, $options['at']);
        $this->assertSame([$kurta->id, $tiers->id], $options['live_offers']->pluck('id')->all(), 'every running offer (removed ones are excluded by the engine)');
        $this->assertSame([$kurta->id], $options['exclude_offer_ids']);
        $this->assertTrue($options['order_discount_taken']);
        $this->assertTrue($options['reward_by_reward_line']);
        // a coupon takes the slot: the tier offer is not applied; the removed Kurta offer neither
        $this->assertNull($priced['result']['order_offer']);
        $this->assertSame([], $priced['result']['item_offers']);
        $this->assertSame([$tiers->id => 'order_discount_taken'], $priced['result']['not_applied']);

        $this->pricing($spy)->price($this->store, $items, null, '0.00', [], $at);
        $this->assertFalse($spy->calls[1]['order_discount_taken']);
        $this->assertSame([], $spy->calls[1]['exclude_offer_ids']);
    }

    public function test_the_reward_tier_is_the_one_whose_item_is_on_a_reward_line(): void
    {
        // ₹999+: a Belt free; ₹4,999+: a Kurta A for ₹99
        $offer = $this->reward([[999, $this->belt, null, 0, 1], [4999, $this->a, null, 99, 1]]);
        // order value 2 × 1,999 + 3 × 499 = 5,495 (the Belt reward line does not count): both tiers reached
        $items = [$this->item($this->sareeP, 2), $this->item($this->b, 3), $this->rewardItem($this->belt)];

        // the engine's default rule: the highest tier reached (Kurta A) - not in the order: no reward, Kurta A suggested
        $default = app(OfferCalculator::class)->calculate($this->store, OrderOfferPricing::engineLines($items));
        $this->assertNull($default['reward']);
        $this->assertSame($this->a->id, $default['suggestions'][0]['product_id']);

        // price(): by the reward line - the ₹999 tier, the Belt free (99.50); nothing refused
        $priced = $this->price($items);
        $this->assertSame([$offer->id, 99.5, 999.0, 0.0], [$priced['result']['reward']['offer_id'], $priced['result']['reward']['discount'],
            $priced['result']['reward']['tier_min'], $priced['result']['reward']['special_price']]);
        $this->assertSame(['offer_id' => $offer->id, 'discount' => 99.5, 'reward' => true, 'reward_units' => 1], $priced['result']['lines'][2]);
        $this->assertSame([], $priced['errors']);
    }

    public function test_removed_offers_are_excluded_and_only_this_stores_ones_are_kept(): void
    {
        $kurta20 = $this->percentOn('categories', [$this->kurtaCat->id], 20);              // Offer 1
        $kurta10 = $this->percentOn('categories', [$this->kurtaCat->id], 10);              // Offer 2
        $switchedOff = $this->percentOn('products', [$this->sareeP->id], 50, ['active' => false]);
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $theirs = Offer::create(['store_id' => $sibling->id, 'name' => 'Theirs', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 90]);
        $items = [$this->item($this->a, 1)];

        // ids: whole numbers above 0, no repeats, sorted; another store's offer and an unknown id are dropped; this store's
        // switched-off offer is kept (it is this store's)
        $priced = $this->price($items, null, null, [$switchedOff->id, (string) $kurta20->id, $theirs->id, 999999, 'abc', 0, -3, 2.5, $kurta20->id]);
        $this->assertSame([$kurta20->id, $switchedOff->id], $priced['removed']);
        // the removed 20 % is not judged at all; the 10 % applies: 599 × 10 % = 59.90
        $this->assertSame([[$kurta10->id, 59.9]], array_map(fn ($o) => [$o['offer_id'], $o['discount']], $priced['result']['item_offers']));
        $this->assertSame([], $priced['result']['not_applied']);
        $this->assertNotSame($this->price($items)['fingerprint'], $priced['fingerprint'], 'the removed set is in the fingerprint');

        // at most 100 (the smallest ids): an offer with id 150 is cut off - and so applies
        $far = (new Offer())->forceFill(['id' => 150, 'store_id' => $this->store->id, 'name' => 'Far', 'type' => 'percent_off', 'applies_to' => 'order',
            'discount_value' => 5, 'active' => true, 'priority' => 0]);
        $far->save();
        $priced = $this->price($items, null, null, range(1, 150));
        $this->assertSame(Offer::where('store_id', $this->store->id)->where('id', '<=', 100)->orderBy('id')->pluck('id')->all(), $priced['removed']);
        $this->assertNotContains(150, $priced['removed']);
        $this->assertSame(150, $priced['result']['order_offer']['offer_id']);
    }

    public function test_reward_lines_the_order_does_not_earn_are_refused_q6(): void
    {
        $offer = $this->reward([[999, $this->belt, null, 0, 1]]);
        $notEarned = "This item was added as an offer reward, but the order doesn't qualify for it now. Remove it, make it a normal line, or add more to the order.";
        $this->assertSame($notEarned, OrderOfferPricing::REWARD_NOT_EARNED);

        // order value 399 < 999: the Belt reward line gets nothing
        $priced = $this->price([$this->item($this->c, 1), $this->rewardItem($this->belt)]);
        $this->assertSame(['items.1.reward' => $notEarned], $priced['errors']);
        $this->assertNotSame(OrderOfferPricing::NO_OFFERS, $priced['fingerprint'], 'a reward-marked line is never "no offers"');

        // 1,999 reaches the tier, but it covers 1 Belt of the 3 (keys as submitted)
        $priced = $this->price([4 => $this->item($this->sareeP, 1), 9 => $this->rewardItem($this->belt, 3)]);
        $this->assertSame(['items.9.reward' => 'Only 1 of these get the special price. Change the quantity to 1, or add the other units as a normal line.'],
            $priced['errors']);
        $this->assertSame([$offer->id, 1, 99.5], [$priced['result']['lines'][9]['offer_id'], $priced['result']['lines'][9]['reward_units'], $priced['result']['lines'][9]['discount']]);

        // earned: nothing refused
        $this->assertSame([], $this->price([$this->item($this->sareeP, 1), $this->rewardItem($this->belt)])['errors']);
        // a reward mark on an item that is no tier's reward
        $this->assertSame(['items.1.reward' => $notEarned], $this->price([$this->item($this->sareeP, 1), $this->rewardItem($this->dupatta)])['errors']);
        // R4 (a reward line with a line discount) is refused on its own (rewardManualDiscountErrors), not as "not earned"
        $r4 = [$this->item($this->sareeP, 1), $this->rewardItem($this->belt, 1, ['line_discount_type' => 'flat', 'line_discount_value' => 10])];
        $this->assertSame([], $this->price($r4)['errors']);
        $this->assertSame(['items.1.line_discount_value' => OrderOfferPricing::REWARD_WITH_LINE_DISCOUNT], OrderOfferPricing::rewardManualDiscountErrors($r4));
    }

    public function test_lines_the_engine_cannot_use_are_ignored_without_an_error(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        // a preview may send rows still being typed (a row that is not even a list of fields counts as one without a quantity)
        $priced = $this->price([$this->item($this->a, 1), 'junk', ['product_id' => 999999, 'qty' => 1, 'unit_price' => 10], ['qty' => 'abc', 'reward' => true]]);
        $this->assertSame([1 => 'invalid_quantity', 2 => 'unknown_product', 3 => 'invalid_quantity'], $priced['result']['ignored_lines']);
        $this->assertSame([0], array_keys($priced['result']['lines']));
        $this->assertSame(119.8, $priced['result']['lines'][0]['discount']);
        $this->assertSame([], $priced['errors'], 'an ignored reward row is not judged');
    }

    public function test_pricing_a_new_order_never_opens_a_transaction_locks_or_writes(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->amountTiers([[3000, 300]]);
        $this->reward([[999, $this->belt, null, 0, 1]]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt)];

        // the harness sees locks
        [, $locks] = $this->watch(fn () => [Offer::query()->lockForUpdate()->get(), Product::query()->sharedLock()->get()]);
        $this->assertSame(['offers:for update', 'products:shared'], $locks);

        [$statements, $locks, $transactions] = $this->watch(fn () => $this->price($items, null, null, [1, 2]));
        $this->assertNotEmpty($statements);
        $this->assertSame([], $locks, 'plain reads only');
        $this->assertSame(0, $transactions);
        $this->assertSame([], array_values(array_filter($statements, fn ($sql) => !preg_match('/^\s*select\b/i', $sql))), 'reads only');
    }

    // ================================================================== fingerprint()

    public function test_the_fingerprint_is_none_without_applied_offers_or_reward_marks(): void
    {
        $empty = ['lines' => [], 'item_offers' => [], 'order_offer' => null, 'reward' => null];
        $this->assertSame('none', OrderOfferPricing::NO_OFFERS);
        $this->assertSame('none', OrderOfferPricing::fingerprint([], $empty, false, []));
        // the slot and removed offers alone don't count: nothing applies
        $this->assertSame('none', OrderOfferPricing::fingerprint([], $empty, true, [5]));

        // no offers in the store
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 1)];
        $this->assertSame('none', $this->price($items)['fingerprint']);
        // offers that don't apply to this order
        $this->percentOn('products', [$this->dupatta->id], 20);
        $this->assertSame('none', $this->price($items)['fingerprint']);
        $this->assertSame('none', $this->price($items, 'SAVE10', 25, [1])['fingerprint']);
        // a reward-marked line with nothing applied: a real fingerprint
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->price([...$items, $this->rewardItem($this->belt)])['fingerprint']);
        // an offer applies: a real fingerprint
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->price($items)['fingerprint']);
    }

    public function test_the_fingerprint_is_stable_and_ignores_line_keys_and_names(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->amountTiers([[3000, 300]]);
        $this->reward([[999, $this->belt, null, 0, 1]]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt)];
        $priced = $this->price($items);

        $this->assertSame($priced['fingerprint'], $this->price($items)['fingerprint'], 'the same order twice');
        // other submitted keys (and a client 'key' on each row): the same - positions count, keys are not hashed
        $rekeyed = [5 => $items[0] + ['key' => 'x1'], 9 => $items[1] + ['key' => 'x2'], 12 => $items[2] + ['key' => 'x3']];
        $this->assertSame($priced['fingerprint'], $this->price($rekeyed)['fingerprint']);
        // names, hints and 'saved' flags are not hashed
        $result = $priced['result'];
        $result['item_offers'][0]['name'] = 'Renamed';
        $result['suggestions'] = [['type' => 'reach_tier', 'offer_id' => 1, 'message' => 'x']];
        $result['order_offer']['saved'] = true;
        $this->assertSame($priced['fingerprint'], OrderOfferPricing::fingerprint(OrderOfferPricing::engineLines($items), $result, false, []));
    }

    public function test_the_fingerprint_changes_with_any_line_discount_slot_or_removed_offer(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->amountTiers([[3000, 300]]);
        $this->reward([[999, $this->belt, null, 0, 1]]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt)];
        $priced = $this->price($items);
        $lines = OrderOfferPricing::engineLines($items);
        $result = $priced['result'];
        $base = OrderOfferPricing::fingerprint($lines, $result, false, []);
        $this->assertSame($priced['fingerprint'], $base);

        $line = fn (int $i, array $set) => array_replace($lines, [$i => array_replace($lines[$i], $set)]);
        $out = fn (callable $change) => (function () use ($result, $change) {
            $r = $result;
            $change($r);

            return $r;
        })();
        $swapped = [0 => ['key' => 0] + $lines[1], 1 => ['key' => 1] + $lines[0], 2 => $lines[2]];
        $swappedResult = $out(fn (&$r) => $r['lines'] = [0 => $result['lines'][1], 1 => $result['lines'][0], 2 => $result['lines'][2]]);
        $variants = [
            'a quantity' => [$line(0, ['qty' => 3]), $result, false, []],
            'a unit price' => [$line(1, ['unit_price' => 1998.99]), $result, false, []],
            'a manual line discount' => [$line(1, ['manual_discount' => 0.01]), $result, false, []],
            'a product' => [$line(1, ['product_id' => $this->b->id]), $result, false, []],
            'a variant' => [$line(1, ['variant_id' => $this->lehRed->id]), $result, false, []],
            'a reward mark' => [$line(1, ['reward' => true]), $out(fn (&$r) => $r['lines'][1]['reward'] = true), false, []],
            'the line order' => [$swapped, $swappedResult, false, []],
            'a line\'s offer discount' => [$lines, $out(fn (&$r) => $r['lines'][0]['discount'] = 239.61), false, []],
            'a line\'s offer' => [$lines, $out(fn (&$r) => $r['lines'][1]['offer_id'] = $kurta->id), false, []],
            'reward units' => [$lines, $out(fn (&$r) => $r['lines'][2]['reward_units'] = 2), false, []],
            'the order offer\'s amount' => [$lines, $out(fn (&$r) => $r['order_offer']['discount'] = 300.01), false, []],
            'the order offer\'s tier' => [$lines, $out(fn (&$r) => $r['order_offer']['tier_min'] = 2999.0), false, []],
            'no order offer' => [$lines, $out(fn (&$r) => $r['order_offer'] = null), false, []],
            'the reward amount' => [$lines, $out(fn (&$r) => $r['reward']['discount'] = 99.49), false, []],
            'the reward tier' => [$lines, $out(fn (&$r) => $r['reward']['tier_min'] = 1000.0), false, []],
            'the special price' => [$lines, $out(fn (&$r) => $r['reward']['special_price'] = 0.01), false, []],
            'the slot taken' => [$lines, $result, true, []],
            'a removed offer' => [$lines, $result, false, [7]],
        ];
        $seen = [$base => 'base'];
        foreach ($variants as $what => [$l, $r, $taken, $removed]) {
            $fingerprint = OrderOfferPricing::fingerprint($l, $r, $taken, $removed);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint, $what);
            $this->assertArrayNotHasKey($fingerprint, $seen, "{$what} changes the fingerprint (same as " . ($seen[$fingerprint] ?? '') . ')');
            $seen[$fingerprint] = $what;
        }
    }

    // ================================================================== previewPayload()

    public function test_the_preview_payload_is_a_whitelist_and_its_maps_are_json_objects(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%']);
        $tiers = $this->amountTiers([[3000, 300], [6000, 600]], ['name' => 'Big order']);
        $belt = $this->reward([[999, $this->belt, null, 0, 1]], ['name' => 'Free belt']);
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50, ['name' => 'Dupatta deal']);
        $saree = $this->percentOn('products', [$this->sareeP->id], 5, ['name' => 'Saree 5%']);
        $old = $this->percentOrder(30, ['name' => 'Old deal', 'active' => false]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt), ['product_id' => 999999, 'qty' => 1, 'unit_price' => 5]];
        $priced = $this->price($items, null, null, [$saree->id, $old->id]);
        // 4,956.40: the ₹3,000 tier, ₹1,043.60 short of the ₹6,000 one; no Dupatta; Saree 5 % and Old deal removed
        $this->assertSame([$saree->id, $old->id], $priced['removed']);

        $payload = OrderOfferPricing::previewPayload($priced, [$old->id => 'Old deal']);
        $this->assertSame(['fingerprint', 'kept', 'lines', 'item_offers', 'order_offer', 'reward', 'suggestions', 'warnings', 'not_applied', 'saved_not_applied',
            'ignored_lines', 'offer_names', 'removed_offers', 'errors', 'checked_at'], array_keys($payload));
        $this->assertSame($priced['fingerprint'], $payload['fingerprint']);
        $this->assertFalse($payload['kept']);
        $this->assertSame('2026-12-10T12:00:00+00:00', $payload['checked_at']);

        $json = json_encode($payload);
        foreach (['cost_price', '"terms"', 'stock_qty', '"totals"', '"models"', '"saved":[', 'store_id', '"tiers"', '"targets"', 'selling_price'] as $never) {
            $this->assertStringNotContainsString($never, $json, "{$never} never goes out");
        }
        // maps are objects ({} when empty), lists are lists
        foreach (['"saved_not_applied":{}', '"errors":{}', '"warnings":[]', '"lines":{"0":{', '"units":{}', '"ignored_lines":{"3":"unknown_product"}'] as $fragment) {
            $this->assertStringContainsString($fragment, $json);
        }
        $decoded = json_decode($json);
        foreach (['lines', 'not_applied', 'saved_not_applied', 'ignored_lines', 'offer_names', 'errors'] as $map) {
            $this->assertIsObject($decoded->{$map}, $map);
        }
        $this->assertIsObject($decoded->item_offers[0]->lines);
        $this->assertIsObject($decoded->reward->lines);
        $this->assertIsArray($decoded->suggestions);
        $this->assertIsArray($decoded->removed_offers);

        $this->assertSame(['offer_id' => $kurta->id, 'name' => 'Kurta 20%', 'type' => 'percent_off', 'discount' => 239.6, 'saved' => false],
            array_diff_key((array) $payload['item_offers'][0], ['lines' => 0, 'units' => 0]));
        $this->assertEquals((object) [0 => 239.6], $payload['item_offers'][0]['lines']);
        $this->assertSame(['offer_id' => $tiers->id, 'name' => 'Big order', 'type' => 'amount_off', 'discount' => 300.0, 'tier_min' => 3000.0, 'saved' => false],
            $payload['order_offer']);
        $this->assertSame([['type' => 'reach_tier', 'offer_id' => $tiers->id, 'missing' => 1043.6, 'tier_min' => 6000.0, 'tier_discount' => 600.0,
            'message' => 'Add ₹1,043.60 more to get ₹600 off ("Big order").']], $payload['suggestions']);
        $this->assertEquals((object) [$dupatta->id => 'no_matching_items'], $payload['not_applied']);
        // every offer the payload mentions is named: applied as applied, today's names, the caller's name for a removed offer
        // that is not running
        $this->assertEquals((object) [$kurta->id => 'Kurta 20%', $tiers->id => 'Big order', $belt->id => 'Free belt', $dupatta->id => 'Dupatta deal',
            $saree->id => 'Saree 5%', $old->id => 'Old deal'], $payload['offer_names']);
        $this->assertSame([['offer_id' => $saree->id, 'name' => 'Saree 5%'], ['offer_id' => $old->id, 'name' => 'Old deal']], $payload['removed_offers']);

        // without the caller's name, a removed offer that is not running has no name here
        $this->assertSame(['offer_id' => $old->id, 'name' => 'Deleted offer'], OrderOfferPricing::previewPayload($priced, [])['removed_offers'][1]);
        // the reward errors go out as an object too
        $refused = $this->price([$this->item($this->c, 1), $this->rewardItem($this->belt)]);
        $this->assertStringContainsString('"errors":{"items.1.reward":', json_encode(OrderOfferPricing::previewPayload($refused, [])));
    }

    // ================================================================== DiscountLimits::orderDiscountOverSubtotal()

    public function test_the_manual_order_discount_is_checked_again_on_the_subtotal_after_offers(): void
    {
        $over = fn (float $subtotal) => DiscountLimits::subtotalExceeded($subtotal);
        $this->assertSame("The order discount can't be more than the subtotal (₹4,656.40).", $over(4656.4));
        $cases = [
            ['flat', 100, 100.0, null],
            ['flat', 100.01, 100.0, $over(100.0)],
            [null, 100.01, 100.0, $over(100.0)],              // no type counts as flat
            ['percent', 150, 100.0, null],                     // a percentage always fits here (errors() keeps it <= 100 %)
            ['flat', 0, 0.0, null],
            ['flat', '0.00', 50.0, null],
            ['flat', null, 10.0, null],
            ['flat', '99.90', 3 * 33.30, null],                // 99.89999999999999 is 9,990 paise: at the limit
            ['flat', '99.91', 3 * 33.30, $over(99.9)],
            ['flat', '4656.40', 4656.4, null],
            ['flat', '4656.41', 4656.4, $over(4656.4)],
            ['flat', '1000000000000', 99.5, $over(99.5)],
        ];
        foreach ($cases as [$type, $value, $subtotal, $expected]) {
            $this->assertSame($expected, DiscountLimits::orderDiscountOverSubtotal($type, $value, $subtotal), json_encode([$type, $value, $subtotal]));
        }
    }

    // ================================================================== OrderAmountLimits::capacityRefusal()

    public function test_the_capacity_check_covers_the_offer_amounts_after_the_existing_ones(): void
    {
        $fits = ['subtotal' => 100, 'discount_value' => 0, 'discount_amount' => 0, 'tax_total' => 18, 'shipping_cost' => 0, 'total' => 118];
        $line = ['line_total' => 100, 'tax_amount' => 18, 'line_discount_amount' => 0, 'line_discount_value' => 0, 'unit_price' => 100, 'qty' => 1];
        $lineOver = fn (string $what) => ['errors' => ['items.0.qty' => Limits::lineTooLarge($what)], 'banner' => 'Item 1: ' . Limits::lineTooLarge($what)];
        $orderOver = fn (string $what) => ['errors' => [Limits::ORDER_KEY => Limits::orderTooLarge($what)], 'banner' => Limits::orderTooLarge($what)];

        // each new amount: at its column's capacity it fits, a paisa more is refused (named "discount")
        $atCapacity = [['offer_discount_amount', 9999999999.99, 10000000000.00], ['offer_units', 2147483647, 2147483647.01], ['offer_units', 2147483647, 2147483648]];
        foreach ($atCapacity as [$field, $max, $overMax]) {
            $this->assertNull(Limits::capacityRefusal([$line + [$field => $max]], $fits), "line {$field} at capacity");
            $this->assertSame($lineOver('discount'), Limits::capacityRefusal([$line + [$field => $overMax]], $fits), "line {$field} over");
        }
        $this->assertNull(Limits::capacityRefusal([$line], $fits + ['offer_discount_amount' => 9999999999.99]));
        $this->assertSame($orderOver('discount'), Limits::capacityRefusal([$line], $fits + ['offer_discount_amount' => 10000000000.00]));
        $this->assertNull(Limits::capacityRefusal([$line], $fits, [12 => ['discount_amount' => 9999999999.99], 15 => ['discount_amount' => 0]]));
        $this->assertSame($orderOver('discount'), Limits::capacityRefusal([$line], $fits, [12 => ['discount_amount' => 1], 15 => ['discount_amount' => 10000000000.00]]));
        $this->assertSame($orderOver('discount'), Limits::capacityRefusal([$line], $fits, [['discount_amount' => INF]]));
        $this->assertSame($lineOver('discount'), Limits::capacityRefusal([$line + ['offer_discount_amount' => NAN]], $fits));
        // a later line: its own key and banner number
        $this->assertSame(['errors' => ['items.1.qty' => Limits::lineTooLarge('discount')], 'banner' => 'Item 2: ' . Limits::lineTooLarge('discount')],
            Limits::capacityRefusal([$line, $line + ['offer_discount_amount' => 10000000000]], $fits));

        // the existing checks come first
        $this->assertSame($lineOver('total'), Limits::capacityRefusal([['line_total' => 10000000000, 'offer_discount_amount' => 10000000000] + $line], $fits));
        $this->assertSame($orderOver('total'), Limits::capacityRefusal([$line], ['total' => 10000000000, 'offer_discount_amount' => 10000000000] + $fits));
        // a line refusal and an order refusal together: the line's message in the banner (as before)
        $both = Limits::capacityRefusal([$line + ['offer_units' => 3000000000]], $fits, [['discount_amount' => 10000000000]]);
        $this->assertSame(['items.0.qty' => Limits::lineTooLarge('discount'), Limits::ORDER_KEY => Limits::orderTooLarge('discount')], $both['errors']);
        $this->assertSame('Item 1: ' . Limits::lineTooLarge('discount'), $both['banner']);
    }

    public function test_capacity_calls_without_offer_amounts_answer_exactly_as_before(): void
    {
        $fits = ['subtotal' => 100, 'discount_value' => 0, 'discount_amount' => 0, 'tax_total' => 18, 'shipping_cost' => 0, 'total' => 118];
        $line = ['line_total' => 100, 'tax_amount' => 18, 'line_discount_amount' => 0, 'line_discount_value' => 0, 'unit_price' => 100, 'qty' => 1];
        $cases = [
            [[$line], $fits, null],
            [[['line_total' => 9999999999.99, 'tax_amount' => 99999999.99, 'line_discount_amount' => 99999999.99, 'line_discount_value' => 99999999.99,
                'unit_price' => 99999999.99, 'qty' => 2147483647]], ['subtotal' => 9999999999.99, 'discount_value' => 99999999.99, 'discount_amount' => 9999999999.99,
                'tax_total' => 9999999999.99, 'shipping_cost' => 9999999999.99, 'total' => 9999999999.99], null],
            [[$line], ['discount_amount' => 10000000000] + $fits, ['errors' => [Limits::ORDER_KEY => Limits::orderTooLarge('discount')], 'banner' => Limits::orderTooLarge('discount')]],
            [[$line], ['tax_total' => 10000000000] + $fits, ['errors' => [Limits::ORDER_KEY => Limits::orderTooLarge('total')], 'banner' => Limits::orderTooLarge('total')]],
            [[['qty' => 3000000000] + $line], $fits, ['errors' => ['items.0.qty' => Limits::lineTooLarge('total')], 'banner' => 'Item 1: ' . Limits::lineTooLarge('total')]],
            [[['tax_amount' => -INF] + $line], $fits, ['errors' => ['items.0.qty' => Limits::lineTooLarge('GST')], 'banner' => 'Item 1: ' . Limits::lineTooLarge('GST')]],
            [['a' => ['line_discount_value' => 100000000] + $line], $fits, ['errors' => ['items.a.qty' => Limits::lineTooLarge('discount')], 'banner' => 'Item a: ' . Limits::lineTooLarge('discount')]],
            [[], [], null],
        ];
        foreach ($cases as $n => [$lines, $order, $expected]) {
            $this->assertSame($expected, Limits::capacityRefusal($lines, $order), "case {$n}");
            $this->assertSame($expected, Limits::capacityRefusal($lines, $order, []), "case {$n} with no offers");
        }
        $this->assertSame(['unit_price_max' => 1000000, 'shipping_max' => 100000, 'qty_max' => 10000, 'notes_max' => 2000], Limits::forForm(), 'forForm() unchanged');
    }

    // ================================================================== provisionalAfterSave()

    public function test_the_provisional_flag_after_a_save_u1(): void
    {
        // [new status, KEPT path, was provisional, has applied offers, => provisional after the save]
        $table = [
            ['draft', false, false, false, false], ['draft', false, false, true, true], ['draft', false, true, false, false], ['draft', false, true, true, true],
            ['draft', true, false, false, false], ['draft', true, false, true, false], ['draft', true, true, false, true], ['draft', true, true, true, true],
            ['cancelled', false, false, false, false], ['cancelled', false, false, true, true], ['cancelled', false, true, false, false], ['cancelled', false, true, true, true],
            ['cancelled', true, false, false, false], ['cancelled', true, false, true, false], ['cancelled', true, true, false, true], ['cancelled', true, true, true, true],
            ['confirmed', false, false, false, false], ['confirmed', false, false, true, false], ['confirmed', false, true, false, false], ['confirmed', false, true, true, false],
            ['confirmed', true, false, false, false], ['confirmed', true, false, true, false], ['confirmed', true, true, false, false], ['confirmed', true, true, true, false],
            ['delivered', false, false, false, false], ['delivered', false, false, true, false], ['delivered', false, true, false, false], ['delivered', false, true, true, false],
            ['delivered', true, false, false, false], ['delivered', true, false, true, false], ['delivered', true, true, false, false], ['delivered', true, true, true, false],
        ];
        $this->assertCount(32, $table);
        foreach ($table as [$status, $kept, $was, $has, $expected]) {
            $this->assertSame($expected, OrderOfferPricing::provisionalAfterSave($status, $kept, $was, $has), json_encode([$status, $kept, $was, $has]));
        }
    }

    // ================================================================== HTTP: OrderController::store() (step 4)

    private const OFFERS_CHANGED = 'The offers on this order changed after its totals were shown (an offer started, ended, was changed, switched off or removed). '
        . 'Nothing was saved. Check the updated offers and totals, then save again.';

    /** Every simple product and variant of the store in stock (100, written without touching updated_at), so M6's check passes. */
    private function stockUp(): void
    {
        DB::table('products')->where('store_id', $this->store->id)->where('type', 'simple')->update(['stock_qty' => 100]);
        DB::table('product_variants')->where('store_id', $this->store->id)->update(['stock_qty' => 100]);
    }

    private function buyXGetY(string $scope, array $ids, int $x, int $y, $pct = 100): Offer
    {
        return $this->offer(['type' => 'buy_x_get_y', 'applies_to' => $scope, 'buy_qty' => $x, 'get_qty' => $y, 'get_applies_to' => 'same',
            'get_discount_percent' => $pct], $this->targets($scope, $ids));
    }

    /** A coupon issued to the fixture customer. */
    private function coupon(string $code, string $type, $value, array $over = []): Coupon
    {
        $coupon = Coupon::create($over + ['store_id' => $this->store->id, 'name' => $code, 'code' => $code, 'discount_type' => $type,
            'discount_value' => $value, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $coupon->id, 'customer_id' => $this->customer->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $coupon->increment('times_issued');

        return $coupon;
    }

    /** The order form's payload: $items, the fingerprint its offers preview gives for them now (price(), plain reads) and $over. */
    private function form(array $items, array $over = []): array
    {
        $fingerprint = $this->price($items, $over['coupon_code'] ?? null, $over['discount_value'] ?? null, $over['removed_offer_ids'] ?? [])['fingerprint'];

        return $this->orderPayload($items, $over + ['status' => 'confirmed', 'payment_status' => 'pending', 'offers_fingerprint' => $fingerprint]);
    }

    private function postOrder(array $items, array $over = []): TestResponse
    {
        return $this->post($this->s() . '/orders', $this->form($items, $over));
    }

    /** An order created through the order form, accepted. */
    private function created(array $items, array $over = []): Order
    {
        $this->stockUp();
        $before = (int) Order::max('id');
        $this->postOrder($items, $over)->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->sole();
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

    public function test_http_a_new_order_saves_its_item_order_and_reward_offers(): void
    {
        $this->stockUp();
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);                // Offer 1
        $tiers = $this->amountTiers([[3000, 300]]);                                          // Offer 2
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                             // Offer 3
        // Kurta A 2 × 599 = 1,198 × 20 % = 239.60 -> 958.40; Saree 2 × 1,999 = 3,998; the Belt (reward line) free: 99.50 off ->
        // 0.00; a Red Lehenga 2,499. Order value 958.40 + 3,998 + 2,499 = 7,455.40 (the reward line doesn't count) -> 300.00 off.
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2), $this->rewardItem($this->belt), $this->item($this->lehenga, 1, null, $this->lehRed)];
        $order = $this->created($items, ['status' => 'delivered', 'payment_status' => 'paid']);

        // subtotal 958.40 + 3,998 + 0 + 2,499 = 7,455.40; total 7,455.40 - 300 = 7,155.40 (no GST on these products)
        $this->assertSame(['7455.40', '0.00', '300.00', '0.00', '0.00', '7155.40'], $this->header($order));
        $o = $order->fresh();
        $this->assertSame([null, '0.00', null, null, false, false], [$o->discount_type, $o->discount_value, $o->coupon_code, $o->removed_offer_ids,
            $o->offers_check_pending, $o->offers_provisional]);
        // the item offers in the engine's order, then the order offer, then the reward
        $this->assertSame([
            ['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60'],
            ['order', $tiers->id, 1, 'Offer 2', 'amount_off', '3000.00', null, '300.00'],
            ['reward', $belt->id, 2, 'Offer 3', 'order_reward', '999.00', '0.00', '99.50'],
        ], $this->offerRows($order));
        $this->assertSame([
            ['958.40', '0.00', '0.00', $kurta->id, '239.60', 0, false],
            ['3998.00', '0.00', '0.00', null, '0.00', 0, false],
            ['0.00', '0.00', '0.00', $belt->id, '99.50', 1, true],
            ['2499.00', '0.00', '0.00', null, '0.00', 0, false],
        ], $this->lineOffers($order));
        // terms v1: each offer as the save judged it
        $live = fn (Offer $offer) => OfferSnapshot::terms(Offer::with(['targets', 'getTargets', 'tiers.rewardProduct', 'tiers.rewardVariant'])->findOrFail($offer->id));
        $rows = OrderOffer::where('order_id', $order->id)->orderBy('position')->get();
        $this->assertSame([$live($kurta), $live($tiers), $live($belt)], $rows->pluck('terms')->all());
        $this->assertSame([1, '20.00', [['product_id' => null, 'category_id' => $this->kurtaCat->id]]],
            [$rows[0]->terms['v'], $rows[0]->terms['offer']['discount_value'], $rows[0]->terms['targets']]);
        $this->assertSame(['3000.00', '300.00'], [$rows[1]->terms['tiers'][0]['min_order_value'], $rows[1]->terms['tiers'][0]['discount_value']]);
        $this->assertSame(['Belt', '0.00', 1], [$rows[2]->terms['tiers'][0]['reward_name'], $rows[2]->terms['tiers'][0]['reward_price'],
            $rows[2]->terms['tiers'][0]['reward_qty']]);
        $this->assertOfferSums($order);
        // delivered: the reward line takes its unit from stock like any line
        $this->assertSame([98, 98, 99, 99], [(int) $this->a->fresh()->stock_qty, (int) $this->sareeP->fresh()->stock_qty, (int) $this->belt->fresh()->stock_qty,
            (int) $this->lehRed->fresh()->stock_qty]);
        $this->assertSame('Order created successfully.', session('success'));
    }

    public function test_http_buy_x_get_y_amount_off_items_a_capped_order_percentage_and_a_special_price_reward(): void
    {
        $this->stockUp();
        $b2g1 = $this->buyXGetY('categories', [$this->kurtaCat->id], 2, 1);               // Offer 1: buy 2 Kurtas, get 1 free
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50);                // Offer 2: ₹50 off each Dupatta
        $pct = $this->percentOrder(10, ['max_discount' => 150]);                           // Offer 3: 10 % off the order, at most ₹150
        $blue = $this->reward([[1500, $this->lehenga, $this->lehBlue, 1999, 1]]);          // Offer 4: a Blue Lehenga (2,999) for ₹1,999 from ₹1,500
        $items = [$this->item($this->a, 2), $this->item($this->c, 1), $this->item($this->dupatta, 2),
            $this->item($this->lehenga, 1, null, $this->lehBlue, ['reward' => true])];
        $order = $this->created($items);

        // Buy 2 Get 1 over the 3 Kurta units: the cheapest (Kurta C, 399) free, the 2 Kurta A bought (0.00 on their line);
        // Dupatta 2 × 249.50 = 499 less 2 × 50 = 100 -> 399; order value 1,198 + 0 + 399 = 1,597 -> 10 % = 159.70, capped at
        // 150.00; the Blue Lehenga 2,999 -> 1,999: 1,000.00 off. Subtotal 1,198 + 0 + 399 + 1,999 = 3,596; total 3,446.
        $this->assertSame(['3596.00', '0.00', '150.00', '0.00', '0.00', '3446.00'], $this->header($order));
        $this->assertSame([
            ['item', $b2g1->id, 0, 'Offer 1', 'buy_x_get_y', null, null, '399.00'],
            ['item', $dupatta->id, 1, 'Offer 2', 'amount_off', null, null, '100.00'],
            ['order', $pct->id, 2, 'Offer 3', 'percent_off', null, null, '150.00'],
            ['reward', $blue->id, 3, 'Offer 4', 'order_reward', '1500.00', '1999.00', '1000.00'],
        ], $this->offerRows($order));
        // offer_units: Buy X Get Y's discounted units on their line, the reward's units on the reward line
        $this->assertSame([
            ['1198.00', '0.00', '0.00', $b2g1->id, '0.00', 0, false],
            ['0.00', '0.00', '0.00', $b2g1->id, '399.00', 1, false],
            ['399.00', '0.00', '0.00', $dupatta->id, '100.00', 0, false],
            ['1999.00', '0.00', '0.00', $blue->id, '1000.00', 1, true],
        ], $this->lineOffers($order));
        $this->assertSame([2, null], [OrderOffer::where('order_id', $order->id)->where('kind', 'item')->first()->terms['offer']['buy_qty'],
            OrderOffer::where('order_id', $order->id)->where('kind', 'order')->first()->tier_min]);
        $this->assertOfferSums($order);
    }

    public function test_http_gst_is_worked_out_after_the_offers_in_both_tax_modes(): void
    {
        $p18 = $this->product(['name' => 'Silk 18', 'sku' => 'SILK18', 'tax_rate' => 18, 'selling_price' => 1250]);
        $p5 = $this->product(['name' => 'Cotton 5', 'sku' => 'COTTON5', 'tax_rate' => 5, 'selling_price' => 500]);
        $gift = $this->product(['name' => 'Gift 18', 'sku' => 'GIFT18', 'tax_rate' => 18, 'selling_price' => 150]);
        $this->percentOn('products', [$p18->id], 20);              // 1,250 less 250 -> 1,000
        $this->amountTiers([[1000, 300]]);                          // order value 1,000 + 500 = 1,500 -> 300 off
        $this->reward([[1000, $gift, null, 100, 1]]);              // the Gift (150) for 100: 50 off
        $items = [$this->item($p18, 1), $this->item($p5, 1), $this->rewardItem($gift)];
        $taxes = fn (Order $o) => OrderItem::where('order_id', $o->id)->orderBy('id')->get()->map(fn (OrderItem $l) => [$l->line_total, $l->tax_amount])->all();

        // prices exclude tax: the order offer is shared over ALL lines, the reward line at its price paid (Q2) - base 1,000 +
        // 500 + 100 = 1,600 -> 187.50 / 93.75 / 18.75; GST 18 % of 812.50 = 146.25, 5 % of 406.25 = 20.3125, 18 % of 81.25 =
        // 14.625 -> 181.1875; total 1,600 + 181.1875 - 300 = 1,481.1875
        $this->store->setSetting('prices_include_tax', '0');
        $exclusive = $this->created($items);
        $this->assertSame(['1600.00', '0.00', '300.00', '181.19', '0.00', '1481.19'], $this->header($exclusive));
        $this->assertSame([['1000.00', '146.25'], ['500.00', '20.31'], ['100.00', '14.63']], $taxes($exclusive));
        $this->assertFalse($exclusive->fresh()->prices_include_tax);

        // prices include tax: the GST inside those remainders - 812.50 × 18/118 = 123.9407, 406.25 × 5/105 = 19.3452, 81.25 ×
        // 18/118 = 12.3941 -> 155.68; the total is the subtotal less the offer: 1,300.00
        $this->store->setSetting('prices_include_tax', '1');
        $inclusive = $this->created($items);
        $this->assertSame(['1600.00', '0.00', '300.00', '155.68', '0.00', '1300.00'], $this->header($inclusive));
        $this->assertSame([['1000.00', '123.94'], ['500.00', '19.35'], ['100.00', '12.39']], $taxes($inclusive));
        $this->assertTrue($inclusive->fresh()->prices_include_tax);
        $this->assertOfferSums($exclusive);
        $this->assertOfferSums($inclusive);
    }

    public function test_http_a_coupon_works_on_the_subtotal_after_item_offers_and_special_prices_c4(): void
    {
        $gift = $this->product(['name' => 'Gift Box', 'sku' => 'GIFTBOX', 'selling_price' => 150]);
        $this->stockUp();
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);       // Offer 1
        $tiers = $this->amountTiers([[2000, 300]]);                                 // Offer 2: the coupon holds the slot (D3)
        $giftOffer = $this->reward([[1000, $gift, null, 100, 1]]);                  // Offer 3: the Gift for 100
        $pct = $this->coupon('PCT10', 'percent', 10);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 1), $this->rewardItem($gift)];
        $this->assertSame([$tiers->id => 'order_discount_taken'], $this->price($items, 'PCT10')['result']['not_applied']);

        $order = $this->created($items, ['coupon_code' => 'PCT10']);
        // lines 958.40 + 1,999 + 100 (the Gift at its price paid) = 3,057.40; 10 % = 305.74 - not 10 % of the 3,347 before the
        // offers (334.70) nor of the 2,957.40 without the reward line (295.74); total 2,751.66; no order offer
        $this->assertSame(['3057.40', '305.74', '0.00', '0.00', '0.00', '2751.66'], $this->header($order));
        $o = $order->fresh();
        $this->assertSame(['PCT10', 'percent', '10.00'], [$o->coupon_code, $o->discount_type, $o->discount_value]);
        $this->assertSame([
            ['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60'],
            ['reward', $giftOffer->id, 1, 'Offer 3', 'order_reward', '1000.00', '100.00', '50.00'],
        ], $this->offerRows($order));
        $this->assertSame($order->id, (int) CouponIssuance::where('coupon_id', $pct->id)->sole()->used_order_id);
        $this->assertOfferSums($order);

        // the coupon's minimum is compared with that subtotal too: ₹3,100 is not reached by 3,057.40 (the 3,347 before offers would)
        $this->coupon('MIN3100', 'flat', 100, ['min_order_value' => 3100]);
        $this->assertRefused(fn () => $this->postOrder($items, ['coupon_code' => 'MIN3100']),
            ['coupon_code' => 'Order subtotal must be at least ₹3100.00 to use this coupon.'], null, 'the coupon minimum after offers');
    }

    public function test_http_a_manual_order_discount_keeps_the_order_offer_out_d3(): void
    {
        $this->stockUp();
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->amountTiers([[3000, 300]]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2)];

        // flat ₹100: the item offer still applies (958.40 + 3,998 = 4,956.40), the ₹300 order offer doesn't; total 4,856.40
        $flat = $this->created($items, ['discount_type' => 'flat', 'discount_value' => 100]);
        $this->assertSame(['4956.40', '100.00', '0.00', '0.00', '0.00', '4856.40'], $this->header($flat));
        $this->assertSame([['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60']], $this->offerRows($flat));
        // 10 %: 495.64 off 4,956.40 -> 4,460.76
        $pct = $this->created($items, ['discount_type' => 'percent', 'discount_value' => 10]);
        $this->assertSame(['4956.40', '495.64', '0.00', '0.00', '0.00', '4460.76'], $this->header($pct));
        $this->assertCount(1, $this->offerRows($pct));
        // without one the order offer takes the slot: 4,956.40 - 300 = 4,656.40
        $none = $this->created($items);
        $this->assertSame(['4956.40', '0.00', '300.00', '0.00', '0.00', '4656.40'], $this->header($none));
        foreach ([$flat, $pct, $none] as $order) {
            $this->assertOfferSums($order);
        }
    }

    public function test_http_a_reward_line_with_a_line_discount_is_refused_before_anything_else_r4(): void
    {
        $this->stockUp();
        $this->reward([[999, $this->belt, null, 0, 1]]);
        $items = [$this->item($this->sareeP, 1), $this->rewardItem($this->belt, 1, ['line_discount_type' => 'flat', 'line_discount_value' => 10])];
        $payload = $this->form($items);
        $statements = [];
        $transactions = 0;
        $recording = false;
        DB::listen(function (QueryExecuted $q) use (&$statements, &$recording) {
            if ($recording) {
                $statements[] = $q->sql;
            }
        });
        DB::connection()->getEventDispatcher()->listen(TransactionBeginning::class, function () use (&$transactions, &$recording) {
            if ($recording) {
                $transactions++;
            }
        });
        $before = $this->tables();

        $recording = true;
        $this->post($this->s() . '/orders', $payload)->assertRedirect();
        $recording = false;

        $this->assertSame(['items.1.line_discount_value' => OrderOfferPricing::REWARD_WITH_LINE_DISCOUNT], $this->fieldErrors());
        $this->assertNull(session('error'), 'a field error, like H1');
        $this->assertSame($before, $this->tables(), 'nothing written');
        $this->assertSame(0, $transactions, 'refused before the order transaction');
        // refused right after H1: before the product check (the first read after it), the store lock, any offer / order read or
        // any write
        $after = '/^select \* from "products"|^select \* from "stores" where "stores"\."id" = \?|^select \* from "store_locks"|from "(offers|offer_tiers|offer_items|order_offers|orders)"'
            . '|^(insert|update|delete) /';
        $this->assertNotEmpty($statements, 'the request ran (validation reads)');
        $this->assertSame([], array_values(preg_grep($after, $statements)), implode("\n", $statements));
    }

    public function test_http_reward_lines_must_be_earned_q6(): void
    {
        $this->stockUp();
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                            // Offer 1
        // earned: 1,999 reaches ₹999 - the Belt free
        $order = $this->created([$this->item($this->sareeP, 1), $this->rewardItem($this->belt)]);
        $this->assertSame(['1999.00', '0.00', '0.00', '0.00', '0.00', '1999.00'], $this->header($order));
        $this->assertSame([['reward', $belt->id, 0, 'Offer 1', 'order_reward', '999.00', '0.00', '99.50']], $this->offerRows($order));
        $this->assertSame([['1999.00', '0.00', '0.00', null, '0.00', 0, false], ['0.00', '0.00', '0.00', $belt->id, '99.50', 1, true]], $this->lineOffers($order));
        $this->assertOfferSums($order);

        // not earned: a Kurta C (399) doesn't reach ₹999 - refused under the line and in the banner, nothing written
        $this->assertRefused(fn () => $this->postOrder([$this->item($this->c, 1), $this->rewardItem($this->belt)]),
            ['items.1.reward' => OrderOfferPricing::REWARD_NOT_EARNED], OrderOfferPricing::REWARD_NOT_EARNED, 'not earned');
        // more units than the tier gives: 3 Belts, 1 at the special price
        $limited = 'Only 1 of these get the special price. Change the quantity to 1, or add the other units as a normal line.';
        $this->assertRefused(fn () => $this->postOrder([$this->item($this->sareeP, 1), $this->rewardItem($this->belt, 3)]),
            ['items.1.reward' => $limited], $limited, 'more units than the offer covers');
        // a reward mark on an item that is no tier's reward
        $this->assertRefused(fn () => $this->postOrder([$this->item($this->sareeP, 1), $this->rewardItem($this->dupatta)]),
            ['items.1.reward' => OrderOfferPricing::REWARD_NOT_EARNED], OrderOfferPricing::REWARD_NOT_EARNED, 'not a reward item');
        $this->assertSame(1, Order::count());
    }

    public function test_http_a_save_is_refused_when_its_offers_are_not_the_ones_the_form_showed_q9(): void
    {
        $this->stockUp();
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 1)];
        $payload = $this->form($items);                                   // the preview: Kurta 20 %
        $refused = fn (array $send, string $label) => $this->assertRefused(fn () => $this->post($this->s() . '/orders', $send),
            ['offers' => self::OFFERS_CHANGED], self::OFFERS_CHANGED, $label);

        // changed after the preview (25 % now)
        $kurta->update(['discount_value' => 25]);
        $refused($payload, 'the offer changed since the preview');
        // not a fingerprint of these offers
        $refused(['offers_fingerprint' => str_repeat('a', 64)] + $payload, 'another fingerprint');
        // none sent - a page that showed no offers, or a form from before offers - while an offer applies
        $refused(array_diff_key($payload, ['offers_fingerprint' => 0]), 'no fingerprint');
        $refused(['offers_fingerprint' => null] + $payload, 'an empty fingerprint');
        $refused(['offers_fingerprint' => 'none'] + $payload, '"none"');
        $this->assertSame(0, Order::count());

        // the preview of the offers as they are now: saved - 1,198 × 25 % = 299.50 -> 898.50 + 1,999 = 2,897.50
        $order = $this->created($items);
        $this->assertSame(['2897.50', '0.00', '0.00', '0.00', '0.00', '2897.50'], $this->header($order));

        // no offer applies (the Kurta offer doesn't cover a Saree): no fingerprint, or "none", saves as before
        $saree = [$this->item($this->sareeP, 1)];
        $this->assertSame(OrderOfferPricing::NO_OFFERS, $this->price($saree)['fingerprint']);
        foreach ([[], ['offers_fingerprint' => 'none'], ['offers_fingerprint' => '']] as $sent) {
            $before = (int) Order::max('id');
            $this->post($this->s() . '/orders', $sent + $this->orderPayload($saree, ['status' => 'confirmed']))->assertSessionHasNoErrors()->assertRedirect();
            $plain = Order::where('id', '>', $before)->sole();
            $this->assertSame(['1999.00', '0.00', '0.00', '0.00', '0.00', '1999.00'], $this->header($plain));
            $this->assertSame([], $this->offerRows($plain));
        }
    }

    public function test_http_offers_removed_on_the_form_are_kept_out_and_saved_c3(): void
    {
        $this->stockUp();
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);                // Offer 1: removed by the staff
        $tiers = $this->amountTiers([[3000, 300]]);                                          // Offer 2
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $theirs = Offer::create(['store_id' => $sibling->id, 'name' => 'Theirs', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 90]);
        $items = [$this->item($this->a, 2), $this->item($this->sareeP, 2)];

        // removed: the Kurta offer, another store's offer and an unknown id - only this store's is kept; Kurta A at full price:
        // 1,198 + 3,998 = 5,196 -> 300 off; total 4,896
        $order = $this->created($items, ['removed_offer_ids' => [$kurta->id, $theirs->id, 999999]]);
        $this->assertSame(['5196.00', '0.00', '300.00', '0.00', '0.00', '4896.00'], $this->header($order));
        $this->assertSame([$kurta->id], $order->fresh()->removed_offer_ids);
        $this->assertSame([['order', $tiers->id, 0, 'Offer 2', 'amount_off', '3000.00', null, '300.00']], $this->offerRows($order));
        // the edit page lists it by name
        $props = json_decode(json_encode($this->get($this->s() . "/orders/{$order->id}/edit")->assertOk()->viewData('page')), true)['props'];
        $this->assertSame([['offer_id' => $kurta->id, 'name' => 'Offer 1']], $props['removedOffers']);
        // none removed: NULL, not an empty list
        $this->assertNull($this->created($items, ['removed_offer_ids' => []])->fresh()->removed_offer_ids);
    }

    public function test_http_another_stores_offers_never_apply(): void
    {
        $this->stockUp();
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        Offer::create(['store_id' => $sibling->id, 'name' => 'Theirs 90%', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 90, 'active' => true]);
        $theirs = Offer::create(['store_id' => $sibling->id, 'name' => 'Theirs on our Kurta', 'type' => 'percent_off', 'applies_to' => 'products',
            'discount_value' => 50, 'active' => true]);
        OfferItem::create(['offer_id' => $theirs->id, 'role' => 'target', 'product_id' => $this->a->id]);
        $items = [$this->item($this->a, 2)];

        $this->assertSame(OrderOfferPricing::NO_OFFERS, $this->price($items)['fingerprint']);
        $order = $this->created($items);
        $this->assertSame(['1198.00', '0.00', '0.00', '0.00', '0.00', '1198.00'], $this->header($order));
        $this->assertSame([], $this->offerRows($order));
        // the create form is told this store runs no offers
        $props = json_decode(json_encode($this->get($this->s() . '/orders/create')->assertOk()->viewData('page')), true)['props'];
        $this->assertFalse($props['offersActive']);
    }

    public function test_http_staff_without_the_offers_permission_still_get_offers_q14(): void
    {
        $this->stockUp();
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $employee = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Counter Staff', 'email' => 'counter@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $employee->id, 'role' => 'employee', 'permissions' => null]);
        $this->assertTrue($employee->hasPermission($this->store, 'orders.create'));
        $this->assertFalse($employee->hasPermission($this->store, 'offers.read'));
        $this->actingAs($employee);

        $props = json_decode(json_encode($this->get($this->s() . '/orders/create')->assertOk()->viewData('page')), true)['props'];
        $this->assertTrue($props['offersActive']);
        $order = $this->created([$this->item($this->a, 2)]);
        $this->assertSame(['958.40', '0.00', '0.00', '0.00', '0.00', '958.40'], $this->header($order));
        $this->assertSame([['item', $kurta->id, 0, 'Offer 1', 'percent_off', null, null, '239.60']], $this->offerRows($order));
    }

    public function test_http_offers_applied_while_draft_or_cancelled_are_provisional_u1(): void
    {
        $this->stockUp();
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        foreach (['draft' => true, 'cancelled' => true, 'confirmed' => false, 'delivered' => false] as $status => $provisional) {
            $order = $this->created([$this->item($this->a, 1)], ['status' => $status]);
            $this->assertSame([$status, $provisional, false], [$order->status, $order->offers_provisional, $order->offers_check_pending], $status);
            // the offer applies whatever the status: 599 × 20 % = 119.80 -> 479.20
            $this->assertSame(['119.80', '479.20'], [OrderItem::where('order_id', $order->id)->sole()->offer_discount_amount, $order->subtotal], $status);
        }
        // a draft without offers is not provisional
        $plain = $this->created([$this->item($this->sareeP, 1)], ['status' => 'draft']);
        $this->assertFalse($plain->offers_provisional);
    }

    public function test_http_a_flat_order_discount_is_checked_again_on_the_subtotal_after_offers(): void
    {
        $this->stockUp();
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $items = [$this->item($this->a, 2)];   // 1,198 -> 958.40 after the item offer
        // ₹1,000 passes H1 (it is under the 1,198 before offers) but is more than the 958.40 the order is saved with; with
        // shipping the total would still be 8.40 above 0 (958.40 - 1,000 + 50), so nothing else would catch it
        $this->assertRefused(fn () => $this->postOrder($items, ['discount_type' => 'flat', 'discount_value' => 1000, 'shipping_cost' => 50]),
            ['discount_value' => "The order discount can't be more than the subtotal (₹958.40)."], null, 'a flat discount over the subtotal after offers');
        // no type counts as flat
        $this->assertRefused(fn () => $this->postOrder($items, ['discount_value' => '958.41', 'shipping_cost' => 50]),
            ['discount_value' => "The order discount can't be more than the subtotal (₹958.40)."], null, 'no type');

        // exactly the subtotal after offers: saved - 958.40 - 958.40 + 50 shipping = 50.00
        $order = $this->created($items, ['discount_type' => 'flat', 'discount_value' => '958.40', 'shipping_cost' => 50]);
        $this->assertSame(['958.40', '958.40', '0.00', '0.00', '50.00', '50.00'], $this->header($order));
        // a percentage stays within 100 % (H1): 100 % = 958.40
        $all = $this->created($items, ['discount_type' => 'percent', 'discount_value' => 100, 'shipping_cost' => 50]);
        $this->assertSame(['958.40', '958.40', '0.00', '0.00', '50.00', '50.00'], $this->header($all));
    }

    public function test_http_offer_amounts_that_do_not_fit_their_columns_are_refused_l3(): void
    {
        $this->stockUp();
        $this->percentOn('categories', [$this->kurtaCat->id], 100);
        // two lines at the limits: each 10,000 × ₹9,99,999.99 = ₹9,99,99,99,900 off - it fits a line (DECIMAL(12,2)), and both
        // lines come to 0.00 - but the offer's order_offers row would hold ₹19,99,99,99,800: refused before anything is written
        $this->assertRefused(fn () => $this->postOrder([$this->item($this->a, 10000, 999999.99), $this->item($this->b, 10000, 999999.99)], ['status' => 'cancelled']),
            [Limits::ORDER_KEY => Limits::orderTooLarge('discount')], Limits::orderTooLarge('discount'), 'the offer row');
        // one line whose offer discount alone is over a line's capacity: 10,000 × ₹10,00,000 = ₹10,00,00,00,000
        $this->assertRefused(fn () => $this->postOrder([$this->item($this->a, 10000, 1000000)], ['status' => 'cancelled']),
            ['items.0.qty' => Limits::lineTooLarge('discount'), Limits::ORDER_KEY => Limits::orderTooLarge('discount')],
            'Item 1: ' . Limits::lineTooLarge('discount'), 'the line');
        $this->assertSame(0, Order::count());
    }

    public function test_http_an_order_has_at_most_1000_lines_q22a(): void
    {
        $this->stockUp();
        $line = $this->item($this->belt, 1);
        $this->assertRefused(fn () => $this->postOrder(array_fill(0, 1001, $line), ['status' => 'cancelled']),
            ['items' => 'The items field must not have more than 1000 items.'], null, '1,001 lines');
        $order = $this->created(array_fill(0, 1000, $line), ['status' => 'cancelled']);
        $this->assertSame(1000, $order->items()->count());
        $this->assertSame(['99500.00', '0.00', '0.00', '0.00', '0.00', '99500.00'], $this->header($order));
    }

    public function test_http_a_line_discount_without_a_type_is_flat_q22c(): void
    {
        $this->stockUp();
        // no line_discount_type key at all (an API client): ₹50 off the line, not a server error
        $line = ['product_id' => $this->a->id, 'variant_id' => null, 'qty' => 2, 'unit_price' => 599, 'line_discount_value' => 50];
        $order = $this->created([$line]);
        $this->assertSame([['1148.00', '50.00', '0.00', null, '0.00', 0, false]], $this->lineOffers($order));
        $this->assertSame(['1148.00', '0.00', '0.00', '0.00', '0.00', '1148.00'], $this->header($order));
        $this->assertNull(OrderItem::where('order_id', $order->id)->sole()->line_discount_type);
    }

    /**
     * store()'s money before Phase 3 for an order without a coupon - copied line by line from commit a8156e7 (the line loop,
     * the manual order discount, applyLineTaxes() and the total) as the reference "as before".
     */
    private function legacyMoney(array $items, ?string $discountType, $discountValue, $shipping, bool $pricesIncludeTax): array
    {
        $subtotal = 0;
        $processedItems = [];
        foreach ($items as $item) {
            $lineSubtotal = $item['qty'] * $item['unit_price'];
            $lineDiscountAmount = 0;
            if (!empty($item['line_discount_value']) && $item['line_discount_value'] > 0) {
                $lineDiscountAmount = $item['line_discount_type'] === 'percent'
                    ? $lineSubtotal * ($item['line_discount_value'] / 100)
                    : $item['line_discount_value'];
            }
            $lineTotal = $lineSubtotal - $lineDiscountAmount;
            $subtotal += $lineTotal;
            $processedItems[] = [...$item, 'line_discount_amount' => round($lineDiscountAmount, 2), 'line_total' => DiscountLimits::money($lineTotal)];
        }
        $orderDiscountAmount = 0;
        if (!empty($discountValue) && $discountValue > 0) {
            $orderDiscountAmount = $discountType === 'percent' ? $subtotal * ($discountValue / 100) : $discountValue;
        }
        $orderDiscount = (float) $orderDiscountAmount;
        $rates = Product::withTrashed()->whereIn('id', array_column($items, 'product_id'))->pluck('tax_rate', 'id')->all();
        $base = 0;
        foreach ($processedItems as $item) {
            $base += (float) $item['line_total'];
        }
        $taxTotal = 0;
        $lines = [];
        foreach ($processedItems as $item) {
            $rate = (float) ($rates[$item['product_id']] ?? 0);
            $lineTotal = (float) $item['line_total'];
            $taxable = $orderDiscount > 0 && $base > 0 ? max(0, $lineTotal - $orderDiscount * $lineTotal / $base) : $lineTotal;
            $taxAmount = $rate <= 0 ? 0 : ($pricesIncludeTax ? $taxable * $rate / (100 + $rate) : $taxable * $rate / 100);
            $taxTotal += $taxAmount;
            $lines[] = [$item['line_discount_amount'], $item['line_total'], DiscountLimits::money($taxAmount)];
        }
        $taxTotal = DiscountLimits::money($taxTotal);
        $shippingCost = round((float) $shipping, 2);
        $total = ($pricesIncludeTax ? $subtotal - $orderDiscountAmount : $subtotal + $taxTotal - $orderDiscountAmount) + $shippingCost;

        return ['order' => [DiscountLimits::money($subtotal), DiscountLimits::money($orderDiscountAmount), $taxTotal, $shippingCost, round(max(0, $total), 2)],
            'lines' => $lines];
    }

    public function test_http_an_order_without_offers_is_saved_exactly_as_before(): void
    {
        $this->a->update(['tax_rate' => 5]);
        $this->b->update(['tax_rate' => 12]);
        $this->belt->update(['tax_rate' => 18]);
        // float-noise lines: 3 × 33.33 = 99.99 at 12.5 % (12.49875 -> 87.49); 7 × 99.99 = 699.93 at 33.33 % (233.286669 ->
        // 466.64); 3 × 0.70 = 2.0999999999999996 less 0.10 (-> 2.00); 2 × 399 = 798 with a 0 % "discount"
        $items = [
            $this->item($this->a, 3, 33.33, null, ['line_discount_type' => 'percent', 'line_discount_value' => 12.5]),
            $this->item($this->b, 7, 99.99, null, ['line_discount_type' => 'percent', 'line_discount_value' => 33.33]),
            $this->item($this->belt, 3, 0.70, null, ['line_discount_type' => 'flat', 'line_discount_value' => 0.10]),
            $this->item($this->c, 2, 399, null, ['line_discount_type' => 'percent', 'line_discount_value' => 0]),
        ];
        $cases = [
            'exclusive, 7.5 % off, shipping' => [['discount_type' => 'percent', 'discount_value' => 7.5, 'shipping_cost' => 49.99], '0'],
            'inclusive, flat 100.10 off' => [['discount_type' => 'flat', 'discount_value' => 100.10], '1'],
            'no order discount' => [[], '0'],
        ];
        $columns = fn (Order $o) => [
            collect((array) DB::table('orders')->find($o->id))->except(['id', 'order_number', 'created_at', 'updated_at'])->all(),
            DB::table('order_items')->where('order_id', $o->id)->orderBy('id')->get()
                ->map(fn ($l) => collect((array) $l)->except(['id', 'order_id', 'created_at', 'updated_at'])->all())->all(),
        ];
        foreach ($cases as $label => [$over, $includeTax]) {
            Offer::query()->delete();
            $this->store->setSetting('prices_include_tax', $includeTax);
            $without = $this->created($items, $over);                    // the store has no offers
            // offers that apply to none of it: another product's, an order tier and a reward out of reach, a switched-off one
            $this->percentOn('products', [$this->dupatta->id], 50);
            $this->amountTiers([[100000, 5000]]);
            $this->reward([[100000, $this->belt, null, 0, 1]]);
            $this->percentOn('categories', [$this->kurtaCat->id], 50, ['active' => false]);
            $this->assertSame(OrderOfferPricing::NO_OFFERS, $this->price($items, null, $over['discount_value'] ?? null)['fingerprint']);
            $with = $this->created($items, $over);

            // the very same values stored, column by column (the offer columns at their defaults) ...
            $this->assertSame($columns($without), $columns($with), $label);
            $this->assertSame([], $this->offerRows($with));
            $o = $with->fresh();
            $this->assertSame(['0.00', null, false, false], [$o->offer_discount_amount, $o->removed_offer_ids, $o->offers_check_pending, $o->offers_provisional]);
            // ... and they are the values the code before Phase 3 works out
            $legacy = $this->legacyMoney($items, $over['discount_type'] ?? null, $over['discount_value'] ?? null, $over['shipping_cost'] ?? 0, $includeTax === '1');
            $this->assertSame($legacy['order'], [(float) $o->subtotal, (float) $o->discount_amount, (float) $o->tax_total, (float) $o->shipping_cost, (float) $o->total], $label);
            $this->assertSame($legacy['lines'], OrderItem::where('order_id', $o->id)->orderBy('id')->get()
                ->map(fn (OrderItem $l) => [(float) $l->line_discount_amount, (float) $l->line_total, (float) $l->tax_amount])->all(), $label);
            $this->assertSame([87.49, 466.64, 2.0, 798.0], array_column($legacy['lines'], 1), 'the line totals by hand');
        }
    }
}
