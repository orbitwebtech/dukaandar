<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferTier;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P5 Quantity Tiers, managing offers: a percentage-off or fixed-amount-off offer on chosen products / categories can be set
 * to "Discount by quantity" (request flag quantity_tiers) with tiers [{min_qty, discount_value}] - 1 to 10, quantities 2 to
 * 1,000 and each only once (stored lowest first), a percentage above 0 and up to 100, an amount above 0. The offer's own
 * discount is then empty. Quantity tiers and order-value tiers never mix; a higher tier may give less. Permissions: offers.*.
 * Runs on the isolated in-memory SQLite schema.
 */
class OfferQuantityTierManagementTest extends TestCase
{
    use StockLedgerFixtures;

    private Category $kurti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->kurti = Category::create(['store_id' => $this->store->id, 'name' => 'Kurti']);
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function payload(array $over = []): array
    {
        return $over + ['name' => 'Kurti Bulk', 'description' => null, 'type' => 'percent_off', 'applies_to' => 'categories',
            'category_ids' => [$this->kurti->id], 'discount_value' => '', 'max_discount' => '', 'min_order_value' => '', 'active' => true,
            'priority' => 0, 'starts_at' => null, 'ends_at' => null, 'quantity_tiers' => true,
            'tiers' => [['min_qty' => 5, 'discount_value' => 15], ['min_qty' => 3, 'discount_value' => 10]]];
    }

    private function create(array $payload): Offer
    {
        $before = (int) Offer::max('id');
        $this->post("{$this->s()}/offers", $payload)->assertSessionHasNoErrors()->assertRedirect("{$this->s()}/offers");

        return Offer::where('id', '>', $before)->sole();
    }

    private function tierRows(Offer $offer): array
    {
        return OfferTier::where('offer_id', $offer->id)->orderBy('position')->get(['position', 'min_qty', 'min_order_value', 'discount_value'])
            ->map(fn ($t) => [$t->position, $t->min_qty, $t->min_order_value, $t->discount_value])->all();
    }

    private function refused(array $payload, array $errors, string $label): void
    {
        $before = DB::table('offers')->count();
        $this->post("{$this->s()}/offers", $payload)->assertSessionHasErrors($errors);
        $this->assertSame($before, DB::table('offers')->count(), "{$label}: nothing saved");
    }

    // ------------------------------------------------------------------ saving

    public function test_a_percentage_offer_by_quantity_is_saved_with_its_tiers_lowest_first_and_no_discount_of_its_own(): void
    {
        $offer = $this->create($this->payload(['discount_value' => '20', 'max_discount' => '500']));

        $this->assertSame(['percent_off', 'categories', null, '500.00'], [$offer->type, $offer->applies_to, $offer->discount_value, $offer->max_discount]);
        $this->assertSame([[0, 3, null, '10.00'], [1, 5, null, '15.00']], $this->tierRows($offer), 'sorted by quantity; the order-value column empty');
    }

    public function test_a_fixed_amount_offer_by_quantity_is_saved(): void
    {
        $offer = $this->create($this->payload(['type' => 'amount_off', 'name' => 'Socks Bulk', 'tiers' => [['min_qty' => 3, 'discount_value' => 50], ['min_qty' => 6, 'discount_value' => 100]]]));

        $this->assertSame(['amount_off', 'categories', null], [$offer->type, $offer->applies_to, $offer->discount_value]);
        $this->assertSame([[0, 3, null, '50.00'], [1, 6, null, '100.00']], $this->tierRows($offer));
    }

    public function test_a_higher_tier_may_give_a_lower_discount(): void
    {
        $offer = $this->create($this->payload(['tiers' => [['min_qty' => 3, 'discount_value' => 15], ['min_qty' => 5, 'discount_value' => 10]]]));

        $this->assertSame([[0, 3, null, '15.00'], [1, 5, null, '10.00']], $this->tierRows($offer));
    }

    public function test_the_list_and_the_edit_form_show_the_quantity_tiers(): void
    {
        $offer = $this->create($this->payload());

        $row = collect($this->props($this->get("{$this->s()}/offers")->assertOk())['offers']['data'])->firstWhere('id', $offer->id);
        $this->assertSame([['min_qty' => 3, 'discount_value' => 10], ['min_qty' => 5, 'discount_value' => 15]], $row['tiers']);
        $this->assertSame([], $row['problems']);

        $form = $this->props($this->get("{$this->s()}/offers/{$offer->id}/edit")->assertOk())['offer'];
        $this->assertSame([['min_qty' => 3, 'discount_value' => 10], ['min_qty' => 5, 'discount_value' => 15]], $form['tiers']);
        $this->assertNull($form['discount_value']);
    }

