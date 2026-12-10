<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Support\WhatsappNumber;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers Phase A - the country rules of a WhatsApp number (WhatsappNumber::TRUNK_ZERO_CODES / TEN_DIGIT_CODES, from
 * Google libphonenumber's numbering-plan metadata):
 *  - FA-L6: one trunk 0 typed after the code of a trunk-0 country is dropped ("+44 07911 123456" -> "+447911123456") on
 *    the customers form and the order quick-add; a 0 that is part of the number (+39, +225, +242, +229, +241) and any
 *    other country's number are kept; a customer saved before with the 0 is still found as a duplicate (row unchanged);
 *  - NF-1: a "+" and 10 digits number of a country whose mobile numbers have that length (Singapore +65 9123 4567) is
 *    that country's number - no longer treated as an Indian number saved before CU-H1 - so the Indian 65912 34567 and
 *    the Singaporean +65 9123 4567 are two customers. Indian numbers saved without +91 before CU-H1 ("+9811111111") are
 *    still found. The links (FA-M1) are checked in tests/js/whatsappNumber.test.mjs.
 *  - corrections H1 / M1 (independent review): "+" and 10 digits is another country's number only when the digits
 *    after the code match its libphonenumber mobile pattern (TEN_DIGIT_MOBILE_PATTERNS) - otherwise it is an old Indian
 *    number, which keeps every digit (no trunk 0 dropped), also when saved from the edit form, and is still found.
 * tests/fixtures/whatsapp_normalization.json is shared with the JS test (the forms' copy of the rules).
 */
class CustomerWhatsappCountryRulesTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private const FIXTURE = __DIR__ . '/../fixtures/whatsapp_normalization.json';
    private const DUPLICATE = 'A customer with this WhatsApp number already exists.';

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->fixture = json_decode(file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------------ the lists

    public function test_the_country_code_lists_are_the_shared_fixtures(): void
    {
        $this->assertSame($this->fixture['trunk_zero_codes'], WhatsappNumber::TRUNK_ZERO_CODES);
        // correction M1: the mobile-pattern table, code by code (PHP turns the numeric keys into ints - compared as text)
        $patterns = [];
        foreach (WhatsappNumber::TEN_DIGIT_MOBILE_PATTERNS as $code => $pattern) {
            $patterns[(string) $code] = $pattern;
        }
        $fixture = [];
        foreach ($this->fixture['ten_digit_mobile_patterns'] as $code => $pattern) {
            $fixture[(string) $code] = $pattern;
        }
        $this->assertSame($fixture, $patterns);
        $this->assertCount(44, $patterns);
        foreach ($patterns as $code => $pattern) {
            $this->assertNotFalse(@preg_match('/^(?:' . $pattern . ')\z/', ''), "+{$code}: a valid pattern");
        }
        $this->assertNotContains('91', WhatsappNumber::TRUNK_ZERO_CODES, 'India keeps its own rule');
        foreach (['39', '378', '225', '229', '241', '242', '250', '226', '1', '7', '34', '65'] as $kept) {
            $this->assertNotContains($kept, WhatsappNumber::TRUNK_ZERO_CODES, "+{$kept} keeps its 0");
        }
        foreach (['65', '64', '673', '679', '960', '961', '95', '47', '45'] as $tenDigit) {
            $this->assertArrayHasKey($tenDigit, $patterns, "+{$tenDigit}");
        }
        foreach (['60', '62', '63', '66', '82', '86', '880', '91'] as $landlineOnly) {
            $this->assertArrayNotHasKey($landlineOnly, $patterns, "+{$landlineOnly}: no new exception");
        }
    }

    // ------------------------------------------------------------------ FA-L6: the trunk 0

    public function test_customers_form_drops_one_trunk_zero_and_keeps_a_zero_that_is_part_of_the_number(): void
    {
        $cases = [
            '+44 07911 123456' => '+447911123456', '+49 0151 23456789' => '+4915123456789', '+61 0412 345 678' => '+61412345678',
            '+971 050 123 4567' => '+971501234567', '+92 0300 1234567' => '+923001234567', '+880 01712 345678' => '+8801712345678',
            '+27 082 123 4567' => '+27821234567',
            // kept: the 0 is part of the number, or the country has no trunk 0
            '+39 06 1234 5678' => '+390612345678', '+225 07 07 12 34 56' => '+2250707123456', '+242 06 123 4567' => '+242061234567',
            '+229 01 97 12 34 56' => '+2290197123456', '+241 01 23 45 67' => '+24101234567', '+34 0612 345 678' => '+340612345678',
            '+1 0415 555 0123' => '+104155550123',
        ];
        foreach ($cases as $typed => $stored) {
            $this->post(self::A . '/customers', ['name' => "Abroad {$typed}", 'whatsapp' => $typed])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($stored, Customer::where('name', "Abroad {$typed}")->value('whatsapp'), $typed);
        }
    }

    public function test_order_quick_add_drops_the_trunk_zero_too(): void
    {
        $this->placeQuickAdd('Visitor UK', '+44 07911 123456');
        $this->assertSame('+447911123456', Customer::where('name', 'Visitor UK')->value('whatsapp'));

        $this->placeQuickAdd('Visitor Rome', '+39 06 1234 5678');
        $this->assertSame('+390612345678', Customer::where('name', 'Visitor Rome')->value('whatsapp'));
    }

    public function test_the_same_number_with_and_without_the_trunk_zero_is_a_duplicate(): void
    {
        Customer::create(['store_id' => $this->store->id, 'name' => 'Ben', 'whatsapp' => '+447911123456']);
        $before = [Customer::count(), Order::count()];

        $this->post(self::A . '/customers', ['name' => 'Ben Again', 'whatsapp' => '+44 07911 123456'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        $this->post(self::A . '/orders', $this->quickAddPayload('Ben Again', '+44 07911 123456'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Ben')]);

        $this->assertSame($before, [Customer::count(), Order::count()]);
    }

    public function test_a_customer_saved_with_the_trunk_zero_before_the_fix_is_still_found_and_its_row_is_unchanged(): void
    {
        $old = Customer::create(['store_id' => $this->store->id, 'name' => 'Olivia', 'whatsapp' => '+4407911123456']);
        $other = $this->customer('Ravi', '9833333333');
        $before = [Customer::count(), Order::count()];

        foreach (['+44 7911 123456', '+44 07911 123456', '+447911123456'] as $typed) {
            $this->post(self::A . '/customers', ['name' => 'Again', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->put(self::A . "/customers/{$other->id}", ['name' => 'Ravi', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->post(self::A . '/orders', $this->quickAddPayload('Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Olivia')]);
        }

        $this->assertSame($before, [Customer::count(), Order::count()]);
        $this->assertSame('+4407911123456', $old->fresh()->whatsapp, 'never rewritten by a lookup');
        $this->assertSame('+919833333333', $other->fresh()->whatsapp);

        // saving it from the edit form (which shows +44 / 7911123456) stores the number without the 0
        $this->put(self::A . "/customers/{$old->id}", ['name' => 'Olivia', 'whatsapp' => '+447911123456'])->assertSessionHasNoErrors();
        $this->assertSame('+447911123456', $old->fresh()->whatsapp);
    }

    // ------------------------------------------------------------------ NF-1: real "+" and 10 digits numbers

    public function test_a_singapore_number_and_the_indian_number_with_the_same_digits_are_two_customers(): void
    {
        Customer::create(['store_id' => $this->store->id, 'name' => 'Sam (Singapore)', 'whatsapp' => '+6591234567']);

        $this->post(self::A . '/customers', ['name' => 'Suresh (India)', 'whatsapp' => '65912 34567'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('+916591234567', Customer::where('name', 'Suresh (India)')->value('whatsapp'));

        $this->placeQuickAdd('Sanjay (India)', '+91 47412 34567');
        Customer::create(['store_id' => $this->store->id, 'name' => 'Nora (Norway)', 'whatsapp' => '+4741234567']);
        $this->post(self::A . '/customers', ['name' => 'Dan (Denmark)', 'whatsapp' => '+45 20 12 34 56'])->assertSessionHasNoErrors();
        $this->post(self::A . '/customers', ['name' => 'Dev (India)', 'whatsapp' => '4520123456'])->assertSessionHasNoErrors();

        $this->assertSame(6, Customer::count(), 'Sam, Suresh, Sanjay, Nora, Dan and Dev');
    }

    public function test_the_same_foreign_number_is_still_a_duplicate(): void
    {
        Customer::create(['store_id' => $this->store->id, 'name' => 'Sam', 'whatsapp' => '+6591234567']);

        $this->post(self::A . '/customers', ['name' => 'Sam Again', 'whatsapp' => '+65 9123 4567'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        $this->post(self::A . '/orders', $this->quickAddPayload('Sam Again', '+65 9123 4567'))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo('Sam')]);
        $this->assertSame(1, Customer::count());
    }

    public function test_indian_numbers_saved_without_91_before_cu_h1_are_still_found(): void
    {
        // "+" and the 10 digits of a code without 10-digit mobile numbers: still the Indian customer (CU-H1 unchanged)
        Customer::create(['store_id' => $this->store->id, 'name' => 'Kiran', 'whatsapp' => '+9811111111']);
        Customer::create(['store_id' => $this->store->id, 'name' => 'Lata', 'whatsapp' => '+8612345678']);

        foreach (['98111 11111' => 'Kiran', '+91 86123 45678' => 'Lata'] as $typed => $owner) {
            $this->post(self::A . '/customers', ['name' => 'Again', 'whatsapp' => $typed])
                ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
            $this->post(self::A . '/orders', $this->quickAddPayload('Again', $typed))
                ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo($owner)]);
        }
        $this->assertSame(2, Customer::count());
    }

    // ------------------------------------------------------------------ corrections H1 / M1 (independent review)

    public function test_h1_old_indian_numbers_keep_every_digit_in_the_normaliser_and_are_found_by_the_indian_number(): void
    {
        $h1 = $this->fixture['old_indian_numbers']['h1'];
        $this->assertContains('+9405123456', $h1);
        $this->assertContains('+9000123456', $h1);
        foreach (array_merge($h1, $this->fixture['old_indian_numbers']['m1']) as $stored) {
            $this->assertSame($stored, Customer::normalizeWhatsapp($stored), "{$stored}: unchanged");
            $this->assertTrue(WhatsappNumber::isOldIndianNumber(substr($stored, 1)), $stored);
            $this->assertContains($stored, Customer::whatsappLookupValues('+91' . substr($stored, 1)), "{$stored}: found by its Indian number");
        }
        // the stored value is its own lookup; a number that drops its 0 is a different (foreign) number, not this customer
        $this->assertSame(['+9405123456'], Customer::whatsappLookupValues('+9405123456'));
        $this->assertSame(['+945123456'], Customer::whatsappLookupValues('+945123456'));
        $this->assertSame(['+900123456'], Customer::whatsappLookupValues('+900123456'));
        // FA-L6 unchanged for real foreign numbers typed with their trunk 0 (longer than 10 digits)
        $this->assertSame('+94771234567', Customer::normalizeWhatsapp('+94 077 123 4567'));
        $this->assertSame('+905321234567', Customer::normalizeWhatsapp('+90 0532 123 4567'));
        $this->assertSame(['+94771234567', '+940771234567'], Customer::whatsappLookupValues('+94771234567'));
    }

    public function test_h1_saving_an_old_indian_customer_from_the_edit_form_changes_no_digit(): void
    {
        foreach (['+9405123456', '+9000123456', '+8600123456', '+6300123456', '+9800123456', '+6200123456', '+9500123456', '+9610123456'] as $i => $stored) {
            $old = Customer::create(['store_id' => $this->store->id, 'name' => "Old Indian {$i}", 'whatsapp' => $stored]);
            $indian = '+91' . substr($stored, 1);

            // duplicate detection BEFORE editing: the Indian number finds the old row (customers form, edit of another, quick-add)
            $this->assertDuplicateEverywhere(substr($stored, 1), "Old Indian {$i}");
            $this->assertDuplicateEverywhere($indian, "Old Indian {$i}");

            // the edit form sends the stored value unchanged (data.whatsapp starts as customer.whatsapp) with another change
            $this->put(self::A . "/customers/{$old->id}", ['name' => "Old Indian {$i}", 'whatsapp' => $stored, 'city' => 'Surat'])
                ->assertSessionHasNoErrors()->assertRedirect();
            $fresh = $old->fresh();
            $this->assertSame($stored, $fresh->whatsapp, "{$stored}: no digit changed");
            $this->assertSame('Surat', $fresh->city);

            // ... and saved a second time: still unchanged
            $this->put(self::A . "/customers/{$old->id}", ['name' => "Old Indian {$i}", 'whatsapp' => $stored])->assertSessionHasNoErrors();
            $this->assertSame($stored, $old->fresh()->whatsapp);

            // duplicate detection AFTER editing: still found
            $this->assertDuplicateEverywhere($indian, "Old Indian {$i}");
        }
        $this->assertSame(9, Customer::count(), 'the 8 old customers + Ravi; no duplicate was created');

        // correcting it to +91 from the edit form is still possible (the customer's own row is not a duplicate)
        $old = Customer::where('whatsapp', '+9405123456')->first();
        $this->put(self::A . "/customers/{$old->id}", ['name' => $old->name, 'whatsapp' => '+91 94051 23456'])->assertSessionHasNoErrors();
        $this->assertSame('+919405123456', $old->fresh()->whatsapp);
    }

    public function test_m1_a_foreign_number_needs_the_countrys_mobile_pattern_not_just_its_code(): void
    {
        foreach ($this->fixture['foreign_ten_digit_mobiles']['numbers'] as $mobile) {
            $this->assertTrue(WhatsappNumber::isTenDigitCountryNumber(substr($mobile, 1)), $mobile);
            $this->assertNotContains($mobile, Customer::whatsappLookupValues('+91' . substr($mobile, 1)), "{$mobile}: another customer");
        }
        foreach ($this->fixture['old_indian_numbers']['m1'] as $indian) {
            $this->assertFalse(WhatsappNumber::isTenDigitCountryNumber(substr($indian, 1)), $indian);
        }
        foreach (['6012345678', '6212345678', '6312345678', '6612345678', '8212345678', '8612345678', '8801234567'] as $landlineOnly) {
            $this->assertFalse(WhatsappNumber::isTenDigitCountryNumber($landlineOnly), "+{$landlineOnly}");
        }
        $this->assertFalse(WhatsappNumber::isTenDigitCountryNumber('659123456'), '9 digits');
        $this->assertFalse(WhatsappNumber::isTenDigitCountryNumber('65912345678'), '11 digits');
    }

    public function test_m1_old_indian_rows_of_a_listed_code_are_found_again_and_real_foreign_mobiles_stay_separate(): void
    {
        // +95 12345678 is not a Myanmar mobile (they start 9...): the old Indian 95123 45678 is found by its Indian number
        Customer::create(['store_id' => $this->store->id, 'name' => 'Old 95', 'whatsapp' => '+9512345678']);
        Customer::create(['store_id' => $this->store->id, 'name' => 'Old 65', 'whatsapp' => '+6512345678']);
        $this->assertDuplicateEverywhere('95123 45678', 'Old 95');
        $this->assertDuplicateEverywhere('+91 65123 45678', 'Old 65');

        // real mobiles of the same codes are other customers: both the foreign and the Indian number can be added
        Customer::create(['store_id' => $this->store->id, 'name' => 'Myint (Myanmar)', 'whatsapp' => '+9592123456']);
        Customer::create(['store_id' => $this->store->id, 'name' => 'Sam (Singapore)', 'whatsapp' => '+6581234567']);
        $this->post(self::A . '/customers', ['name' => 'Mohan (India)', 'whatsapp' => '95921 23456'])->assertSessionHasNoErrors();
        $this->placeQuickAdd('Sunil (India)', '+91 65812 34567');
        $this->assertSame('+919592123456', Customer::where('name', 'Mohan (India)')->value('whatsapp'));
        $this->assertSame('+916581234567', Customer::where('name', 'Sunil (India)')->value('whatsapp'));
        $this->assertSame(7, Customer::count(), 'Ravi, Old 95, Old 65, Myint, Sam, Mohan, Sunil');

        // saving the old rows from the edit form keeps them unchanged
        foreach (['Old 95' => '+9512345678', 'Old 65' => '+6512345678'] as $name => $stored) {
            $row = Customer::where('name', $name)->first();
            $this->put(self::A . "/customers/{$row->id}", ['name' => $name, 'whatsapp' => $stored])->assertSessionHasNoErrors();
            $this->assertSame($stored, $row->fresh()->whatsapp);
        }
    }

    /**
     * Customers review F1 (Option A): an old Indian number starting with 91 is stored as "+91" and 8 digits
     * ("+9123456789" = 91234 56789), which today's +91 rule refuses. Editing that customer's other details keeps the
     * number exactly as stored; a changed number is still checked, and the duplicate checks are unchanged.
     */
    public function test_f1_an_old_indian_number_starting_with_91_does_not_block_editing_the_customer(): void
    {
        foreach (['+9123456789', '+9198765432', '+9100012345'] as $i => $stored) {
            $row = Customer::create(['store_id' => $this->store->id, 'name' => "Old 91 {$i}", 'whatsapp' => $stored]);
            $this->assertFalse(WhatsappNumber::isValid($stored), "{$stored}: refused as a new number");
            $indian = '+91' . substr($stored, 1);

            // duplicate detection before editing
            $this->assertDuplicateEverywhere(substr($stored, 1), "Old 91 {$i}");

            // the edit form sends the stored value (phone untouched) - or the same number re-typed with spaces
            foreach ([$stored, '+91 ' . substr($stored, 3, 4) . ' ' . substr($stored, 7)] as $sent) {
                $this->put(self::A . "/customers/{$row->id}", ['name' => "Old 91 {$i}", 'whatsapp' => $sent, 'city' => "City {$i}", 'notes' => 'kept'])
                    ->assertSessionHasNoErrors()->assertRedirect();
                $fresh = $row->fresh();
                $this->assertSame($stored, $fresh->whatsapp, "{$sent}: number not changed or repaired");
                $this->assertSame("City {$i}", $fresh->city);
                $this->assertSame('kept', $fresh->notes);
            }

            // duplicate detection after editing
            $this->assertDuplicateEverywhere($indian, "Old 91 {$i}");
        }

        $row = Customer::where('whatsapp', '+9123456789')->first();

        // a CHANGED number is still checked: an invalid one is refused and nothing is saved
        foreach (['+91 2345 6788', '+91 12345', '12345', 'abc'] as $invalid) {
            $this->put(self::A . "/customers/{$row->id}", ['name' => 'Renamed', 'whatsapp' => $invalid])
                ->assertSessionHasErrors(['whatsapp' => WhatsappNumber::INVALID]);
            $this->assertSame(['Old 91 0', '+9123456789'], [$row->fresh()->name, $row->fresh()->whatsapp], $invalid);
        }
        // ... a number of another customer is still a duplicate
        $this->put(self::A . "/customers/{$row->id}", ['name' => 'Old 91 0', 'whatsapp' => '9833333333'])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        $this->assertSame('+9123456789', $row->fresh()->whatsapp);
        // ... and the full Indian number can be entered (its own old row is not a duplicate)
        $this->put(self::A . "/customers/{$row->id}", ['name' => 'Old 91 0', 'whatsapp' => '+91 91234 56789'])->assertSessionHasNoErrors();
        $this->assertSame('+919123456789', $row->fresh()->whatsapp);

        // the exception is only for the customer's OWN stored number: another customer or a new one can't take it
        $ravi = Customer::where('name', 'Ravi')->first();
        $this->put(self::A . "/customers/{$ravi->id}", ['name' => 'Ravi', 'whatsapp' => '+9198765432'])
            ->assertSessionHasErrors(['whatsapp' => WhatsappNumber::INVALID]);
        $this->post(self::A . '/customers', ['name' => 'New', 'whatsapp' => '+9100012345'])
            ->assertSessionHasErrors(['whatsapp' => WhatsappNumber::INVALID]);
        $this->assertSame('+919833333333', $ravi->fresh()->whatsapp);
        $this->assertSame(4, Customer::count(), 'the 3 old customers + Ravi');

        // an empty stored number is never "unchanged": a value without digits is refused
        $empty = Customer::create(['store_id' => $this->store->id, 'name' => 'No number', 'whatsapp' => '']);
        $this->put(self::A . "/customers/{$empty->id}", ['name' => 'No number', 'whatsapp' => 'none'])
            ->assertSessionHasErrors(['whatsapp' => WhatsappNumber::INVALID]);
        $this->assertSame('', $empty->fresh()->whatsapp);
    }

    /**
     * Migration 000027 compatibility (corrections H1 / M1). The migration is NOT run here (no migration is run or
     * changed): it rewrites a row only when Customer::normalizeWhatsapp() of its number differs from the stored value,
     * so on a database where it has not run yet, the old Indian numbers are left exactly as they are.
     */
    public function test_migration_000027_would_leave_old_indian_numbers_unchanged(): void
    {
        $source = file_get_contents(database_path('migrations/2024_01_01_000027_normalize_customer_whatsapp.php'));
        $this->assertStringContainsString('$normalized = Customer::normalizeWhatsapp($customer->whatsapp);', $source);
        $this->assertMatchesRegularExpression("/if \\(\\\$normalized === '' \\|\\| \\\$normalized === \\\$customer->whatsapp\\) \\{\\s+continue;/", $source);

        foreach (array_merge($this->fixture['old_indian_numbers']['h1'], $this->fixture['old_indian_numbers']['m1'],
            $this->fixture['foreign_ten_digit_mobiles']['numbers']) as $stored) {
            $this->assertSame($stored, Customer::normalizeWhatsapp($stored), "{$stored}: skipped by 000027");
        }
        // what 000027 still corrects there: numbers without a country code, Indian wrong forms, a foreign trunk 0
        foreach (['9405123456' => '+919405123456', '09405123456' => '+919405123456', '+9109405123456' => '+919405123456',
            '+4407911123456' => '+447911123456'] as $stored => $normalized) {
            $this->assertSame($normalized, Customer::normalizeWhatsapp($stored), $stored);
        }
    }

    // ------------------------------------------------------------------ helpers

    /** The number is refused as a duplicate of $owner on the customers form, the edit of another customer and quick-add. */
    private function assertDuplicateEverywhere(string $typed, string $owner): void
    {
        $other = Customer::where('name', 'Ravi')->first() ?? $this->customer('Ravi', '9833333333');
        $before = [Customer::count(), Order::count()];

        $this->post(self::A . '/customers', ['name' => 'Again', 'whatsapp' => $typed])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        $this->put(self::A . "/customers/{$other->id}", ['name' => 'Ravi', 'whatsapp' => $typed])
            ->assertSessionHasErrors(['whatsapp' => self::DUPLICATE]);
        $this->post(self::A . '/orders', $this->quickAddPayload('Again', $typed))
            ->assertSessionHasErrors(['new_customer.whatsapp' => $this->belongsTo($owner)]);

        $this->assertSame($before, [Customer::count(), Order::count()], "{$typed}: nothing saved");
        $this->assertSame('+919833333333', $other->fresh()->whatsapp);
    }

    private function belongsTo(string $name): string
    {
        return WhatsappNumber::alreadyBelongsTo($name);
    }

    private function quickAddPayload(string $name, string $whatsapp): array
    {
        return [
            'customer_id' => null,
            'new_customer' => ['name' => $name, 'whatsapp' => $whatsapp],
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed',
        ];
    }

    private function placeQuickAdd(string $name, string $whatsapp): void
    {
        $this->post(self::A . '/orders', $this->quickAddPayload($name, $whatsapp))->assertSessionHasNoErrors()->assertRedirect();
    }
}
