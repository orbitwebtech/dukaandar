<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders M11 (approved 2026-12-03, Option B): business days and times are the shop's (Asia/Kolkata, UTC+05:30) while the
 * app keeps running in UTC and every stored timestamp stays UTC.
 *  - From 00:00 to 05:30 IST the shop's "today" is already the new day (create-order default, duplicate, reports, dashboard,
 *    birthdays, expenses); sales by hour and "new customers" read the stored UTC timestamps in IST.
 *  - order_date (and the other date-only form fields) reach the browser as the plain stored day ('Y-m-d'), so an edit
 *    sends back exactly that day - also if the PHP default time zone is not UTC.
 *  - Offer schedules are the shop's wall-clock time, stored as typed, and start / end at that IST instant: in the offers
 *    list, the offers preview, the order save and the confirmation of a draft.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class BusinessTimezoneTest extends TestCase
{
    use StockLedgerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        DB::table('products')->update(['stock_qty' => 500]);
        // the fixture customers were created at the real clock - put them well before every day these tests look at
        DB::table('customers')->update(['created_at' => '2026-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    /** Travel to an instant given in UTC. */
    private function atUtc(string $utc): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function rawOrderDate(Order $order): string
    {
        return substr((string) DB::table('orders')->where('id', $order->id)->value('order_date'), 0, 10);
    }

    private function orderOffer(array $over = []): Offer
    {
        $before = (int) Offer::max('id');
        $this->post("{$this->s()}/offers", $over + [
            'name' => 'Midnight Sale', 'description' => null, 'type' => 'percent_off', 'applies_to' => 'order', 'discount_value' => 10,
            'active' => true, 'priority' => 0, 'starts_at' => '2026-12-05T00:00', 'ends_at' => '2026-12-05T23:59',
        ])->assertSessionHasNoErrors()->assertRedirect("{$this->s()}/offers");

        return Offer::where('id', '>', $before)->sole();
    }

    private function offerStatusInList(string $name): string
    {
        $rows = collect($this->props($this->get("{$this->s()}/offers")->assertOk())['offers']['data'])->keyBy('name');

        return $rows[$name]['status'];
    }

    private function previewOrderOffer(array $items, string $status = 'confirmed'): ?array
    {
        return $this->postJson("{$this->s()}/orders/offers-preview", ['items' => $items, 'status' => $status])->assertOk()->json('order_offer');
    }

    /** A new order through the form, with the fingerprint its offers preview gives now. */
    private function orderWithOffers(array $items, array $over = []): Order
    {
        $fingerprint = $this->postJson("{$this->s()}/orders/offers-preview", ['items' => $items, 'status' => $over['status'] ?? 'confirmed'])
            ->assertOk()->json('fingerprint');

        return $this->createOrder($items, $over + ['status' => 'confirmed', 'payment_status' => 'pending', 'offers_fingerprint' => $fingerprint]);
    }

    // ------------------------------------------------------------------ 1-2. the 00:00-05:30 IST boundary, create-order default

    public function test_the_business_day_turns_at_midnight_ist_not_at_midnight_utc(): void
    {
        $this->atUtc('2026-12-02 18:29:59');                                  // 23:59:59 IST on 2 Dec
        $this->assertSame('2026-12-02', $this->props($this->get("{$this->s()}/orders/create")->assertOk())['today']);

        $this->atUtc('2026-12-02 18:30:00');                                  // 00:00:00 IST on 3 Dec (still 2 Dec in UTC)
        $this->assertSame('2026-12-03', $this->props($this->get("{$this->s()}/orders/create")->assertOk())['today']);

        $this->atUtc('2026-12-02 23:59:59');                                  // 05:29:59 IST on 3 Dec
        $this->assertSame('2026-12-03', $this->props($this->get("{$this->s()}/orders/create")->assertOk())['today']);

        $this->atUtc('2026-12-03 05:00:00');                                  // 10:30 IST, the same day in both zones
        $this->assertSame('2026-12-03', $this->props($this->get("{$this->s()}/orders/create")->assertOk())['today']);
    }

    // ------------------------------------------------------------------ 3. duplicate

    public function test_a_duplicated_order_is_dated_the_shops_day(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['order_date' => '2026-11-20']);

        $this->atUtc('2026-12-02 20:00:00');                                  // 01:30 IST on 3 Dec
        $before = (int) Order::max('id');
        $this->post("{$this->s()}/orders/{$order->id}/duplicate")->assertRedirect();
        $copy = Order::where('id', '>', $before)->sole();

        $this->assertSame('2026-12-03', $this->rawOrderDate($copy));
        $this->assertSame('2026-11-20', $this->rawOrderDate($order), 'the original keeps its date');
    }

    // ------------------------------------------------------------------ 4. editing keeps the saved date

    public function test_editing_an_order_three_times_keeps_its_saved_date(): void
    {
        $this->atUtc('2026-12-02 20:00:00');
        $order = $this->createOrder([$this->line($this->shirt, 2)], ['order_date' => '2026-12-01']);
        $rawBefore = DB::table('orders')->where('id', $order->id)->value('order_date');

        foreach ([1, 2, 3] as $round) {
            $page = $this->props($this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk());
            $this->assertSame('2026-12-01', $page['order']['order_date'], "edit page, round {$round}: the plain stored day");
            $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload([$this->line($this->shirt, 2)], [
                'order_date' => $page['order']['order_date'], 'order_version' => $page['orderVersion'],
            ]))->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($rawBefore, DB::table('orders')->where('id', $order->id)->value('order_date'), "stored date unchanged, round {$round}");
        }

        // the order page and the list send the same plain day
        $this->assertSame('2026-12-01', $this->props($this->get("{$this->s()}/orders/{$order->id}")->assertOk())['order']['order_date']);
        $list = collect($this->props($this->get("{$this->s()}/orders")->assertOk())['orders']['data'])->keyBy('id');
        $this->assertSame('2026-12-01', $list[$order->id]['order_date']);
    }

    public function test_the_edit_page_sends_the_stored_day_whatever_the_php_time_zone(): void
    {
        $order = $this->createOrder([$this->line($this->shirt, 1)], ['order_date' => '2026-12-01']);
        $customer = $this->customer;
        $customer->update(['birthdate' => '1990-12-03', 'anniversary' => '2015-06-01']);

        // the trap M11 closes: a date column read as 00:00 in a zone ahead of UTC used to be sent as the previous day's UTC time
        date_default_timezone_set('Asia/Kolkata');
        $this->assertSame('2026-12-01', $this->props($this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk())['order']['order_date']);
        $edit = $this->props($this->get("{$this->s()}/customers/{$customer->id}/edit")->assertOk())['customer'];
        $this->assertSame(['1990-12-03', '2015-06-01'], [$edit['birthdate'], $edit['anniversary']]);
    }

    // ------------------------------------------------------------------ 5. reports: Today, This Week, This Month

    public function test_report_periods_are_the_shops_days_weeks_and_months(): void
    {
        $this->createOrder([$this->line($this->shirt, 1)], ['order_date' => '2026-12-31']);                     // 99.50
        $this->createOrder([$this->line($this->shirt, 2)], ['order_date' => '2027-01-01']);                     // 199.00

        $this->atUtc('2026-12-31 20:00:00');                                  // 01:30 IST on Friday 1 Jan 2027
        $sales = fn (string $period) => $this->props($this->get("{$this->s()}/reports/sales?period={$period}")->assertOk());

        $today = $sales('today');
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-01-01'], $today['dateRange']);
        $this->assertSame([1, 199], [$today['stats']['totalOrders'], (int) $today['stats']['totalRevenue']]);

        $week = $sales('this_week');                                          // Monday 28 Dec - Sunday 3 Jan
        $this->assertSame(['from' => '2026-12-28', 'to' => '2027-01-03'], $week['dateRange']);
        $this->assertSame(2, $week['stats']['totalOrders']);

        $month = $sales('this_month');
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-01-31'], $month['dateRange']);
        $this->assertSame([1, 199], [$month['stats']['totalOrders'], (int) $month['stats']['totalRevenue']]);

        // a custom range is the shop's days too
        $custom = $this->props($this->get("{$this->s()}/reports/sales?period=custom&from=2026-12-31&to=2026-12-31")->assertOk());
        $this->assertSame([1, 99], [$custom['stats']['totalOrders'], (int) $custom['stats']['totalRevenue']]);

        // later the same day (10:30 IST) the answers are the same
        $this->atUtc('2027-01-01 05:00:00');
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-01-01'], $sales('today')['dateRange']);
    }

    // ------------------------------------------------------------------ 6. sales by hour

    public function test_sales_by_hour_are_the_hours_of_the_shops_day(): void
    {
        $this->atUtc('2026-12-02 13:45:00');                                  // 19:15 IST
        $this->createOrder([$this->line($this->shirt, 1)], ['order_date' => '2026-12-02']);
        $this->atUtc('2026-12-02 18:40:00');                                  // 00:10 IST on 3 Dec
        $this->createOrder([$this->line($this->shirt, 2)], ['order_date' => '2026-12-03']);
        $this->atUtc('2026-12-02 19:20:00');                                  // 00:50 IST on 3 Dec
        $this->createOrder([$this->line($this->cap, 1)], ['order_date' => '2026-12-03']);

        $props = $this->props($this->get("{$this->s()}/reports/sales?period=custom&from=2026-12-01&to=2026-12-05")->assertOk());
        $hours = collect($props['hourOfDay'])->map(fn ($h) => [(int) $h['hour'], (int) $h['count'], round((float) $h['total'], 2)])->all();

        $this->assertSame([[0, 2, 298.5], [19, 1, 99.5]], $hours, 'hour 0: 2 orders (00:10 and 00:50 IST); hour 19: 1 order');
    }

    // ------------------------------------------------------------------ 7. new customers

    public function test_new_customers_are_counted_on_the_shops_day(): void
    {
        $this->atUtc('2026-12-02 18:29:59');                                  // 23:59:59 IST on 2 Dec
        Customer::create(['store_id' => $this->store->id, 'name' => 'Late Night', 'whatsapp' => '919999999993']);
        $this->atUtc('2026-12-02 18:30:00');                                  // 00:00:00 IST on 3 Dec
        Customer::create(['store_id' => $this->store->id, 'name' => 'Midnight', 'whatsapp' => '919999999994']);

        $this->atUtc('2026-12-03 06:00:00');
        $count = fn (string $day) => $this->props($this->get("{$this->s()}/reports/sales?period=custom&from={$day}&to={$day}")
            ->assertOk())['stats']['newCustomers'];

        $this->assertSame(1, $count('2026-12-02'), 'only the 23:59:59 IST customer');
        $this->assertSame(1, $count('2026-12-03'), 'only the 00:00 IST customer');
        $this->assertSame(1, $this->props($this->get("{$this->s()}/reports/sales?period=today")->assertOk())['stats']['newCustomers']);
    }

    // ------------------------------------------------------------------ 8. dashboard: this month, birthdays and anniversaries

    public function test_the_dashboard_month_is_the_shops_month(): void
    {
        $this->createOrder([$this->line($this->shirt, 1)], ['order_date' => '2026-11-30']);                     // 99.50
        $this->createOrder([$this->line($this->shirt, 2)], ['order_date' => '2026-12-01']);                     // 199.00

        $this->atUtc('2026-11-30 19:00:00');                                  // 00:30 IST on 1 Dec
        $stats = $this->props($this->get("{$this->s()}/dashboard")->assertOk())['stats'];
        $this->assertSame([1, 199], [$stats['totalOrders'], (int) $stats['totalRevenue']], "December's order only");
    }

    public function test_birthdays_and_anniversaries_count_from_the_shops_day(): void
    {
        $this->customer->update(['birthdate' => '1990-12-03']);
        $this->customer2->update(['anniversary' => '2015-12-02']);

        $this->atUtc('2026-12-02 20:00:00');                                  // 01:30 IST on 3 Dec
        $events = collect($this->props($this->get("{$this->s()}/dashboard")->assertOk())['upcomingCelebrations'])
            ->map(fn ($e) => [$e['name'], $e['type'], $e['date'], $e['days_until']])->all();

        // the birthday is today; yesterday's anniversary is next year's, outside the 30-day window
        $this->assertSame([['Asha', 'birthday', '2026-12-03', 0]], $events);

        $this->atUtc('2026-12-02 18:00:00');                                  // 23:30 IST on 2 Dec
        $events = collect($this->props($this->get("{$this->s()}/dashboard")->assertOk())['upcomingCelebrations'])
            ->map(fn ($e) => [$e['name'], $e['type'], $e['date'], $e['days_until']])->all();
        $this->assertSame([['Ravi', 'anniversary', '2026-12-02', 0], ['Asha', 'birthday', '2026-12-03', 1]], $events);
    }

    // ------------------------------------------------------------------ 9-10. offer schedules

    public function test_an_offer_starts_and_ends_at_the_ist_times_typed_and_is_stored_as_typed(): void
    {
        $offer = $this->orderOffer();
        $this->assertSame(['2026-12-05 00:00:00', '2026-12-05 23:59:00'],
            [DB::table('offers')->where('id', $offer->id)->value('starts_at'), DB::table('offers')->where('id', $offer->id)->value('ends_at')],
            'stored exactly as typed');

        $expect = [
            '2026-12-04 18:29:59' => 'scheduled',   // 23:59:59 IST on 4 Dec
            '2026-12-04 18:30:00' => 'active',      // 00:00 IST on 5 Dec (still 4 Dec in UTC)
            '2026-12-05 18:28:59' => 'active',      // 23:58:59 IST
            '2026-12-05 18:29:00' => 'expired',     // 23:59 IST: the end
        ];
        foreach ($expect as $utc => $status) {
            $this->atUtc($utc);
            $this->assertSame($status, $this->offerStatusInList('Midnight Sale'), "offers list at {$utc} UTC");
            $this->assertSame($status, Offer::find($offer->id)->statusAt(now()), "statusAt at {$utc} UTC");
            // the order form checks offers while one has not ended (OrderController::storeMayHaveRunningOffers, an SQL test of ends_at)
            $this->assertSame($status !== 'expired', $this->props($this->get("{$this->s()}/orders/create")->assertOk())['offersActive'],
                "create-order page offersActive at {$utc} UTC");
        }

        // the edit form shows back the times typed
        $form = $this->props($this->get("{$this->s()}/offers/{$offer->id}/edit")->assertOk())['offer'];
        $this->assertSame(['2026-12-05T00:00', '2026-12-05T23:59'], [$form['starts_at'], $form['ends_at']]);
    }

    public function test_the_offers_preview_and_the_order_save_follow_the_ist_schedule(): void
    {
        $offer = $this->orderOffer();
        $items = [$this->line($this->shirt, 2)];                              // 199.00

        $this->atUtc('2026-12-04 18:29:59');                                  // 23:59:59 IST on 4 Dec: not started
        $this->assertNull($this->previewOrderOffer($items));
        $early = $this->orderWithOffers($items);
        $this->assertSame('0.00', (string) $early->offer_discount_amount);

        $this->atUtc('2026-12-04 18:30:00');                                  // 00:00 IST on 5 Dec: running
        $this->assertSame($offer->id, $this->previewOrderOffer($items)['offer_id']);
        $saved = $this->orderWithOffers($items);
        $this->assertSame('19.90', (string) $saved->offer_discount_amount);
        $this->assertSame([$offer->id], DB::table('order_offers')->where('order_id', $saved->id)->pluck('offer_id')->map(fn ($id) => (int) $id)->all());

        $this->atUtc('2026-12-05 18:29:00');                                  // 23:59 IST: ended
        $this->assertNull($this->previewOrderOffer($items));
    }

    public function test_confirming_a_draft_checks_its_offers_on_the_ist_clock(): void
    {
        $this->orderOffer();
        $this->atUtc('2026-12-05 18:00:00');                                  // 23:30 IST on 5 Dec: running
        $draft = $this->orderWithOffers([$this->line($this->shirt, 2)], ['status' => 'draft']);
        $this->assertSame([1, 'draft'], [(int) $draft->offers_provisional, $draft->status]);

        $this->atUtc('2026-12-05 18:29:00');                                  // 23:59 IST: the offer ended
        $this->patch("{$this->s()}/orders/{$draft->id}/quick", ['status' => 'confirmed', 'payment_status' => 'pending', 'payment_method' => 'cash'])
            ->assertSessionHas('error');
        $this->assertSame('draft', $draft->fresh()->status, 'refused (U1): its offer ended at 23:59 IST');

        $this->atUtc('2026-12-05 18:28:30');                                  // 23:58:30 IST: still running
        $this->patch("{$this->s()}/orders/{$draft->id}/quick", ['status' => 'confirmed', 'payment_status' => 'pending', 'payment_method' => 'cash'])
            ->assertSessionMissing('error');
        $this->assertSame(['confirmed', 0], [$draft->fresh()->status, (int) $draft->fresh()->offers_provisional]);
    }

    // ------------------------------------------------------------------ 11. customer, expense and admin date forms

    public function test_the_expense_form_and_this_months_expenses_use_the_shops_day(): void
    {
        $org = $this->owner->organization;
        $make = fn (string $day, float $amount) => Expense::create(['organization_id' => $org->id, 'recorded_by' => $this->owner->id,
            'category' => 'Rent', 'amount' => $amount, 'expense_date' => $day]);
        $old = $make('2026-11-30', 100);
        $make('2026-12-01', 250);

        $this->atUtc('2026-11-30 19:00:00');                                  // 00:30 IST on 1 Dec
        $this->assertSame('2026-12-01', $this->props($this->get('/org/expenses/create')->assertOk())['today']);
        $edit = $this->props($this->get("/org/expenses/{$old->id}/edit")->assertOk());
        $this->assertSame(['2026-11-30', '2026-12-01'], [$edit['expense']['expense_date'], $edit['today']]);
        $this->assertEquals(250.0, $this->props($this->get('/org/expenses')->assertOk())['summary']['this_month_total'], "December's expense only");
    }

    public function test_the_admin_organization_form_gets_plain_days(): void
    {
        $org = $this->owner->organization;
        $org->update(['trial_ends_at' => '2026-12-20', 'subscription_ends_at' => '2027-01-31']);
        $admin = User::create(['system_role' => 'super_admin', 'name' => 'Platform Admin', 'email' => 'm11-admin@test.local',
            'password' => 'password', 'email_verified_at' => now()]);

        date_default_timezone_set('Asia/Kolkata');
        $form = $this->props($this->actingAs($admin)->get("/admin/organizations/{$org->id}/edit")->assertOk())['organization'];
        $this->assertSame(['2026-12-20', '2027-01-31'], [$form['trial_ends_at'], $form['subscription_ends_at']]);
    }

    // ------------------------------------------------------------------ 12. orders without offers are unchanged

    public function test_an_order_without_offers_saves_and_reads_back_unchanged(): void
    {
        $this->atUtc('2026-12-02 20:00:00');
        $order = $this->createOrder([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], ['order_date' => '2026-12-02']);
        $keep = ['order_date', 'subtotal', 'discount_amount', 'tax_total', 'total', 'offer_discount_amount', 'status', 'customer_id', 'created_at'];
        $before = (array) DB::table('orders')->where('id', $order->id)->first($keep);
        $lines = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get(['product_id', 'variant_id', 'qty', 'unit_price', 'line_total'])
            ->map(fn ($r) => (array) $r)->all();

        $page = $this->props($this->get("{$this->s()}/orders/{$order->id}/edit")->assertOk());
        $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload([$this->line($this->shirt, 2), $this->line($this->saree, 1, $this->red)], [
            'order_date' => $page['order']['order_date'], 'order_version' => $page['orderVersion'],
        ]))->assertSessionHasNoErrors();

        $this->assertSame($before, (array) DB::table('orders')->where('id', $order->id)->first($keep));
        $this->assertSame($lines, DB::table('order_items')->where('order_id', $order->id)->orderBy('id')
            ->get(['product_id', 'variant_id', 'qty', 'unit_price', 'line_total'])->map(fn ($r) => (array) $r)->all());
    }
}
