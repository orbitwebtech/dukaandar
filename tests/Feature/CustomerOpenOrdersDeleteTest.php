<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\Concerns\CustomerSectionFixtures;
use Tests\TestCase;

/**
 * Customers audit CU-M5, option B (approved 2026-12-07): a customer who has an open order - Draft or Confirmed - in this
 * store can't be deleted. The server refuses (CustomerController::destroy, whatever the page shows) with a message that
 * the open orders must be delivered, cancelled or deleted first, and writes nothing. A customer whose orders are all
 * Delivered or Cancelled (or who has none) is deleted exactly as before (a soft delete). The check runs in a transaction
 * that first takes the store's order lock (the one every order create / duplicate takes first), then locks the
 * customer's orders, then deletes - so an order created or re-opened at the same moment is either seen or waits.
 */
class CustomerOpenOrdersDeleteTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;
    use CustomerSectionFixtures;

    private Customer $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerSection();
        $this->asha = $this->customer('Asha Patel', '9876543210');
    }

    /** B1 */
    public function test_a_draft_order_blocks_the_delete(): void
    {
        $this->placeOrder($this->asha, 1, 'draft');
        $this->assertRefused(1);
    }

    /** B2 */
    public function test_a_confirmed_order_blocks_the_delete(): void
    {
        $this->placeOrder($this->asha, 1, 'confirmed');
        $this->assertRefused(1);
    }

    /** B3 */
    public function test_several_open_orders_are_counted_and_finished_ones_are_not(): void
    {
        $this->placeOrder($this->asha, 1, 'draft');
        $this->placeOrder($this->asha, 1, 'confirmed');
        $this->placeOrder($this->asha, 1, 'confirmed');
        $this->placeOrder($this->asha, 1, 'delivered');
        $this->cancel($this->placeOrder($this->asha, 1, 'confirmed'));
        $this->assertRefused(3);
    }

    /** B4 */
    public function test_a_customer_with_only_delivered_and_cancelled_orders_is_deleted_as_before(): void
    {
        $delivered = $this->placeOrder($this->asha, 2, 'delivered');
        $cancelled = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->cancel($cancelled);
        $before = $this->counts();

        $this->delete(self::A . "/customers/{$this->asha->id}")
            ->assertRedirect(route('customers.index', ['store' => 'store-a']))->assertSessionHas('success', 'Customer deleted.');

        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $this->assertSame($before, $this->counts(), 'orders, lines, coupons and ledger kept');
        $this->assertSame(['delivered', 'cancelled'], [$delivered->fresh()->status, $cancelled->fresh()->status]);
    }

    /** B5 */
    public function test_a_customer_without_orders_is_deleted_as_before(): void
    {
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('success', 'Customer deleted.');
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
    }

    /** B6 */
    public function test_once_the_open_orders_are_resolved_the_customer_can_be_deleted(): void
    {
        $draft = $this->placeOrder($this->asha, 1, 'draft');
        $confirmed = $this->placeOrder($this->asha, 1, 'confirmed');
        $another = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->assertRefused(3);

        $this->delete(self::A . "/orders/{$draft->id}")->assertRedirect();   // a deleted order no longer counts
        $this->assertRefused(2);
        $this->cancel($confirmed);
        $this->assertRefused(1);
        $this->patch(self::A . "/orders/{$another->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        $this->delete(self::A . "/customers/{$this->asha->id}")->assertSessionHas('success', 'Customer deleted.');
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
    }

    /** B7 */
    public function test_a_re_opened_order_blocks_again(): void
    {
        $order = $this->placeOrder($this->asha, 1, 'delivered');
        $this->patch(self::A . "/orders/{$order->id}/quick", ['status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHasNoErrors(); // undo the delivery
        $this->assertRefused(1);
    }

    /** B8: the page is not the protection - any request is refused */
    public function test_the_server_refuses_however_the_request_is_sent(): void
    {
        $this->placeOrder($this->asha, 1, 'confirmed');
        $deleter = $this->member('employee', ['customers.read', 'customers.delete'], 'deleter@test.local');
        $this->actingAs($deleter);
        $before = $this->snapshot();

        // a plain request, an Inertia (page) request, a JSON request, and a method-spoofed form post
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('error');
        $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])->delete(self::A . "/customers/{$this->asha->id}")->assertSessionHas('error');
        $this->deleteJson(self::A . "/customers/{$this->asha->id}")->assertSessionHas('error');
        $this->post(self::A . "/customers/{$this->asha->id}", ['_method' => 'DELETE'])->assertSessionHas('error');

        $this->assertSame($before, $this->snapshot(), 'nothing written by any of them');
        $this->assertNull($this->asha->fresh()->deleted_at);

        $this->actingAs($this->member('employee', null, 'emp@test.local')); // no customers.delete: still 403 first
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertForbidden();
    }

    /** B9 */
    public function test_only_this_stores_live_orders_count(): void
    {
        $deletedOpen = $this->placeOrder($this->asha, 1, 'confirmed');
        $this->delete(self::A . "/orders/{$deletedOpen->id}")->assertRedirect(); // a soft-deleted open order
        Order::create(['store_id' => $this->otherStore->id, 'order_number' => 'ORD-B-1', 'customer_id' => $this->asha->id, // pre-C1 row of another store
            'order_date' => now()->toDateString(), 'subtotal' => 50, 'total' => 50, 'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'confirmed']);

        $this->delete(self::A . "/customers/{$this->asha->id}")->assertSessionHas('success', 'Customer deleted.');
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
    }

    /** B10 */
    public function test_another_customers_open_orders_do_not_matter(): void
    {
        $this->placeOrder($this->customer('Ravi', '9833333333'), 1, 'confirmed');
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertSessionHas('success', 'Customer deleted.');
    }

    /** B11: the order of the statements (reliability under concurrent requests; SQLite ignores the locks themselves) */
    public function test_the_check_takes_the_store_order_lock_then_the_customers_orders_then_deletes_in_one_transaction(): void
    {
        $this->placeOrder($this->asha, 1, 'delivered');

        $transactions = 0;
        Event::listen(TransactionBeginning::class, function () use (&$transactions) { $transactions++; });
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertSessionHas('success');
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $at = fn (string $pattern) => collect($log)->search(fn ($q) => preg_match($pattern, $q) === 1);
        $lock = $at('/^select .* from "store_locks" where "store_id" = \? and "name" = \?/');
        $orders = $at('/^select .* from "orders" where "store_id" = \? and "customer_id" = \?/');
        $delete = $at('/^update "customers" set "deleted_at"/');
        $this->assertNotFalse($lock, 'the store order lock is taken');
        $this->assertNotFalse($orders, "the customer's orders are read");
        $this->assertNotFalse($delete, 'the customer is soft-deleted');
        $this->assertTrue($lock < $orders && $orders < $delete, 'lock -> orders -> delete');
        $this->assertSame(1, $transactions, 'one transaction');

        // a refused delete writes nothing
        $ravi = $this->customer('Ravi', '9833333333');
        $this->placeOrder($ravi, 1, 'draft');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->delete(self::A . "/customers/{$ravi->id}")->assertSessionHas('error');
        $writes = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => preg_match('/^(insert|update|delete)\b/i', $q) && !str_contains($q, '"sessions"'));
        DB::disableQueryLog();
        $this->assertSame([], $writes->values()->all(), 'no write on a refused delete');
    }

    // ------------------------------------------------------------------ helpers

    /** The delete is refused with the open-orders message naming $open orders; nothing at all is written. */
    private function assertRefused(int $open): void
    {
        $before = $this->snapshot();
        $this->delete(self::A . "/customers/{$this->asha->id}")
            ->assertRedirect()
            ->assertSessionHas('error', $this->message($open))
            ->assertSessionMissing('success');
        $this->assertSame($before, $this->snapshot(), 'nothing written');
        $this->assertNull($this->asha->fresh()->deleted_at, 'still active');
        $this->assertContains('Asha Patel', array_column($this->props($this->get(self::A . '/customers'))['customers']['data'], 'name'));
    }

    private function message(int $open): string
    {
        return $open === 1
            ? "Asha Patel can't be deleted because they have 1 open order (draft or confirmed). Deliver, cancel or delete it first: draft and confirmed orders must be resolved before a customer can be deleted."
            : "Asha Patel can't be deleted because they have {$open} open orders (draft or confirmed). Deliver, cancel or delete them first: draft and confirmed orders must be resolved before a customer can be deleted.";
    }

    private function cancel(Order $order): void
    {
        $this->patch(self::A . "/orders/{$order->id}/quick", ['status' => 'cancelled', 'payment_status' => 'pending', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
    }

    private function counts(): array
    {
        return [Order::count(), OrderItem::count(), CouponIssuance::count(), StockMovement::count()];
    }

    private function snapshot(): array
    {
        return [
            Customer::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            Order::withTrashed()->orderBy('id')->get()->map->getAttributes()->all(),
            $this->counts(),
            (int) $this->shirt->fresh()->stock_qty,
        ];
    }
}
