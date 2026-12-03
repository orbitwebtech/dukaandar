<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\OfferCalculator;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5 Quantity Tiers (approved 2026-12-03), the calculation engine (App\Services\OfferCalculator). A percentage-off or
 * fixed-amount-off offer on chosen products / categories can discount by quantity: tiers "from N items" (offer_tiers.min_qty).
 *  - The units counted are every unit of the offer's items on the lines it may take - products and variants together; lines
 *    with a manual line discount, reward lines and lines a better offer took do not count (R4, R1, D2).
 *  - The tier is the highest one whose quantity is reached (a higher tier may give less - Q-T11); its % (or ₹ off each
 *    unit, never more than the line) applies to every counted unit; a percentage offer's maximum discount is shared as before.
 *  - Below the first tier nothing is taken off and the order gets an "Add N more items" hint; below the next tier too.
 * Hand-calculated figures. Runs on the isolated in-memory SQLite schema.
 */
class OfferQuantityTierTest extends TestCase
{
    use StockLedgerFixtures;

    private Category $kurti;
    private Category $socksCat;
    private Category $lehengaCat;
    private Product $a;
    private Product $b;
    private Product $socks;
    private Product $cheapSocks;
    private Product $lehenga;
    private ProductVariant $lehRed;
    private ProductVariant $lehBlue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $cat = fn (string $name) => Category::create(['store_id' => $this->store->id, 'name' => $name]);
        $this->kurti = $cat('Kurti');
        $this->socksCat = $cat('Socks');
        $this->lehengaCat = $cat('Lehenga');
        $p = fn (string $name, $price, ?Category $c, array $over = []) => $this->product($over + ['name' => $name, 'sku' => strtoupper(str_replace(' ', '', $name)),
            'selling_price' => $price, 'category_id' => $c?->id]);
        $this->a = $p('Kurti A', 1000, $this->kurti);
        $this->b = $p('Kurti B', 800, $this->kurti);
        $this->socks = $p('Socks', 120, $this->socksCat);
        $this->cheapSocks = $p('Cheap Socks', 40, $this->socksCat);
        $this->lehenga = $p('Lehenga', null, $this->lehengaCat, ['type' => 'variable']);
        $this->lehRed = $this->variant($this->lehenga, 'LEH-RED', ['Color' => 'Red']);
        $this->lehRed->update(['price' => 2000]);
        $this->lehBlue = $this->variant($this->lehenga, 'LEH-BLUE', ['Color' => 'Blue']);
        $this->lehBlue->update(['price' => 3000]);
    }

    // ------------------------------------------------------------------ helpers

    /** An offer on chosen categories / products with quantity tiers [[min_qty, discount_value], ...]. */
    private function qtyOffer(string $type, string $scope, array $ids, array $tiers, array $over = []): Offer
    {
        $offer = Offer::create($over + ['store_id' => $this->store->id, 'name' => 'Kurti Bulk', 'type' => $type, 'applies_to' => $scope,
            'discount_value' => null, 'active' => true, 'priority' => 0]);
        $column = $scope === 'products' ? 'product_id' : 'category_id';
        foreach ($ids as $id) {
            OfferItem::create(['offer_id' => $offer->id, 'role' => 'target', $column => $id]);
        }
        foreach ($tiers as $i => [$qty, $value]) {
            OfferTier::create(['offer_id' => $offer->id, 'position' => $i, 'min_order_value' => null, 'min_qty' => $qty, 'discount_value' => $value]);
        }

        return $offer->fresh();
    }

    private function kurtiBulk(array $over = []): Offer
    {
        return $this->qtyOffer('percent_off', 'categories', [$this->kurti->id], [[3, 10], [5, 15]], $over);
    }

    private function line(string $key, Product $product, int $qty, ?ProductVariant $variant = null, array $extra = []): array
    {
        return $extra + ['key' => $key, 'product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => $qty,
            'unit_price' => (float) ($variant?->price ?? $product->selling_price)];
    }

    private function calc(array $lines, array $options = []): array
    {
        return app(OfferCalculator::class)->calculate($this->store, $lines, $options);
    }

    private function discounts(array $r): array
    {
        return array_map(fn ($l) => $l['discount'], $r['lines']);
    }

    private function hints(array $r): array
    {
        return array_values(array_map(fn ($s) => [$s['type'], $s['qty'] ?? null, $s['message']], $r['suggestions']));
    }

    // ------------------------------------------------------------------ thresholds

    public function test_below_the_first_tier_nothing_is_taken_off_and_the_order_is_told_how_many_more_items_are_needed(): void
    {
        $offer = $this->kurtiBulk();
        $r = $this->calc([$this->line('a', $this->a, 2)]);

        $this->assertSame(['a' => 0.0], $this->discounts($r));
        $this->assertSame([], $r['item_offers']);
        $this->assertSame('not_enough_items', $r['not_applied'][$offer->id]);
        $this->assertSame([['reach_quantity', 1, 'Add 1 more item for 10% off ("Kurti Bulk").']], $this->hints($r));
    }

    public function test_the_first_tier_takes_its_percentage_off_every_counted_unit_and_points_to_the_next_tier(): void
    {
        $offer = $this->kurtiBulk();
        // 2 x 1000 + 1 x 800 = 3 units: 10 % -> 200 + 80
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('b', $this->b, 1)]);

        $this->assertSame(['a' => 200.0, 'b' => 80.0], $this->discounts($r));
        $this->assertSame([['offer_id' => $offer->id, 'name' => 'Kurti Bulk', 'type' => 'percent_off', 'discount' => 280.0,
            'lines' => ['a' => 200.0, 'b' => 80.0], 'tier_min' => 3]], $r['item_offers']);
        $this->assertSame([['reach_quantity', 2, 'Add 2 more items for 15% off ("Kurti Bulk").']], $this->hints($r));
        $this->assertSame([$offer->id, $offer->id], [$r['lines']['a']['offer_id'], $r['lines']['b']['offer_id']]);
    }

    public function test_the_highest_tier_reached_applies_and_the_last_tier_needs_no_hint(): void
    {
        $this->kurtiBulk();
        // 2 x 1000 + 3 x 800 = 5 units: 15 % -> 300 + 360
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('b', $this->b, 3)]);

        $this->assertSame(['a' => 300.0, 'b' => 360.0], $this->discounts($r));
        $this->assertSame([660.0, 5], [$r['item_offers'][0]['discount'], $r['item_offers'][0]['tier_min']]);
        $this->assertSame([], $this->hints($r));
        // 7 units: still the 5+ tier
        $r = $this->calc([$this->line('a', $this->a, 4), $this->line('b', $this->b, 3)]);
        $this->assertSame(['a' => 600.0, 'b' => 360.0], $this->discounts($r));
    }

    public function test_a_higher_tier_may_give_less_the_highest_tier_reached_still_applies(): void
    {
        $this->qtyOffer('percent_off', 'categories', [$this->kurti->id], [[3, 15], [5, 10]]);

        $three = $this->calc([$this->line('a', $this->a, 3)]);
        $five = $this->calc([$this->line('a', $this->a, 5)]);

        $this->assertSame([450.0, 3], [$three['item_offers'][0]['discount'], $three['item_offers'][0]['tier_min']]);
        $this->assertSame([500.0, 5], [$five['item_offers'][0]['discount'], $five['item_offers'][0]['tier_min']], '10 % of 5000, the 5+ tier');
    }

    public function test_products_and_their_variants_are_counted_together(): void
    {
        $offer = $this->qtyOffer('percent_off', 'categories', [$this->lehengaCat->id], [[3, 10]]);
        // Red x 2 (2000) + Blue x 1 (3000) = 3 units of the category: 10 % -> 400 + 300
        $r = $this->calc([$this->line('r', $this->lehenga, 2, $this->lehRed), $this->line('u', $this->lehenga, 1, $this->lehBlue)]);

        $this->assertSame(['r' => 400.0, 'u' => 300.0], $this->discounts($r));
        $this->assertSame($offer->id, $r['item_offers'][0]['offer_id']);
    }

    // ------------------------------------------------------------------ what does not count

    public function test_a_line_with_a_manual_discount_does_not_count_nor_get_the_offer(): void
    {
        $offer = $this->kurtiBulk();
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('b', $this->b, 1, null, ['manual_discount' => 50])]);

        $this->assertSame(['a' => 0.0, 'b' => 0.0], $this->discounts($r), '2 units count: below the first tier');
        $this->assertSame('not_enough_items', $r['not_applied'][$offer->id]);
        $this->assertSame([['reach_quantity', 1, 'Add 1 more item for 10% off ("Kurti Bulk").']], $this->hints($r));
    }

    public function test_a_reward_line_does_not_count(): void
    {
        $this->kurtiBulk();
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('b', $this->b, 1, null, ['reward' => true])]);

        $this->assertSame(0.0, $r['lines']['a']['discount']);
        $this->assertSame([], $r['item_offers']);
    }

    public function test_without_any_of_its_items_the_offer_gives_no_hint(): void
    {
        $offer = $this->kurtiBulk();
        $r = $this->calc([$this->line('s', $this->socks, 2)]);

        $this->assertSame('no_matching_items', $r['not_applied'][$offer->id]);
        $this->assertSame([], $this->hints($r));
    }

    // ------------------------------------------------------------------ the maximum discount, fixed amounts

    public function test_the_offers_maximum_discount_is_shared_across_the_lines(): void
    {
        $this->kurtiBulk(['max_discount' => 500]);
        // 15 % of 2000 + 2400 = 660 -> capped at 500, shared 2000 : 2400 (largest remainder) -> 227.27 + 272.73
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('b', $this->b, 3)]);

        $this->assertSame(['a' => 227.27, 'b' => 272.73], $this->discounts($r));
        $this->assertSame(500.0, $r['item_offers'][0]['discount']);
    }

    public function test_a_fixed_amount_tier_takes_its_amount_off_each_unit_never_more_than_the_line(): void
    {
        $this->qtyOffer('amount_off', 'categories', [$this->socksCat->id], [[3, 50], [6, 100]], ['name' => 'Socks Bulk']);

        $r = $this->calc([$this->line('s', $this->socks, 6)]);
        $this->assertSame(['s' => 600.0], $this->discounts($r), '6 x 100');
        $this->assertSame(6, $r['item_offers'][0]['tier_min']);

        $r = $this->calc([$this->line('c', $this->cheapSocks, 6)]);
        $this->assertSame(['c' => 240.0], $this->discounts($r), '6 x 100 = 600, but the line is 240');

        $r = $this->calc([$this->line('s', $this->socks, 4)]);
        $this->assertSame(['s' => 200.0], $this->discounts($r), '4 x 50');
        $this->assertSame([['reach_quantity', 2, 'Add 2 more items for ₹100 off each ("Socks Bulk").']], $this->hints($r));
    }

    // ------------------------------------------------------------------ competing offers (biggest saving first, D2)

    public function test_competing_item_offers_keep_the_biggest_saving_first_rule(): void
    {
        $bulk = $this->kurtiBulk();
        $product = Offer::create(['store_id' => $this->store->id, 'name' => 'Kurti A 20%', 'type' => 'percent_off', 'applies_to' => 'products',
            'discount_value' => 20, 'active' => true, 'priority' => 0]);
        OfferItem::create(['offer_id' => $product->id, 'role' => 'target', 'product_id' => $this->a->id]);

        // A x 2 + B x 3: the bulk offer (660) beats the product offer (400) and takes all five lines
        $r = $this->calc([$this->line('a', $this->a, 2), $this->line('b', $this->b, 3)]);
        $this->assertSame([$bulk->id], array_column($r['item_offers'], 'offer_id'));
        $this->assertSame(['a' => 300.0, 'b' => 360.0], $this->discounts($r));
        $this->assertSame('better_offer', $r['not_applied'][$product->id]);

        // A x 4 + B x 1: the product offer (800) goes first; B x 1 left is below the first tier -> 800 in all
        $r = $this->calc([$this->line('a', $this->a, 4), $this->line('b', $this->b, 1)]);
        $this->assertSame([$product->id], array_column($r['item_offers'], 'offer_id'));
        $this->assertSame(['a' => 800.0, 'b' => 0.0], $this->discounts($r));
        $this->assertSame('better_offer', $r['not_applied'][$bulk->id]);
    }

    public function test_an_offer_without_a_discount_and_without_tiers_is_invalid_as_before(): void
    {
        $offer = $this->qtyOffer('percent_off', 'categories', [$this->kurti->id], []);
        $r = $this->calc([$this->line('a', $this->a, 5)]);

        $this->assertSame('invalid_settings', $r['not_applied'][$offer->id]);
        $this->assertSame([], $r['item_offers']);
    }
}
