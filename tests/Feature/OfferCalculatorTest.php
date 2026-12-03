<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\OfferCalculator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 2: the offer calculation engine (App\Services\OfferCalculator). Every expected amount is worked out by hand
 * in the comment next to it (₹; paise rounded half up once per discount). Rules: D1-D14 and the user's decisions R1-R4
 * (2026-12-01) - see the class doc of OfferCalculator.
 * Catalogue: Kurta A ₹599, Kurta B ₹499, Kurta C ₹399 (category Kurta), Saree ₹1,999 (Saree), Dupatta ₹249.50 (Dupatta),
 * Belt ₹99.50 (no category), Lehenga (variable, Lehenga): Red ₹2,499, Blue ₹2,999.
 */
class OfferCalculatorTest extends TestCase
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

    // ------------------------------------------------------------------ helpers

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

    private function calc(array $lines, array $options = []): array
    {
        return app(OfferCalculator::class)->calculate($this->store, $lines, $options);
    }

    private function totals(array $r, array $expected): void
    {
        foreach ($expected as $key => $value) {
            $this->assertSame((float) $value, $r['totals'][$key], "totals.{$key}");
        }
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

    // ================================================================== 1. Percentage discount

    public function test_percentage_off_the_whole_order(): void
    {
        $offer = $this->percentOrder(10);
        // 2 × 599 = 1,198 + 1,999 = 3,197.00; 10 % = 319.70
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame($offer->id, $r['order_offer']['offer_id']);
        $this->assertSame(319.7, $r['order_offer']['discount']);
        $this->assertNull($r['order_offer']['tier_min']);
        $this->totals($r, ['gross' => 3197, 'item_discount' => 0, 'order_value' => 3197, 'order_discount' => 319.7, 'offer_discount' => 319.7, 'net' => 2877.3]);
        $this->assertSame(['a' => 0.0, 's' => 0.0], $this->discounts($r), 'an order discount is not put on the lines');
        $this->assertSame([], $r['item_offers']);
    }

    public function test_percentage_minimum_order_value_boundaries(): void
    {
        $offer = $this->percentOrder(10, ['min_order_value' => 3000]);
        // 599 + 399 + 1,999 = 2,997.00 < 3,000: not applied, ₹3 short
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('c', $this->c, 1), $this->line('s', $this->sareeP, 1)]);
        $this->assertNull($r['order_offer']);
        $this->assertSame('minimum_not_reached', $r['not_applied'][$offer->id]);
        $this->assertSame(3.0, $this->suggestionOf($r, 'reach_minimum', $offer->id)['missing']);
        // 599 + 401.99 (typed price) + 1,999 = 2,999.99: still 0.01 short
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('c', $this->c, 1, 401.99), $this->line('s', $this->sareeP, 1)]);
        $this->assertNull($r['order_offer']);
        $this->assertSame(0.01, $this->suggestionOf($r, 'reach_minimum', $offer->id)['missing']);
        // 599 + 402 + 1,999 = 3,000.00 exactly: applies, 10 % = 300.00
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('c', $this->c, 1, 402), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame(300.0, $r['order_offer']['discount']);
    }

    public function test_percentage_maximum_discount(): void
    {
        $capped = $this->percentOrder(20, ['max_discount' => 500]);
        // 20 % of 3,197.00 = 639.40 -> capped at 500.00
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame(500.0, $r['order_offer']['discount']);
        $capped->update(['max_discount' => 700]);
        // 639.40 is under the 700 cap
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame(639.4, $r['order_offer']['discount']);
        $capped->update(['max_discount' => 639.40]);
        $this->assertSame(639.4, $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 1)])['order_offer']['discount'], 'cap exactly equal');
    }

    public function test_percentage_on_selected_categories(): void
    {
        $offer = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        // Kurta lines only: 2 × 599 = 1,198 × 20 % = 239.60; 399 × 20 % = 79.80; total 319.40; Saree untouched
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('c', $this->c, 1), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame(['a' => 239.6, 'c' => 79.8, 's' => 0.0], $this->discounts($r));
        $this->assertSame([$offer->id, $offer->id, null], array_column($r['lines'], 'offer_id'));
        $this->assertSame(['a' => 239.6, 'c' => 79.8], $r['item_offers'][0]['lines']);
        // gross 1,198 + 399 + 1,999 = 3,596.00; order value 3,596.00 - 319.40 = 3,276.60
        $this->totals($r, ['gross' => 3596, 'item_discount' => 319.4, 'order_value' => 3276.6, 'offer_discount' => 319.4, 'net' => 3276.6]);
    }

    public function test_percentage_on_selected_products_rounds_half_up(): void
    {
        $this->percentOn('products', [$this->b->id, $this->dupatta->id], 15);
        // Kurta B 499 × 15 % = 74.85; Dupatta 3 × 249.50 = 748.50 × 15 % = 112.275 -> 112.28 (half up); Kurta C not selected
        $r = $this->calc([$this->line('b', $this->b, 1), $this->line('d', $this->dupatta, 3), $this->line('c', $this->c, 1)]);
        $this->assertSame(['b' => 74.85, 'd' => 112.28, 'c' => 0.0], $this->discounts($r));
        $this->totals($r, ['item_discount' => 187.13]);
    }

    public function test_percentage_rounding_examples(): void
    {
        $this->percentOn('products', [$this->dupatta->id], 12.5);
        // 249.50 × 12.5 % = 31.1875 -> 31.19
        $this->assertSame(31.19, $this->calc([$this->line('d', $this->dupatta, 1)])['totals']['item_discount']);
        // 748.50 × 12.5 % = 93.5625 -> 93.56
        $this->assertSame(93.56, $this->calc([$this->line('d', $this->dupatta, 3)])['totals']['item_discount']);
    }

    public function test_an_item_maximum_discount_is_shared_by_proportion_and_adds_up_exactly(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 50, ['max_discount' => 300]);
        // uncapped 299.50 + 249.50 + 199.50 = 748.50 > 300 -> share 30,000 paise by 599 : 499 : 399 (of 1,497):
        //   30,000 × 59,900 / 149,700 = 12,004 r 1,200 | × 49,900 = 10,000 r 0 | × 39,900 = 7,995 r 148,500 -> 29,999;
        //   the 1 paisa left goes to the largest remainder (Kurta C): 120.04 + 100.00 + 79.96 = 300.00
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1), $this->line('c', $this->c, 1)]);
        $this->assertSame(['a' => 120.04, 'b' => 100.0, 'c' => 79.96], $this->discounts($r));
        $this->totals($r, ['item_discount' => 300]);
    }

    public function test_an_item_minimum_order_value_is_judged_before_any_offers(): void
    {
        $kurta = $this->percentOn('categories', [$this->kurtaCat->id], 20, ['min_order_value' => 2000]);
        // 599 + 1,999 = 2,598 >= 2,000: 599 × 20 % = 119.80
        $this->assertSame(119.8, $this->calc([$this->line('a', $this->a, 1), $this->line('s', $this->sareeP, 1)])['totals']['item_discount']);
        // 599 + 499 = 1,098 < 2,000: not applied, ₹902 short
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1)]);
        $this->assertSame('minimum_not_reached', $r['not_applied'][$kurta->id]);
        $this->assertSame(902.0, $this->suggestionOf($r, 'reach_minimum', $kurta->id)['missing']);
        // R3: another item offer's discount does not count against it - 50 % off the Saree (999.50) still leaves the
        // order at 2,598 before offers
        $this->percentOn('products', [$this->sareeP->id], 50);
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame(['a' => 119.8, 's' => 999.5], $this->discounts($r));
        // R3 / R1: reward lines are not part of it - 599 + a Saree added as a reward = 599 before offers
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('r', $this->sareeP, 1, null, null, ['reward' => true])]);
        $this->assertSame('minimum_not_reached', $r['not_applied'][$kurta->id]);
    }

    // ================================================================== 2. Fixed amount discount

    public function test_fixed_amount_tiers_only_the_highest_reached_applies(): void
    {
        $offer = $this->amountTiers([[5999, 1000], [3999, 500]]);
        $at = fn ($value) => $this->calc([$this->line('x', $this->sareeP, 1, $value)]);
        $r = $at(3998.99);
        $this->assertNull($r['order_offer']);
        $this->assertSame('no_tier_reached', $r['not_applied'][$offer->id]);
        $this->assertSame(0.01, $this->suggestionOf($r, 'reach_minimum', $offer->id)['missing']);
        $this->assertSame([500.0, 3999.0], [$at(3999)['order_offer']['discount'], $at(3999)['order_offer']['tier_min']]);
        $this->assertSame(500.0, $at(5000)['order_offer']['discount']);
        $this->assertSame([1000.0, 5999.0], [$at(5999)['order_offer']['discount'], $at(5999)['order_offer']['tier_min']]);
        $this->assertSame(1000.0, $at(6500)['order_offer']['discount']);
        $this->totals($at(6500), ['order_value' => 6500, 'order_discount' => 1000, 'net' => 5500]);
    }

    public function test_fixed_amount_suggests_the_next_tier(): void
    {
        $offer = $this->amountTiers([[3999, 500], [5999, 1000]]);
        // 4,500: ₹500 off now; ₹1,499 more for ₹1,000 off
        $r = $this->calc([$this->line('x', $this->sareeP, 1, 4500)]);
        $this->assertSame(500.0, $r['order_offer']['discount']);
        $s = $this->suggestionOf($r, 'reach_tier', $offer->id);
        $this->assertSame([1499.0, 5999.0, 1000.0], [$s['missing'], $s['tier_min'], $s['tier_discount']]);
        $this->assertSame('Add ₹1,499 more to get ₹1,000 off ("' . $offer->name . '").', $s['message']);
    }

    public function test_fixed_amount_never_takes_more_than_the_order_value(): void
    {
        $this->amountTiers([[0, 100]]);
        // a ₹50 order: ₹100 off is capped at 50.00
        $r = $this->calc([$this->line('x', $this->belt, 1, 50)]);
        $this->assertSame(50.0, $r['order_offer']['discount']);
        $this->totals($r, ['net' => 0]);
    }

    public function test_fixed_amount_off_each_unit_of_selected_items(): void
    {
        $this->amountEach('categories', [$this->kurtaCat->id], 50);
        // 2 Kurta A × 50 = 100.00; 1 Kurta C × 50 = 50.00; Saree not a Kurta
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('c', $this->c, 1), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame(['a' => 100.0, 'c' => 50.0, 's' => 0.0], $this->discounts($r));
        $this->totals($r, ['item_discount' => 150]);
    }

    public function test_fixed_amount_per_unit_never_takes_more_than_the_line(): void
    {
        $this->amountEach('products', [$this->c->id], 700);
        // ₹700 off each ₹399 unit: capped at the line, 2 × 399 = 798.00
        $r = $this->calc([$this->line('c', $this->c, 2)]);
        $this->assertSame(798.0, $r['lines']['c']['discount']);
        $this->totals($r, ['net' => 0]);
    }

    // ================================================================== 3. Buy X Get Y

    public function test_buy_2_get_1_free_the_cheapest_unit(): void
    {
        $offer = $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);
        // 599, 499, 399: the cheapest (399) is free; all three lines are used by the offer
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1), $this->line('c', $this->c, 1)]);
        $this->assertSame(['a' => 0.0, 'b' => 0.0, 'c' => 399.0], $this->discounts($r));
        $this->assertSame([$offer->id, $offer->id, $offer->id], array_column($r['lines'], 'offer_id'));
        $this->totals($r, ['item_discount' => 399, 'net' => 1098]);
    }

    public function test_buy_x_get_y_discounts_the_cheapest_units_across_all_lines(): void
    {
        $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);
        // 3 × 599 + 3 × 399 = 6 units -> 2 groups -> the 2 cheapest units overall (both 399) are free: 798.00
        // (not one per group of three expensive-first, which would give 599 + 399)
        $r = $this->calc([$this->line('a', $this->a, 3), $this->line('c', $this->c, 3)]);
        $this->assertSame(['a' => 0.0, 'c' => 798.0], $this->discounts($r));
    }

    public function test_buy_x_get_y_repeat_limit(): void
    {
        $this->bxgy('categories', [$this->kurtaCat->id], 2, 1, 'same', [], 100, ['max_uses_per_order' => 1]);
        // 6 units would give 2 free; the limit allows 1: 399.00
        $r = $this->calc([$this->line('a', $this->a, 3), $this->line('c', $this->c, 3)]);
        $this->assertSame(399.0, $r['totals']['item_discount']);
        $this->assertNull($this->suggestionOf($r, 'add_get_items'), 'no "add more" at the limit');
    }

    public function test_buy_x_get_y_short_group_and_not_enough_units(): void
    {
        $b2g2 = $this->bxgy('products', [$this->a->id], 2, 2);
        // Buy 2 Get 2 with 3 units: 2 bought, 1 of the 2 earned units is there -> 599.00 free, "add 1 more"
        $r = $this->calc([$this->line('a', $this->a, 3)]);
        $this->assertSame(599.0, $r['totals']['item_discount']);
        $this->assertSame(1, $this->suggestionOf($r, 'add_get_items', $b2g2->id)['qty']);
        $b2g2->update(['active' => false]);

        $b2g1 = $this->bxgy('products', [$this->a->id], 2, 1);
        // Buy 2 Get 1 with only 2 units: nothing free yet, "add 1 more to get it free"
        $r = $this->calc([$this->line('a', $this->a, 2)]);
        $this->assertSame(0.0, $r['totals']['item_discount']);
        $this->assertSame('not_enough_items', $r['not_applied'][$b2g1->id]);
        $s = $this->suggestionOf($r, 'add_get_items', $b2g1->id);
        $this->assertSame(1, $s['qty']);
        $this->assertStringContainsString('to get it free', $s['message']);
    }

    public function test_buy_x_get_y_at_a_percentage_off(): void
    {
        $this->bxgy('categories', [$this->kurtaCat->id], 1, 1, 'same', [], 50);
        // Buy 1 Get 1 at 50 %: 599 and 499 -> the cheaper 499 × 50 % = 249.50
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1)]);
        $this->assertSame(['a' => 0.0, 'b' => 249.5], $this->discounts($r));
    }

    public function test_buy_x_get_y_percentage_rounding(): void
    {
        $this->bxgy('products', [$this->dupatta->id], 1, 1, 'same', [], 33.33);
        // 249.50 × 33.33 % = 83.15835 -> 83.16
        $this->assertSame(83.16, $this->calc([$this->line('d', $this->dupatta, 2)])['totals']['item_discount']);
    }

    public function test_buy_from_one_category_get_another_category(): void
    {
        $offer = $this->bxgy('categories', [$this->kurtaCat->id], 2, 1, 'categories', [$this->dupattaCat->id]);
        // 2 Kurtas + 1 Dupatta: the Dupatta (249.50) is free
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('d', $this->dupatta, 1)]);
        $this->assertSame(['a' => 0.0, 'd' => 249.5], $this->discounts($r));
        // 2 Kurtas, no Dupatta yet: nothing, "add 1"
        $r = $this->calc([$this->line('a', $this->a, 2)]);
        $this->assertSame(0.0, $r['totals']['item_discount']);
        $this->assertSame(1, $this->suggestionOf($r, 'add_get_items', $offer->id)['qty']);
        // 4 Kurtas + 3 Dupattas: 2 groups (Dupatta + 2 Kurtas each); the 3rd Dupatta has no Kurtas left -> 2 × 249.50 = 499.00
        $r = $this->calc([$this->line('a', $this->a, 4), $this->line('d', $this->dupatta, 3)]);
        $this->assertSame(['a' => 0.0, 'd' => 499.0], $this->discounts($r));
        $this->assertNull($this->suggestionOf($r, 'add_get_items'));
        // 5 Kurtas + 1 Dupatta: 1 group; 3 Kurtas left earn another -> "add 1 more Dupatta"
        $r = $this->calc([$this->line('a', $this->a, 5), $this->line('d', $this->dupatta, 1)]);
        $this->assertSame(249.5, $r['totals']['item_discount']);
        $this->assertSame(1, $this->suggestionOf($r, 'add_get_items', $offer->id)['qty']);
    }

    public function test_buy_one_product_get_a_different_product(): void
    {
        $this->bxgy('products', [$this->a->id], 1, 1, 'products', [$this->b->id]);
        // buy Kurta A, get Kurta B free: 499.00
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1)]);
        $this->assertSame(['a' => 0.0, 'b' => 499.0], $this->discounts($r));
    }

    public function test_buy_any_products_get_the_cheapest_free(): void
    {
        $this->bxgy('order', [], 3, 1);
        // any products: 99.50, 249.50, 399, 399 -> 4 units -> 1 free: the Belt 99.50
        $r = $this->calc([$this->line('t', $this->belt, 1), $this->line('d', $this->dupatta, 1), $this->line('c', $this->c, 2)]);
        $this->assertSame(['t' => 99.5, 'd' => 0.0, 'c' => 0.0], $this->discounts($r));
    }

    // ================================================================== 4. Special price on order value (rewards)

    private function rewardOffer(array $over = []): Offer
    {
        // ₹2,999+: a Red Lehenga free; ₹4,999+: a Kurta A for ₹99
        return $this->reward([[2999, $this->lehenga, $this->lehRed, 0, 1], [4999, $this->a, null, 99, 1]], $over);
    }

    public function test_reward_highest_tier_on_the_reward_line(): void
    {
        $offer = $this->rewardOffer();
        // order value 2 × 1,999 + 3 × 499 = 5,495 (the reward line does not count, R1) -> ₹4,999 tier: Kurta A 599 -> 99 = 500.00
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->line('r', $this->a, 1, null, null, ['reward' => true])]);
        $this->assertSame($offer->id, $r['reward']['offer_id']);
        $this->assertSame([500.0, 4999.0, 99.0], [$r['reward']['discount'], $r['reward']['tier_min'], $r['reward']['special_price']]);
        $this->assertSame(['r' => ['units' => 1, 'discount' => 500.0]], $r['reward']['lines']);
        $this->assertSame(['offer_id' => $offer->id, 'discount' => 500.0, 'reward' => true, 'reward_units' => 1], $r['lines']['r']);
        // gross 3,998 + 1,497 + 599 = 6,094; net 6,094 - 500 = 5,594
        $this->totals($r, ['gross' => 6094, 'order_value' => 5495, 'reward_discount' => 500, 'offer_discount' => 500, 'net' => 5594]);
        $this->assertSame([], $r['warnings']);
    }

    public function test_reward_lower_tier_free_variant_and_next_tier_hint(): void
    {
        $offer = $this->rewardOffer();
        // 1,999 + 2 × 599 + 499 = 3,696 -> ₹2,999 tier: Red Lehenga 2,499 free = 2,499.00; ₹1,303 more for the next tier
        $r = $this->calc([$this->line('s', $this->sareeP, 1), $this->line('a', $this->a, 2), $this->line('b', $this->b, 1),
            $this->line('r', $this->lehenga, 1, null, $this->lehRed, ['reward' => true])]);
        $this->assertSame([2499.0, 2999.0, 0.0], [$r['reward']['discount'], $r['reward']['tier_min'], $r['reward']['special_price']]);
        $this->assertSame(1303.0, $this->suggestionOf($r, 'reach_tier', $offer->id)['missing']);
    }

    public function test_reward_only_on_the_highest_tier_item(): void
    {
        $this->rewardOffer();
        // 5,495 reaches ₹4,999 (Kurta A), but the order has the Red Lehenga as its reward line: no reward, the line is flagged,
        // and Kurta A is suggested
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->line('r', $this->lehenga, 1, null, $this->lehRed, ['reward' => true])]);
        $this->assertNull($r['reward']);
        $this->assertSame('reward_line_unused', $r['warnings'][0]['code']);
        $this->assertSame($this->a->id, $this->suggestionOf($r, 'add_reward')['product_id']);
    }

    public function test_reward_not_in_the_order_is_suggested_not_added(): void
    {
        $offer = $this->rewardOffer();
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3)]);
        $this->assertNull($r['reward']);
        $this->assertSame('reward_not_in_cart', $r['not_applied'][$offer->id]);
        $s = $this->suggestionOf($r, 'add_reward', $offer->id);
        $this->assertSame([4999.0, $this->a->id, null, 1, 99.0], [$s['tier_min'], $s['product_id'], $s['variant_id'], $s['qty'], $s['special_price']]);
        $this->assertSame('The order qualifies: add Kurta A for ₹99 ("' . $offer->name . '").', $s['message']);
        $this->totals($r, ['reward_discount' => 0, 'net' => 5495]);
    }

    public function test_reward_quantity_limit(): void
    {
        $this->reward([[4999, $this->a, null, 99, 2]]);
        // 3 Kurta A added as rewards, the tier gives 2: 2 × (599 - 99) = 1,000.00; the 3rd unit stays at 599
        $r = $this->calc([$this->line('s', $this->sareeP, 3), $this->line('r', $this->a, 3, null, null, ['reward' => true])]);
        $this->assertSame(1000.0, $r['reward']['discount']);
        $this->assertSame(['offer_id' => $r['reward']['offer_id'], 'discount' => 1000.0, 'reward' => true, 'reward_units' => 2], $r['lines']['r']);
        $this->assertSame('reward_units_limited', $r['warnings'][0]['code']);
    }

    public function test_reward_lines_do_not_count_towards_the_order_value(): void
    {
        $this->rewardOffer();
        // R1: 2 × 1,999 + 499 + 399 = 4,896; the Kurta A reward line (599) would make 5,495 but does not count ->
        // only ₹2,999 is reached (Red Lehenga): the Kurta A line gets nothing
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 1), $this->line('c', $this->c, 1),
            $this->line('r', $this->a, 1, null, null, ['reward' => true])]);
        $this->assertSame(4896.0, $r['totals']['order_value']);
        $this->assertNull($r['reward']);
        $this->assertSame($this->lehRed->id, $this->suggestionOf($r, 'add_reward')['variant_id']);
        $this->assertSame('reward_line_unused', $r['warnings'][0]['code']);
    }

    public function test_reward_price_typed_below_the_special_price_gives_no_negative_discount(): void
    {
        $this->rewardOffer();
        $r = $this->calc([$this->line('s', $this->sareeP, 3), $this->line('r', $this->a, 1, 50, null, ['reward' => true])]);
        $this->assertSame(0.0, $r['reward']['discount']);
        $this->totals($r, ['net' => 5997 + 50]);
    }

    public function test_reward_variant_must_match(): void
    {
        $this->rewardOffer();
        // ₹2,999 tier is the Red Lehenga; a Blue Lehenga reward line does not get it
        $r = $this->calc([$this->line('s', $this->sareeP, 1), $this->line('a', $this->a, 2), $this->line('b', $this->b, 1),
            $this->line('r', $this->lehenga, 1, null, $this->lehBlue, ['reward' => true])]);
        $this->assertNull($r['reward']);
        $this->assertSame($this->lehRed->id, $this->suggestionOf($r, 'add_reward')['variant_id']);
    }

    public function test_only_one_reward_offer_the_biggest_saving(): void
    {
        $beltFree = $this->reward([[999, $this->belt, null, 0, 1]]);
        $dupattaFree = $this->reward([[999, $this->dupatta, null, 0, 1]]);
        // both qualify (1,999) and both rewards are in the order: Dupatta free (249.50) beats Belt free (99.50)
        $r = $this->calc([$this->line('s', $this->sareeP, 1), $this->line('t', $this->belt, 1, null, null, ['reward' => true]),
            $this->line('d', $this->dupatta, 1, null, null, ['reward' => true])]);
        $this->assertSame($dupattaFree->id, $r['reward']['offer_id']);
        $this->assertSame(249.5, $r['reward']['discount']);
        $this->assertSame('better_offer', $r['not_applied'][$beltFree->id]);
        $this->assertSame([['line' => 't', 'code' => 'reward_line_unused']], array_map(fn ($w) => ['line' => $w['line'], 'code' => $w['code']], $r['warnings']));
    }

    public function test_reward_tier_whose_item_cannot_be_sold_falls_back_to_the_next_tier(): void
    {
        $offer = $this->reward([[2999, $this->belt, null, 0, 1], [4999, $this->dupatta, null, 0, 1]]);
        $this->dupatta->delete(); // archived: the ₹4,999 tier can't be used
        $r = $this->calc([$this->line('s', $this->sareeP, 3), $this->line('t', $this->belt, 1, null, null, ['reward' => true])]);
        $this->assertSame([99.5, 2999.0], [$r['reward']['discount'], $r['reward']['tier_min']]);
        // a deleted product (tier without its item) is skipped the same way
        OfferTier::where('offer_id', $offer->id)->where('min_order_value', 4999)->update(['reward_product_id' => null]);
        $this->assertSame(99.5, $this->calc([$this->line('s', $this->sareeP, 3), $this->line('t', $this->belt, 1, null, null, ['reward' => true])])['reward']['discount']);
    }

    // ================================================================== multiple offers, priority, stacking

    public function test_the_biggest_saving_wins_a_line(): void
    {
        $pct = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $each = $this->amountEach('categories', [$this->kurtaCat->id], 150);
        // Kurta A 599: 20 % = 119.80 vs ₹150 off -> ₹150 wins
        $r = $this->calc([$this->line('a', $this->a, 1)]);
        $this->assertSame(['offer_id' => $each->id, 'discount' => 150.0], array_intersect_key($r['lines']['a'], ['offer_id' => 1, 'discount' => 1]));
        $this->assertSame('better_offer', $r['not_applied'][$pct->id]);
        // staff removed the ₹150 offer from this order (D1): 20 % applies
        $r = $this->calc([$this->line('a', $this->a, 1)], ['exclude_offer_ids' => [$each->id]]);
        $this->assertSame(['offer_id' => $pct->id, 'discount' => 119.8], array_intersect_key($r['lines']['a'], ['offer_id' => 1, 'discount' => 1]));
    }

    public function test_equal_savings_go_to_the_higher_priority_then_the_older_offer(): void
    {
        $older = $this->percentOn('categories', [$this->kurtaCat->id], 10, ['priority' => 1]);
        $higher = $this->percentOn('categories', [$this->kurtaCat->id], 10, ['priority' => 5]);
        $this->assertSame($higher->id, $this->calc([$this->line('a', $this->a, 1)])['lines']['a']['offer_id']);
        $higher->update(['priority' => 1]);
        $this->assertSame($older->id, $this->calc([$this->line('a', $this->a, 1)])['lines']['a']['offer_id'], 'same priority: the older offer');
    }

    public function test_item_offers_share_the_lines_one_offer_per_line(): void
    {
        $bxgy = $this->bxgy('products', [$this->b->id, $this->c->id], 1, 1);
        $pct = $this->percentOn('categories', [$this->kurtaCat->id], 20);
        // Buy 1 Get 1 on B + C saves 399 (C free) > 20 % of all three Kurtas (119.80 + 99.80 + 79.80 = 299.40): it takes B and C;
        // then 20 % applies to the line left, Kurta A: 119.80. Total 518.80
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('b', $this->b, 1), $this->line('c', $this->c, 1)]);
        $this->assertSame(['a' => 119.8, 'b' => 0.0, 'c' => 399.0], $this->discounts($r));
        $this->assertSame([$pct->id, $bxgy->id, $bxgy->id], array_column($r['lines'], 'offer_id'));
        $this->assertSame([$bxgy->id, $pct->id], array_column($r['item_offers'], 'offer_id'), 'in the order applied');
        $this->totals($r, ['item_discount' => 518.8]);
    }

    public function test_order_discount_is_on_the_value_after_item_offers(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $order = $this->percentOrder(10);
        // 599 + 1,999 = 2,598; Kurta 20 % = 119.80 -> order value 2,478.20; 10 % = 247.82; total 367.62; net 2,230.38
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('s', $this->sareeP, 1)]);
        $this->totals($r, ['item_discount' => 119.8, 'order_value' => 2478.2, 'order_discount' => 247.82, 'offer_discount' => 367.62, 'net' => 2230.38]);
        // D5: its minimum is judged on the value after item offers - 2,478.20 < 2,500 (although 2,598 before)
        $order->update(['min_order_value' => 2500]);
        $r = $this->calc([$this->line('a', $this->a, 1), $this->line('s', $this->sareeP, 1)]);
        $this->assertNull($r['order_offer']);
        $this->assertSame(21.8, $this->suggestionOf($r, 'reach_minimum', $order->id)['missing']);
    }

    public function test_one_order_discount_offer_the_biggest_saving(): void
    {
        $pct = $this->percentOrder(10);
        $tier = $this->amountTiers([[3000, 300]]);
        // 3,197: 10 % = 319.70 vs ₹300 -> 10 %
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 1)]);
        $this->assertSame($pct->id, $r['order_offer']['offer_id']);
        $this->assertSame('better_offer', $r['not_applied'][$tier->id]);
        // equal savings (319.70 each): the higher priority
        OfferTier::where('offer_id', $tier->id)->update(['discount_value' => 319.70]);
        $tier->update(['priority' => 3]);
        $this->assertSame($tier->id, $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 1)])['order_offer']['offer_id']);
    }

    public function test_a_reward_and_an_order_discount_both_apply(): void
    {
        $tier = $this->amountTiers([[3999, 500]]);
        $reward = $this->rewardOffer();
        // R2: order value 5,495 -> ₹500 off the order AND Kurta A for ₹99 (500.00): 1,000.00 off
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->line('r', $this->a, 1, null, null, ['reward' => true])]);
        $this->assertSame([$tier->id, $reward->id], [$r['order_offer']['offer_id'], $r['reward']['offer_id']]);
        $this->totals($r, ['order_discount' => 500, 'reward_discount' => 500, 'offer_discount' => 1000, 'net' => 6094 - 1000]);
    }

    public function test_a_coupon_or_manual_order_discount_takes_the_order_slot(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $order = $this->percentOrder(10);
        $reward = $this->rewardOffer();
        // D3: with a coupon / manual order discount, no order-discount offer; item offers and the reward still apply
        $r = $this->calc([$this->line('s', $this->sareeP, 2), $this->line('b', $this->b, 3), $this->line('r', $this->a, 1, null, null, ['reward' => true])],
            ['order_discount_taken' => true]);
        $this->assertNull($r['order_offer']);
        $this->assertSame('order_discount_taken', $r['not_applied'][$order->id]);
        $this->assertSame(299.4, $r['totals']['item_discount']); // 3 × 499 = 1,497 × 20 %
        // order value 3,998 + 1,497 - 299.40 = 5,195.60 >= 4,999 -> the reward still applies
        $this->assertSame($reward->id, $r['reward']['offer_id']);
    }

    public function test_a_manual_line_discount_wins_over_item_offers(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        // R4: Kurta A with ₹100 manual discount (599 -> 499) gets no item offer but counts: order value 499 + (499 - 99.80) = 898.20
        $r = $this->calc([$this->line('a', $this->a, 1, null, null, ['manual_discount' => 100]), $this->line('b', $this->b, 1)]);
        $this->assertSame(['a' => 0.0, 'b' => 99.8], $this->discounts($r));
        $this->assertNull($r['lines']['a']['offer_id']);
        $this->totals($r, ['gross' => 1098, 'manual_discount' => 100, 'item_discount' => 99.8, 'order_value' => 898.2, 'net' => 898.2]);
        // ... and it can't be a reward line
        $r = $this->calc([$this->line('a', $this->a, 1, null, null, ['manual_discount' => 100, 'reward' => true])]);
        $this->assertFalse($r['lines']['a']['reward']);
        $this->assertSame('reward_with_manual_discount', $r['warnings'][0]['code']);
    }

    // ================================================================== statuses, stores

    public function test_only_switched_on_offers_inside_their_schedule_count(): void
    {
        $now = Carbon::parse('2026-12-10 12:00:00', 'Asia/Kolkata'); // Orders M11: 12:00 on the shop's clock - offer schedules are IST
        $this->percentOrder(10, ['name' => 'running']);
        $starts = $this->percentOrder(15, ['starts_at' => '2026-12-10 12:00:00']);
        $this->percentOrder(50, ['active' => false]);
        $this->percentOrder(60, ['starts_at' => '2026-12-11 00:00:00']);
        $ends = $this->percentOrder(70, ['ends_at' => '2026-12-10 12:00:00']);
        $lines = [$this->line('s', $this->sareeP, 1)];
        // at 12:00:00 - 15 % starts now (counts), 70 % has ended (not), 50 % is off, 60 % is scheduled: 15 % is the best
        $this->assertSame($starts->id, $this->calc($lines, ['at' => $now])['order_offer']['offer_id']);
        // a second earlier: 15 % has not started, 70 % is still running and wins
        $this->assertSame($ends->id, $this->calc($lines, ['at' => $now->copy()->subSecond()])['order_offer']['offer_id']);
        // default time is now
        Carbon::setTestNow($now);
        $this->assertSame($starts->id, $this->calc($lines)['order_offer']['offer_id']);
    }

    public function test_another_stores_offers_are_ignored(): void
    {
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        Offer::create(['store_id' => $sibling->id, 'name' => 'Theirs', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 90]);
        $r = $this->calc([$this->line('s', $this->sareeP, 1)]);
        $this->assertNull($r['order_offer']);
        $this->assertSame([], $r['not_applied']);
    }

    // ================================================================== invalid input, edge cases

    public function test_an_empty_order(): void
    {
        $this->percentOrder(10);
        $this->amountTiers([[0, 100]]);
        $r = $this->calc([]);
        $this->assertNull($r['order_offer']);
        $this->totals($r, ['gross' => 0, 'order_value' => 0, 'offer_discount' => 0, 'net' => 0]);
    }

    public function test_invalid_lines_are_ignored_with_a_reason(): void
    {
        $this->percentOrder(10);
        $sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $theirs = $this->product(['name' => 'Theirs', 'sku' => 'THEIRS', 'selling_price' => 10], $sibling);
        $lines = [
            $this->line('ok', $this->sareeP, 1),
            $this->line('q0', $this->a, 0), $this->line('qneg', $this->a, -1), ['key' => 'qfrac', 'product_id' => $this->a->id, 'qty' => 2.5, 'unit_price' => 599],
            $this->line('qbig', $this->a, 10001),
            $this->line('pneg', $this->a, 1, -5), $this->line('ptext', $this->a, 1, 'abc'), $this->line('pinf', $this->a, 1, INF),
            $this->line('pbig', $this->a, 1, 1000000.01), $this->line('mneg', $this->a, 1, null, null, ['manual_discount' => -1]),
            $this->line('store', $theirs, 1), ['key' => 'unknown', 'product_id' => 999999, 'qty' => 1, 'unit_price' => 1],
            $this->line('variant', $this->lehenga, 1, 100, $this->lehRed, ['variant_id' => $this->a->id + 100000]), 'not-a-line',
        ];
        $r = $this->calc($lines);
        $this->assertSame(['q0' => 'invalid_quantity', 'qneg' => 'invalid_quantity', 'qfrac' => 'invalid_quantity', 'qbig' => 'invalid_quantity',
            'pneg' => 'invalid_price', 'ptext' => 'invalid_price', 'pinf' => 'invalid_price', 'pbig' => 'invalid_price', 'mneg' => 'invalid_manual_discount',
            'store' => 'unknown_product', 'unknown' => 'unknown_product', 'variant' => 'unknown_variant', 13 => 'invalid_line'], $r['ignored_lines']);
        $this->assertSame(['ok'], array_keys($r['lines']));
        $this->assertSame(199.9, $r['order_offer']['discount']); // 10 % of the one valid line, 1,999
    }

    public function test_an_offer_that_lost_its_products_is_not_applied(): void
    {
        $offer = $this->percentOn('products', [$this->a->id], 20);
        OfferItem::where('offer_id', $offer->id)->delete(); // e.g. the product was deleted permanently
        $r = $this->calc([$this->line('a', $this->a, 1)]);
        $this->assertSame('invalid_settings', $r['not_applied'][$offer->id]);
        $this->assertSame(0.0, $r['totals']['offer_discount']);
    }

    public function test_largest_amounts_are_exact(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 50, ['max_discount' => 10000000]);
        // one line of 10,000 × ₹10,00,000 = ₹1,000 crore: 50 % is capped at ₹1 crore
        $r = $this->calc([$this->line('a', $this->a, 10000, 1000000)]);
        $this->assertSame(10000000.0, $r['totals']['item_discount']);
        $this->assertSame(10000000000.0, $r['totals']['gross']);
        // two equal lines share the ₹1 crore cap exactly (cap × amount needs more than 64 bits: brick/math)
        $r = $this->calc([$this->line('a', $this->a, 10000, 1000000), $this->line('b', $this->b, 10000, 1000000)]);
        $this->assertSame(['a' => 5000000.0, 'b' => 5000000.0], $this->discounts($r));
    }

    public function test_the_engine_writes_nothing(): void
    {
        $this->percentOn('categories', [$this->kurtaCat->id], 20);
        $this->percentOrder(10);
        $this->rewardOffer();
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (!preg_match('/^\s*select/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $before = DB::table('offers')->count() . '/' . DB::table('offer_tiers')->count() . '/' . DB::table('offer_items')->count() . '/' . DB::table('products')->count();
        $this->calc([$this->line('a', $this->a, 2), $this->line('s', $this->sareeP, 3), $this->line('r', $this->a, 1, null, null, ['reward' => true])]);
        $this->assertSame([], $writes, 'only reads');
        $this->assertSame($before, DB::table('offers')->count() . '/' . DB::table('offer_tiers')->count() . '/' . DB::table('offer_items')->count() . '/' . DB::table('products')->count());
    }

    public function test_totals_always_add_up(): void
    {
        $this->bxgy('categories', [$this->kurtaCat->id], 2, 1);
        $this->percentOn('products', [$this->dupatta->id], 12.5);
        $this->amountTiers([[999, 111.11], [4999, 555.55]]);
        $this->reward([[2999, $this->belt, null, 9.99, 1]]);
        $r = $this->calc([$this->line('a', $this->a, 3), $this->line('c', $this->c, 2), $this->line('d', $this->dupatta, 5), $this->line('s', $this->sareeP, 1, null, null, ['manual_discount' => 0.55]),
            $this->line('t', $this->belt, 1, null, null, ['reward' => true])]);
        $t = $r['totals'];
        $this->assertEqualsWithDelta($t['item_discount'] + $t['order_discount'] + $t['reward_discount'], $t['offer_discount'], 0.0001);
        $this->assertEqualsWithDelta($t['gross'] - $t['manual_discount'] - $t['offer_discount'], $t['net'], 0.0001);
        $this->assertEqualsWithDelta(array_sum($this->discounts($r)), $t['item_discount'] + $t['reward_discount'], 0.0001);
        // hand check: Kurtas 3 × 599 + 2 × 399 -> 5 units, 1 group (2+1) and 2 left (= X, short of the free unit): the cheapest 399 free;
        // Dupatta 5 × 249.50 = 1,247.50 × 12.5 % = 155.9375 -> 155.94; item 554.94.
        // order value: 1,797 + 798 + 1,247.50 + (1,999 - 0.55) - 554.94 = 5,286.01 -> ₹4,999 tier: 555.55; Belt reward 99.50 -> 9.99 = 89.51
        $this->assertSame([554.94, 5286.01, 555.55, 89.51], [$t['item_discount'], $t['order_value'], $t['order_discount'], $t['reward_discount']]);
    }
}
