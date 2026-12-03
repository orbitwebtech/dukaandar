<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * Orders audit M6 (user decisions 2026-11-30, Option B - no schema change): CONFIRMED orders reserve their units.
 *  - Reserved = the quantities on this store's other, non-deleted Confirmed orders (variants and simple products; repeated
 *    lines summed). Available = stock on hand - reserved. Drafts, cancelled, delivered and deleted orders reserve nothing.
 *  - Creating an order (draft, confirmed or delivered - a walk-in sale) and changing an order to Confirmed or Delivered
 *    (or a cancelled one back to Draft) must fit what is available. Delivering a confirmed order uses its own
 *    reservation (stock on hand). Undoing a delivery reserves the units again; cancelling releases them.
 *  - An edit is never refused for quantities it does not add (an over-promised order stays editable); quantities it adds
 *    must fit what is available - the order's own reservation is never counted against it.
 *  - The reservations are read after the stock rows are locked, so two orders can't reserve the same units.
 * Runs on the isolated in-memory SQLite schema (BuildsIsolatedSqliteSchema refuses any other database).
 */
class OrderStockReservationTest extends TestCase
{
    use StockLedgerFixtures;

    private const PRODUCTS_LOCK = '/^select \* from "products" where "store_id" = \? and "id" in /';
    private const VARIANTS_LOCK = '/^select \* from "product_variants" where "store_id" = \? and "id" in /';
    private const RESERVATIONS = '/from "order_items" inner join "orders" on .*"orders"\."status" = \?/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
    }

    // ------------------------------------------------------------------ helpers

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function make(array $lines, string $status, array $over = []): TestResponse
    {
        return $this->post("{$this->s()}/orders", $this->orderPayload($lines, $over + ['status' => $status, 'payment_status' => 'pending']));
    }

    private function confirmed(int $capQty, array $over = []): Order
    {
        return $this->createOrder([$this->line($this->cap, $capQty)], $over + ['status' => 'confirmed', 'payment_status' => 'pending']);
    }

    private function quickTo(Order $order, string $to): TestResponse
    {
        $o = $order->fresh();
        return $this->patch("{$this->s()}/orders/{$order->id}/quick", ['status' => $to, 'payment_status' => $o->payment_status, 'payment_method' => $o->payment_method]);
    }

    /** The Edit form saved with these lines (cap only) and overrides. */
    private function edit(Order $order, int $capQty, array $over = []): TestResponse
    {
        $o = $order->fresh();
        return $this->put("{$this->s()}/orders/{$order->id}", $this->orderPayload([$this->line($this->cap, $capQty)],
            $over + ['status' => $o->status, 'payment_status' => $o->payment_status, 'notes' => $o->notes]));
    }

    private function capStock(): int
    {
        return (int) $this->cap->fresh()->stock_qty;
    }

    private function snapshot(): array
    {
        $out = [];
        foreach (['orders', 'order_items', 'products', 'product_variants', 'stock_movements', 'customers', 'coupon_issuances'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        return $out;
    }

    private function assertRefused(callable $send, array $fieldErrors, ?string $banner, string $label): void
    {
        $before = $this->snapshot();
        $response = $send()->assertRedirect();
        if ($fieldErrors) {
            $response->assertSessionHasErrors($fieldErrors);
        }
        if ($banner !== null) {
            $this->assertSame($banner, session('error'), "{$label}: the banner");
        }
        $this->assertSame($before, $this->snapshot(), "{$label}: nothing written");
    }

    private static function reservedMessage(string $name, int $available, int $reserved, int $stock): string
    {
        return $available > 0
            ? "Only {$available} available for {$name}: {$reserved} of the {$stock} in stock are reserved for confirmed orders."
            : "None available for {$name}: all {$stock} in stock are reserved for confirmed orders.";
    }

    /** A confirmed order of another customer written straight to the tables, as if another request had just committed it. */
    private function commitOtherConfirmedOrder(int $capQty): void
    {
        $id = DB::table('orders')->insertGetId(['store_id' => $this->store->id, 'order_number' => 'ORD-9999', 'customer_id' => $this->customer2->id,
            'order_date' => now()->toDateString(), 'subtotal' => 0, 'total' => 0, 'status' => 'confirmed', 'payment_status' => 'pending',
            'payment_method' => 'cash', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert(['order_id' => $id, 'store_id' => $this->store->id, 'product_id' => $this->cap->id, 'qty' => $capQty,
            'unit_price' => 99.5, 'line_total' => 99.5 * $capQty, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function firstIndex(array $statements, string $pattern): int
    {
        foreach ($statements as $i => $sql) {
            if (preg_match($pattern, $sql)) return $i;
        }
        return -1;
    }

    // ------------------------------------------------------------------ confirmed orders reserve

    public function test_a_confirmed_order_reserves_its_units_and_nothing_moves_until_delivery(): void
    {
        $this->confirmed(7);
        $this->assertSame(10, $this->capStock(), 'reserving takes nothing out of stock');

        $this->assertRefused(fn () => $this->make([$this->line($this->cap, 4)], 'confirmed'),
            ['items.0.qty' => self::reservedMessage('Cap', 3, 7, 10)], self::reservedMessage('Cap', 3, 7, 10), 'a second confirmed order');
        $this->make([$this->line($this->cap, 3)], 'confirmed')->assertSessionHasNoErrors();
        $this->assertRefused(fn () => $this->make([$this->line($this->cap, 1)], 'confirmed'),
            ['items.0.qty' => self::reservedMessage('Cap', 0, 10, 10)], null, 'all 10 reserved');
        $this->assertSame(10, $this->capStock());
    }

    public function test_variants_and_repeated_lines_of_the_same_item_are_counted(): void
    {
        // red has 20: one confirmed order holds 6 + 5 on two lines, and a green line that does not affect red
        $this->createOrder([$this->line($this->saree, 6, $this->red), $this->line($this->saree, 5, $this->red), $this->line($this->saree, 3, $this->green)],
            ['status' => 'confirmed', 'payment_status' => 'pending']);
        $red = 'Silk Saree (Color: Red, Size: M)';

        // 9 red available: two lines of 5 + 5 are summed and refused on both lines
        $this->assertRefused(fn () => $this->make([$this->line($this->saree, 5, $this->red), $this->line($this->saree, 5, $this->red)], 'confirmed'),
            ['items.0.qty' => self::reservedMessage($red, 9, 11, 20), 'items.1.qty' => self::reservedMessage($red, 9, 11, 20)], null, 'red 5 + 5');
        $this->make([$this->line($this->saree, 5, $this->red), $this->line($this->saree, 4, $this->red), $this->line($this->saree, 17, $this->green)], 'confirmed')
            ->assertSessionHasNoErrors();
        $this->assertSame([20, 20], [(int) $this->red->fresh()->stock_qty, (int) $this->green->fresh()->stock_qty]);
    }

    public function test_drafts_reserve_nothing_but_are_checked_against_what_is_available(): void
    {
        $this->createOrder([$this->line($this->cap, 10)], ['status' => 'draft', 'payment_status' => 'pending']);
        $this->confirmed(10); // the draft holds nothing
        $this->assertRefused(fn () => $this->make([$this->line($this->cap, 1)], 'draft'),
            ['items.0.qty' => self::reservedMessage('Cap', 0, 10, 10)], null, 'a new draft against reserved stock');
    }

    public function test_a_walk_in_sale_cannot_take_units_reserved_for_confirmed_orders(): void
    {
        $reserved = $this->confirmed(8);
        $this->assertRefused(fn () => $this->make([$this->line($this->cap, 3)], 'delivered'),
            ['items.0.qty' => self::reservedMessage('Cap', 2, 8, 10)], null, 'walk-in sale of 3');
        $this->make([$this->line($this->cap, 2)], 'delivered')->assertSessionHasNoErrors();
        $this->assertSame(8, $this->capStock());

        $this->quickTo($reserved, 'delivered')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(0, $this->capStock(), 'the confirmed order still gets its 8');
    }

    public function test_cancelled_and_deleted_orders_reserve_nothing(): void
    {
        $this->createOrder([$this->line($this->cap, 10)], ['status' => 'cancelled', 'payment_status' => 'pending']);
        $a = $this->confirmed(6);
        $b = $this->confirmed(4);
        $this->assertRefused(fn () => $this->make([$this->line($this->cap, 1)], 'confirmed'), ['items.0.qty'], null, 'fully reserved');

        $this->quickTo($a, 'cancelled')->assertSessionHasNoErrors();
        $this->make([$this->line($this->cap, 6)], 'confirmed')->assertSessionHasNoErrors();

        $this->delete("{$this->s()}/orders/{$b->id}")->assertSessionHas('success', 'Order deleted.');
        $this->make([$this->line($this->cap, 4)], 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame(10, $this->capStock());
    }

    // ------------------------------------------------------------------ status changes

    public function test_changing_the_status_follows_the_reservations(): void
    {
        $draft = $this->createOrder([$this->line($this->cap, 6)], ['status' => 'draft', 'payment_status' => 'pending']);
        $held = $this->confirmed(6);
        $cancelled = $this->createOrder([$this->line($this->cap, 5)], ['status' => 'cancelled', 'payment_status' => 'pending']);
        $msg = self::reservedMessage('Cap', 4, 6, 10);

        $this->assertRefused(fn () => $this->quickTo($draft, 'confirmed'), [], "Can't mark this order as confirmed — not enough stock available: {$msg}", 'draft -> confirmed');
        $this->assertRefused(fn () => $this->quickTo($draft, 'delivered'), [], "Can't mark this order as delivered — not enough stock: {$msg}", 'draft -> delivered');
        $this->assertRefused(fn () => $this->quickTo($cancelled, 'confirmed'), [], "Can't mark this order as confirmed — not enough stock available: "
            . self::reservedMessage('Cap', 4, 6, 10), 'cancelled -> confirmed');
        $this->assertRefused(fn () => $this->quickTo($cancelled, 'draft'), [], "Can't make this order a draft again — not enough stock available: "
            . self::reservedMessage('Cap', 4, 6, 10), 'cancelled -> draft');

        // delivering the confirmed order uses its own reservation
        $this->quickTo($held, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame(4, $this->capStock());
        // undoing the delivery puts the 6 back AND reserves them again
        $this->quickTo($held, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame(10, $this->capStock());
        $this->assertRefused(fn () => $this->make([$this->line($this->cap, 5)], 'confirmed'), ['items.0.qty' => $msg], null, 'reserved again after the undo');
        // cancelling releases them: the draft can now be confirmed
        $this->quickTo($held, 'cancelled')->assertSessionHasNoErrors();
        $this->quickTo($draft, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $draft->fresh()->status);
        // moving a confirmed order back to Draft releases its units too
        $this->quickTo($draft, 'draft')->assertSessionHasNoErrors();
        $this->make([$this->line($this->cap, 10)], 'confirmed')->assertSessionHasNoErrors();
    }

    public function test_over_promised_confirmed_orders_are_delivered_first_come(): void
    {
        $a = $this->confirmed(3);
        $b = $this->confirmed(3);
        $this->cap->update(['stock_qty' => 4]); // e.g. a damaged-stock adjustment after both were confirmed

        $this->quickTo($a, 'delivered')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->capStock());
        $this->assertRefused(fn () => $this->quickTo($b, 'delivered'), [], "Can't mark this order as delivered — not enough stock: Only 1 in stock for Cap.", 'the second one');
    }

    // ------------------------------------------------------------------ edits

    public function test_an_over_promised_order_stays_editable_and_only_added_quantities_are_checked(): void
    {
        $order = $this->confirmed(5);
        $other = $this->confirmed(3);
        $this->cap->update(['stock_qty' => 4]); // now over-promised: 8 reserved, 4 in stock

        $this->edit($order, 5, ['notes' => 'call first'])->assertSessionHasNoErrors();
        $this->edit($order, 4)->assertSessionHasNoErrors();
        $this->assertSame([4, 'confirmed'], [(int) $order->fresh()->items()->sole()->qty, $order->fresh()->status]);

        // adding a unit: refused - 3 of the 4 are reserved for the other order (this order's own reservation is not counted)
        $this->assertRefused(fn () => $this->edit($order, 5), ['items.0.qty' => self::reservedMessage('Cap', 1, 3, 4)], null, 'an added unit');

        // cancelling through the Edit form never needs stock
        $this->edit($order, 9, ['status' => 'cancelled'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(4, $this->capStock());
        $this->assertSame('confirmed', $other->fresh()->status);
    }

    public function test_a_confirmed_order_never_counts_its_own_reservation_against_itself(): void
    {
        $order = $this->confirmed(10);
        $this->edit($order, 10, ['notes' => 'all ten'])->assertSessionHasNoErrors();
        $this->edit($order, 9)->assertSessionHasNoErrors();
        $this->edit($order, 10)->assertSessionHasNoErrors(); // back up to 10: 10 available for it
        $this->assertRefused(fn () => $this->edit($order, 11), ['items.0.qty' => 'Only 10 in stock for Cap'], null, '11 of 10');

        // delivering it through the Edit form needs the units on hand
        $this->cap->update(['stock_qty' => 7]);
        $this->assertRefused(fn () => $this->edit($order, 10, ['status' => 'delivered']), ['items.0.qty' => 'Only 7 in stock for Cap'], null, 'deliver 10 of 7');
        $this->edit($order, 10, ['notes' => 'still confirmed'])->assertSessionHasNoErrors();
        $this->edit($order, 7, ['status' => 'delivered'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->capStock());
    }

    public function test_a_draft_edit_that_adds_nothing_is_never_refused(): void
    {
        $draft = $this->createOrder([$this->line($this->cap, 5)], ['status' => 'draft', 'payment_status' => 'pending']);
        $this->cap->update(['stock_qty' => 0]);

        $this->edit($draft, 5, ['notes' => 'quote for Asha'])->assertSessionHasNoErrors();
        $this->edit($draft, 2)->assertSessionHasNoErrors();
        $this->assertRefused(fn () => $this->edit($draft, 3), ['items.0.qty' => 'Out of stock: Cap'], null, 'an added unit');
        // confirming it is a new reservation: checked in full
        $this->assertRefused(fn () => $this->edit($draft, 2, ['status' => 'confirmed']), ['items.0.qty' => 'Out of stock: Cap'], null, 'draft -> confirmed by edit');
    }

    public function test_a_delivered_order_edit_counts_what_it_took_and_respects_other_reservations(): void
    {
        $delivered = $this->createOrder([$this->line($this->cap, 4)], ['status' => 'delivered', 'payment_status' => 'paid']);
        $this->confirmed(5); // 6 left, 5 reserved: 1 available
        $this->edit($delivered, 4, ['notes' => 'same four'])->assertSessionHasNoErrors();
        $this->edit($delivered, 5)->assertSessionHasNoErrors(); // 4 it took + 1 available
        $this->assertRefused(fn () => $this->edit($delivered, 6), ['items.0.qty' => self::reservedMessage('Cap', 5, 5, 10)], null, 'one more than available');
        $this->assertSame(5, $this->capStock());
    }

    // ------------------------------------------------------------------ concurrency

    public function test_an_order_confirmed_by_another_request_just_before_the_lock_is_seen(): void
    {
        $this->cap->update(['stock_qty' => 1]);
        $injected = false;
        DB::listen(function (QueryExecuted $q) use (&$injected) {
            if (!$injected && preg_match(self::PRODUCTS_LOCK, $q->sql)) {
                $injected = true;
                $this->commitOtherConfirmedOrder(1); // committed by the other request before this one got the stock-row lock
            }
        });

        $this->make([$this->line($this->cap, 1)], 'confirmed')->assertRedirect()
            ->assertSessionHasErrors(['items.0.qty' => self::reservedMessage('Cap', 0, 1, 1)]);
        $this->assertTrue($injected);
        // (the simulated commit shares the test's single SQLite connection, so it is rolled back with this refused request)
        $this->assertSame(0, Order::where('customer_id', $this->customer->id)->count(), 'this request created nothing');
    }

    public function test_a_quick_confirmation_sees_a_reservation_committed_just_before_its_lock(): void
    {
        $this->cap->update(['stock_qty' => 1]);
        $draft = $this->createOrder([$this->line($this->cap, 1)], ['status' => 'draft', 'payment_status' => 'pending']);
        $injected = false;
        DB::listen(function (QueryExecuted $q) use (&$injected) {
            if (!$injected && preg_match(self::PRODUCTS_LOCK, $q->sql)) {
                $injected = true;
                $this->commitOtherConfirmedOrder(1);
            }
        });

        $this->quickTo($draft, 'confirmed')->assertRedirect();
        $this->assertSame("Can't mark this order as confirmed — not enough stock available: " . self::reservedMessage('Cap', 0, 1, 1), session('error'));
        $this->assertTrue($injected);
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_the_reservations_are_read_after_the_stock_rows_are_locked(): void
    {
        $draft = $this->createOrder([$this->line($this->cap, 1), $this->line($this->saree, 1, $this->red)], ['status' => 'draft', 'payment_status' => 'pending']);
        $flows = [
            'create' => fn () => $this->make([$this->line($this->cap, 1), $this->line($this->saree, 1, $this->red)], 'confirmed')->assertSessionHasNoErrors(),
            'edit' => fn () => $this->put("{$this->s()}/orders/{$draft->id}", $this->orderPayload([$this->line($this->cap, 2), $this->line($this->saree, 1, $this->red)],
                ['status' => 'draft', 'payment_status' => 'pending']))->assertSessionHasNoErrors(),
            'quick confirm' => fn () => $this->quickTo($draft, 'confirmed')->assertSessionHasNoErrors(),
        ];
        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log) { $log[] = 'BEGIN'; });
        Event::listen(TransactionCommitted::class, function () use (&$log) { $log[] = 'COMMIT'; });
        Event::listen(TransactionRolledBack::class, function () use (&$log) { $log[] = 'ROLLBACK'; });
        DB::listen(function (QueryExecuted $q) use (&$log) { $log[] = $q->sql; });

        foreach ($flows as $label => $flow) {
            $from = count($log);
            $flow();
            $start = array_search('BEGIN', array_slice($log, $from, null, true), true);
            $this->assertNotFalse($start, "{$label}: runs in a transaction");
            $sql = [];
            for ($i = $start + 1; $i < count($log) && !in_array($log[$i], ['BEGIN', 'COMMIT', 'ROLLBACK'], true); $i++) {
                $sql[] = $log[$i];
            }
            $products = $this->firstIndex($sql, self::PRODUCTS_LOCK);
            $variants = $this->firstIndex($sql, self::VARIANTS_LOCK);
            $reservations = $this->firstIndex($sql, self::RESERVATIONS);
            $this->assertGreaterThan(-1, $reservations, "{$label}: reservations read\n" . implode("\n", $sql));
            $this->assertGreaterThan(max($products, $variants), $reservations, "{$label}: after the stock rows are locked");
            // before the stock-row locks, only the transaction's earlier LOCKS run (store / order / its lines) - no plain
            // read, so on MySQL the reservation read's snapshot starts after the locks are held
            foreach (array_slice($sql, 0, $products) as $statement) {
                $this->assertMatchesRegularExpression('/^select \* from "(stores|store_locks|orders|order_items)" where /', $statement, "{$label}: {$statement}");
            }
            $firstWrite = $this->firstIndex($sql, '/^(insert|update|delete) /');
            $this->assertTrue($firstWrite === -1 || $firstWrite > $reservations, "{$label}: read before anything is written");
        }
    }

    // ------------------------------------------------------------------ the order form

    public function test_the_order_form_gets_the_quantities_reserved_by_other_orders(): void
    {
        $mine = $this->createOrder([$this->line($this->cap, 2), $this->line($this->saree, 3, $this->red)], ['status' => 'confirmed', 'payment_status' => 'pending']);
        $this->createOrder([$this->line($this->cap, 4), $this->line($this->cap, 1)], ['status' => 'confirmed', 'payment_status' => 'pending', 'customer_id' => $this->customer2->id]);
        $this->createOrder([$this->line($this->cap, 1)], ['status' => 'draft', 'payment_status' => 'pending']);
        $this->createOrder([$this->line($this->cap, 1)], ['status' => 'cancelled', 'payment_status' => 'pending']);
        $gone = $this->confirmed(1);
        $this->delete("{$this->s()}/orders/{$gone->id}")->assertSessionHas('success');

        $capKey = "p:{$this->cap->id}";
        $redKey = "v:{$this->red->id}";
        $this->assertEquals([$capKey => 7, $redKey => 3], $this->props($this->get("{$this->s()}/orders/create")->assertOk())['reservedStock'], 'a new order: every confirmed order');
        $this->assertEquals([$capKey => 5], $this->props($this->get("{$this->s()}/orders/{$mine->id}/edit")->assertOk())['reservedStock'], 'its own reservation left out');
    }
}
