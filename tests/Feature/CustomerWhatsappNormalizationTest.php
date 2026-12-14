<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\WhatsappNumber;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Customers audit CU-H1: a WhatsApp number entered with a trunk 0 ("09876543210"), with the country code pasted or typed
 * again ("+91 98765 43210", "91 9876543210"), or as a plain number in the order form's customer search used to be saved
 * as a different, wrong number ("+9109876543210", "+91919876543210", "+9876543210") - accepted, past the duplicate
 * check, with broken WhatsApp / invoice links. Every format is now saved as "+919876543210", on the customers form and
 * the order form's quick-add; an Indian number must be exactly 10 digits; a duplicate is refused however it is entered,
 * including against a customer saved wrongly before the fix (whose row is never changed). Other countries are unchanged.
 *
 * tests/fixtures/whatsapp_normalization.json is SHARED with tests/js/whatsappNumber.test.mjs (the forms' copy of the
 * rule). Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class CustomerWhatsappNormalizationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const FIXTURE = __DIR__ . '/../fixtures/whatsapp_normalization.json';
    private const INVALID = 'Enter a valid WhatsApp number.';
    private const DUPLICATE = 'A customer with this WhatsApp number already exists.';
    private const ASHA = '+919876543210';

    private array $fixture;
    private User $owner;
    private Store $store;
    private Customer $asha;   // store A, +919876543210
    private Customer $ravi;   // store A, +919833333333
    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();
        $this->fixture = json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);

        $org = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $org->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'password']);
        $org->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $org->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);

        $this->asha = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => self::ASHA]);
        $this->ravi = Customer::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'whatsapp' => '+919833333333']);

        $this->shirt = Product::create([
            'store_id' => $this->store->id, 'name' => 'Linen Shirt', 'type' => 'simple', 'sku' => 'SKU-SHIRT',
            'selling_price' => 250.5, 'tax_rate' => 0, 'stock_qty' => 100, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ the rule itself

    /** N1 */
    public function test_normalisation_and_validity_match_the_shared_fixture(): void
    {
        $this->assertGreaterThanOrEqual(30, count($this->fixture['normalize']));
        foreach ($this->fixture['normalize'] as [$input, $expected, $valid]) {
            $this->assertSame($expected, Customer::normalizeWhatsapp($input), "normalise " . json_encode($input));
            $this->assertSame($valid, WhatsappNumber::isValid($expected), "validity of {$expected}");
        }
    }

    /** N2 */
    public function test_duplicate_lookup_values_match_the_shared_fixture(): void
    {
        foreach ($this->fixture['lookup'] as [$number, $values]) {
            $this->assertSame($values, Customer::whatsappLookupValues($number), $number);
        }
    }

    /** WhatsApp W2: the server sends to the same digits the wa.me links use (normalizePhone, the JS test's "links") */
    public function test_whatsapp_link_digits_match_the_shared_fixture(): void
    {
        $this->assertGreaterThanOrEqual(10, count($this->fixture['links']));
        foreach ($this->fixture['links'] as [$stored, $digits]) {
            $this->assertSame($digits, Customer::whatsappLinkDigits($stored), $stored);
        }
        $this->assertSame('', Customer::whatsappLinkDigits(null));
    }

    // ------------------------------------------------------------------ customers form

    /** C1 */
    public function test_customers_add_saves_every_format_as_the_same_canonical_number(): void
    {
        $this->asha->delete(); // frees +919876543210 (unique among active customers only)

        foreach ($this->fixture['indian_formats'] as $i => $typed) {
            $name = "Format {$i}";
            $this->post(self::A . '/customers', ['name' => $name, 'whatsapp' => $typed])
                ->assertSessionHasNoErrors()->assertRedirect();
            $created = Customer::where('name', $name)->firstOrFail();
            $this->assertSame(self::ASHA, $created->whatsapp, json_encode($typed));
            $created->delete(); // free the number for the next format
        }
    }

    /** C2 */
    public function test_customers_add_refuses_a_duplicate_entered_in_any_format(): void
    {
        $before = Customer::withTrashed()->count();

        foreach ($this->fixture['indian_formats'] as $typed) {
            $this->post(self::A . '/customers', ['name' => 'Asha Again', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        }

        $this->assertSame($before, Customer::withTrashed()->count());
    }

    /** C3 */
    public function test_customers_edit_normalises_the_number_and_refuses_another_customers_number_in_any_format(): void
    {
        foreach ($this->fixture['indian_formats'] as $typed) {
            $this->put(self::A . "/customers/{$this->ravi->id}", ['name' => 'Ravi', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->assertSame('+919833333333', $this->ravi->fresh()->whatsapp);

            $this->put(self::A . "/customers/{$this->asha->id}", ['name' => 'Asha', 'whatsapp' => $typed])
                ->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame(self::ASHA, $this->asha->fresh()->whatsapp, 'keeping its own number in any format: ' . json_encode($typed));
        }

        $this->put(self::A . "/customers/{$this->ravi->id}", ['name' => 'Ravi', 'whatsapp' => '098333-33333'])->assertSessionHasNoErrors();
        $this->assertSame('+919833333333', $this->ravi->fresh()->whatsapp);
    }

    // ------------------------------------------------------------------ order form quick-add

    /** Q1 */
    public function test_order_quick_add_saves_every_format_as_the_same_canonical_number(): void
    {
        $this->asha->delete();

        foreach ($this->fixture['indian_formats'] as $i => $typed) {
            $name = "Walk-in {$i}";
            $order = $this->createOrder($this->quickAdd($name, $typed));
            $created = Customer::where('name', $name)->firstOrFail();
            $this->assertSame(self::ASHA, $created->whatsapp, json_encode($typed));
            $this->assertSame($created->id, (int) $order->customer_id);
            $created->delete(); // free the number; the order keeps its (now deleted) customer
        }
    }

    /** Q2 */
    public function test_order_quick_add_refuses_a_duplicate_entered_in_any_format_before_anything_is_written(): void
    {
        $before = $this->counts();

        foreach ($this->fixture['indian_formats'] as $typed) {
            $transactions = $this->countTransactions();
            $this->post(self::A . '/orders', $this->quickAdd('Asha Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Asha')]);
            $this->assertSame(0, $transactions(), 'refused before any transaction: ' . json_encode($typed));
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame(100, (int) $this->shirt->fresh()->stock_qty);
    }

    // ------------------------------------------------------------------ invalid and incomplete numbers

    /** V1 */
    public function test_invalid_and_incomplete_numbers_are_refused_on_add_edit_and_quick_add(): void
    {
        $invalid = collect($this->fixture['normalize'])->filter(fn ($c) => !$c[2] && $c[0] !== '')->pluck(0)->all();
        $this->assertContains('987654321', $invalid);           // 9 digits
        $this->assertContains('+91 98765 4321', $invalid);      // 9 digits after +91
        $this->assertContains('98765432101', $invalid);         // 11 digits
        $this->assertContains('+91 0987654321', $invalid);      // 0 + 9 digits
        $before = $this->counts();

        foreach ($invalid as $typed) {
            $this->post(self::A . '/customers', ['name' => 'Bad', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::INVALID]);
            $this->put(self::A . "/customers/{$this->ravi->id}", ['name' => 'Ravi', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::INVALID]);
            $this->post(self::A . '/orders', $this->quickAdd('Bad', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => self::INVALID]);
        }

        // what the forms send for an incomplete Indian number typed in the number box (combinePhone)
        foreach (['+91987654321', '+919876543', '+9198765432101'] as $sent) {
            $this->post(self::A . '/customers', ['name' => 'Bad', 'whatsapp' => $sent])->assertSessionHasErrors(['whatsapp' => self::INVALID]);
            $this->post(self::A . '/orders', $this->quickAdd('Bad', $sent))->assertSessionHasErrors(['new_customer.whatsapp' => self::INVALID]);
        }

        $this->post(self::A . '/customers', ['name' => 'Bad', 'whatsapp' => ''])->assertSessionHasErrors('whatsapp');
        $this->post(self::A . '/orders', $this->quickAdd('Bad', ''))->assertSessionHasErrors('new_customer.whatsapp');

        $this->assertSame($before, $this->counts(), 'no customer, order or line written');
        $this->assertSame('+919833333333', $this->ravi->fresh()->whatsapp);
    }

    // ------------------------------------------------------------------ customers saved wrongly before the fix

    /** L1 */
    public function test_customers_saved_with_a_wrong_number_before_the_fix_still_count_as_duplicates(): void
    {
        // as the old forms saved them: trunk 0 kept, +91 pasted again, a plain number read as another country
        $leela = Customer::create(['store_id' => $this->store->id, 'name' => 'Leela', 'whatsapp' => '+9109812345678']);
        $mohan = Customer::create(['store_id' => $this->store->id, 'name' => 'Mohan', 'whatsapp' => '+91919822222222']);
        $kiran = Customer::create(['store_id' => $this->store->id, 'name' => 'Kiran', 'whatsapp' => '+9811111111']);
        $rows = Customer::orderBy('id')->get()->map->getAttributes()->all();
        $before = $this->counts();

        foreach ([['98123 45678', 'Leela'], ['09812345678', 'Leela'], ['+91 98222 22222', 'Mohan'], ['9822222222', 'Mohan'], ['9811111111', 'Kiran'], ['+91 98111-11111', 'Kiran']] as [$typed, $owner]) {
            $this->post(self::A . '/customers', ['name' => 'Again', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->post(self::A . '/orders', $this->quickAdd('Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo($owner)]);
            $this->put(self::A . "/customers/{$this->ravi->id}", ['name' => 'Ravi', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame($rows, Customer::orderBy('id')->get()->map->getAttributes()->all(), 'no stored row changed');
    }

    /** L2 */
    public function test_saving_a_wrongly_saved_customer_from_the_edit_form_stores_the_correct_number(): void
    {
        $leela = Customer::create(['store_id' => $this->store->id, 'name' => 'Leela', 'whatsapp' => '+9109812345678']);

        // the edit form shows +91 / 9812345678 (splitPhone) and sends +919812345678 (combinePhone) - see the JS test
        $this->put(self::A . "/customers/{$leela->id}", ['name' => 'Leela', 'whatsapp' => '+919812345678'])->assertSessionHasNoErrors();
        $this->assertSame('+919812345678', $leela->fresh()->whatsapp);

        // a page opened before the deploy sends the old form's value - corrected too
        $mohan = Customer::create(['store_id' => $this->store->id, 'name' => 'Mohan', 'whatsapp' => '+91919822222222']);
        $this->put(self::A . "/customers/{$mohan->id}", ['name' => 'Mohan', 'whatsapp' => '+91919822222222'])->assertSessionHasNoErrors();
        $this->assertSame('+919822222222', $mohan->fresh()->whatsapp);
    }

    /**
     * Customers review NR-1: one person saved twice before CU-H1 in different forms of the same number. The duplicate
     * check matches both forms, so saving any detail of EITHER customer used to fail with "already exists". An unchanged
     * number no longer blocks editing; both stored numbers stay exactly as they are (a correction that would collide
     * with the other customer is not saved); a genuinely new duplicate or another customer's number is still refused.
     */
    public function test_nr1_both_customers_of_an_old_duplicate_pair_can_edit_their_other_details(): void
    {
        // [first (correct or older form), second (old wrong form)] - Asha (+919876543210) is the first of pair 0
        $pairs = [
            ['+919876543210', '+9109876543210'],   // trunk 0 kept
            ['+919822222222', '+91919822222222'],  // +91 typed again
            ['+919811111111', '+9811111111'],      // plain number read as another country
            ['+447911123456', '+4407911123456'],   // FA-L6: foreign trunk 0 kept
            ['+919844444444', '9844444444'],       // left without "+" by migration 000027 (clash skipped)
        ];
        $rows = [];
        foreach ($pairs as $p => [$first, $second]) {
            $rows[$p][0] = $p === 0 ? $this->asha : Customer::create(['store_id' => $this->store->id, 'name' => "First {$p}", 'whatsapp' => $first]);
            $rows[$p][1] = Customer::create(['store_id' => $this->store->id, 'name' => "Second {$p}", 'whatsapp' => $second]);
        }
        $storedBefore = Customer::orderBy('id')->pluck('whatsapp', 'id')->all();
        $countsBefore = $this->counts();

        foreach ($rows as $p => $pair) {
            foreach ($pair as $r => $row) {
                $stored = $row->whatsapp;
                // what the edit form sends: the stored value (phone untouched), or the form's own display of it (phone
                // box touched, nothing changed: splitPhone + combinePhone = the normalised number)
                foreach (array_unique([$stored, Customer::normalizeWhatsapp($stored)]) as $v => $sent) {
                    $this->put(self::A . "/customers/{$row->id}", [
                        'name' => "Edited {$p}-{$r}-{$v}", 'whatsapp' => $sent, 'city' => "City {$p}{$r}{$v}",
                        'address' => 'New address', 'notes' => 'Note', 'size_pref' => ['M', 'XL'], 'birthdate' => '1990-05-04',
                    ])->assertSessionHasNoErrors()->assertRedirect();

                    $fresh = $row->fresh();
                    $this->assertSame($stored, $fresh->whatsapp, "pair {$p} row {$r} sent {$sent}: number kept exactly");
                    $this->assertSame(["Edited {$p}-{$r}-{$v}", "City {$p}{$r}{$v}", 'New address', 'Note', ['M', 'XL']],
                        [$fresh->name, $fresh->city, $fresh->address, $fresh->notes, $fresh->size_pref]);
                    $this->assertSame('1990-05-04', $fresh->birthdate->format('Y-m-d'));
                }
            }
        }
        $this->assertSame($storedBefore, Customer::orderBy('id')->pluck('whatsapp', 'id')->all(), 'no stored number changed');
        $this->assertSame($countsBefore, $this->counts());

        // a genuinely new duplicate is still refused, in every form, on the customers form and the order quick-add
        foreach ([['98765 43210', 0], ['+91 98222 22222', 1], ['9811111111', 2], ['+44 07911 123456', 3], ['+91 98444-44444', 4]] as [$typed, $p]) {
            $this->post(self::A . '/customers', ['name' => 'Again', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->post(self::A . '/orders', $this->quickAdd('Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo($rows[$p][0]->fresh()->name)]);
        }
        $this->assertSame($countsBefore, $this->counts(), 'nothing created');

        // changing a number to ANOTHER customer's number is still refused (Ravi; another pair) - nothing saved
        foreach ([[$rows[0][1], '98333 33333'], [$rows[1][0], '+919811111111'], [$rows[3][1], '9844444444'], [$this->ravi, '+9109876543210']] as [$row, $typed]) {
            $before = $row->fresh()->getAttributes();
            $this->put(self::A . "/customers/{$row->id}", ['name' => 'Taken', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->assertSame($before, $row->fresh()->getAttributes(), "{$typed}: refused, nothing saved");
        }
        // ... and an invalid new number is still refused
        $this->put(self::A . "/customers/{$rows[0][1]->id}", ['name' => 'X', 'whatsapp' => '+91 98765'])
            ->assertSessionHasErrors(['whatsapp' => self::INVALID]);

        // CU-H1 does not overwrite an old number into a collision: the wrong-form customer sending its partner's exact
        // (its own corrected) number keeps its stored value
        $this->put(self::A . "/customers/{$rows[0][1]->id}", ['name' => 'Second 0', 'whatsapp' => '+91 98765 43210'])->assertSessionHasNoErrors();
        $this->assertSame('+9109876543210', $rows[0][1]->fresh()->whatsapp);

        // a pair customer can still change to a genuinely new number - checked and saved normally
        $this->put(self::A . "/customers/{$rows[0][1]->id}", ['name' => 'Second 0', 'whatsapp' => '98000 00001'])->assertSessionHasNoErrors();
        $this->assertSame('+919800000001', $rows[0][1]->fresh()->whatsapp);
        // ... after which the first customer's number is no longer a pair and its edits are unaffected
        $this->put(self::A . "/customers/{$this->asha->id}", ['name' => 'Asha', 'whatsapp' => self::ASHA, 'city' => 'Surat'])->assertSessionHasNoErrors();
        $this->assertSame(self::ASHA, $this->asha->fresh()->whatsapp);

        // an unchanged stored number whose correction is not a valid number is kept, and other details save
        $odd = Customer::create(['store_id' => $this->store->id, 'name' => 'Odd', 'whatsapp' => '+91 98555 5555']);
        $this->put(self::A . "/customers/{$odd->id}", ['name' => 'Odd', 'whatsapp' => '+91 98555 5555', 'city' => 'Pune'])->assertSessionHasNoErrors();
        $this->assertSame(['+91 98555 5555', 'Pune'], [$odd->fresh()->whatsapp, $odd->fresh()->city]);
    }

    // ------------------------------------------------------------------ unchanged behaviour

    /** U1 */
    public function test_numbers_of_other_countries_are_saved_exactly_as_before(): void
    {
        $others = collect($this->fixture['combine'])->filter(fn ($c) => $c[0] !== '+91' && !str_starts_with($c[1], '+'))->values();
        $this->assertCount(5, $others);

        foreach ($others as $i => [$dial, $typed, $sent]) {
            $this->post(self::A . '/customers', ['name' => "Abroad {$i}", 'whatsapp' => $sent])->assertSessionHasNoErrors();
            $this->assertSame($sent, Customer::where('name', "Abroad {$i}")->value('whatsapp'), "{$dial} {$typed}");
            // Phase A (FA-L6): "+44" + "07911 123456" now sends the same number as "+44" + "7911 123456" - free it for the next row
            Customer::where('name', "Abroad {$i}")->delete();
        }

        $this->createOrder($this->quickAdd('Visitor', '+6591234567'));
        $this->assertSame('+6591234567', Customer::where('name', 'Visitor')->value('whatsapp'));
    }

    /** U2 */
    public function test_an_indian_number_that_itself_starts_with_91_is_not_shortened(): void
    {
        foreach (['9198765432', '+91 91987 65432', '09198765432', '+91919198765432'] as $i => $typed) {
            $this->post(self::A . '/customers', ['name' => "Ninety-one {$i}", 'whatsapp' => $typed])->assertSessionHasNoErrors();
            $created = Customer::where('name', "Ninety-one {$i}")->firstOrFail();
            $this->assertSame('+919198765432', $created->whatsapp, $typed);
            $created->delete();
        }
    }

    // ------------------------------------------------------------------ helpers

    private function belongsTo(string $name): string
    {
        return "This WhatsApp number already belongs to {$name}. Select them from the customer list instead.";
    }

    private function quickAdd(string $name, string $whatsapp): array
    {
        return [
            'customer_id' => null,
            'new_customer' => ['name' => $name, 'whatsapp' => $whatsapp],
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 250.5]],
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ];
    }

    private function createOrder(array $payload): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::A . '/orders', $payload)->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    /** Counts the database transactions begun from now on; call the returned closure to read the count. */
    private function countTransactions(): \Closure
    {
        $count = 0;
        Event::listen(TransactionBeginning::class, function () use (&$count) { $count++; });

        return function () use (&$count) { return $count; };
    }

    private function counts(): array
    {
        return [Order::count(), OrderItem::count(), Customer::withTrashed()->count()];
    }
}
