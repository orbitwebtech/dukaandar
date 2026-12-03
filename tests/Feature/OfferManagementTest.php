<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Offers Phase 1 (approved 2026-12-01): the offers management module - create, edit, activate / deactivate and delete
 * offers of four types (percentage off, fixed amount off, Buy X Get Y, special price on order value), with their
 * product / category selection, order-value tiers and schedule. Offers don't touch orders yet (Phase 3).
 * Fixtures (StockLedgerFixtures): Cap and Cotton Shirt (simple, ₹99.50), Silk Saree (variable: Red / Blue / Green ₹300.50).
 */
class OfferManagementTest extends TestCase
{
    use StockLedgerFixtures;

    private Category $kurtis;
    private Category $caps;
    private Store $sibling;
    private Product $siblingProduct;
    private Category $siblingCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->kurtis = Category::create(['store_id' => $this->store->id, 'name' => 'Kurtis']);
        $this->caps = Category::create(['store_id' => $this->store->id, 'name' => 'Caps']);
        $this->sibling = Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Sibling', 'slug' => 'sibling', 'status' => 'active']);
        $this->siblingProduct = $this->product(['name' => 'Sibling Cap', 'sku' => 'SIB-CAP', 'stock_qty' => 5], $this->sibling);
        $this->siblingCategory = Category::create(['store_id' => $this->sibling->id, 'name' => 'Sibling Kurtis']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Festive Sale', 'description' => 'Diwali week', 'type' => 'percent_off', 'applies_to' => 'order',
            'discount_value' => 20, 'active' => true, 'priority' => 0, 'starts_at' => null, 'ends_at' => null,
        ];
    }

    private function createOffer(array $payload): Offer
    {
        $before = (int) Offer::max('id');
        $this->post("{$this->s()}/offers", $payload)->assertSessionHasNoErrors()->assertRedirect("{$this->s()}/offers");

        return Offer::where('id', '>', $before)->sole();
    }

    private function amountTiers(array $tiers): array
    {
        return $this->payload(['type' => 'amount_off', 'applies_to' => 'order', 'discount_value' => null,
            'tiers' => array_map(fn ($t) => ['min_order_value' => $t[0], 'discount_value' => $t[1]], $tiers)]);
    }

    private function rewardTiers(array $tiers): array
    {
        return $this->payload(['type' => 'order_reward', 'applies_to' => 'order', 'discount_value' => null,
            'tiers' => array_map(fn ($t) => ['min_order_value' => $t[0], 'reward_product_id' => $t[1], 'reward_variant_id' => $t[2] ?? null,
                'reward_price' => $t[3] ?? 0, 'reward_qty' => $t[4] ?? 1], $tiers)]);
    }

    private function bxgy(array $over = []): array
    {
        return $this->payload($over + ['type' => 'buy_x_get_y', 'applies_to' => 'categories', 'category_ids' => [$this->kurtis->id],
            'discount_value' => null, 'buy_qty' => 2, 'get_qty' => 1, 'get_applies_to' => 'same', 'get_discount_percent' => 100]);
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['offers', 'offer_tiers', 'offer_items'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    /** The request is refused with these field errors and writes nothing. */
    private function assertRefused(string $method, string $uri, array $payload, array $errors, string $label): void
    {
        $before = $this->snapshot();
        $response = $this->call($method, $uri, $payload);
        $response->assertRedirect();
        $response->assertSessionHasErrors($errors);
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing written");
    }

    private function refusedOnCreate(array $payload, array $errors, string $label): void
    {
        $this->assertRefused('POST', "{$this->s()}/offers", $payload, $errors, $label);
    }

    private function items(Offer $offer, string $role, string $column): array
    {
        return OfferItem::where('offer_id', $offer->id)->where('role', $role)->orderBy($column)->pluck($column)->map(fn ($v) => (int) $v)->all();
    }

    private function tierRows(Offer $offer): array
    {
        return OfferTier::where('offer_id', $offer->id)->orderBy('position')->get()
            ->map(fn (OfferTier $t) => array_filter([
                'position' => $t->position, 'min' => (float) $t->min_order_value,
                'discount' => $t->discount_value === null ? null : (float) $t->discount_value,
                'product' => $t->reward_product_id, 'variant' => $t->reward_variant_id,
                'price' => $t->reward_price === null ? null : (float) $t->reward_price, 'qty' => $t->reward_qty,
            ], fn ($v) => $v !== null))->all();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    // ------------------------------------------------------------------ creating each type

    public function test_a_percentage_offer_on_the_whole_order_is_saved(): void
    {
        $response = $this->post("{$this->s()}/offers", $this->payload(['max_discount' => 500, 'min_order_value' => 1000, 'priority' => 5,
            'starts_at' => '2026-12-05T10:00', 'ends_at' => '2026-12-10T21:30']));
        $response->assertSessionHasNoErrors()->assertRedirect("{$this->s()}/offers")->assertSessionHas('success', 'Offer created.');

        $offer = Offer::sole();
        $this->assertSame($this->store->id, (int) $offer->store_id);
        $this->assertSame(['Festive Sale', 'Diwali week', 'percent_off', 'order'], [$offer->name, $offer->description, $offer->type, $offer->applies_to]);
        $this->assertSame(['20.00', '500.00', '1000.00'], [$offer->discount_value, $offer->max_discount, $offer->min_order_value]);
        $this->assertSame([true, 5], [$offer->active, $offer->priority]);
        $this->assertSame(['2026-12-05 10:00:00', '2026-12-10 21:30:00'], [$offer->starts_at->format('Y-m-d H:i:s'), $offer->ends_at->format('Y-m-d H:i:s')]);
        $this->assertSame([0, 0], [OfferItem::count(), OfferTier::count()]);
    }

    public function test_a_percentage_offer_on_products_or_categories_saves_its_selection(): void
    {
        $products = $this->createOffer($this->payload(['applies_to' => 'products',
            'product_ids' => [$this->saree->id, $this->cap->id, $this->cap->id], 'category_ids' => [$this->kurtis->id]]));
        $this->assertSame([$this->cap->id, $this->saree->id], $this->items($products, 'target', 'product_id'), 'each product once');
        $this->assertSame(0, OfferItem::where('offer_id', $products->id)->whereNotNull('category_id')->count(), 'categories not saved for a product offer');

        $categories = $this->createOffer($this->payload(['name' => 'Kurti week', 'applies_to' => 'categories',
            'category_ids' => [$this->kurtis->id, $this->caps->id], 'product_ids' => [$this->cap->id]]));
        $this->assertSame([$this->kurtis->id, $this->caps->id], $this->items($categories, 'target', 'category_id'));
        $this->assertSame(0, OfferItem::where('offer_id', $categories->id)->whereNotNull('product_id')->count());
    }

    public function test_a_fixed_amount_offer_with_order_value_tiers_is_saved_lowest_tier_first(): void
    {
        $offer = $this->createOffer($this->amountTiers([[5999, 1000], [3999, 500]]));

        $this->assertSame(['amount_off', 'order'], [$offer->type, $offer->applies_to]);
        $this->assertNull($offer->discount_value);
        $this->assertNull($offer->min_order_value, 'the tiers hold the minimums');
        $this->assertSame([['position' => 0, 'min' => 3999.0, 'discount' => 500.0], ['position' => 1, 'min' => 5999.0, 'discount' => 1000.0]], $this->tierRows($offer));
    }

    public function test_a_fixed_amount_offer_per_unit_on_chosen_products(): void
    {
        $offer = $this->createOffer($this->payload(['type' => 'amount_off', 'applies_to' => 'products', 'discount_value' => 25.5,
            'min_order_value' => 999, 'product_ids' => [$this->shirt->id], 'tiers' => [['min_order_value' => 100, 'discount_value' => 10]]]));

        $this->assertSame(['25.50', '999.00'], [$offer->discount_value, $offer->min_order_value]);
        $this->assertSame([$this->shirt->id], $this->items($offer, 'target', 'product_id'));
        $this->assertSame(0, OfferTier::count(), 'no tiers for a per-unit offer');
    }

    public function test_a_buy_x_get_y_offer_is_saved(): void
    {
        $same = $this->createOffer($this->bxgy(['max_uses_per_order' => 2, 'get_product_ids' => [$this->cap->id]]));
        $this->assertSame(['buy_x_get_y', 'categories', 2, 1, 'same', '100.00', 2],
            [$same->type, $same->applies_to, $same->buy_qty, $same->get_qty, $same->get_applies_to, $same->get_discount_percent, $same->max_uses_per_order]);
        $this->assertSame([$this->kurtis->id], $this->items($same, 'target', 'category_id'));
        $this->assertSame([], $this->items($same, 'get', 'product_id'), 'the free items are the bought items');
        $this->assertNull($same->discount_value);

        $other = $this->createOffer($this->bxgy(['name' => 'Shirt + cap', 'applies_to' => 'products', 'product_ids' => [$this->shirt->id],
            'category_ids' => [], 'buy_qty' => 3, 'get_qty' => 2, 'get_applies_to' => 'products', 'get_product_ids' => [$this->cap->id],
            'get_discount_percent' => 50]));
        $this->assertSame([3, 2, 'products', '50.00', null], [$other->buy_qty, $other->get_qty, $other->get_applies_to, $other->get_discount_percent, $other->max_uses_per_order]);
        $this->assertSame([$this->shirt->id], $this->items($other, 'target', 'product_id'));
        $this->assertSame([$this->cap->id], $this->items($other, 'get', 'product_id'));

        $any = $this->createOffer($this->bxgy(['name' => 'Any item', 'applies_to' => 'order', 'category_ids' => [$this->kurtis->id],
            'get_applies_to' => 'categories', 'get_category_ids' => [$this->caps->id]]));
        $this->assertSame([], $this->items($any, 'target', 'category_id'), 'any product: no selection saved');
        $this->assertSame([$this->caps->id], $this->items($any, 'get', 'category_id'));
    }

    public function test_an_order_reward_offer_with_tiers_is_saved(): void
    {
        $offer = $this->createOffer($this->rewardTiers([[4999, $this->cap->id, null, 0, 1], [2999, $this->saree->id, $this->red->id, 199, 2]]));

        $this->assertSame(['order_reward', 'order'], [$offer->type, $offer->applies_to]);
        $this->assertSame([
            ['position' => 0, 'min' => 2999.0, 'product' => $this->saree->id, 'variant' => $this->red->id, 'price' => 199.0, 'qty' => 2],
            ['position' => 1, 'min' => 4999.0, 'product' => $this->cap->id, 'price' => 0.0, 'qty' => 1],
        ], $this->tierRows($offer));
    }

    public function test_settings_that_do_not_belong_to_the_type_are_not_saved(): void
    {
        $offer = $this->createOffer($this->payload([
            'max_discount' => null, 'buy_qty' => 2, 'get_qty' => 1, 'get_applies_to' => 'products', 'get_product_ids' => [$this->cap->id],
            'get_discount_percent' => 100, 'max_uses_per_order' => 3, 'product_ids' => [$this->cap->id], 'category_ids' => [$this->kurtis->id],
            'tiers' => [['min_order_value' => 100, 'discount_value' => 10, 'reward_product_id' => $this->cap->id, 'reward_price' => 5, 'reward_qty' => 1]],
        ]));

        foreach (['max_discount', 'buy_qty', 'get_qty', 'get_applies_to', 'get_discount_percent', 'max_uses_per_order'] as $column) {
            $this->assertNull($offer->{$column}, $column);
        }
        $this->assertSame([0, 0], [OfferItem::count(), OfferTier::count()]);

        $bxgy = $this->createOffer($this->bxgy(['name' => 'BxGy', 'min_order_value' => 500, 'max_discount' => 100, 'discount_value' => 15]));
        $this->assertSame(['500.00', null, null], [$bxgy->min_order_value, $bxgy->max_discount, $bxgy->discount_value]);

        $reward = $this->createOffer($this->rewardTiers([[999, $this->cap->id]]) + ['min_order_value' => 50]);
        $this->assertNull($reward->min_order_value);
    }

    // ------------------------------------------------------------------ validation

    public function test_the_common_fields_are_validated(): void
    {
        $this->refusedOnCreate($this->payload(['name' => '  ']), ['name'], 'blank name');
        $this->refusedOnCreate($this->payload(['name' => str_repeat('a', 256)]), ['name'], 'long name');
        $this->refusedOnCreate($this->payload(['description' => str_repeat('a', 501)]), ['description'], 'long description');
        $this->refusedOnCreate($this->payload(['type' => 'bundle']), ['type'], 'unknown type');
        $this->refusedOnCreate($this->payload(['applies_to' => 'everything']), ['applies_to'], 'unknown scope');
        $this->refusedOnCreate($this->payload(['priority' => -1]), ['priority'], 'negative priority');
        $this->refusedOnCreate($this->payload(['priority' => 1001]), ['priority'], 'priority over 1000');
        $this->refusedOnCreate($this->payload(['starts_at' => 'soon']), ['starts_at'], 'not a date');
        $this->refusedOnCreate($this->payload(['starts_at' => '2026-12-10T10:00', 'ends_at' => '2026-12-10T10:00']), ['ends_at' => 'The end must be after the start.'], 'end = start');
        $this->refusedOnCreate($this->payload(['starts_at' => '2026-12-10T10:00', 'ends_at' => '2026-12-09T10:00']), ['ends_at'], 'end before start');

        $endOnly = $this->createOffer($this->payload(['name' => '  Ends only  ', 'description' => '  ', 'ends_at' => '2026-12-31T23:59', 'priority' => null]));
        $this->assertSame(['Ends only', null, 0], [$endOnly->name, $endOnly->description, $endOnly->priority], 'trimmed; blank description and priority defaulted');
        $this->assertNull($endOnly->starts_at);
    }

    public function test_percentages_must_be_above_0_and_at_most_100(): void
    {
        foreach ([0, -5, 100.01, 12.345, 'abc', null] as $bad) {
            $this->refusedOnCreate($this->payload(['discount_value' => $bad]), ['discount_value'], 'percent ' . var_export($bad, true));
            $this->refusedOnCreate($this->bxgy(['get_discount_percent' => $bad]), ['get_discount_percent'], 'get percent ' . var_export($bad, true));
        }
        $this->createOffer($this->payload(['discount_value' => 100]));
        $this->createOffer($this->payload(['discount_value' => 0.5]));
        $this->createOffer($this->bxgy(['get_discount_percent' => 12.5]));
    }

    public function test_amounts_and_quantities_have_limits(): void
    {
        $this->refusedOnCreate($this->payload(['min_order_value' => -1]), ['min_order_value'], 'negative minimum');
        $this->refusedOnCreate($this->payload(['min_order_value' => 10000000.01]), ['min_order_value'], 'minimum over ₹1 crore');
        $this->refusedOnCreate($this->payload(['max_discount' => 0]), ['max_discount'], 'zero cap');
        $this->refusedOnCreate($this->payload(['max_discount' => 10.555]), ['max_discount'], '3 decimals');
        $this->refusedOnCreate($this->payload(['type' => 'amount_off', 'applies_to' => 'products', 'product_ids' => [$this->cap->id], 'discount_value' => 0]), ['discount_value'], 'zero amount');
        $this->refusedOnCreate($this->payload(['type' => 'amount_off', 'applies_to' => 'products', 'product_ids' => [$this->cap->id], 'discount_value' => 10000001]), ['discount_value'], 'amount over ₹1 crore');
        foreach (['buy_qty' => [0, 1001, 1.5], 'get_qty' => [0, 1001], 'max_uses_per_order' => [0, 1001]] as $field => $values) {
            foreach ($values as $bad) {
                $this->refusedOnCreate($this->bxgy([$field => $bad]), [$field], "{$field} {$bad}");
            }
        }
        $this->refusedOnCreate($this->bxgy(['buy_qty' => null]), ['buy_qty'], 'buy qty required');
        $this->refusedOnCreate($this->bxgy(['get_applies_to' => 'order']), ['get_applies_to'], 'get scope');
        $this->createOffer($this->payload(['min_order_value' => 10000000, 'max_discount' => 10000000]));
        $this->createOffer($this->bxgy(['buy_qty' => 1000, 'get_qty' => 1000, 'max_uses_per_order' => 1000]));
    }

    public function test_non_finite_numbers_are_refused_with_a_field_error_not_a_server_error(): void
    {
        $cases = [
            'discount_value' => $this->payload(['discount_value' => '__INF__']),
            'min_order_value' => $this->payload(['min_order_value' => '__INF__']),
            'max_discount' => $this->payload(['max_discount' => '__INF__']),
            'tiers.0.min_order_value' => $this->amountTiers([['__INF__', 10]]),
            'tiers.0.discount_value' => $this->amountTiers([[100, '__INF__']]),
            'tiers.0.reward_price' => $this->rewardTiers([[100, $this->cap->id, null, '__INF__']]),
            'get_discount_percent' => $this->bxgy(['get_discount_percent' => '__INF__']),
        ];
        foreach ($cases as $field => $payload) {
            foreach (['1e400', '-1e400'] as $number) {
                $body = str_replace('"__INF__"', $number, json_encode($payload));
                $response = $this->call('POST', "{$this->s()}/offers", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
                $this->assertSame(422, $response->getStatusCode(), "{$field} {$number}");
                $this->assertArrayHasKey($field, $response->json('errors'), "{$field} {$number}");
                $this->assertStringContainsString('must be a number', $response->json('errors')[$field][0], "{$field} {$number}");
            }
        }
        $this->assertSame(0, Offer::count());
    }

    public function test_a_selection_is_required_when_the_offer_is_for_products_or_categories(): void
    {
        $this->refusedOnCreate($this->payload(['applies_to' => 'products', 'product_ids' => []]), ['product_ids' => 'Choose at least one product.'], 'no products');
        $this->refusedOnCreate($this->payload(['applies_to' => 'categories']), ['category_ids' => 'Choose at least one category.'], 'no categories');
        $this->refusedOnCreate($this->bxgy(['category_ids' => []]), ['category_ids'], 'BxGy buy categories');
        $this->refusedOnCreate($this->bxgy(['get_applies_to' => 'products', 'get_product_ids' => []]), ['get_product_ids' => 'Choose at least one product.'], 'BxGy get products');
        $this->refusedOnCreate($this->bxgy(['get_applies_to' => 'categories']), ['get_category_ids' => 'Choose at least one category.'], 'BxGy get categories');
        $this->refusedOnCreate($this->payload(['applies_to' => 'products', 'product_ids' => 'x']), ['product_ids'], 'not a list');
        $this->refusedOnCreate($this->payload(['applies_to' => 'products', 'product_ids' => range(1, 501)]), ['product_ids'], 'more than 500');
    }

    public function test_only_this_stores_products_and_categories_can_be_chosen(): void
    {
        $this->refusedOnCreate($this->payload(['applies_to' => 'products', 'product_ids' => [$this->cap->id, $this->siblingProduct->id]]),
            ['product_ids' => 'A selected product is not available in this store.'], 'another store\'s product');
        $this->refusedOnCreate($this->payload(['applies_to' => 'products', 'product_ids' => [999999]]), ['product_ids'], 'unknown product');
        $this->refusedOnCreate($this->payload(['applies_to' => 'categories', 'category_ids' => [$this->siblingCategory->id]]),
            ['category_ids' => 'A selected category is not available in this store.'], 'another store\'s category');
        $this->refusedOnCreate($this->bxgy(['get_applies_to' => 'products', 'get_product_ids' => [$this->siblingProduct->id]]), ['get_product_ids'], 'BxGy get from another store');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->siblingProduct->id]]), ['tiers.0.reward_product_id' => 'The selected product is not available in this store.'], 'reward from another store');
    }

    public function test_archived_products_cannot_be_added_but_stay_on_an_offer_that_already_has_them(): void
    {
        $offer = $this->createOffer($this->payload(['applies_to' => 'products', 'product_ids' => [$this->shirt->id, $this->cap->id]]));
        $this->shirt->delete(); // archived

        $this->refusedOnCreate($this->payload(['applies_to' => 'products', 'product_ids' => [$this->shirt->id]]),
            ['product_ids' => "Cotton Shirt has been archived and can't be added to an offer."], 'new offer');

        $this->put("{$this->s()}/offers/{$offer->id}", $this->payload(['name' => 'Renamed', 'applies_to' => 'products', 'product_ids' => [$this->shirt->id, $this->cap->id]]))
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->shirt->id, $this->cap->id], $this->items($offer, 'target', 'product_id'), 'kept on the offer that had it (ascending ids)');
        $this->assertSame('Renamed', $offer->fresh()->name);
    }

    public function test_tier_rules_for_fixed_amount_offers(): void
    {
        $this->refusedOnCreate($this->amountTiers([]), ['tiers' => 'Add at least one tier.'], 'no tiers');
        $this->refusedOnCreate($this->amountTiers(array_map(fn ($i) => [$i * 100, 10], range(1, 11))), ['tiers' => 'An offer can have at most 10 tiers.'], '11 tiers');
        $this->refusedOnCreate($this->amountTiers([[3999, 500], [3999, 800]]), ['tiers.1.min_order_value' => 'Each tier needs a different minimum order value.'], 'same minimum twice');
        $this->refusedOnCreate($this->amountTiers([[3999, 4000]]), ['tiers.0.discount_value' => "The discount can't be more than this tier's minimum order value (₹3,999)."], 'discount over minimum');
        $this->refusedOnCreate($this->amountTiers([[3999, 0]]), ['tiers.0.discount_value'], 'zero discount');
        $this->refusedOnCreate($this->amountTiers([[null, 100]]), ['tiers.0.min_order_value'], 'missing minimum');

        $offer = $this->createOffer($this->amountTiers([[0, 100], [3999, 3999]]));
        $this->assertSame([['position' => 0, 'min' => 0.0, 'discount' => 100.0], ['position' => 1, 'min' => 3999.0, 'discount' => 3999.0]], $this->tierRows($offer));
    }

    public function test_tier_rules_for_special_price_rewards(): void
    {
        $this->refusedOnCreate($this->rewardTiers([[0, $this->cap->id]]), ['tiers.0.min_order_value'], 'a reward needs a minimum order value');
        $this->refusedOnCreate($this->rewardTiers([[999, null]]), ['tiers.0.reward_product_id'], 'no product');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->saree->id]]), ['tiers.0.reward_variant_id' => 'Choose a variant of Silk Saree.'], 'variable without variant');
        $other = $this->product(['name' => 'Kurta', 'sku' => 'KURTA', 'type' => 'variable', 'selling_price' => null]);
        $otherVariant = $this->variant($other, 'KURTA-S', ['Size' => 'S']);
        $this->refusedOnCreate($this->rewardTiers([[999, $this->saree->id, $otherVariant->id]]), ['tiers.0.reward_variant_id' => 'The selected variant does not belong to Silk Saree.'], 'another product\'s variant');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->cap->id, $this->red->id]]), ['tiers.0.reward_variant_id'], 'a variant for a simple product');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->cap->id, null, 99.51]]), ['tiers.0.reward_price' => "The special price can't be more than the item's price (₹99.50)."], 'price over the item price');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->saree->id, $this->red->id, 300.51]]), ['tiers.0.reward_price' => "The special price can't be more than the item's price (₹300.50)."], 'price over the variant price');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->cap->id, null, -1]]), ['tiers.0.reward_price'], 'negative price');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->cap->id, null, 10, 0]]), ['tiers.0.reward_qty'], 'zero quantity');
        $this->refusedOnCreate($this->rewardTiers([[999, $this->cap->id], [999, $this->shirt->id]]), ['tiers.1.min_order_value'], 'same minimum twice');
        $draft = $this->product(['name' => 'Belt', 'sku' => 'BELT', 'status' => 'draft']);
        $this->refusedOnCreate($this->rewardTiers([[999, $draft->id]]), ['tiers.0.reward_product_id' => 'Belt is a draft product. Make it Active before using it as a reward.'], 'draft product');
        $this->shirt->delete();
        $this->refusedOnCreate($this->rewardTiers([[999, $this->shirt->id]]), ['tiers.0.reward_product_id' => "Cotton Shirt has been archived and can't be added to an offer."], 'archived product');

        $offer = $this->createOffer($this->rewardTiers([[999, $this->cap->id, null, 99.5], [1999, $this->saree->id, $this->red->id, 300.5]]));
        $this->assertCount(2, $offer->tiers);
    }

    // ------------------------------------------------------------------ edit, activate, delete

    public function test_editing_an_offer_replaces_its_settings_tiers_and_selection(): void
    {
        $offer = $this->createOffer($this->amountTiers([[3999, 500], [5999, 1000]]));
        $response = $this->put("{$this->s()}/offers/{$offer->id}", $this->payload(['name' => 'Kurti 10%', 'applies_to' => 'categories',
            'category_ids' => [$this->kurtis->id], 'discount_value' => 10, 'active' => false, 'priority' => 3]));
        $response->assertSessionHasNoErrors()->assertRedirect("{$this->s()}/offers")->assertSessionHas('success', 'Offer updated.');

        $offer->refresh();
        $this->assertSame(['Kurti 10%', 'percent_off', 'categories', '10.00', false, 3],
            [$offer->name, $offer->type, $offer->applies_to, $offer->discount_value, $offer->active, $offer->priority]);
        $this->assertSame(0, OfferTier::where('offer_id', $offer->id)->count(), 'old tiers removed');
        $this->assertSame([$this->kurtis->id], $this->items($offer, 'target', 'category_id'));

        $this->put("{$this->s()}/offers/{$offer->id}", $this->rewardTiers([[2999, $this->cap->id, null, 49]]))->assertSessionHasNoErrors();
        $this->assertSame(0, OfferItem::where('offer_id', $offer->id)->count(), 'old selection removed');
        $this->assertSame([['position' => 0, 'min' => 2999.0, 'product' => $this->cap->id, 'price' => 49.0, 'qty' => 1]], $this->tierRows($offer));

        $this->assertRefused('PUT', "{$this->s()}/offers/{$offer->id}", $this->payload(['discount_value' => 101]), ['discount_value'], 'invalid edit');
    }

    public function test_an_offer_can_be_activated_and_deactivated(): void
    {
        $offer = $this->createOffer($this->payload());

        $this->from("{$this->s()}/offers")->post("{$this->s()}/offers/{$offer->id}/toggle")
            ->assertRedirect("{$this->s()}/offers")->assertSessionHas('success', 'Offer deactivated.');
        $this->assertFalse($offer->fresh()->active);
        $this->post("{$this->s()}/offers/{$offer->id}/toggle")->assertSessionHas('success', 'Offer activated.');
        $this->assertTrue($offer->fresh()->active);
    }

    public function test_deleting_an_offer_removes_its_tiers_and_selection(): void
    {
        $keep = $this->createOffer($this->payload(['applies_to' => 'products', 'product_ids' => [$this->cap->id]]));
        $offer = $this->createOffer($this->rewardTiers([[999, $this->cap->id], [1999, $this->shirt->id]]));
        $bxgy = $this->createOffer($this->bxgy(['get_applies_to' => 'products', 'get_product_ids' => [$this->cap->id]]));

        $this->from("{$this->s()}/offers")->delete("{$this->s()}/offers/{$offer->id}")
            ->assertRedirect("{$this->s()}/offers")->assertSessionHas('success', 'Offer deleted.');
        $this->delete("{$this->s()}/offers/{$bxgy->id}")->assertSessionHas('success', 'Offer deleted.');

        $this->assertSame([$keep->id], Offer::pluck('id')->all());
        $this->assertSame(0, OfferTier::count());
        $this->assertSame([$keep->id], OfferItem::pluck('offer_id')->all());
        $this->assertNotNull($this->cap->fresh(), 'products untouched');
    }

    public function test_another_stores_offer_cannot_be_opened_changed_or_deleted(): void
    {
        $theirs = Offer::create(['store_id' => $this->sibling->id, 'name' => 'Theirs', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 10]);
        $before = $this->snapshot();

        $this->get("{$this->s()}/offers/{$theirs->id}/edit")->assertNotFound();
        $this->put("{$this->s()}/offers/{$theirs->id}", $this->payload())->assertNotFound();
        $this->post("{$this->s()}/offers/{$theirs->id}/toggle")->assertNotFound();
        $this->delete("{$this->s()}/offers/{$theirs->id}")->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ the list

    public function test_the_list_shows_this_stores_offers_with_their_status(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Asia/Kolkata')); // Orders M11: 12:00 on the shop's clock - offer schedules are IST
        $make = fn (string $name, array $over = []) => Offer::create($over + ['store_id' => $this->store->id, 'name' => $name, 'type' => 'percent_off',
            'applies_to' => 'order', 'discount_value' => 10]);
        $make('Running');
        $make('Running window', ['starts_at' => '2026-12-10 12:00:00', 'ends_at' => '2026-12-10 12:00:01']);
        $make('Starts tomorrow', ['starts_at' => '2026-12-11 00:00:00']);
        $make('Ended', ['ends_at' => '2026-12-10 12:00:00']);
        $make('Switched off', ['active' => false, 'starts_at' => '2026-12-11 00:00:00']);
        Offer::create(['store_id' => $this->sibling->id, 'name' => 'Sibling offer', 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 5]);

        $rows = collect($this->props($this->get("{$this->s()}/offers")->assertOk())['offers']['data'])->keyBy('name');
        $this->assertEqualsCanonicalizing(['Running', 'Running window', 'Starts tomorrow', 'Ended', 'Switched off'], $rows->keys()->all(), 'only this store');
        $this->assertSame(['active', 'active', 'scheduled', 'expired', 'inactive'],
            [$rows['Running']['status'], $rows['Running window']['status'], $rows['Starts tomorrow']['status'], $rows['Ended']['status'], $rows['Switched off']['status']]);
        $this->assertSame('2026-12-11 00:00', $rows['Starts tomorrow']['starts_at']);
        $this->assertSame([], $rows['Running']['problems']);

        $found = $this->props($this->get("{$this->s()}/offers?search=start")->assertOk());
        $this->assertSame(['Starts tomorrow'], collect($found['offers']['data'])->pluck('name')->all());
        $this->assertSame('start', $found['filters']['search']);
    }

    public function test_the_list_describes_each_offer(): void
    {
        $this->createOffer($this->payload(['name' => 'P', 'applies_to' => 'products', 'product_ids' => [$this->cap->id]]));
        $this->createOffer(['name' => 'A'] + $this->amountTiers([[3999, 500]]));
        $this->createOffer($this->bxgy(['name' => 'B', 'get_applies_to' => 'products', 'get_product_ids' => [$this->cap->id]]));
        $this->createOffer(['name' => 'R'] + $this->rewardTiers([[4999, $this->saree->id, $this->red->id, 99]]));

        $rows = collect($this->props($this->get("{$this->s()}/offers")->assertOk())['offers']['data'])->keyBy('name');
        $this->assertSame([['kind' => 'product', 'id' => $this->cap->id, 'name' => 'Cap']], $rows['P']['targets']);
        $this->assertSame([['min_order_value' => 3999, 'discount_value' => 500, 'reward_name' => null, 'reward_price' => null, 'reward_qty' => null]], $rows['A']['tiers']);
        $this->assertSame([['kind' => 'category', 'id' => $this->kurtis->id, 'name' => 'Kurtis']], $rows['B']['targets']);
        $this->assertSame([['kind' => 'product', 'id' => $this->cap->id, 'name' => 'Cap']], $rows['B']['get_targets']);
        $this->assertSame('Silk Saree (Color: Red, Size: M)', $rows['R']['tiers'][0]['reward_name']);
        $this->assertSame([99, 1], [$rows['R']['tiers'][0]['reward_price'], $rows['R']['tiers'][0]['reward_qty']]);
    }

    public function test_deleting_products_variants_or_categories_used_by_offers_still_works_and_flags_the_offer(): void
    {
        $byProduct = $this->createOffer($this->payload(['name' => 'Shirt deal', 'applies_to' => 'products', 'product_ids' => [$this->shirt->id]]));
        $byCategory = $this->createOffer($this->payload(['name' => 'Kurti deal', 'applies_to' => 'categories', 'category_ids' => [$this->kurtis->id]]));
        $reward = $this->createOffer(['name' => 'Rewards'] + $this->rewardTiers([[999, $this->shirt->id], [1999, $this->saree->id, $this->red->id]]));
        $healthy = $this->createOffer($this->payload(['name' => 'Healthy', 'applies_to' => 'products', 'product_ids' => [$this->cap->id]]));

        $this->shirt->forceDelete(); // a permanent product delete (the database rule, whatever page does it)
        $this->red->delete();        // a variant removed from its product
        $this->delete("{$this->s()}/categories/{$this->kurtis->id}")->assertSessionHas('success', 'Category deleted.');

        $this->assertSame(0, OfferItem::where('offer_id', $byProduct->id)->count(), 'the deleted product leaves the offer');
        $this->assertSame(0, OfferItem::where('offer_id', $byCategory->id)->count(), 'the deleted category leaves the offer');
        $this->assertSame([[null, null], [$this->saree->id, null]],
            OfferTier::where('offer_id', $reward->id)->orderBy('position')->get()->map(fn ($t) => [$t->reward_product_id, $t->reward_variant_id])->all(), 'the tiers stay');

        $rows = collect($this->props($this->get("{$this->s()}/offers")->assertOk())['offers']['data'])->keyBy('name');
        $this->assertSame(['No products are selected (they may have been deleted).'], $rows['Shirt deal']['problems']);
        $this->assertSame(['No categories are selected (they may have been deleted).'], $rows['Kurti deal']['problems']);
        $this->assertSame(['Tier ₹999: the reward product was deleted.', 'Tier ₹1,999: choose a variant of Silk Saree.'], $rows['Rewards']['problems']);
        $this->assertSame([], $rows['Healthy']['problems']);

        $this->cap->delete(); // archived
        $this->saree->update(['status' => 'draft']);
        $rows = collect($this->props($this->get("{$this->s()}/offers")->assertOk())['offers']['data'])->keyBy('name');
        $this->assertSame(['Cap has been archived.'], $rows['Healthy']['problems']);
        $this->assertContains('Tier ₹1,999: Silk Saree is a draft.', $rows['Rewards']['problems']);
    }

    // ------------------------------------------------------------------ the form

    public function test_the_form_gets_this_stores_products_and_categories(): void
    {
        $archived = $this->product(['name' => 'Old Hat', 'sku' => 'HAT']);
        $offer = $this->createOffer($this->payload(['applies_to' => 'products', 'product_ids' => [$archived->id], 'starts_at' => '2026-12-05T10:00',
            'max_discount' => 250.5]));
        $archived->delete();

        $create = $this->props($this->get("{$this->s()}/offers/create")->assertOk());
        $names = collect($create['products'])->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Cap', 'Cotton Shirt', 'Silk Saree'], $names, 'this store, not archived');
        $saree = collect($create['products'])->firstWhere('name', 'Silk Saree');
        $this->assertSame(['id', 'name', 'sku', 'type', 'status', 'archived', 'price', 'variants'], array_keys($saree));
        $this->assertSame(['id' => $this->red->id, 'label' => 'Color: Red, Size: M', 'sku' => 'SAREE-RED', 'price' => 300.5], $saree['variants'][0]);
        $this->assertStringNotContainsString('cost_price', json_encode($create['products']), 'no purchase costs');
        $this->assertEqualsCanonicalizing(['Kurtis', 'Caps'], collect($create['categories'])->pluck('name')->all());
        $this->assertArrayNotHasKey('offer', $create);

        $edit = $this->props($this->get("{$this->s()}/offers/{$offer->id}/edit")->assertOk());
        $this->assertSame(['id' => $offer->id, 'name' => 'Festive Sale', 'description' => 'Diwali week', 'type' => 'percent_off', 'applies_to' => 'products',
            'discount_value' => 20, 'max_discount' => 250.5, 'min_order_value' => null, 'product_ids' => [$archived->id], 'category_ids' => [],
            'buy_qty' => null, 'get_qty' => null, 'get_applies_to' => null, 'get_product_ids' => [], 'get_category_ids' => [],
            'get_discount_percent' => null, 'max_uses_per_order' => null, 'tiers' => [], 'starts_at' => '2026-12-05T10:00', 'ends_at' => null,
            'priority' => 0, 'active' => true], $edit['offer']);
        $hat = collect($edit['products'])->firstWhere('id', $archived->id);
        $this->assertTrue($hat['archived'], 'the archived product already on the offer is listed, marked archived');
    }
}
