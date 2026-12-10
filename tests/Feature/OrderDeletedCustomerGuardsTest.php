<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit, concurrency follow-ups (approved 2026-12-08):
 *  #1  Duplicate re-checks the order's customer inside its transaction, under the store's order lock, with a locking
 *      read - a customer deleted after the early check is refused, nothing written.
 *  #2  An edit that moves an order to another customer re-reads that customer with a locking read at the end of the
 *      transaction (after its stats UPDATE has locked the row) - deleted meanwhile: refused, everything rolled back.
 *  #3B Strict policy: no order is saved Draft or Confirmed while its customer is deleted - Edit, the order page's status /
 *      payment change, reopening a Cancelled or Delivered order, a legacy open order kept open - refused before anything
 *      is written, and re-checked under lock at the end. Delivering, cancelling or deleting such an order still works.
 *  R4  The customer delete transaction is retried (3 attempts) after a deadlock, like the order transactions.
 *
 * SQLite (one connection, no row locks) can't run two transactions at once: a query hook stands in for the concurrent
 * delete at the exact point it would land. These tests check the logic, the statement order and the rollback - not
 * MySQL / MariaDB locking itself, which is unverified (no database concurrency testing approved).
 */
class OrderDeletedCustomerGuardsTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private const UNAVAILABLE = 'The selected customer is not available in this store.';
    private const DUPLICATE_REFUSED = "This order can't be duplicated: its customer is not available in this store.";
    // the final, locking re-read of the order's customer (selected columns make it recognisable)
    private const GUARD_READ = '/^select "id", "name", "deleted_at" from "customers" where "customers"\."store_id" = \? and "customers"\."store_id" is not null and "customers"\."id" = \? limit 1/';

    private Customer $asha;
    private Customer $ravi;
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha Patel', '9876543210');
        $this->ravi = $this->customer('Ravi', '9833333333');
        $this->coupon = Coupon::create(['store_id' => $this->store->id, 'name' => 'Ten', 'code' => 'TEN', 'discount_type' => 'flat', 'discount_value' => 10, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
    }

    // ================================================================== #1 Duplicate

    /** D1 */
    public function test_an_order_of_an_active_customer_is_still_duplicated(): void
    {
        $order = $this->placeOrder($this->asha, 2, 'delivered');
        $this->post(self::A . "/orders/{$order->id}/duplicate")->assertRedirect()->assertSessionHas('success');

        $copy = Order::latest('id')->first();
        $this->assertNotSame($order->id, $copy->id);
        $this->assertSame(['draft', $this->asha->id, 2], [$copy->status, (int) $copy->customer_id, (int) $copy->items()->sum('qty')]);
    }

    /** D2 */
    public function test_an_order_of_an_already_deleted_customer_is_not_duplicated(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'delivered');
        $this->asha->delete();
        $before = $this->snapshot();

        $this->post(self::A . "/orders/{$order->id}/duplicate")->assertRedirect()->assertSessionHas('error', self::DUPLICATE_REFUSED);
        $this->assertSame($before, $this->snapshot());
    }

    /** D3: the customer is deleted after the early check, before the copy's transaction takes the store lock */
    public function test_a_customer_deleted_between_the_early_check_and_the_lock_is_refused_with_nothing_written(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'delivered');
        $this->onFirstQuery('/^select exists\(select \* from "customers"/', fn () => DB::table('customers')->where('id', $this->asha->id)->update(['deleted_at' => now()]));
        $before = $this->snapshot(['customers']);

        $this->post(self::A . "/orders/{$order->id}/duplicate")->assertRedirect()->assertSessionHas('error', self::DUPLICATE_REFUSED);

        $this->assertSame($before, $this->snapshot(['customers']), 'no order, line, number or stock written');
        $this->assertNotNull($this->asha->fresh()->deleted_at, 'the (concurrent) delete stands');
        $this->assertSame(0, Order::where('status', 'draft')->count());
    }

    /** D4 */
    public function test_duplicate_rechecks_the_customer_inside_the_transaction_after_the_store_lock(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'delivered');
        $sql = $this->statementsOf(fn () => $this->post(self::A . "/orders/{$order->id}/duplicate")->assertSessionHas('success'));

        $lock = $this->first($sql, '/^select \* from "store_locks" where "store_id" = \? and "name" = \?/');
        $recheck = $this->first($sql, self::GUARD_READ); // lockCustomerRow(): the locking re-read
        $insert = $this->first($sql, '/^insert into "orders"/');
        $this->assertTrue($lock < $recheck && $recheck < $insert, 'store lock -> customer re-check -> insert');
    }

    // ================================================================== #2 Change of customer

    /** C1 */
    public function test_moving_an_order_to_an_active_customer_still_works(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['customer_id' => $this->ravi->id]))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($this->ravi->id, (int) $order->fresh()->customer_id);
        $this->assertSame([0, 1], [(int) $this->asha->fresh()->total_orders, (int) $this->ravi->fresh()->total_orders]);
    }

    /** C2 */
    public function test_moving_an_order_to_an_already_deleted_customer_is_refused(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->ravi->delete();
        $before = $this->snapshot();

        $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['customer_id' => $this->ravi->id]))->assertSessionHasErrors(['customer_id' => self::UNAVAILABLE]);
        $this->assertSame($before, $this->snapshot());
    }

    /** C3: the new customer is deleted after the edit read them - refused at the end, everything rolled back */
    public function test_a_customer_deleted_during_the_move_is_refused_and_everything_rolls_back(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        CouponIssuance::create(['coupon_id' => $this->coupon->id, 'customer_id' => $this->ravi->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $before = $this->snapshot();

        // right after the edit read Ravi (as active), Ravi is deleted (SQLite: inside this transaction - rolled back with it)
        $this->onFirstQuery('/^select \* from "customers" where "customers"\."store_id" = \? and "customers"\."store_id" is not null and "customers"\."id" = \? and "customers"\."deleted_at" is null limit 1/',
            fn () => DB::table('customers')->where('id', $this->ravi->id)->update(['deleted_at' => now()]));

        // a save that would also deliver (stock), redeem Ravi's coupon and recompute both customers' stats
        $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['customer_id' => $this->ravi->id, 'status' => 'delivered', 'coupon_code' => 'TEN',
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 3, 'unit_price' => 100]]]))
            ->assertSessionHasErrors(['customer_id' => self::UNAVAILABLE]);

        $this->assertSame($before, $this->snapshot(), 'order, lines, stock, coupon, stats and ledger exactly as before');
    }

    /** C4 */
    public function test_the_edit_rereads_its_customer_with_the_locking_read_only_after_the_stats_update(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        $sql = $this->statementsOf(fn () => $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['customer_id' => $this->ravi->id]))->assertSessionHasNoErrors());

        $orderLock = $this->first($sql, '/^select \* from "orders" where "store_id" = \? and "orders"\."id" = \?/');
        $headerUpdate = $this->first($sql, '/^update "orders" set /');
        $lastStats = $this->last($sql, '/^update "customers" set /');
        $guard = $this->first($sql, self::GUARD_READ);
        $this->assertTrue($orderLock < $headerUpdate && $headerUpdate < $lastStats && $lastStats < $guard, 'order lock -> header -> customer stats -> guard');
        $this->assertSame(1, collect($sql)->filter(fn ($q) => preg_match(self::GUARD_READ, $q))->count(), 'one guard read, no earlier customer lock');
    }

    // ================================================================== #3B Strict policy

    /** S1 */
    public function test_reopening_a_cancelled_order_of_a_deleted_customer_is_refused_on_both_pages(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $this->asha->delete();

        foreach (['draft', 'confirmed'] as $to) {
            $before = $this->snapshot();
            $this->quick($order, $to)->assertSessionHas('error', $this->openMessage($to));
            $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['status' => $to]))->assertSessionHas('error', $this->openMessage($to));
            $this->assertSame($before, $this->snapshot(), "cancelled -> {$to}: nothing written");
        }
    }

    /** S2 */
    public function test_undoing_a_delivery_of_a_deleted_customers_order_is_refused_on_both_pages(): void
    {
        $order = $this->placeOrder($this->asha, 2, 'delivered');
        $this->asha->delete();
        $before = $this->snapshot();

        $this->quick($order, 'confirmed')->assertSessionHas('error', $this->openMessage('confirmed'));
        $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['status' => 'confirmed', 'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 2, 'unit_price' => 100]]]))
            ->assertSessionHas('error', $this->openMessage('confirmed'));

        $this->assertSame($before, $this->snapshot(), 'stock not put back, stats unchanged, still delivered');
        $this->assertSame('delivered', $order->fresh()->status);
    }

    /** S3: a legacy open order (customer deleted before option B) can't be saved while it stays open */
    public function test_a_legacy_open_order_of_a_deleted_customer_cannot_be_saved_while_it_stays_open(): void
    {
        $confirmed = $this->placeOrder($this->asha, 1, 'confirmed');
        $draft = $this->placeOrder($this->asha, 1, 'draft');
        $this->asha->delete(); // the state of a customer deleted before option B
        $before = $this->snapshot();

        $this->quick($confirmed, 'confirmed', ['payment_status' => 'pending'])->assertSessionHas('error', $this->openMessage('confirmed')); // payment-only change
        $this->quick($draft, 'confirmed')->assertSessionHas('error', $this->openMessage('confirmed'));
        $this->quick($confirmed, 'draft')->assertSessionHas('error', $this->openMessage('draft'));
        $this->put(self::A . "/orders/{$confirmed->id}", $this->editPayload(['status' => 'confirmed', 'notes' => 'changed',
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 4, 'unit_price' => 100]]]))->assertSessionHas('error', $this->openMessage('confirmed'));
        $this->put(self::A . "/orders/{$draft->id}", $this->editPayload(['status' => 'draft']))->assertSessionHas('error', $this->openMessage('draft'));

        $this->assertSame($before, $this->snapshot(), 'nothing written');
    }

    /** S4: ... but it can still be resolved: delivered, cancelled or deleted */
    public function test_an_open_order_of_a_deleted_customer_can_still_be_delivered_cancelled_or_deleted(): void
    {
        $toDeliver = $this->placeOrder($this->asha, 1, 'confirmed');
        $toCancel = $this->placeOrder($this->asha, 1, 'draft');
        $toEdit = $this->placeOrder($this->asha, 1, 'confirmed');
        $toDelete = $this->placeOrder($this->asha, 1, 'confirmed');
        $delivered = $this->placeOrder($this->asha, 2, 'delivered');
        $this->asha->delete();
        $stock = (int) $this->shirt->fresh()->stock_qty;

        $this->quick($toDeliver, 'delivered')->assertSessionHas('success');
        $this->assertSame($stock - 1, (int) $this->shirt->fresh()->stock_qty);
        $this->quick($toCancel, 'cancelled')->assertSessionHas('success');
        $this->put(self::A . "/orders/{$toEdit->id}", $this->editPayload(['status' => 'delivered']))->assertSessionHasNoErrors()->assertRedirect();
        $this->delete(self::A . "/orders/{$toDelete->id}")->assertSessionHas('success');
        $this->quick($delivered, 'cancelled')->assertSessionHas('success'); // undo a delivery by cancelling: stock back
        $this->assertSame($stock, (int) $this->shirt->fresh()->stock_qty);

        $this->assertSame(['delivered', 'cancelled', 'delivered', 'cancelled'],
            [$toDeliver->fresh()->status, $toCancel->fresh()->status, $toEdit->fresh()->status, $delivered->fresh()->status]);
        $this->assertSoftDeleted('orders', ['id' => $toDelete->id]);
        $this->assertSame([2, '200.00'], [(int) Customer::withTrashed()->find($this->asha->id)->total_orders, Customer::withTrashed()->find($this->asha->id)->total_spent]);
        $this->assertSame(0, Order::where('customer_id', $this->asha->id)->whereIn('status', ['draft', 'confirmed'])->count(), 'no open order left');
    }

    /** S5: reopening refused - the coupon the order would take back is untouched */
    public function test_a_refused_reactivation_leaves_the_coupon_unused(): void
    {
        $issuance = CouponIssuance::create(['coupon_id' => $this->coupon->id, 'customer_id' => $this->asha->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);
        $order = $this->placeOrder($this->asha, 2, 'confirmed', ['coupon_code' => 'TEN']);
        $this->assertNotNull($issuance->fresh()->used_at);
        $this->quick($order, 'cancelled')->assertSessionHas('success'); // M1: releases the coupon
        $this->assertNull($issuance->fresh()->used_at);
        $this->asha->delete();
        $before = $this->snapshot();

        $this->quick($order, 'confirmed')->assertSessionHas('error', $this->openMessage('confirmed'));
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($issuance->fresh()->used_at, 'not taken back');
    }

    /** S6: the customer is deleted while the order page reopens the order - refused at the end, rolled back */
    public function test_a_customer_deleted_during_a_reopen_is_caught_by_the_final_locking_read(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->quick($order, 'cancelled')->assertSessionHasNoErrors();
        $before = $this->snapshot();

        // right after the order page's request read Asha (as active), Asha is deleted (SQLite: inside this transaction)
        $this->onFirstQuery('/^select \* from "customers" where "customers"\."store_id" = \? and "customers"\."store_id" is not null and "customers"\."id" = \? limit 1/',
            fn () => DB::table('customers')->where('id', $this->asha->id)->update(['deleted_at' => now()]));

        $this->quick($order, 'confirmed')->assertSessionHas('error', $this->openMessage('confirmed'));
        $this->assertSame($before, $this->snapshot(), 'still cancelled; stock reservation, coupon and stats untouched');
    }

    /** S7: the same through the Edit form (the order's own customer, deleted after the edit read them) */
    public function test_a_customer_deleted_during_an_edit_that_keeps_the_order_open_is_caught_at_the_end(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'confirmed');
        $before = $this->snapshot();
        $this->onFirstQuery('/^select \* from "customers" where "customers"\."store_id" = \? and "customers"\."store_id" is not null and "customers"\."id" = \? limit 1/',
            fn () => DB::table('customers')->where('id', $this->asha->id)->update(['deleted_at' => now()]));

        $this->put(self::A . "/orders/{$order->id}", $this->editPayload(['items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 5, 'unit_price' => 100]]]))
            ->assertSessionHas('error', $this->openMessage('confirmed'));
        $this->assertSame($before, $this->snapshot());
    }

    /** S8: a new order whose customer is deleted while it is being saved is refused too (the same final read) */
    public function test_a_new_order_whose_customer_is_deleted_while_saving_is_refused(): void
    {
        $before = $this->snapshot();
        $this->onFirstQuery('/^select \* from "customers" where "customers"\."store_id" = \? and "customers"\."store_id" is not null and "customers"\."id" = \? and "customers"\."deleted_at" is null limit 1/',
            fn () => DB::table('customers')->where('id', $this->asha->id)->update(['deleted_at' => now()]));

        $this->post(self::A . '/orders', [
            'customer_id' => $this->asha->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered',
        ])->assertSessionHasErrors(['customer_id' => self::UNAVAILABLE]);
        $this->assertSame($before, $this->snapshot());
    }

    /**
     * S9. The customer row is locked LAST, as before: by the stats UPDATE when the totals change, else by the guard's own
     * locking read at that same point (updateStats() writes nothing when the totals are unchanged).
     */
    public function test_the_order_page_rereads_its_customer_with_the_locking_read_last(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'draft');

        // draft -> confirmed: the totals change, so the stats UPDATE comes first, then the guard read
        $sql = $this->statementsOf(fn () => $this->quick($order, 'confirmed')->assertSessionHas('success'));
        $orderLock = $this->first($sql, '/^select \* from "orders" where "store_id" = \? and "orders"\."id" = \?/');
        $stats = $this->last($sql, '/^update "customers" set /');
        $guard = $this->first($sql, self::GUARD_READ);
        // (statements before the order lock are the request's own: authentication, route binding, permissions)
        $early = $this->first($sql, '/^select \* from "customers" where "customers"\."store_id" = \? and "customers"\."store_id" is not null and "customers"\."id" = \? limit 1/');
        $this->assertTrue($orderLock < $early && $early < $stats && $stats < $guard, 'order lock -> early plain read -> stats -> guard read');

        // confirmed -> delivered: the totals stay the same (no customer UPDATE) - the guard read still comes after every
        // other lock and write of the transaction (order, stock), before the stock ledger
        $sql = $this->statementsOf(fn () => $this->quick($order, 'delivered')->assertSessionHas('success'));
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_starts_with($q, 'update "customers"'))), 'no stats write');
        $lastWrite = $this->last($sql, '/^update "(orders|products|product_variants)" set /');
        $guard = $this->first($sql, self::GUARD_READ);
        $ledger = $this->first($sql, '/^insert into "stock_movements"/');
        $this->assertTrue($lastWrite < $guard && $guard < $ledger, 'order / stock writes -> guard read -> ledger');
    }

    // ================================================================== R4 Deadlock retry

    /** R1 */
    public function test_a_customer_delete_hit_by_a_deadlock_is_retried_and_applied_once(): void
    {
        $this->placeOrder($this->asha, 1, 'delivered');
        $orderChecks = 0;
        DB::listen(function (QueryExecuted $q) use (&$orderChecks) {
            if (preg_match('/^select "id", "status" from "orders" where "store_id" = \? and "customer_id" = \?/', $q->sql)) {
                $orderChecks++;
            }
        });
        // the first attempt's soft delete runs, then the database reports a deadlock: rolled back and retried
        $this->onFirstQuery('/^update "customers" set "deleted_at"/', fn () => throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));

        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('success', 'Customer deleted.');

        $this->assertSame(2, $orderChecks, 'checked again on the retry');
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $this->assertSame(1, Customer::onlyTrashed()->count(), 'deleted once');
    }

    /** R2 */
    public function test_the_customer_delete_gives_up_after_three_attempts_with_nothing_written(): void
    {
        $attempts = 0;
        DB::listen(function (QueryExecuted $q) use (&$attempts) {
            if (preg_match('/^select "id", "status" from "orders" where "store_id" = \? and "customer_id" = \?/', $q->sql)) {
                $attempts++;
                throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $this->delete(self::A . "/customers/{$this->asha->id}")->assertStatus(500);
        $this->assertSame(3, $attempts, 'three attempts, like the order transactions');
        $this->assertNull($this->asha->fresh()->deleted_at);
    }

    /** R3 */
    public function test_a_delete_refused_for_open_orders_is_not_retried(): void
    {
        $this->placeOrder($this->asha, 1, 'draft');
        $sql = $this->statementsOf(fn () => $this->delete(self::A . "/customers/{$this->asha->id}")->assertSessionHas('error'));
        $this->assertSame(1, collect($sql)->filter(fn ($q) => str_starts_with($q, 'select "id", "status" from "orders"'))->count());
        $this->assertNull($this->asha->fresh()->deleted_at);
    }

    // ================================================================== helpers

    private function quick(Order $order, string $status, array $over = [])
    {
        return $this->patch(self::A . "/orders/{$order->id}/quick", $over + ['status' => $status, 'payment_status' => 'paid', 'payment_method' => 'cash']);
    }

    private function editPayload(array $over = []): array
    {
        return array_merge([
            'customer_id' => $this->asha->id, 'sales_user_id' => $this->owner->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => 1, 'unit_price' => 100]],
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed',
        ], $over);
    }

    private function openMessage(string $status): string
    {
        return "This order's customer (Asha Patel) has been deleted, so the order can't be saved as " . ucfirst($status)
            . ": an order of a deleted customer can't stay open. It can still be delivered, cancelled or deleted.";
    }

    /** Runs $then right after the first query matching $pattern (once). */
    private function onFirstQuery(string $pattern, \Closure $then): void
    {
        $fired = false;
        DB::listen(function (QueryExecuted $q) use (&$fired, $pattern, $then) {
            if (!$fired && preg_match($pattern, $q->sql)) {
                $fired = true;
                $then();
            }
        });
    }

    /** The SQL statements $action runs, in order. */
    private function statementsOf(\Closure $action): array
    {
        $sql = [];
        $listening = true;
        DB::listen(function (QueryExecuted $q) use (&$sql, &$listening) {
            if ($listening) {
                $sql[] = $q->sql;
            }
        });
        $action();
        $listening = false;

        return $sql;
    }

    private function first(array $sql, string $pattern): int
    {
        $i = collect($sql)->search(fn ($q) => preg_match($pattern, $q) === 1);
        $this->assertNotFalse($i, "no statement matches {$pattern}");

        return $i;
    }

    private function last(array $sql, string $pattern): int
    {
        $i = collect($sql)->keys()->filter(fn ($k) => preg_match($pattern, $sql[$k]) === 1)->last();
        $this->assertNotNull($i, "no statement matches {$pattern}");

        return $i;
    }

    /** Everything a refused save must leave as it was; $except: tables a concurrent delete may change. */
    private function snapshot(array $except = []): array
    {
        $rows = fn ($query) => $query->orderBy('id')->get()->map(fn ($r) => collect((array) $r)->except(['updated_at'])->all())->all();

        return array_diff_key([
            'orders' => $rows(DB::table('orders')),
            'order_items' => $rows(DB::table('order_items')),
            'order_offers' => $rows(DB::table('order_offers')),
            'coupon_issuances' => $rows(DB::table('coupon_issuances')),
            'coupons' => $rows(DB::table('coupons')),
            'customers' => $rows(DB::table('customers')),
            'products' => $rows(DB::table('products')),
            'stock_movements' => $rows(DB::table('stock_movements')),
        ], array_flip($except));
    }
}