    public function test_an_offer_can_be_switched_between_one_discount_and_discount_by_quantity(): void
    {
        $offer = $this->create($this->payload());

        $this->put("{$this->s()}/offers/{$offer->id}", $this->payload(['quantity_tiers' => false, 'discount_value' => 12]))->assertSessionHasNoErrors();
        $this->assertSame(['12.00', []], [$offer->fresh()->discount_value, $this->tierRows($offer)]);

        $this->put("{$this->s()}/offers/{$offer->id}", $this->payload())->assertSessionHasNoErrors();
        $this->assertSame([null, [[0, 3, null, '10.00'], [1, 5, null, '15.00']]], [$offer->fresh()->discount_value, $this->tierRows($offer)]);
    }

    // ------------------------------------------------------------------ refused

    public function test_quantities_must_be_whole_numbers_from_2_to_1000_each_only_once(): void
    {
        $tiers = fn (array $t) => $this->payload(['tiers' => $t]);
        $this->refused($tiers([['min_qty' => 1, 'discount_value' => 10]]), ['tiers.0.min_qty'], 'quantity 1');
        $this->refused($tiers([['min_qty' => 1001, 'discount_value' => 10]]), ['tiers.0.min_qty'], 'quantity 1001');
        $this->refused($tiers([['min_qty' => 2.5, 'discount_value' => 10]]), ['tiers.0.min_qty'], 'not whole');
        $this->refused($tiers([['min_qty' => '', 'discount_value' => 10]]), ['tiers.0.min_qty'], 'missing');
        $this->refused($tiers([['min_qty' => 3, 'discount_value' => 10], ['min_qty' => 3, 'discount_value' => 15]]),
            ['tiers.1.min_qty' => 'Each tier needs a different quantity.'], 'twice');
        $this->refused($tiers([]), ['tiers' => 'Add at least one tier.'], 'none');
        $this->refused($tiers(array_map(fn ($i) => ['min_qty' => $i + 1, 'discount_value' => 5], range(1, 11))), ['tiers' => 'An offer can have at most 10 tiers.'], '11 tiers');
    }

    public function test_a_percentage_is_above_0_and_up_to_100_and_an_amount_above_0(): void
    {
        $this->refused($this->payload(['tiers' => [['min_qty' => 3, 'discount_value' => 0]]]), ['tiers.0.discount_value'], '0 %');
        $this->refused($this->payload(['tiers' => [['min_qty' => 3, 'discount_value' => 100.5]]]), ['tiers.0.discount_value'], '100.5 %');
        $this->refused($this->payload(['type' => 'amount_off', 'tiers' => [['min_qty' => 3, 'discount_value' => 0]]]), ['tiers.0.discount_value'], '₹0');
        $this->create($this->payload(['tiers' => [['min_qty' => 3, 'discount_value' => 100]]]));
    }

    public function test_quantity_tiers_are_only_for_percentage_or_fixed_amount_offers_on_chosen_items_and_never_mix(): void
    {
        $this->refused($this->payload(['applies_to' => 'order', 'category_ids' => []]), ['quantity_tiers'], 'the whole order');
        $this->refused($this->payload(['type' => 'buy_x_get_y', 'buy_qty' => 2, 'get_qty' => 1, 'get_applies_to' => 'same', 'get_discount_percent' => 100]),
            ['quantity_tiers'], 'Buy X Get Y');
        $this->refused($this->payload(['tiers' => [['min_qty' => 3, 'min_order_value' => 1000, 'discount_value' => 10]]]), ['tiers.0.min_order_value'], 'a quantity tier with an order value');
        // an order-value offer can't take a quantity
        $this->refused(['name' => 'Order tiers', 'type' => 'amount_off', 'applies_to' => 'order', 'active' => true, 'priority' => 0,
            'tiers' => [['min_order_value' => 1000, 'discount_value' => 100, 'min_qty' => 3]]], ['tiers.0.min_qty'], 'an order-value tier with a quantity');
    }

    public function test_only_staff_who_may_create_offers_can_save_one(): void
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Clerk', 'email' => 'qt-clerk@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => 'employee', 'permissions' => ['offers.read']]);

        $this->actingAs($user)->post("{$this->s()}/offers", $this->payload())->assertForbidden();
        $this->assertSame(0, Offer::count());
    }
}
