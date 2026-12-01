<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * P2 Adjust Stock (decisions D6 / D7 / D8, presets C6): direction + whole quantity 1..1,000,000 + a preset reason of
 * that direction ("Other" needs a note); a decrease larger than the stock is refused (never clamped); an increase adds
 * exactly the quantity; a variable product needs a variant; every adjustment is recorded in the stock history.
 */
class StockAdjustmentTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures(); // shirt 50, cap 10, saree (variable): red / blue / green 20
    }

    private function adjust(Product $product, array $fields)
    {
        return $this->post($this->s() . "/products/{$product->id}/adjust-stock", $fields + ['variant_id' => null]);
    }

    private function member(string $role, ?array $permissions = null): User
    {
        $u = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => "Member $role", 'email' => uniqid($role) . '@test.local', 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $u->id, 'role' => $role, 'permissions' => $permissions]);

        return $u;
    }

    // ------------------------------------------------------------------ increase / decrease

    public function test_an_increase_adds_exactly_the_quantity_and_records_reason_note_and_user(): void
    {
        $this->assertNull($this->shirt->last_restocked_at);
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => 7, 'reason' => 'received_without_bill', 'note' => 'Invoice to follow'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Stock adjusted.');

        $this->assertSame(57, (int) $this->shirt->fresh()->stock_qty);
        $this->assertNotNull($this->shirt->fresh()->last_restocked_at, 'an increase is recorded as a restock (as before)');
        $m = $this->movementsOf($this->shirt)->sole();
        $this->assertSame(['manual_increase', 7, 57, 'received_without_bill', 'Invoice to follow', $this->owner->id, 'Ledger Owner'],
            [$m->type, $m->quantity_change, $m->balance_after, $m->reason, $m->note, (int) $m->user_id, $m->user_name]);
    }

    public function test_a_variant_can_be_increased_and_decreased(): void
    {
        $this->adjust($this->saree, ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 4, 'reason' => 'customer_return'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->saree->fresh()->last_restocked_at, 'a variant restock is recorded on its product');
        $this->adjust($this->saree, ['variant_id' => $this->red->id, 'direction' => 'decrease', 'quantity' => 5, 'reason' => 'expired'])->assertSessionHasNoErrors();

        $this->assertSame(19, (int) $this->red->fresh()->stock_qty);
        $this->assertSame([['manual_increase', 4, 24], ['manual_decrease', -5, 19]], $this->ledgerOf($this->red));
        $this->assertSame([20, 20], [(int) $this->blue->fresh()->stock_qty, (int) $this->green->fresh()->stock_qty], 'other variants untouched');
        $this->assertSame(0, (int) $this->saree->fresh()->stock_qty, 'the variable product\'s own stock is never touched');
    }

    public function test_a_decrease_can_take_the_stock_to_exactly_zero_and_does_not_count_as_a_restock(): void
    {
        $this->adjust($this->cap, ['direction' => 'decrease', 'quantity' => 10, 'reason' => 'lost_or_stolen'])->assertSessionHasNoErrors();

        $this->assertSame(0, (int) $this->cap->fresh()->stock_qty);
        $this->assertNull($this->cap->fresh()->last_restocked_at);
        $this->assertSame([['manual_decrease', -10, 0]], $this->ledgerOf($this->cap));
    }

    public function test_d6_a_decrease_larger_than_the_stock_is_refused_and_writes_nothing(): void
    {
        $this->adjust($this->cap, ['direction' => 'decrease', 'quantity' => 11, 'reason' => 'damaged'])
            ->assertSessionHasErrors(['quantity' => "Only 10 in stock - you can't remove 11."]);
        $this->adjust($this->saree, ['variant_id' => $this->blue->id, 'direction' => 'decrease', 'quantity' => 21, 'reason' => 'damaged'])
            ->assertSessionHasErrors('quantity');

        $this->assertSame([10, 20], [(int) $this->cap->fresh()->stock_qty, (int) $this->blue->fresh()->stock_qty]);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_d6_zero_or_negative_stock_cannot_be_decreased_and_an_increase_adds_exactly(): void
    {
        $neg = $this->product(['name' => 'Oversold', 'sku' => 'NEG', 'stock_qty' => -4]);
        $zero = $this->product(['name' => 'Empty', 'sku' => 'ZERO', 'stock_qty' => 0]);

        $this->adjust($neg, ['direction' => 'decrease', 'quantity' => 1, 'reason' => 'damaged'])
            ->assertSessionHasErrors(['quantity' => 'There is no stock to remove (current stock: -4).']);
        $this->adjust($zero, ['direction' => 'decrease', 'quantity' => 1, 'reason' => 'damaged'])
            ->assertSessionHasErrors(['quantity' => 'There is no stock to remove (current stock: 0).']);
        $this->adjust($neg, ['direction' => 'increase', 'quantity' => 6, 'reason' => 'count_correction'])->assertSessionHasNoErrors();

        $this->assertSame(2, (int) $neg->fresh()->stock_qty, '-4 + 6, no jump to 0 first');
        $this->assertSame([['manual_increase', 6, 2]], $this->ledgerOf($neg));
        $this->assertSame(0, (int) $zero->fresh()->stock_qty);
    }

    public function test_the_stock_can_not_go_above_the_integer_maximum(): void
    {
        $huge = $this->product(['name' => 'Huge', 'sku' => 'HUGE', 'stock_qty' => 2147483000]);
        $this->adjust($huge, ['direction' => 'increase', 'quantity' => 1000, 'reason' => 'found_in_count'])
            ->assertSessionHasErrors(['quantity' => 'That would take the stock above the maximum (2,147,483,647).']);
        $this->assertSame(2147483000, (int) $huge->fresh()->stock_qty);
        $this->assertSame(0, StockMovement::count());
    }

    // ------------------------------------------------------------------ validation (server-side, independent of the form)

    public static function badQuantities(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'decimal' => [1.5], 'text' => ['abc'], 'too large' => [1000001], 'blank' => ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badQuantities')]
    public function test_the_quantity_must_be_a_whole_number_from_1_to_1000000(mixed $quantity): void
    {
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => $quantity, 'reason' => 'found_in_count'])->assertSessionHasErrors('quantity');
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_the_largest_allowed_quantity_is_accepted(): void
    {
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => 1000000, 'reason' => 'count_correction'])->assertSessionHasNoErrors();
        $this->assertSame(1000050, (int) $this->shirt->fresh()->stock_qty);
    }

    public function test_d7_a_preset_reason_of_the_chosen_direction_is_required(): void
    {
        foreach ([
            ['direction' => 'increase', 'quantity' => 1],                               // missing
            ['direction' => 'increase', 'quantity' => 1, 'reason' => 'damaged'],        // a decrease reason
            ['direction' => 'decrease', 'quantity' => 1, 'reason' => 'customer_return'], // an increase reason
            ['direction' => 'increase', 'quantity' => 1, 'reason' => 'gift'],           // not a preset
        ] as $fields) {
            $this->adjust($this->shirt, $fields)->assertSessionHasErrors('reason');
        }
        $this->assertSame(0, StockMovement::count());

        // the shared presets work in both directions
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => 2, 'reason' => 'count_correction'])->assertSessionHasNoErrors();
        $this->adjust($this->shirt, ['direction' => 'decrease', 'quantity' => 1, 'reason' => 'count_correction'])->assertSessionHasNoErrors();
        $this->assertSame(51, (int) $this->shirt->fresh()->stock_qty);
    }

    public function test_d7_other_needs_a_note_and_the_note_is_limited_to_500_characters(): void
    {
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => 1, 'reason' => 'other'])
            ->assertSessionHasErrors(['note' => 'Add a note when the reason is Other.']);
        $this->adjust($this->shirt, ['direction' => 'decrease', 'quantity' => 1, 'reason' => 'other', 'note' => '   '])
            ->assertSessionHasErrors('note');
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count', 'note' => str_repeat('a', 501)])
            ->assertSessionHasErrors('note');
        $this->assertSame(0, StockMovement::count());

        $this->adjust($this->shirt, ['direction' => 'decrease', 'quantity' => 2, 'reason' => 'other', 'note' => 'Given to the tailor for alteration samples'])->assertSessionHasNoErrors();
        $this->assertSame([['manual_decrease', -2, 48]], $this->ledgerOf($this->shirt));
        $this->assertSame('Given to the tailor for alteration samples', $this->movementsOf($this->shirt)->sole()->note);
    }

    public function test_the_direction_is_required_and_must_be_increase_or_decrease(): void
    {
        $this->adjust($this->shirt, ['quantity' => 1, 'reason' => 'found_in_count'])->assertSessionHasErrors('direction');
        $this->adjust($this->shirt, ['direction' => 'sideways', 'quantity' => 1, 'reason' => 'found_in_count'])->assertSessionHasErrors('direction');
        $this->assertSame(0, StockMovement::count());
    }

    public function test_the_old_request_format_is_refused(): void
    {
        $this->adjust($this->shirt, ['adjustment' => 5])->assertSessionHasErrors(['direction', 'quantity', 'reason']);
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);
    }

    // ------------------------------------------------------------------ variants, store isolation, archive, permissions

    public function test_a_variable_product_needs_a_variant(): void
    {
        $this->adjust($this->saree, ['direction' => 'increase', 'quantity' => 3, 'reason' => 'found_in_count'])
            ->assertSessionHasErrors(['variant_id' => 'Choose which variant to adjust.']);
        $this->assertSame(0, (int) $this->saree->fresh()->stock_qty);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_variant_of_another_product_or_another_store_is_not_found(): void
    {
        $otherStore = Store::create(['organization_id' => $this->owner->organization_id, 'name' => 'Second', 'slug' => 'second', 'status' => 'active']);
        $foreign = $this->product(['name' => 'Foreign Saree', 'sku' => 'F-SAREE', 'type' => 'variable', 'selling_price' => null], $otherStore);
        $foreignVariant = $this->variant($foreign, 'F-RED', ['Color' => 'Red']);

        $this->adjust($this->shirt, ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertNotFound();
        $this->adjust($this->saree, ['variant_id' => $foreignVariant->id, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertNotFound();
        $this->post("/store/second/products/{$foreign->id}/adjust-stock", ['variant_id' => $this->red->id, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertNotFound();
        $this->post($this->s() . "/products/{$foreign->id}/adjust-stock", ['variant_id' => $foreignVariant->id, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertNotFound();

        $this->assertSame([20, 20], [(int) $this->red->fresh()->stock_qty, (int) $foreignVariant->fresh()->stock_qty]);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_archived_product_can_not_be_adjusted(): void
    {
        $this->shirt->delete(); // archive
        $this->adjust($this->shirt, ['direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'])->assertNotFound();
        $this->assertSame(50, (int) Product::withTrashed()->find($this->shirt->id)->stock_qty);
    }

    public function test_only_users_who_may_update_products_can_adjust_stock(): void
    {
        $fields = ['direction' => 'increase', 'quantity' => 1, 'reason' => 'found_in_count'];
        $this->actingAs($this->member('employee'))->post($this->s() . "/products/{$this->shirt->id}/adjust-stock", $fields + ['variant_id' => null])->assertForbidden();
        $this->actingAs($this->member('employee', Permissions::defaultsFor('sales')))->post($this->s() . "/products/{$this->shirt->id}/adjust-stock", $fields + ['variant_id' => null])->assertForbidden();
        $this->assertSame(50, (int) $this->shirt->fresh()->stock_qty);

        $manager = $this->member('manager');
        $this->actingAs($manager)->post($this->s() . "/products/{$this->shirt->id}/adjust-stock", $fields + ['variant_id' => null])->assertSessionHasNoErrors();
        $this->assertSame(51, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame([$manager->id, $manager->name], [(int) $this->movementsOf($this->shirt)->sole()->user_id, $this->movementsOf($this->shirt)->sole()->user_name]);
    }
}
