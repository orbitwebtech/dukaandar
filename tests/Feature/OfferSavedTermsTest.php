<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SnapshotOffer;
use App\Models\Store;
use App\Services\OfferCalculator;
use App\Support\OfferSnapshot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 3, step 2: the engine's saved-terms options (App\Services\OfferCalculator: live_offers, saved_offers with the
 * U2 live-version rule, reward_by_reward_line, the new output keys) and App\Support\OfferSnapshot (terms / hydrate).
 * Without the new options the engine's output must stay exactly as it was (Phase 2): those expectations are whole results,
 * worked out by hand. Every amount is in ₹, paise rounded half up once per discount.
 * Catalogue (as OfferCalculatorTest): Kurta A ₹599, Kurta B ₹499, Kurta C ₹399 (category Kurta), Saree ₹1,999 (Saree),
 * Dupatta ₹249.50 (Dupatta), Belt ₹99.50 (no category), Lehenga (variable, Lehenga): Red ₹2,499, Blue ₹2,999.
 */
class OfferSavedTermsTest extends TestCase
{
    use StockLedgerFixtures;

    private const RELATIONS = ['targets', 'getTargets', 'tiers.rewardProduct', 'tiers.rewardVariant'];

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
        Model::preventLazyLoading(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers (as OfferCalculatorTest)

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

    private function percentOrder($pct, array $over = []): Offer
    {
        return $this->offer($over + ['type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => $pct]);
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

    private function rewardOffer(array $over = []): Offer
    {
        // ₹2,999+: a Red Lehenga free; ₹4,999+: a Kurta A for ₹99
        return $this->reward([[2999, $this->lehenga, $this->lehRed, 0, 1], [4999, $this->a, null, 99, 1]], $over);
    }

    private function targets(string $scope, array $ids): array
    {
        $column = ['products' => 'product_id', 'categories' => 'category_id'][$scope] ?? null;

        return $column ? array_map(fn ($id) => [$column => $id], $ids) : [];
    }

    private function line(string $key, Product $p, int $qty, $price = null, ?ProductVariant $v = null, array $over = []): array
    {
        return $over + ['key' => $key, 'product_id' => $p->id, 'variant_id' => $v?->id, 'qty' => $qty,
            'unit_price' => $price ?? (float) ($v?->price ?? $p->selling_price)];
    }

    private function rewardLine(string $key, Product $p, int $qty = 1, ?ProductVariant $v = null): array
    {
        return $this->line($key, $p, $qty, null, $v, ['reward' => true]);
    }

    private function engine(): OfferCalculator
    {
        return app(OfferCalculator::class);
    }

    private function calc(array $lines, array $options = []): array
    {
        return $this->engine()->calculate($this->store, $lines, $options);
    }

    private function discounts(array $r): array
    {
        return array_map(fn ($l) => $l['discount'], $r['lines']);
    }

    private function suggestionOf(array $r, string $type, ?int $offerId = null): ?array
    {
        foreach ($r['suggestions'] as $s) {
            if ($s['type'] === $type && ($offerId === null || $s['offer_id'] === $offerId)) {
                return $s;
            }
        }

        return null;
    }

    /** The offer as the engine loads it (every relation it reads). */
    private function loaded(Offer $offer): Offer
    {
        return Offer::with(self::RELATIONS)->findOrFail($offer->id);
    }

    /** The offer as an order keeps it: its terms now, through JSON (order_offers.terms), hydrated back - the live offer may change afterwards. */
    private function terms(Offer $offer): array
    {
        return json_decode(json_encode(OfferSnapshot::terms($this->loaded($offer))), true);
    }

    private function saved(Offer $offer, ?float $tierMin = null): array
    {
        return ['offer' => OfferSnapshot::hydrate($this->store, $this->terms($offer)), 'tier_min' => $tierMin];
    }

    /** An extended result without the new keys - what calculate() returns without the new options. */
    private function withoutNewKeys(array $r): array
    {
        unset($r['saved_not_applied']);
        foreach (array_keys($r['item_offers']) as $i) {
            unset($r['item_offers'][$i]['units'], $r['item_offers'][$i]['saved']);
        }
        if ($r['order_offer']) {
            unset($r['order_offer']['saved']);
        }
        if ($r['reward']) {
            unset($r['reward']['saved']);
        }

        return $r;
    }

    private function totalsOf(float $gross, float $manual, float $item, float $orderValue, float $order, float $reward, float $offer, float $net): array
    {
        return ['gross' => $gross, 'manual_discount' => $manual, 'item_discount' => $item, 'order_value' => $orderValue, 'order_discount' => $order,
            'reward_discount' => $reward, 'offer_discount' => $offer, 'net' => $net];
    }

    private function noLine(bool $reward = false): array
    {
        return ['offer_id' => null, 'discount' => 0.0, 'reward' => $reward, 'reward_units' => 0];
    }

    // ================================================================== 1. no new options: exactly the Phase 2 output

    public function test_identity_percent_items_order_minimum_and_ignored_line(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);              // Offer 1
        $order = $this->percentOrder(10, ['min_order_value' => 5000]);                  // Offer 2
        $dupatta = $this->amountEach('products', [$this->dupatta->id], 50);            // Offer 3
        // Kurta lines: 2 × 599 = 1,198 × 20 % = 239.60; 399 × 20 % = 79.80 -> 319.40. No Dupatta: Offer 3 has nothing.
        // Order value 1,198 + 399 + 1,999 - 319.40 = 3,276.60 < 5,000: Offer 2 is ₹1,723.40 short.
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('c', $this->c, 1), $this->line('s', $this->sareeP, 1),
            ['key' => 'bad', 'product_id' => 999999, 'qty' => 1, 'unit_price' => 1]]);

        $this->assertSame([
            'lines' => [
                'a' => ['offer_id' => $kurta->id, 'discount' => 239.6, 'reward' => false, 'reward_units' => 0],
                'c' => ['offer_id' => $kurta->id, 'discount' => 79.8, 'reward' => false, 'reward_units' => 0],
                's' => $this->noLine(),
            ],
            'item_offers' => [
                ['offer_id' => $kurta->id, 'name' => 'Offer 1', 'type' => 'percent_off', 'discount' => 319.4, 'lines' => ['a' => 239.6, 'c' => 79.8]],
            ],
            'order_offer' => null,
            'reward' => null,
            'suggestions' => [
                ['type' => 'reach_minimum', 'offer_id' => $order->id, 'missing' => 1723.4, 'message' => 'Add ₹1,723.40 more to get "Offer 2".'],
            ],
            'not_applied' => [$dupatta->id => 'no_matching_items', $order->id => 'minimum_not_reached'],
            'ignored_lines' => ['bad' => 'unknown_product'],
            'warnings' => [],
            'totals' => $this->totalsOf(3596, 0, 319.4, 3276.6, 0, 0, 319.4, 3276.6),
        ], $r);
    }

    public function test_identity_buy_x_get_y_short_group_and_manual_line(): void
    {
        $b2g2 = $this->bxgy('products', [$this->a->id], 2, 2);                          // Offer 1
        // Buy 2 Get 2 with 3 Kurta A: 2 bought, 1 of the 2 earned units is there -> 599.00 free, "add 1 more".
        // Dupatta with a ₹49.50 manual discount: no offer, counts 200.00. Gross 1,797 + 1,999 + 249.50 = 4,045.50;
        // order value 1,797 - 599 + 1,999 + 200 = 3,397.00
        $r = $this->calc([$this->line('a', $this->a, 3), $this->line('s', $this->sareeP, 1),
            $this->line('d', $this->dupatta, 1, null, null, ['manual_discount' => 49.5])]);

        $this->assertSame([
            'lines' => [
                'a' => ['offer_id' => $b2g2->id, 'discount' => 599.0, 'reward' => false, 'reward_units' => 0],
                's' => $this->noLine(),
                'd' => $this->noLine(),
            ],
            'item_offers' => [
                ['offer_id' => $b2g2->id, 'name' => 'Offer 1', 'type' => 'buy_x_get_y', 'discount' => 599.0, 'lines' => ['a' => 599.0]],
            ],
            'order_offer' => null,
            'reward' => null,
            'suggestions' => [
                ['type' => 'add_get_items', 'offer_id' => $b2g2->id, 'qty' => 1, 'message' => "Add 1 more of the offer's items to get it free (\"Offer 1\")."],
            ],
            'not_applied' => [],
            'ignored_lines' => [],
            'warnings' => [],
            'totals' => $this->totalsOf(4045.5, 49.5, 599, 3397, 0, 0, 599, 3397),
        ], $r);
    }

    public function test_identity_order_tier_with_next_tier_hint(): void
    {
        $tiers = $this->amountTiers([[3999, 500], [5999, 1000]]);                       // Offer 1
        $pct = $this->percentOrder(5);                                                    // Offer 2
        // 4,500: the ₹3,999 tier gives 500.00; 5 % = 225.00 loses; ₹1,499 more for ₹1,000 off
        $r = $this->calc([$this->line('x', $this->sareeP, 1, 4500)]);

        $this->assertSame([
            'lines' => ['x' => $this->noLine()],
            'item_offers' => [],
            'order_offer' => ['offer_id' => $tiers->id, 'name' => 'Offer 1', 'type' => 'amount_off', 'discount' => 500.0, 'tier_min' => 3999.0],
            'reward' => null,
            'suggestions' => [
                ['type' => 'reach_tier', 'offer_id' => $tiers->id, 'missing' => 1499.0, 'tier_min' => 5999.0, 'tier_discount' => 1000.0,
                    'message' => 'Add ₹1,499 more to get ₹1,000 off ("Offer 1").'],
            ],
            'not_applied' => [$pct->id => 'better_offer'],
            'ignored_lines' => [],
            'warnings' => [],
            'totals' => $this->totalsOf(4500, 0, 0, 4500, 500, 0, 500, 4000),
        ], $r);
    }

    public function test_identity_reward_applied(): void
    {
        $reward = $this->rewardOffer();                                                   // Offer 1
        // order value 2 × 1,999 + 3 × 499 = 5,495 (the reward line does not count) -> ₹4,999 tier: Kurta A 599 -> 99 = 500.00
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->rewardLine('r', $this->a)]);

