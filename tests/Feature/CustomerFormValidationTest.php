<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers Phase A - the customers form's rules, the same on add and edit (CustomerController::customerRules()):
 *  - FA-L2: size preferences are a list of S, M, L, XL, XXL, Custom - each once, at most 6 - (an object or any array used
 *    to be accepted, and an object stored crashed the edit form - see tests/js/customerForm.test.mjs);
 *  - FA-L3: birthdate / anniversary are a real 'Y-m-d' day from 1900-01-01 to the shop's today, in the business time zone
 *    (IST) - "20261-12-08" used to be saved as 2001-12-08, and any year was accepted;
 *  - CU-L4: notes up to 5,000 characters (unlimited before: a database error on MySQL past 64 KB).
 * A refused save writes nothing. The form page gets the shop's today for its date pickers.
 */
class CustomerFormValidationTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha', '9876543210', ['size_pref' => ['M']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ FA-L2: size preferences

    public function test_valid_size_lists_are_saved(): void
    {
        foreach ([[], ['M'], ['S', 'XL'], ['S', 'M', 'L', 'XL', 'XXL', 'Custom']] as $i => $sizes) {
            $this->post(self::A . '/customers', $this->form("Sizes {$i}", "98000000{$i}0", ['size_pref' => $sizes]))->assertSessionHasNoErrors();
            $this->assertSame($sizes, Customer::where('name', "Sizes {$i}")->firstOrFail()->size_pref);

            $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['size_pref' => $sizes]))->assertSessionHasNoErrors();
            $this->assertSame($sizes, $this->asha->fresh()->size_pref);
        }

        $this->post(self::A . '/customers', $this->form('No Sizes', '9800000099'))->assertSessionHasNoErrors();
        $this->assertNull(Customer::where('name', 'No Sizes')->value('size_pref'));
    }

    public function test_invalid_size_preferences_are_refused_on_add_and_edit(): void
    {
        $before = Customer::count();
        foreach ([
            'an object' => ['a' => 'b'],
            'an object of sizes' => ['kurti' => 'M'],
            'a list with a gap' => [0 => 'M', 2 => 'L'],
            'an unknown size' => ['M', 'XS'],
            'a lower-case size' => ['m'],
            'a duplicate' => ['M', 'M'],
            'a nested list' => ['M', ['L']],
            'a nested object' => [['s' => 'S']],
            'a number' => [1],
            'seven entries' => ['S', 'M', 'L', 'XL', 'XXL', 'Custom', 'M'],
            'a 100-character value' => [str_repeat('X', 100)],
            'text' => 'M',
        ] as $case => $sizes) {
            $this->assertSizeError($this->post(self::A . '/customers', $this->form('Bad Sizes', '9800000001', ['size_pref' => $sizes])), $case);
            $this->assertSizeError($this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['size_pref' => $sizes])), "edit: {$case}");
        }

        $this->assertSame($before, Customer::count(), 'nothing added');
        $this->assertSame(['M'], $this->asha->fresh()->size_pref, 'nothing changed');
    }

    public function test_the_edit_page_opens_for_a_customer_whose_sizes_were_stored_as_an_object(): void
    {
        Customer::whereKey($this->asha->id)->update(['size_pref' => json_encode(['kurti' => 'M'])]);

        $props = $this->props($this->get(self::A . "/customers/{$this->asha->id}/edit")->assertOk());
        $this->assertSame(['kurti' => 'M'], $props['customer']['size_pref'], 'sent as stored - the form reads only known sizes');
    }

    // ------------------------------------------------------------------ FA-L3: dates

    public function test_dates_from_1900_to_the_shops_today_are_saved(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00', 'Asia/Kolkata'));

        foreach (['1900-01-01', '1990-05-04', '2026-12-07', '2026-12-08'] as $i => $day) {
            $this->post(self::A . '/customers', $this->form("Dates {$i}", "98100000{$i}0", ['birthdate' => $day, 'anniversary' => $day]))
                ->assertSessionHasNoErrors();
            $customer = Customer::where('name', "Dates {$i}")->firstOrFail();
            $this->assertSame([$day, $day], [$customer->birthdate->toDateString(), $customer->anniversary->toDateString()]);
        }

        $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['birthdate' => '1985-02-28', 'anniversary' => null]))
            ->assertSessionHasNoErrors();
        $this->assertSame('1985-02-28', $this->asha->fresh()->birthdate->toDateString());
        $this->assertNull($this->asha->fresh()->anniversary);
    }

    public function test_badly_formed_early_and_future_dates_are_refused_on_add_and_edit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00', 'Asia/Kolkata'));
        $before = Customer::count();

        foreach ([
            '20261-12-08' => 'Enter the %s as a valid date.',   // a five-digit year (was saved as 2001-12-08)
            '2026-2-3' => 'Enter the %s as a valid date.',
            '08-12-2026' => 'Enter the %s as a valid date.',
            '2026-02-30' => 'Enter the %s as a valid date.',
            '2026-12-08 10:00:00' => 'Enter the %s as a valid date.',
            'yesterday' => 'Enter the %s as a valid date.',
            '1899-12-31' => "The %s can't be before 1 January 1900.",
            '1000-01-01' => "The %s can't be before 1 January 1900.",
            '2026-12-09' => "The %s can't be in the future.",
            '2099-01-01' => "The %s can't be in the future.",
        ] as $day => $message) {
            foreach (['birthdate', 'anniversary'] as $field) {
                $this->post(self::A . '/customers', $this->form('Bad Date', '9810000001', [$field => $day]))
                    ->assertSessionHasErrors([$field => sprintf($message, $field)]);
                $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', [$field => $day]))
                    ->assertSessionHasErrors([$field => sprintf($message, $field)]);
            }
        }

        $this->assertSame($before, Customer::count());
        $this->assertNull($this->asha->fresh()->birthdate);
    }

    public function test_today_is_the_shops_day_around_midnight_ist(): void
    {
        // 01:00 IST on 8 Dec is still 7 Dec in UTC (the app's zone): the shop's today, 8 Dec, is accepted ...
        Carbon::setTestNow(Carbon::parse('2026-12-08 01:00', 'Asia/Kolkata'));
        $this->assertSame('2026-12-07', now()->toDateString(), 'UTC is still the day before');
        $this->post(self::A . '/customers', $this->form('Born Today', '9820000001', ['birthdate' => '2026-12-08']))->assertSessionHasNoErrors();
        $this->assertSame('2026-12-08', Customer::where('name', 'Born Today')->firstOrFail()->birthdate->toDateString());
        // ... and 9 Dec is the future
        $this->post(self::A . '/customers', $this->form('Born Tomorrow', '9820000002', ['birthdate' => '2026-12-09']))
            ->assertSessionHasErrors(['birthdate' => "The birthdate can't be in the future."]);

        // 23:30 IST on 8 Dec is 18:00 UTC: 8 Dec is today, 9 Dec is still the future
        Carbon::setTestNow(Carbon::parse('2026-12-08 23:30', 'Asia/Kolkata'));
        $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['anniversary' => '2026-12-08']))->assertSessionHasNoErrors();
        $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['anniversary' => '2026-12-09']))
            ->assertSessionHasErrors(['anniversary' => "The anniversary can't be in the future."]);

        // the form's date pickers get the same day
        Carbon::setTestNow(Carbon::parse('2026-12-08 01:00', 'Asia/Kolkata'));
        $this->assertSame('2026-12-08', $this->props($this->get(self::A . '/customers/create')->assertOk())['today']);
        $this->assertSame('2026-12-08', $this->props($this->get(self::A . "/customers/{$this->asha->id}/edit")->assertOk())['today']);
    }

    // ------------------------------------------------------------------ CU-L4: notes

    public function test_notes_up_to_5000_characters_are_saved_and_longer_notes_are_refused(): void
    {
        $note = str_repeat('a', 4999) . 'न'; // 5,000 characters (one of them multi-byte)
        $this->post(self::A . '/customers', $this->form('Long Note', '9830000001', ['notes' => $note]))->assertSessionHasNoErrors();
        $this->assertSame($note, Customer::where('name', 'Long Note')->value('notes'));

        $tooLong = $note . 'b';
        $before = Customer::count();
        $this->post(self::A . '/customers', $this->form('Too Long', '9830000002', ['notes' => $tooLong]))
            ->assertSessionHasErrors(['notes' => 'Notes can be at most 5,000 characters.']);
        $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['notes' => $tooLong]))
            ->assertSessionHasErrors(['notes' => 'Notes can be at most 5,000 characters.']);
        $this->assertSame($before, Customer::count());
        $this->assertNull($this->asha->fresh()->notes);

        $this->put(self::A . "/customers/{$this->asha->id}", $this->form('Asha', '9876543210', ['notes' => $note]))->assertSessionHasNoErrors();
        $this->assertSame($note, $this->asha->fresh()->notes);
    }

    // ------------------------------------------------------------------ unchanged rules

    public function test_the_other_fields_keep_their_rules(): void
    {
        $this->post(self::A . '/customers', ['whatsapp' => '9840000001'])->assertSessionHasErrors('name');
        $this->post(self::A . '/customers', ['name' => 'No Number'])->assertSessionHasErrors('whatsapp');
        $this->post(self::A . '/customers', $this->form(str_repeat('N', 256), '9840000002'))->assertSessionHasErrors('name');
        $this->post(self::A . '/customers', $this->form('Long City', '9840000003', ['city' => str_repeat('c', 256)]))->assertSessionHasErrors('city');
        $this->post(self::A . '/customers', $this->form('Long Address', '9840000004', ['address' => str_repeat('a', 1001)]))->assertSessionHasErrors('address');

        $this->post(self::A . '/customers', $this->form('Full', '9840000005', [
            'city' => 'Surat', 'address' => '12 Ring Road', 'birthdate' => '1990-05-04', 'anniversary' => '2015-11-02',
            'size_pref' => ['M', 'L'], 'notes' => 'Prefers cotton',
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $full = Customer::where('name', 'Full')->firstOrFail();
        $this->assertSame(['+919840000005', 'Surat', '12 Ring Road', ['M', 'L'], 'Prefers cotton'],
            [$full->whatsapp, $full->city, $full->address, $full->size_pref, $full->notes]);
    }

    // ------------------------------------------------------------------ helpers

    private function form(string $name, string $number, array $extra = []): array
    {
        return ['name' => $name, 'whatsapp' => $number] + $extra;
    }

    private function assertSizeError($response, string $case): void
    {
        $bag = $response->getSession()->get('errors'); // a ViewErrorBag, or its array form
        $errors = $bag instanceof \Illuminate\Support\ViewErrorBag ? $bag->getBag('default')->toArray() : ($bag['default']['messages'] ?? []);
        $sizeErrors = array_filter($errors, fn ($key) => $key === 'size_pref' || str_starts_with($key, 'size_pref.'), ARRAY_FILTER_USE_KEY);
        $this->assertNotEmpty($sizeErrors, "{$case}: refused with a size error");
        foreach ($sizeErrors as $messages) {
            $this->assertContains($messages[0], ['Choose sizes from the list.', 'Choose sizes from the list, each once.'], $case);
        }
        $response->assertRedirect();
    }
}
