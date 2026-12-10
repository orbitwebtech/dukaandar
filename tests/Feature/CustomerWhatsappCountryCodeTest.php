<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Support\WhatsappNumber;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers NEW-1: a NEW or CHANGED WhatsApp number of "+" and 10 digits that is read as an old Indian number
 * (WhatsappNumber::isOldIndianNumber - e.g. "+9876543210", typed with a "+" but without +91, or +98 picked with
 * "76543210") is refused with WhatsappNumber::NEEDS_COUNTRY_CODE: it was saved as-is and the duplicate checks missed
 * the same person's "+919876543210" (a second customer, the same WhatsApp chat). Customer creation, customer editing
 * (changed number only) and the order form's quick-add (creating and editing an order). A customer's stored, unchanged
 * number is still saved (F1 / NR-1), and Customer::normalizeWhatsapp is unchanged.
 */
class CustomerWhatsappCountryCodeTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private const NEEDS = 'Enter the number with its country code, e.g. +91 98765 43210.';
    private const INVALID = 'Enter a valid WhatsApp number.';
    private const DUPLICATE = 'A customer with this WhatsApp number already exists.';

    /** What a user can type or send that ends as "+9876543210" (the customers form sends "+dial" + national digits). */
    private const MISSING_CODE_INPUTS = ['+9876543210', '+98765 43210', '+98 76543210', '+9876-543-210'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
    }

    /** CC1 */
    public function test_the_rule_matches_only_plus_and_10_digits_read_as_an_old_indian_number(): void
    {
        foreach (['+9876543210', '+9405123456', '+9000123456', '+3221234567', '+8612345678', '+6512345678'] as $number) {
            $this->assertTrue(WhatsappNumber::lacksCountryCode($number), $number);
        }
        foreach ([
            '+919876543210', // a correct Indian number
            '+6591234567', '+4741234567', '+9592123456', // real 10-digit mobiles of another country (Singapore, Norway, Myanmar)
            '+447911123456', '+12025550123', '+97150123456', // other lengths
            '+987654321', '+98765432101', '9876543210', '', null,
        ] as $number) {
            $this->assertFalse(WhatsappNumber::lacksCountryCode($number), var_export($number, true));
        }
        // normalizeWhatsapp is unchanged: such a value is still stored as typed, and still "valid" for a stored row
        $this->assertSame('+9876543210', Customer::normalizeWhatsapp('+98765 43210'));
        $this->assertTrue(WhatsappNumber::isValid('+9876543210'));
    }

    /** CC2 */
    public function test_creating_a_customer_with_a_number_missing_its_country_code_is_refused(): void
    {
        $this->customer('Asha', '9876543210');

        foreach (self::MISSING_CODE_INPUTS as $typed) {
            $this->post(self::A . '/customers', ['name' => 'Asha Again', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::NEEDS]);
        }
        // refused also when no customer has the number yet - the rule is about the number, not a duplicate
        $this->post(self::A . '/customers', ['name' => 'Lata', 'whatsapp' => '+9822222222'])
            ->assertSessionHasErrors(['whatsapp' => self::NEEDS]);

        $this->assertSame(['Asha' => '+919876543210'], Customer::pluck('whatsapp', 'name')->all());
    }

    /** CC3 */
    public function test_valid_indian_and_foreign_numbers_are_still_accepted_and_duplicates_still_refused(): void
    {
        $accepted = [
            'Meera' => ['98765 43210', '+919876543210'],
            'Ravi' => ['+91 98111 11111', '+919811111111'],
            'Kiran' => ['098222 22222', '+919822222222'],
            'Sam (Singapore)' => ['+65 9123 4567', '+6591234567'], // a real 10-digit foreign mobile
            'Myint (Myanmar)' => ['+95 92123456', '+9592123456'],
            'Olivia (UK)' => ['+44 07911 123456', '+447911123456'],
            'John (US)' => ['+1 202 555 0123', '+12025550123'],
        ];
        foreach ($accepted as $name => [$typed, $stored]) {
            $this->post(self::A . '/customers', ['name' => $name, 'whatsapp' => $typed])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($stored, Customer::where('name', $name)->value('whatsapp'), $name);
        }

        // the duplicate check is unchanged
        $this->post(self::A . '/customers', ['name' => 'Meera Again', 'whatsapp' => '+91 98765 43210'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        $this->post(self::A . '/customers', ['name' => 'Sam Again', 'whatsapp' => '+6591234567'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        // an invalid number keeps its own message (checked first)
        $this->post(self::A . '/customers', ['name' => 'Short', 'whatsapp' => '+91 23456789'])
            ->assertSessionHasErrors(['whatsapp' => self::INVALID]);

        $this->assertSame(count($accepted), Customer::count());
    }

    /** CC4 */
    public function test_editing_a_customer_to_a_number_missing_its_country_code_is_refused(): void
    {
        $this->customer('Asha', '9876543210');
        $ravi = $this->customer('Ravi', '9811111111');

        foreach ([...self::MISSING_CODE_INPUTS, '+9822222222'] as $typed) {
            $this->put(self::A . "/customers/{$ravi->id}", ['name' => 'Ravi Kumar', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::NEEDS]);
        }
        $this->assertSame(['Ravi', '+919811111111'], [$ravi->fresh()->name, $ravi->fresh()->whatsapp], 'nothing saved');

        // a correct changed number is still saved, and another customer's number still refused
        $this->put(self::A . "/customers/{$ravi->id}", ['name' => 'Ravi Kumar', 'whatsapp' => '+91 98222 22222'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['Ravi Kumar', '+919822222222'], [$ravi->fresh()->name, $ravi->fresh()->whatsapp]);
        $this->put(self::A . "/customers/{$ravi->id}", ['name' => 'Ravi Kumar', 'whatsapp' => '98765 43210'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
    }

    /** CC5 */
    public function test_a_customer_saved_earlier_with_such_a_number_can_still_be_edited(): void
    {
        $old = Customer::create(['store_id' => $this->store->id, 'name' => 'Old Asha', 'whatsapp' => '+9876543210']);

        // unchanged - sent as stored, or as the edit form shows it - saves the other details, the number kept as it is
        foreach (['+9876543210', '+98 76543210', '+98765 43210'] as $i => $sent) {
            $this->put(self::A . "/customers/{$old->id}", ['name' => "Old Asha {$i}", 'whatsapp' => $sent, 'city' => 'Surat'])
                ->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame(["Old Asha {$i}", '+9876543210', 'Surat'], [$old->fresh()->name, $old->fresh()->whatsapp, $old->fresh()->city], $sent);
        }

        // changed to another number of the same kind: refused
        $this->put(self::A . "/customers/{$old->id}", ['name' => 'Old Asha', 'whatsapp' => '+9822222222'])
            ->assertSessionHasErrors(['whatsapp' => self::NEEDS]);
        // changed to the correct +91 form of its own number: saved (the user repairs the row)
        $this->put(self::A . "/customers/{$old->id}", ['name' => 'Old Asha', 'whatsapp' => '+91 98765 43210'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('+919876543210', $old->fresh()->whatsapp);
    }

    /** CC6 */
    public function test_an_old_duplicate_pair_stays_editable_and_still_cannot_take_each_others_number(): void
    {
        // the same person saved twice before CU-H1 (NR-1): both rows remain editable
        $plus91 = $this->customer('Asha', '9876543210');
        $old = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha (old)', 'whatsapp' => '+9876543210']);

        $this->put(self::A . "/customers/{$old->id}", ['name' => 'Asha (old row)', 'whatsapp' => '+9876543210'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->put(self::A . "/customers/{$plus91->id}", ['name' => 'Asha (main)', 'whatsapp' => '+91 98765 43210'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['+9876543210', '+919876543210'], [$old->fresh()->whatsapp, $plus91->fresh()->whatsapp]);
        $this->assertSame(['Asha (old row)', 'Asha (main)'], [$old->fresh()->name, $plus91->fresh()->name]);

        // the old row moved to the correct form collides with the other row: the duplicate check still refuses it
        $this->put(self::A . "/customers/{$old->id}", ['name' => 'Asha (old row)', 'whatsapp' => '+91 98765 43210'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        // ... and the +91 row moved to the old form is refused before that
        $this->put(self::A . "/customers/{$plus91->id}", ['name' => 'Asha (main)', 'whatsapp' => '+9876543210'])
            ->assertSessionHasErrors(['whatsapp' => self::NEEDS]);
        $this->assertSame(['+9876543210', '+919876543210'], [$old->fresh()->whatsapp, $plus91->fresh()->whatsapp]);
    }

    /** CC7 */
    public function test_an_order_quick_add_with_a_number_missing_its_country_code_is_refused(): void
    {
        $asha = $this->customer('Asha', '9876543210');
        $order = $this->placeOrder($asha, 1, 'confirmed');
        $orderBefore = $order->fresh()->only(['customer_id', 'updated_at']);

        foreach (self::MISSING_CODE_INPUTS as $typed) {
            // creating an order
            $this->post(self::A . '/orders', $this->quickAdd('Asha QA', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => self::NEEDS]);
            // editing an order
            $this->put(self::A . "/orders/{$order->id}", $this->quickAdd('Asha QA', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => self::NEEDS]);
        }

        $this->assertSame(['Asha'], Customer::pluck('name')->all(), 'no customer created');
        $this->assertSame(1, Order::count(), 'no order created');
        $this->assertEquals($orderBefore, $order->fresh()->only(['customer_id', 'updated_at']), 'the edited order unchanged');

        // a correct number is still quick-added, an existing one still refused
        $this->post(self::A . '/orders', $this->quickAdd('Sam (Singapore)', '+65 9123 4567'))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('+6591234567', Customer::where('name', 'Sam (Singapore)')->value('whatsapp'));
        $this->post(self::A . '/orders', $this->quickAdd('Asha Again', '+91 98765 43210'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => 'This WhatsApp number already belongs to Asha. Select them from the customer list instead.']);
        $this->assertSame(2, Customer::count());
    }

    private function quickAdd(string $name, string $whatsapp): array
    {
        return [
            'customer_id' => null,
            'new_customer' => ['name' => $name, 'whatsapp' => $whatsapp],
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ];
    }
}