        $this->assertSame([
            'lines' => [
                's' => $this->noLine(),
                'b' => $this->noLine(),
                'r' => ['offer_id' => $reward->id, 'discount' => 500.0, 'reward' => true, 'reward_units' => 1],
            ],
            'item_offers' => [],
            'order_offer' => null,
            'reward' => ['offer_id' => $reward->id, 'name' => 'Offer 1', 'type' => 'order_reward', 'discount' => 500.0, 'tier_min' => 4999.0,
                'special_price' => 99.0, 'lines' => ['r' => ['units' => 1, 'discount' => 500.0]]],
            'suggestions' => [],
            'not_applied' => [],
            'ignored_lines' => [],
            'warnings' => [],
            // gross 3,998 + 1,497 + 599 = 6,094; net 6,094 - 500 = 5,594
            'totals' => $this->totalsOf(6094, 0, 0, 5495, 0, 500, 500, 5594),
        ], $r);
    }

    public function test_identity_reward_on_a_lower_tier_item_is_suggested_and_flagged(): void
    {
        $reward = $this->rewardOffer();                                                   // Offer 1
        // 5,495 reaches ₹4,999 (Kurta A); the reward line is the Red Lehenga: no reward, the line is flagged, Kurta A suggested
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->rewardLine('r', $this->lehenga, 1, $this->lehRed)]);

        $this->assertSame([
            'lines' => ['s' => $this->noLine(), 'b' => $this->noLine(), 'r' => $this->noLine(true)],
            'item_offers' => [],
            'order_offer' => null,
            'reward' => null,
            'suggestions' => [
                ['type' => 'add_reward', 'offer_id' => $reward->id, 'tier_min' => 4999.0, 'product_id' => $this->a->id, 'variant_id' => null, 'qty' => 1,
                    'special_price' => 99.0, 'message' => 'The order qualifies: add Kurta A for ₹99 ("Offer 1").'],
            ],
            'not_applied' => [$reward->id => 'reward_not_in_cart'],
            'ignored_lines' => [],
            'warnings' => [
                ['line' => 'r', 'code' => 'reward_line_unused', 'message' => 'This line was added as a reward, but the order does not qualify for it: no special price applies.'],
            ],
            // gross 3,998 + 1,497 + 2,499 = 7,994
            'totals' => $this->totalsOf(7994, 0, 0, 5495, 0, 0, 0, 7994),
        ], $r);
    }

    // ================================================================== 2. live_offers

    public function test_live_offers_passed_in_equal_the_query(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->amountTiers([[3999, 500], [5999, 1000]], ['priority' => 2]);
        $off = $this->percentOrder(50, ['active' => false]);
        $later = $this->percentOrder(60, ['starts_at' => now()->addDay()]);
        $this->rewardOffer();
        $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);
        $lines = [$this->line('a', $this->a, 2), $this->line('c', $this->c, 2), $this->line('s', $this->sareeP, 2), $this->rewardLine('r', $this->a)];

        $engine = $this->engine();
        $live = $engine->liveOffers($this->store, now());
        $this->assertNotContains($off->id, $live->pluck('id')->all(), 'switched off');
        $this->assertNotContains($later->id, $live->pluck('id')->all(), 'not started');
        $this->assertSame(4, $live->count());
        $this->assertSame(2, $live->first()->priority, 'priority first');
        $this->assertTrue($live->first()->relationLoaded('tiers'));

        $queries = [];
        DB::listen(function (QueryExecuted $q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $queried = $engine->calculate($this->store, $lines, ['saved_offers' => []]);
        $queries = [];
        $passed = $engine->calculate($this->store, $lines, ['live_offers' => $live, 'saved_offers' => []]);
        $this->assertSame($queried, $passed);
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => stripos($sql, 'offer') !== false)), 'no offer query when they are passed in');
        // the extended result is today's result plus the new keys only
        $this->assertSame($engine->calculate($this->store, $lines), $this->withoutNewKeys($passed));
        $this->assertSame($engine->calculate($this->store, $lines), $this->withoutNewKeys($engine->calculate($this->store, $lines, ['live_offers' => $live])));

        // exclude_offer_ids still applies to the offers passed in
        $excluded = $engine->calculate($this->store, $lines, ['live_offers' => $live, 'exclude_offer_ids' => [$kurta->id], 'saved_offers' => []]);
        $this->assertNotContains($kurta->id, array_column($excluded['item_offers'], 'offer_id'));
        $this->assertSame($engine->calculate($this->store, $lines, ['exclude_offer_ids' => [$kurta->id], 'saved_offers' => []]), $excluded);
    }

    // ================================================================== 3. saved offers first

    public function test_saved_item_offers_go_first_greedy_with_ties_by_saved_position(): void
    {
        $s1 = $this->percentOn('categories', [$this->kurtaCat->id], 10, ['priority' => 5]); // Offer 1
        $s2 = $this->percentOn('categories', [$this->kurtaCat->id], 10);                    // Offer 2
        $better = $this->percentOn('categories', [$this->kurtaCat->id], 50);                // Offer 3 (live only)
        $saree = $this->percentOn('products', [$this->sareeP->id], 5);                      // Offer 4 (live only)
        $lines = [$this->line('a', $this->a, 1), $this->line('b', $this->b, 1), $this->line('s', $this->sareeP, 1)];

        // Saved in the order S2, S1 - equal savings (59.90 + 49.90 = 109.80 each): S2, saved first, wins although S1 has the
        // higher priority and is older. Then the live offers on the lines left: 5 % of the Saree = 99.95.
        $r = $this->calc($lines, ['saved_offers' => [$this->saved($s2), $this->saved($s1)]]);
        $this->assertSame([
            ['offer_id' => $s2->id, 'name' => 'Offer 2', 'type' => 'percent_off', 'discount' => 109.8, 'lines' => ['a' => 59.9, 'b' => 49.9], 'units' => [], 'saved' => true],
            ['offer_id' => $saree->id, 'name' => 'Offer 4', 'type' => 'percent_off', 'discount' => 99.95, 'lines' => ['s' => 99.95], 'units' => [], 'saved' => false],
        ], $r['item_offers']);
        $this->assertSame(['a' => 59.9, 'b' => 49.9, 's' => 99.95], $this->discounts($r));
        $this->assertSame([$s2->id, $s2->id, $saree->id], array_column($r['lines'], 'offer_id'));
        $this->assertSame([$s1->id => 'better_offer'], $r['saved_not_applied']);
        // live: S2 applied as saved (its live version is out); S1 (dropped) competes but only the Kurtas would suit it and its
        // 109.80 is no better than the saved 109.80 there; 50 % (299.50 + 249.50 = 549.00) would have done better: kept_saved_offer
        $this->assertSame([$s1->id => 'better_offer', $better->id => 'kept_saved_offer'], $r['not_applied']);
        $this->assertSame(209.75, $r['totals']['item_discount']);

        // the bigger saving wins among saved offers whatever the position: 50 % saved second beats 10 % saved first
        $r = $this->calc($lines, ['saved_offers' => [$this->saved($s2), $this->saved($better)]]);
        $this->assertSame([$better->id, $saree->id], array_column($r['item_offers'], 'offer_id'));
        $this->assertSame([true, false], array_column($r['item_offers'], 'saved'));
        $this->assertSame([$s2->id => 'better_offer'], $r['saved_not_applied']);
        $this->assertSame(['a' => 299.5, 'b' => 249.5, 's' => 99.95], $this->discounts($r));
    }

    public function test_a_saved_offer_that_applies_keeps_its_live_version_out(): void
    {
        $x = $this->percentOn('products', [$this->a->id], 20);                              // Offer 1
        $saved = $this->saved($x);
        OfferItem::create(['offer_id' => $x->id, 'role' => 'target', 'product_id' => $this->b->id]); // the live offer now covers Kurta B too
        $lines = [$this->line('a', $this->a, 1), $this->line('b', $this->b, 1)];

        // live only: 20 % on both: 119.80 + 99.80
        $this->assertSame(['a' => 119.8, 'b' => 99.8], $this->discounts($this->calc($lines)));
        // saved: its saved terms (Kurta A only) apply; the live version is never applied a second time (on Kurta B)
        $r = $this->calc($lines, ['saved_offers' => [$saved]]);
        $this->assertSame(['a' => 119.8, 'b' => 0.0], $this->discounts($r));
        $this->assertSame([$x->id], array_column($r['item_offers'], 'offer_id'));
        $this->assertTrue($r['item_offers'][0]['saved']);
        $this->assertNull($r['lines']['b']['offer_id']);
        $this->assertSame([], $r['not_applied']);
        $this->assertSame([], $r['saved_not_applied']);
    }

    public function test_u2_a_saved_offer_that_no_longer_qualifies_is_dropped_and_its_live_version_competes(): void
    {
        $x = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['min_order_value' => 2000]); // Offer 1
        $saved = $this->saved($x);
        $x->update(['min_order_value' => null, 'discount_value' => 10]); // since: no minimum, 10 %

        // 599 + 499 = 1,098 < the saved 2,000 minimum: dropped (₹902 short, the hint flagged saved); the live version (10 %)
        // competes in the same call: 59.90 + 49.90
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1)], ['saved_offers' => [$saved]]);
        $this->assertSame([$x->id => 'minimum_not_reached'], $r['saved_not_applied']);
        $this->assertSame([
            ['offer_id' => $x->id, 'name' => 'Offer 1', 'type' => 'percent_off', 'discount' => 109.8, 'lines' => ['a' => 59.9, 'b' => 49.9], 'units' => [], 'saved' => false],
        ], $r['item_offers']);
        $this->assertSame([
            ['type' => 'reach_minimum', 'offer_id' => $x->id, 'missing' => 902.0, 'message' => 'Add ₹902 more to the order for "Offer 1".', 'saved' => true],
        ], $r['suggestions']);
        $this->assertSame([], $r['not_applied']);
    }

    public function test_u2_a_saved_order_offer_now_an_item_offer_does_not_compete_in_the_item_phase(): void
    {
        $x = $this->percentOrder(10, ['min_order_value' => 1000]);                          // Offer 1: an order discount when saved
        $saved = $this->saved($x);
        // since then the live offer became an item offer: 50 % off Kurtas, no minimum
        $x->update(['applies_to' => 'categories', 'discount_value' => 50, 'min_order_value' => null]);
        OfferItem::create(['offer_id' => $x->id, 'role' => 'target', 'category_id' => $this->kurtaCat->id]);
        $lines = [$this->line('a', $this->a, 1)];
        $this->assertSame(299.5, $this->calc($lines)['lines']['a']['discount'], 'live only: 50 % of 599');

        // the order-discount slot is taken (a coupon): the saved offer is dropped in the order phase - after the item phase,
        // so its live version may not be an item offer in this save
        $r = $this->calc($lines, ['saved_offers' => [$saved], 'order_discount_taken' => true]);
        $this->assertSame([$x->id => 'order_discount_taken'], $r['saved_not_applied']);
        $this->assertSame([], $r['item_offers']);
        $this->assertSame($this->noLine(), $r['lines']['a']);
        $this->assertNull($r['order_offer']);
        $this->assertSame([], $r['not_applied']);

        // the same when it misses its saved minimum (599 < 1,000: ₹401 short)
        $r = $this->calc($lines, ['saved_offers' => [$saved]]);
        $this->assertSame([$x->id => 'minimum_not_reached'], $r['saved_not_applied']);
        $this->assertSame([['type' => 'reach_minimum', 'offer_id' => $x->id, 'missing' => 401.0, 'message' => 'Add ₹401 more to get "Offer 1".', 'saved' => true]],
            $r['suggestions']);
        $this->assertSame([], $r['item_offers']);
        $this->assertSame(0.0, $r['totals']['offer_discount']);
    }

    public function test_u2_a_saved_item_offer_now_an_order_offer_competes_in_the_order_phase(): void
    {
        $y = $this->percentOn('products', [$this->sareeP->id], 20);                         // Offer 1: an item offer when saved
        $saved = $this->saved($y);
        $y->update(['applies_to' => 'order', 'discount_value' => 10]);
        OfferItem::where('offer_id', $y->id)->delete();

        // no Saree: the saved item offer is dropped in the item phase; its live version (now 10 % off the order) competes later
        $r = $this->calc([$this->line('a', $this->a, 1)], ['saved_offers' => [$saved]]);
        $this->assertSame([$y->id => 'no_matching_items'], $r['saved_not_applied']);
        $this->assertSame(['offer_id' => $y->id, 'name' => 'Offer 1', 'type' => 'percent_off', 'discount' => 59.9, 'tier_min' => null, 'saved' => false], $r['order_offer']);
    }

    public function test_the_saved_order_offer_holds_the_order_slot(): void
    {
        $saved = $this->amountTiers([[3000, 300]]);                                        // Offer 1
        $snap = $this->saved($saved, 3000.0);
        OfferTier::where('offer_id', $saved->id)->update(['discount_value' => 1000]);       // the live version gives ₹1,000 now - not used
        $better = $this->percentOrder(20);                                                  // Offer 2
        $worse = $this->percentOrder(1);                                                    // Offer 3
        $lines = [$this->line('s', $this->sareeP, 2)];                                      // 3,998

        $r = $this->calc($lines, ['saved_offers' => [$snap]]);
        $this->assertSame(['offer_id' => $saved->id, 'name' => 'Offer 1', 'type' => 'amount_off', 'discount' => 300.0, 'tier_min' => 3000.0, 'saved' => true],
            $r['order_offer']);
        // 20 % = 799.60 would have done better: kept_saved_offer; 1 % = 39.98 would not: better_offer; the saved offer's live
        // version is not judged at all
        $this->assertSame([$better->id => 'kept_saved_offer', $worse->id => 'better_offer'], $r['not_applied']);
        $this->assertSame([], $r['saved_not_applied']);
        $this->assertSame([300.0, 3698.0], [$r['totals']['order_discount'], $r['totals']['net']]);

        // the slot taken (coupon / manual discount): the saved offer is dropped, and every live order offer too
        $r = $this->calc($lines, ['saved_offers' => [$snap], 'order_discount_taken' => true]);
        $this->assertNull($r['order_offer']);
        $this->assertSame([$saved->id => 'order_discount_taken'], $r['saved_not_applied']);
        $this->assertSame([$saved->id => 'order_discount_taken', $better->id => 'order_discount_taken', $worse->id => 'order_discount_taken'], $r['not_applied']);
    }

    public function test_the_saved_reward_offer_holds_the_reward_slot(): void
    {
        $belt = $this->reward([[999, $this->belt, null, 0, 1]]);                            // Offer 1 (saved)
        $snap = $this->saved($belt, 999.0);
        $dupatta = $this->reward([[999, $this->dupatta, null, 0, 1]]);                      // Offer 2: Dupatta free - better
        $cheap = $this->reward([[500, $this->belt, null, 50, 1]]);                          // Offer 3: Belt for ₹50 - worse
        $lines = [$this->line('s', $this->sareeP, 1), $this->rewardLine('t', $this->belt), $this->rewardLine('d', $this->dupatta)];

        // order value 1,999: the saved offer keeps the slot - the Belt free, 99.50; the Dupatta free (249.50) would have done
        // better; the Belt for ₹50 (49.50) would not
        $r = $this->calc($lines, ['saved_offers' => [$snap]]);
        $this->assertSame(['offer_id' => $belt->id, 'name' => 'Offer 1', 'type' => 'order_reward', 'discount' => 99.5, 'tier_min' => 999.0, 'special_price' => 0.0,
            'lines' => ['t' => ['units' => 1, 'discount' => 99.5]], 'saved' => true], $r['reward']);
        $this->assertSame([$dupatta->id => 'kept_saved_offer', $cheap->id => 'better_offer'], $r['not_applied']);
        $this->assertSame(['s' => $this->noLine(), 't' => ['offer_id' => $belt->id, 'discount' => 99.5, 'reward' => true, 'reward_units' => 1], 'd' => $this->noLine(true)],
            $r['lines']);
        $this->assertSame([['line' => 'd', 'code' => 'reward_line_unused']], array_map(fn ($w) => ['line' => $w['line'], 'code' => $w['code']], $r['warnings']));
        $this->assertSame([], $r['suggestions']);
        // live only, the Dupatta offer wins
        $this->assertSame($dupatta->id, $this->calc($lines)['reward']['offer_id']);
    }

    public function test_a_saved_reward_tier_stays_usable_after_its_item_was_archived(): void
    {
        $offer = $this->reward([[999, $this->belt, null, 0, 1]]);                           // Offer 1
        $terms = $this->terms($offer);                                                      // saved with the order
        $this->belt->delete();                                                              // archived since the order was saved
        // the order is edited later: its saved terms are hydrated now, with the reward item's current (archived) row
        $snap = ['offer' => OfferSnapshot::hydrate($this->store, $terms), 'tier_min' => 999.0];
        $this->assertTrue($snap['offer']->tiers[0]->rewardProduct->trashed());
        $lines = [$this->line('s', $this->sareeP, 1), $this->rewardLine('t', $this->belt)];

        // live: the tier's item can't be sold any more
        $live = $this->calc($lines);
        $this->assertNull($live['reward']);
        $this->assertSame('no_usable_reward', $live['not_applied'][$offer->id]);

        // saved: the tier the order was saved with stays usable (also when judged by the reward line)
        foreach ([[], ['reward_by_reward_line' => true]] as $extra) {
            $r = $this->calc($lines, ['saved_offers' => [$snap]] + $extra);
            $this->assertSame([$offer->id, 99.5, 999.0, 0.0, true],
                [$r['reward']['offer_id'], $r['reward']['discount'], $r['reward']['tier_min'], $r['reward']['special_price'], $r['reward']['saved']]);
            $this->assertSame([], $r['saved_not_applied']);
            $this->assertSame([], $r['not_applied']);
        }

        // only the tier it was saved with: without it, the archived item is not usable (saved, then its live version, both dropped)
        $r = $this->calc($lines, ['saved_offers' => [['offer' => $snap['offer'], 'tier_min' => null]]]);
        $this->assertNull($r['reward']);
        $this->assertSame([$offer->id => 'no_usable_reward'], $r['saved_not_applied']);
        $this->assertSame([$offer->id => 'no_usable_reward'], $r['not_applied']);
    }

    public function test_saved_offers_that_do_not_apply_give_reasons_and_saved_hints(): void
    {
        $reward = $this->reward([[999, $this->belt, null, 0, 1]]);                          // Offer 1
        $tiers = $this->amountTiers([[5000, 500]]);                                         // Offer 2
        $saved = [$this->saved($tiers), $this->saved($reward, 999.0)];
        $reward->delete();                                                                  // both deleted since: no live versions
        $tiers->delete();

        // 3,998: ₹1,002 short of the saved ₹5,000 tier; the saved reward's Belt line was removed from the order
        $r = $this->calc([$this->line('s', $this->sareeP, 2)], ['saved_offers' => $saved]);
        $this->assertSame([$tiers->id => 'no_tier_reached', $reward->id => 'reward_not_in_cart'], $r['saved_not_applied']);
        $this->assertSame([
            ['type' => 'reach_minimum', 'offer_id' => $tiers->id, 'missing' => 1002.0, 'tier_min' => 5000.0, 'tier_discount' => 500.0,
                'message' => 'Add ₹1,002 more to get ₹500 off ("Offer 2").', 'saved' => true],
            ['type' => 'add_reward', 'offer_id' => $reward->id, 'tier_min' => 999.0, 'product_id' => $this->belt->id, 'variant_id' => null, 'qty' => 1,
                'special_price' => 0.0, 'message' => 'The order qualifies: add Belt for free ("Offer 1").', 'saved' => true],
        ], $r['suggestions']);
        $this->assertSame([], $r['not_applied']);
        $this->assertNull($r['order_offer']);
        $this->assertNull($r['reward']);
    }

    public function test_a_removed_saved_offer_is_neither_applied_nor_reported(): void
    {
        $x = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $saved = $this->saved($x);
        $r = $this->calc([$this->line('a', $this->a, 1)], ['saved_offers' => [$saved], 'exclude_offer_ids' => [$x->id]]);
        $this->assertSame([], $r['item_offers']);
        $this->assertSame([], $r['saved_not_applied']);
        $this->assertSame([], $r['not_applied']);
        $this->assertSame(0.0, $r['totals']['offer_discount']);
    }

    // ================================================================== 4. reward_by_reward_line

    public function test_reward_by_reward_line(): void
    {
        $offer = $this->reward([[999, $this->belt, null, 0, 1], [2999, $this->lehenga, $this->lehRed, 0, 1], [4999, $this->a, null, 99, 1]]); // Offer 1
        // order value 2 × 1,999 + 3 × 499 = 5,495 (reward lines excluded); reward lines: the Belt and the Red Lehenga
        $lines = [$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->rewardLine('t', $this->belt),
            $this->rewardLine('r', $this->lehenga, 1, $this->lehRed)];

        // today's rule (no option, or false): the highest tier reached, ₹4,999 (Kurta A) - not in the order: no reward
        foreach ([[], ['reward_by_reward_line' => false]] as $options) {
            $r = $this->calc($lines, $options);
            $this->assertNull($r['reward']);
            $this->assertSame('reward_not_in_cart', $r['not_applied'][$offer->id]);
            $this->assertSame([$this->a->id, 4999.0], [$this->suggestionOf($r, 'add_reward')['product_id'], $this->suggestionOf($r, 'add_reward')['tier_min']]);
        }

        // true: the highest tier reached whose item is on a reward line - ₹2,999 (the Red Lehenga free, 2,499.00), not ₹999 (Belt)
        $r = $this->calc($lines, ['reward_by_reward_line' => true]);
        $this->assertSame(['offer_id' => $offer->id, 'name' => 'Offer 1', 'type' => 'order_reward', 'discount' => 2499.0, 'tier_min' => 2999.0,
            'special_price' => 0.0, 'lines' => ['r' => ['units' => 1, 'discount' => 2499.0]], 'saved' => false], $r['reward']);
        $this->assertSame([['line' => 't', 'code' => 'reward_line_unused']], array_map(fn ($w) => ['line' => $w['line'], 'code' => $w['code']], $r['warnings']));
        $this->assertSame([], $r['suggestions']);
        $this->assertSame([], $r['not_applied']);
        // gross 3,998 + 1,497 + 99.50 + 2,499 = 8,093.50; net 8,093.50 - 2,499 = 5,594.50
        $this->assertSame([5495.0, 2499.0, 5594.5], [$r['totals']['order_value'], $r['totals']['reward_discount'], $r['totals']['net']]);

        // no reached tier's item on a reward line: the highest sellable tier reached is suggested, as today (Kurta A) ...
        $plain = [$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3)];
        $r = $this->calc($plain, ['reward_by_reward_line' => true]);
        $this->assertNull($r['reward']);
        $this->assertSame('reward_not_in_cart', $r['not_applied'][$offer->id]);
        $s = $this->suggestionOf($r, 'add_reward');
        $this->assertSame([$this->a->id, null, 4999.0], [$s['product_id'], $s['variant_id'], $s['tier_min']]);
        // ... skipping a tier whose item can't be sold: Kurta A archived -> the Red Lehenga
        $this->a->delete();
        $s = $this->suggestionOf($this->calc($plain, ['reward_by_reward_line' => true]), 'add_reward');
        $this->assertSame([$this->lehenga->id, $this->lehRed->id, 2999.0], [$s['product_id'], $s['variant_id'], $s['tier_min']]);
    }

    // ================================================================== 5. new output keys

    public function test_units_and_saved_flags(): void
    {
        $b2g1 = $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);                    // Offer 1
        $saree = $this->percentOn('products', [$this->sareeP->id], 10);                     // Offer 2
        $tier = $this->amountTiers([[1000, 100]]);                                          // Offer 3
        $reward = $this->reward([[1000, $this->belt, null, 0, 1]]);                         // Offer 4
        $lines = [$this->line('a', $this->a, 3), $this->line('c', $this->c, 3), $this->line('s', $this->sareeP, 1), $this->rewardLine('t', $this->belt)];
        // Buy 2 Get 1 on 3 × 599 + 3 × 399: 6 units, 2 groups -> the 2 cheapest units (both Kurta C) free: 798.00, units {c: 2};
        // Saree 10 % = 199.90; order value 1,797 + 1,197 + 1,999 - 997.90 = 3,995.10 -> ₹100 off; the Belt free 99.50
        $expectItems = fn (bool $saved) => [
            ['offer_id' => $b2g1->id, 'name' => 'Offer 1', 'type' => 'buy_x_get_y', 'discount' => 798.0, 'lines' => ['c' => 798.0, 'a' => 0.0],
                'units' => ['c' => 2], 'saved' => $saved],
            ['offer_id' => $saree->id, 'name' => 'Offer 2', 'type' => 'percent_off', 'discount' => 199.9, 'lines' => ['s' => 199.9], 'units' => [], 'saved' => $saved],
        ];

        $r = $this->calc($lines, ['saved_offers' => []]);
        $this->assertSame($expectItems(false), $r['item_offers']);
        $this->assertSame(['offer_id' => $tier->id, 'name' => 'Offer 3', 'type' => 'amount_off', 'discount' => 100.0, 'tier_min' => 1000.0, 'saved' => false], $r['order_offer']);
        $this->assertSame([$reward->id, 99.5, false], [$r['reward']['offer_id'], $r['reward']['discount'], $r['reward']['saved']]);
        $this->assertSame([], $r['saved_not_applied']);
        $this->assertSame(3995.1, $r['totals']['order_value']);
        $this->assertArrayNotHasKey('units', $this->calc($lines)['item_offers'][0], 'no new keys without the new options');

        // the same offers saved (unchanged since): the same amounts, all flagged saved, their live versions out
        $r = $this->calc($lines, ['saved_offers' => [$this->saved($b2g1), $this->saved($saree), $this->saved($tier, 1000.0), $this->saved($reward, 1000.0)]]);
        $this->assertSame($expectItems(true), $r['item_offers']);
        $this->assertSame(['offer_id' => $tier->id, 'name' => 'Offer 3', 'type' => 'amount_off', 'discount' => 100.0, 'tier_min' => 1000.0, 'saved' => true], $r['order_offer']);
        $this->assertSame([$reward->id, 99.5, true], [$r['reward']['offer_id'], $r['reward']['discount'], $r['reward']['saved']]);
        $this->assertSame([], $r['not_applied']);
        $this->assertSame([], $r['saved_not_applied']);
        $this->assertSame($this->withoutNewKeys($r)['totals'], $this->calc($lines)['totals']);
    }

    public function test_units_cover_every_discounted_line(): void
    {
        $this->bxgy('categories', [$this->kurtaCat->id], 1, 1);
        // Buy 1 Get 1 on A, A, C, B: 4 units -> the 2 cheapest free: Kurta C (399) and Kurta B (499); both Kurta A bought
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('c', $this->c, 1), $this->line('b', $this->b, 1)], ['live_offers' => $this->engine()->liveOffers($this->store, now())]);
        $this->assertSame(['c' => 399.0, 'b' => 499.0, 'a' => 0.0], $r['item_offers'][0]['lines']);
        $this->assertSame(['c' => 1, 'b' => 1], $r['item_offers'][0]['units']);
        $this->assertSame([], $r['saved_not_applied']);
    }

    // ================================================================== 6. OfferSnapshot and SnapshotOffer

    public function test_terms_v1_shape(): void
    {
        $pct = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['name' => 'Kurta 20%', 'starts_at' => '2026-12-01 10:00:00']);
        $this->assertSame(['v' => 1,
            'offer' => ['id' => $pct->id, 'name' => 'Kurta 20%', 'description' => null, 'type' => 'percent_off', 'applies_to' => 'categories',
                'discount_value' => '20.00', 'max_discount' => null, 'min_order_value' => null, 'buy_qty' => null, 'get_qty' => null, 'get_applies_to' => null,
                'get_discount_percent' => null, 'max_uses_per_order' => null, 'priority' => 0, 'starts_at' => '2026-12-01 10:00:00', 'ends_at' => null],
            'targets' => [['product_id' => null, 'category_id' => $this->kurtaCat->id]], 'get_targets' => [], 'tiers' => []],
            OfferSnapshot::terms($this->loaded($pct)));

        $b = $this->bxgy('products', [$this->a->id, $this->b->id], 2, 1, 'categories', [$this->dupattaCat->id], 50, ['name' => 'B2G1', 'description' => 'Festive',
            'max_uses_per_order' => 3, 'min_order_value' => 999.5, 'priority' => 7, 'ends_at' => '2026-12-31 23:59:59', 'max_discount' => 250]);
        $this->assertSame(['v' => 1,
            'offer' => ['id' => $b->id, 'name' => 'B2G1', 'description' => 'Festive', 'type' => 'buy_x_get_y', 'applies_to' => 'products',
                'discount_value' => null, 'max_discount' => '250.00', 'min_order_value' => '999.50', 'buy_qty' => 2, 'get_qty' => 1, 'get_applies_to' => 'categories',
                'get_discount_percent' => '50.00', 'max_uses_per_order' => 3, 'priority' => 7, 'starts_at' => null, 'ends_at' => '2026-12-31 23:59:59'],
            'targets' => [['product_id' => $this->a->id, 'category_id' => null], ['product_id' => $this->b->id, 'category_id' => null]],
            'get_targets' => [['product_id' => null, 'category_id' => $this->dupattaCat->id]], 'tiers' => []],
            OfferSnapshot::terms($this->loaded($b)));

        $amount = $this->amountTiers([[3999, 500], [5999, 1000.5]], ['name' => 'Big order']);
        $this->assertSame([
            ['min_order_value' => '3999.00', 'discount_value' => '500.00', 'reward_product_id' => null, 'reward_variant_id' => null, 'reward_price' => null,
                'reward_qty' => null, 'reward_name' => null],
            ['min_order_value' => '5999.00', 'discount_value' => '1000.50', 'reward_product_id' => null, 'reward_variant_id' => null, 'reward_price' => null,
                'reward_qty' => null, 'reward_name' => null],
        ], OfferSnapshot::terms($this->loaded($amount))['tiers']);

        $gift = $this->reward([[2999, $this->lehenga, $this->lehRed, 0, 1], [4999, $this->a, null, 99.5, 2]], ['name' => 'Gift']);
        $terms = OfferSnapshot::terms($this->loaded($gift));
        $this->assertSame([
            ['min_order_value' => '2999.00', 'discount_value' => null, 'reward_product_id' => $this->lehenga->id, 'reward_variant_id' => $this->lehRed->id,
                'reward_price' => '0.00', 'reward_qty' => 1, 'reward_name' => 'Lehenga (Color: Red)'],
            ['min_order_value' => '4999.00', 'discount_value' => null, 'reward_product_id' => $this->a->id, 'reward_variant_id' => null,
                'reward_price' => '99.50', 'reward_qty' => 2, 'reward_name' => 'Kurta A'],
        ], $terms['tiers']);
        $this->assertSame(['order_reward', 'order'], [$terms['offer']['type'], $terms['offer']['applies_to']]);
        // never cost or stock data
        $json = json_encode($terms);
        $this->assertStringNotContainsString('cost', $json);
        $this->assertStringNotContainsString('stock', $json);
        $this->assertSame(1, OfferSnapshot::terms($this->loaded($gift))['v']);

        // built only from what the engine evaluated: an offer without its relations loaded is refused, never re-read
        $this->expectException(LogicException::class);
        OfferSnapshot::terms(Offer::findOrFail($gift->id));
    }

    public function test_hydrated_offers_carry_every_relation_the_engine_reads(): void
    {
        $pct = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $bxgy = $this->bxgy('categories', [$this->kurtaCat->id], 2, 1, 'categories', [$this->dupattaCat->id]);
        $tiers = $this->amountTiers([[999, 100], [4999, 500]]);
        $reward = $this->reward([[999, $this->belt, null, 0, 1], [2999, $this->lehenga, $this->lehRed, 0, 1]]);
        $each = $this->amountEach('products', [$this->sareeP->id], 50);
        $all = [$pct, $bxgy, $tiers, $reward, $each];
        $termsList = array_map(fn (Offer $o) => $this->terms($o), $all);

        $queries = [];
        DB::listen(function (QueryExecuted $q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $snaps = OfferSnapshot::hydrateMany($this->store, $termsList);
        // the reward items: one query for the products, one for the variants - nothing else
        $this->assertCount(2, $queries);
        $this->assertStringContainsString('"products"', $queries[0]);
        $this->assertStringContainsString('"product_variants"', $queries[1]);
        $this->assertSame([0, 1, 2, 3, 4], array_keys($snaps));
        foreach ($snaps as $i => $snap) {
            $this->assertInstanceOf(SnapshotOffer::class, $snap);
            $this->assertSame([$all[$i]->id, $this->store->id, true, false], [$snap->id, $snap->store_id, $snap->active, $snap->exists]);
            foreach (['targets', 'getTargets', 'tiers'] as $relation) {
                $this->assertTrue($snap->relationLoaded($relation), "{$relation} set");
            }
            foreach ($snap->tiers as $tier) {
                $this->assertTrue($tier->relationLoaded('rewardProduct') && $tier->relationLoaded('rewardVariant'));
            }
        }
        $this->assertSame($this->belt->id, $snaps[3]->tiers[0]->rewardProduct->id);
        $this->assertSame($this->lehRed->id, $snaps[3]->tiers[1]->rewardVariant->id);
        $this->assertNull($snaps[3]->tiers[0]->rewardVariant);
        $queries = [];
        OfferSnapshot::hydrateMany($this->store, [$termsList[0], $termsList[2]]);
        $this->assertSame([], $queries, 'no reward items: no query');

        // judged on the snapshots only: not one query on offers / offer_tiers / offer_items, no lazy loading
        $lines = [$this->line('a', $this->a, 2), $this->line('c', $this->c, 1), $this->line('d', $this->dupatta, 1), $this->line('s', $this->sareeP, 1),
            $this->rewardLine('t', $this->belt), $this->rewardLine('r', $this->lehenga, 1, $this->lehRed)];
        $saved = array_map(fn ($s) => ['offer' => $s, 'tier_min' => null], $snaps);
        Model::preventLazyLoading(true);
        $r = $this->calc($lines, ['live_offers' => collect(), 'saved_offers' => $saved]);
        Model::preventLazyLoading(false);
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => stripos($sql, 'offer') !== false)));
        // Kurta 20 %: 239.60 + 79.80 = 319.40 beats Buy 2 Get 1 (the Dupatta free, 249.50) for the Kurtas; ₹50 off the Saree;
        // Buy 2 Get 1 is left without Kurtas. Order value 1,198 + 399 + 249.50 + 1,999 = 3,845.50 - 369.40 = 3,476.10 ->
        // the ₹999 tier (100.00), ₹1,522.90 short of ₹4,999; reward: ₹2,999 reached - the Red Lehenga free (2,499.00)
        $this->assertSame([$pct->id, $each->id], array_column($r['item_offers'], 'offer_id'));
        $this->assertSame([319.4, 50.0], array_column($r['item_offers'], 'discount'));
        $this->assertSame([$bxgy->id => 'better_offer'], $r['saved_not_applied']);
        $this->assertSame([$tiers->id, 100.0, 999.0, true], [$r['order_offer']['offer_id'], $r['order_offer']['discount'], $r['order_offer']['tier_min'], $r['order_offer']['saved']]);
        $this->assertSame(1522.9, $this->suggestionOf($r, 'reach_tier', $tiers->id)['missing']);
        $this->assertTrue($this->suggestionOf($r, 'reach_tier', $tiers->id)['saved']);
        $this->assertSame([$reward->id, 2499.0, 2999.0, true], [$r['reward']['offer_id'], $r['reward']['discount'], $r['reward']['tier_min'], $r['reward']['saved']]);
        $this->assertSame(3476.1, $r['totals']['order_value']);
    }

    public function test_hydrate_checks_the_version_and_the_reward_items_store(): void
    {
        $gift = $this->reward([[999, $this->belt, null, 0, 1], [2999, $this->lehenga, $this->lehRed, 0, 1]]);
        $terms = $this->terms($gift);
        $this->assertNull(OfferSnapshot::hydrate($this->store, ['v' => 99] + $terms)); // an unknown version (P5: 2 is now quantity tiers)
        $this->assertNull(OfferSnapshot::hydrate($this->store, array_diff_key($terms, ['v' => 1])));
        $this->assertNull(OfferSnapshot::hydrate($this->store, []));
        $this->assertNull(OfferSnapshot::hydrateMany($this->store, [['v' => 99]])[0]);

        $snap = OfferSnapshot::hydrate($this->store, $terms);
        $this->assertSame([$gift->id, $gift->name, 'order_reward', 'order', true], [$snap->id, $snap->name, $snap->type, $snap->applies_to, $snap->active]);
        $this->assertSame(['999.00', '0.00', 1], [$snap->tiers[0]->min_order_value, $snap->tiers[0]->reward_price, $snap->tiers[0]->reward_qty]);

        // reward items of another store, or a variant of another product: not set (the tier can't be used)
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $theirs = $this->product(['name' => 'Theirs', 'sku' => 'THEIRS', 'selling_price' => 10], $sibling);
        $terms['tiers'][0]['reward_product_id'] = $theirs->id;
        $terms['tiers'][1]['reward_variant_id'] = $this->red->id; // a variant of the fixture Silk Saree, not of the Lehenga
        $snap = OfferSnapshot::hydrate($this->store, $terms);
        $this->assertNull($snap->tiers[0]->rewardProduct);
        $this->assertSame($this->lehenga->id, $snap->tiers[1]->rewardProduct->id);
        $this->assertNull($snap->tiers[1]->rewardVariant);
    }

    public function test_a_snapshot_offer_is_read_only(): void
    {
        $offer = $this->percentOrder(10, ['name' => 'Live name']);
        $snap = $this->saved($offer)['offer'];
        foreach (['save' => fn () => $snap->save(), 'update' => fn () => $snap->update(['name' => 'Changed']), 'delete' => fn () => $snap->delete()] as $what => $call) {
            try {
                $call();
                $this->fail("{$what}() did not throw");
            } catch (LogicException $e) {
                $this->assertStringContainsString('read-only', $e->getMessage(), $what);
            }
        }
        $this->assertSame(['Live name', 1], [Offer::findOrFail($offer->id)->name, Offer::count()]);

        // a relation that was not set is never loaded from the live offer
        $bare = (new SnapshotOffer())->forceFill(['id' => $offer->id, 'type' => 'percent_off']);
        $this->expectException(LogicException::class);
        $bare->tiers;
    }
}
