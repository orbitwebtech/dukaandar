<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Orders audit C2: deleting a customer used to delete every order of that customer (orders.customer_id was
 * ON DELETE CASCADE). Customers are now soft-deleted: the row, its orders, order lines, coupon issuances and the
 * stock ledger stay intact; the customer leaves every active list and can't be picked for a new order, while
 * historical orders, invoices and reports keep showing them. The database refuses to hard-delete a customer who
 * has orders (RESTRICT), and a deleted customer's WhatsApp number can be used again for a new customer.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class CustomerSoftDeleteTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const MSG = 'The selected customer is not available in this store.';

    private User $owner;
    private Store $store;          // store A - the acting store
    private Store $otherStore;     // store B - another organization
    private Customer $asha;        // store A - the customer deleted in the tests
    private Customer $ravi;        // store A - stays active
    private Customer $oldDeleted;  // store A - deleted in setUp
    private Customer $bina;        // store B
    private Product $shirt;        // store A, simple, stock 20, 250.50

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $orgA = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $orgA->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'password']);
        $orgA->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $orgA->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);

        $orgB = Organization::create(['name' => 'Org B', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->otherStore = Store::create(['organization_id' => $orgB->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $this->asha = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '+919999999991', 'city' => 'Surat',
            'birthdate' => now()->addDays(3)->subYears(30)->toDateString()]);
        $this->ravi = Customer::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'whatsapp' => '+919999999992']);
        $this->oldDeleted = Customer::create(['store_id' => $this->store->id, 'name' => 'Old Deleted', 'whatsapp' => '+919999999993']);
        $this->oldDeleted->delete();
        $this->bina = Customer::create(['store_id' => $this->otherStore->id, 'name' => 'Bina', 'whatsapp' => '+919999999994']);

        $this->shirt = Product::create([
            'store_id' => $this->store->id, 'name' => 'Linen Shirt', 'type' => 'simple', 'sku' => 'SKU-SHIRT',
            'selling_price' => 250.5, 'tax_rate' => 0, 'stock_qty' => 20, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);

        $small = Coupon::create(['store_id' => $this->store->id, 'name' => 'Small', 'code' => 'SMALL', 'discount_type' => 'flat', 'discount_value' => 5, 'min_order_value' => 0, 'valid_days' => 30, 'active' => true]);
        CouponIssuance::create(['coupon_id' => $small->id, 'customer_id' => $this->asha->id, 'issued_at' => now(), 'expires_at' => now()->addDays(30)]);

        $this->actingAs($this->owner);
    }

    /** D1 */
    public function test_deleting_a_customer_keeps_their_orders_lines_coupons_ledger_and_stock(): void
    {
        $order = $this->createOrder([$this->line(2)], ['status' => 'delivered', 'coupon_code' => 'SMALL']);
        $issuanceId = CouponIssuance::where('used_order_id', $order->id)->value('id');
        $this->assertNotNull($issuanceId, 'the coupon was redeemed on the order');
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->count(), 'the sale is in the stock ledger');
        $before = $this->counts();

        $this->delete(self::A . "/customers/{$this->asha->id}")
            ->assertRedirect()->assertSessionHas('success', 'Customer deleted.');

        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $this->assertSame($before, $this->counts(), 'no order, line, coupon issuance or ledger row removed');
        $this->assertSame($this->asha->id, (int) $order->fresh()->customer_id);
        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());
        $this->assertSame($order->id, (int) CouponIssuance::find($issuanceId)->used_order_id);
        $this->assertSame(1, StockMovement::where('order_id', $order->id)->count());
        $this->assertSame(18, (int) $this->shirt->fresh()->stock_qty, 'stock untouched');
    }

    /** D2 */
    public function test_a_deleted_customer_disappears_from_every_active_list(): void
    {
        $this->createOrder([$this->line(2)], ['status' => 'delivered']);
        $contains = fn (array $rows, int $id, string $key = 'id') => collect($rows)->pluck($key)->map(fn ($v) => (int) $v)->contains($id);

        // Listed before the deletion (guards against a vacuous pass)
        $this->get(self::A . '/customers')->assertInertia(fn ($p) => $p->where('customers.data', fn ($rows) => $contains($rows->all(), $this->asha->id)));
        $this->get(self::A . '/dashboard')->assertInertia(fn ($p) => $p
            ->where('topCustomers', fn ($rows) => $contains($rows->all(), $this->asha->id))
            ->where('upcomingCelebrations', fn ($rows) => $contains($rows->all(), $this->asha->id, 'customer_id')));

        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);

        $this->get(self::A . '/customers')->assertInertia(fn ($p) => $p->where('customers.data', fn ($rows) => !$contains($rows->all(), $this->asha->id)));
        $this->get(self::A . '/customers?search=Asha')->assertInertia(fn ($p) => $p->has('customers.data', 0));
        $this->get(self::A . '/customers?city=Surat')->assertInertia(fn ($p) => $p->has('customers.data', 0)->where('cities', fn ($c) => !$c->contains('Surat')));
        $this->assertStringNotContainsString('+919999999991', $this->get(self::A . '/customers-export')->streamedContent());
        $this->get(self::A . '/orders/create')->assertInertia(fn ($p) => $p->where('customers', fn ($rows) => !$contains($rows->all(), $this->asha->id)));
        $this->get(self::A . '/dashboard')->assertInertia(fn ($p) => $p
            ->where('stats.totalCustomers', 1) // Ravi only (Old Deleted is deleted, Bina is another store's)
            ->where('topCustomers', fn ($rows) => !$contains($rows->all(), $this->asha->id))
            ->where('upcomingCelebrations', fn ($rows) => !$contains($rows->all(), $this->asha->id, 'customer_id')));
    }

    /** D3 */
    public function test_a_deleted_customers_own_pages_and_actions_return_404(): void
    {
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $id = $this->asha->id;

        $this->get(self::A . "/customers/{$id}")->assertNotFound();
        $this->get(self::A . "/customers/{$id}/edit")->assertNotFound();
        $this->put(self::A . "/customers/{$id}", ['name' => 'Asha', 'whatsapp' => '9999999991'])->assertNotFound();
        $this->delete(self::A . "/customers/{$id}")->assertNotFound();
        $this->post(self::A . "/customers/{$id}/issue-coupon", ['coupon_id' => Coupon::value('id')])->assertNotFound();
        $this->post(self::A . "/customers/{$id}/toggle-reviewed")->assertNotFound();
        $this->get(self::A . "/customers/{$id}/label")->assertNotFound();
        $this->assertSoftDeleted('customers', ['id' => $id]); // still only soft-deleted
    }

    /** D4 */
    public function test_historical_orders_invoices_and_reports_still_show_the_deleted_customer(): void
    {
        $order = $this->createOrder([$this->line(2)], ['status' => 'delivered', 'payment_status' => 'pending']);
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);

        $this->get(self::A . "/orders/{$order->id}")->assertOk()->assertInertia(fn ($p) => $p
            ->component('Vendor/Orders/Show')
            ->where('order.customer.name', 'Asha')
            ->where('order.customer.whatsapp', '+919999999991')
            ->where('order.customer.deleted_at', fn ($v) => $v !== null));
        $this->get(self::A . '/orders')->assertInertia(fn ($p) => $p->where('orders.data.0.customer.name', 'Asha'));
        $this->get(self::A . '/orders?search=Asha')->assertInertia(fn ($p) => $p->has('orders.data', 1)->where('orders.data.0.id', $order->id));
        $this->get(self::A . '/dashboard')->assertInertia(fn ($p) => $p->where('recentOrders.0.customer.name', 'Asha'));

        // Invoices: the store's PDF, the public signed link, and the rendered invoice itself
        $this->get(self::A . "/orders/{$order->id}/invoice-pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(URL::signedRoute('public.invoice', ['order' => $order->id]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $html = view('invoices.pdf', ['order' => Order::with('customer', 'items.product', 'items.variant')->find($order->id), 'settings' => collect()])->render();
        $this->assertStringContainsString('Asha', $html);
        $this->assertStringContainsString('+919999999991', $html);
        $this->assertStringContainsString('Surat', $html);

        // Reports: pending payments, top customers and the sales CSV export
        $this->get(self::A . '/reports/sales?period=this_month')->assertOk()->assertInertia(fn ($p) => $p
            ->where('pendingPayments.0.customer.name', 'Asha')
            ->where('topCustomers.0.name', 'Asha'));
        $csv = $this->get(self::A . '/reports/export/sales?period=this_month')->assertOk()->streamedContent();
        $this->assertStringContainsString($order->order_number, $csv);
        $this->assertStringContainsString('Asha', $csv);
    }

    /** D5 */
    public function test_a_new_order_can_never_use_a_deleted_customer(): void
    {
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $before = $this->counts();
        $transactions = $this->countTransactions();

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => $this->asha->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame(0, $transactions(), 'refused by validation, before any transaction or lock');
        $this->assertSame($before, $this->counts());
        $this->assertSame(20, (int) $this->shirt->fresh()->stock_qty);

        $this->postJson(self::A . '/coupons/validate', ['code' => 'SMALL', 'customer_id' => $this->asha->id, 'subtotal' => 100])
            ->assertNotFound()->assertJson(['valid' => false]);
    }

    /** D6 */
    public function test_an_order_of_a_deleted_customer_stays_editable_with_that_customer_only(): void
    {
        $order = $this->createOrder([$this->line(1)], ['status' => 'confirmed']);
        // Customers audit CU-M5 option B (2026-12-07): the app no longer deletes a customer with an open order. A customer
        // deleted before that rule (set up directly here) can still have one - the rest of this test checks it as before.
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('error');
        $this->assertNull($this->asha->fresh()->deleted_at, 'refused: Asha has an open order');
        $this->asha->delete();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        // Created after the deletion: Asha qualifies (threshold 1) but must never receive it
        $auto = Coupon::create(['store_id' => $this->store->id, 'name' => 'Auto', 'code' => 'AUTO', 'discount_type' => 'flat', 'discount_value' => 50, 'min_order_value' => 0, 'valid_days' => 30, 'auto_send_threshold' => 1, 'active' => true]);

        // The edit form lists the order's own deleted customer (marked by deleted_at), never another deleted one
        $this->get(self::A . "/orders/{$order->id}/edit")->assertOk()->assertInertia(fn ($p) => $p->where('customers', function ($rows) {
            $byId = collect($rows->all())->keyBy(fn ($c) => (int) $c['id']);
            return $byId->has($this->asha->id) && $byId[$this->asha->id]['deleted_at'] !== null
                && $byId->has($this->ravi->id) && $byId[$this->ravi->id]['deleted_at'] === null
                && !$byId->has($this->oldDeleted->id);
        }));

        // Keep the deleted customer and deliver: works, stats follow, no auto-coupon
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(2)], ['customer_id' => $this->asha->id, 'status' => 'delivered']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->asha->id, (int) $order->fresh()->customer_id);
        $this->assertSame(18, (int) $this->shirt->fresh()->stock_qty);
        $asha = Customer::withTrashed()->find($this->asha->id);
        $this->assertSame([1, '501.00'], [(int) $asha->total_orders, (string) $asha->total_spent]);
        $this->assertNotNull($asha->deleted_at, 'still deleted');
        $this->assertSame(0, CouponIssuance::where('coupon_id', $auto->id)->count(), 'no auto-coupon for a deleted customer');

        // Another deleted customer: refused by validation, nothing changes
        $snapshot = $this->snapshot($order);
        $transactions = $this->countTransactions();
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(2)], ['customer_id' => $this->oldDeleted->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);
        $this->assertSame(0, $transactions());
        $this->assertSame($snapshot, $this->snapshot($order));

        // Switching to an active customer works; the deleted customer's stats are recomputed
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(2)], ['customer_id' => $this->ravi->id, 'status' => 'delivered']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->ravi->id, (int) $order->fresh()->customer_id);
        $asha = Customer::withTrashed()->find($this->asha->id);
        $this->assertSame([0, '0.00'], [(int) $asha->total_orders, (string) $asha->total_spent]);
        $this->assertSame(1, (int) $this->ravi->fresh()->total_orders);
        $this->assertSame(18, (int) $this->shirt->fresh()->stock_qty);
    }

    /** D7 */
    public function test_status_changes_and_deletes_of_a_deleted_customers_orders(): void
    {
        $o1 = $this->createOrder([$this->line(1)], ['status' => 'confirmed']);
        $o2 = $this->createOrder([$this->line(2)], ['status' => 'delivered']);
        $this->assertSame(18, (int) $this->shirt->fresh()->stock_qty);
        // Customers audit CU-M5 option B (2026-12-07): refused by the app while o1 is open; a customer deleted before that
        // rule (set up directly here) keeps its open order - the rest of this test checks it as before.
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect()->assertSessionHas('error');
        $this->assertNull($this->asha->fresh()->deleted_at, 'refused: Asha has an open order');
        $this->asha->delete();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
        $auto = Coupon::create(['store_id' => $this->store->id, 'name' => 'Auto', 'code' => 'AUTO', 'discount_type' => 'flat', 'discount_value' => 50, 'min_order_value' => 0, 'valid_days' => 30, 'auto_send_threshold' => 1, 'active' => true]);
        $stats = function () { $c = Customer::withTrashed()->find($this->asha->id); return [(int) $c->total_orders, (string) $c->total_spent]; };
        $mark = fn () => Customer::withTrashed()->whereKey($this->asha->id)->update(['total_orders' => 42]); // so a recompute is visible

        $mark();
        $this->patch(self::A . "/orders/{$o1->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])->assertSessionHas('success');
        $this->assertSame(17, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame([2, '751.50'], $stats(), 'stats recomputed after quick deliver');
        $this->assertSame(0, CouponIssuance::where('coupon_id', $auto->id)->count(), 'no auto-coupon for a deleted customer');

        // Customers audit follow-up #3B (strict, approved 2026-12-08): undoing the delivery would make o1 an open
        // (Confirmed) order of a deleted customer - refused now, nothing written (stock, the marked stats, the order)
        $mark();
        $this->patch(self::A . "/orders/{$o1->id}/quick", ['status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertSessionHas('error', "This order's customer (Asha) has been deleted, so the order can't be saved as Confirmed: an order of a deleted customer can't stay open. It can still be delivered, cancelled or deleted.");
        $this->assertSame(17, (int) $this->shirt->fresh()->stock_qty, 'the delivery is not undone');
        $this->assertSame([42, '751.50'], $stats(), 'stats untouched by the refused save');
        $this->assertSame('delivered', $o1->fresh()->status);

        $mark();
        $this->delete(self::A . "/orders/{$o2->id}")->assertSessionHas('success');
        $this->assertNull(Order::find($o2->id));
        $this->assertSame(19, (int) $this->shirt->fresh()->stock_qty); // (o1 stays delivered: 17 + o2's 2)
        $this->assertSame([1, '250.50'], $stats(), 'stats recomputed after the order delete');
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);
    }

    /** D8 */
    public function test_an_order_of_a_deleted_customer_cannot_be_duplicated(): void
    {
        $order = $this->createOrder([$this->line(1)], ['status' => 'delivered']);
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();
        $before = $this->counts();

        $this->post(self::A . "/orders/{$order->id}/duplicate")
            ->assertSessionHas('error', "This order can't be duplicated: its customer is not available in this store.");

        $this->assertSame($before, $this->counts());
    }

    /** D9 */
    public function test_a_deleted_customers_whatsapp_number_can_be_used_for_a_new_customer(): void
    {
        $order = $this->createOrder([$this->line(1)], ['status' => 'delivered']);
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();

        // Customers form
        $this->post(self::A . '/customers', ['name' => 'Asha Patel', 'whatsapp' => '9999999991'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Customer added successfully.');
        $new = Customer::where('whatsapp', '+919999999991')->firstOrFail();
        $this->assertNotSame($this->asha->id, $new->id);
        $this->assertSame([$this->store->id, 'Asha Patel'], [(int) $new->store_id, $new->name]);
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id, 'name' => 'Asha']);
        $this->assertSame($this->asha->id, (int) $order->fresh()->customer_id, 'the history stays with the old record');

        // Order quick-add with another deleted customer's number
        $quick = $this->createOrder([$this->line(1)], ['customer_id' => null, 'new_customer' => ['name' => 'Returning', 'whatsapp' => '9999999993'], 'status' => 'delivered']);
        $returning = Customer::where('whatsapp', '+919999999993')->firstOrFail();
        $this->assertNotSame($this->oldDeleted->id, $returning->id);
        $this->assertSame($returning->id, (int) $quick->customer_id);
        $this->assertSoftDeleted('customers', ['id' => $this->oldDeleted->id]);

        // Two ACTIVE customers still can't share a number: the form refuses, and so does the database
        $this->post(self::A . '/customers', ['name' => 'Duplicate', 'whatsapp' => '9999999992'])
            ->assertSessionHasErrors(['whatsapp' => 'A customer with this WhatsApp number already exists.']);
        try {
            Customer::create(['store_id' => $this->store->id, 'name' => 'Duplicate', 'whatsapp' => '+919999999992']);
            $this->fail('the unique index must refuse a second active customer with the same number');
        } catch (QueryException) {
            $this->assertSame(1, Customer::where('whatsapp', '+919999999992')->count());
        }
    }

    /** D10 */
    public function test_the_database_refuses_to_hard_delete_a_customer_who_has_orders(): void
    {
        $order = $this->createOrder([$this->line(1)], ['status' => 'delivered']);

        try {
            DB::table('customers')->where('id', $this->asha->id)->delete();
            $this->fail('the orders.customer_id foreign key must refuse the delete');
        } catch (QueryException) {
            // refused (RESTRICT)
        }

        $this->assertSame(1, DB::table('customers')->where('id', $this->asha->id)->count());
        $this->assertNotNull(Order::find($order->id));
        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());

        // Only customers WITH orders are protected: one without orders can still be removed at database level
        DB::table('customers')->where('id', $this->ravi->id)->delete();
        $this->assertSame(0, DB::table('customers')->where('id', $this->ravi->id)->count());
    }

    /** D11 */
    public function test_historical_new_and_repeat_customer_counts_do_not_change_after_a_deletion(): void
    {
        $this->createOrder([$this->line(1)], ['status' => 'delivered']);
        $this->createOrder([$this->line(1)], ['status' => 'delivered']); // Asha is a repeat customer this month
        $counts = function () {
            $stats = null;
            $this->get(self::A . '/reports/sales?period=this_month')->assertOk()
                ->assertInertia(function ($p) use (&$stats) { $stats = $p->toArray()['props']['stats']; });
            return [$stats['newCustomers'], $stats['repeatCustomers']];
        };

        $before = $counts();
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);

        $this->assertSame([3, 1], $before, 'new: Asha, Ravi and Old Deleted (all created this month); repeat: Asha');
        $this->assertSame($before, $counts(), 'past figures are unchanged by the deletion');
    }

    /** D12 */
    public function test_c1_still_holds_for_another_stores_deleted_customer(): void
    {
        $this->bina->delete();
        $this->assertSoftDeleted('customers', ['id' => $this->bina->id]);
        $transactions = $this->countTransactions();

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => $this->bina->id]))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);
        $this->assertSame(0, $transactions());

        $order = $this->createOrder([$this->line(1)]);
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(1)], ['customer_id' => $this->bina->id]))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        // An order saved before C1 that points at store B's (deleted) customer: "keep the order's own customer"
        // never reaches another store
        $legacy = $this->insertOrder($this->store, $this->bina, 'confirmed', 250.5, [[$this->shirt, 1]]);
        $this->put(self::A . "/orders/{$legacy->id}", $this->payload([$this->line(1)], ['customer_id' => $this->bina->id]))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);
        $this->assertSame($this->bina->id, (int) $legacy->fresh()->customer_id);
    }

    /** D13 */
    public function test_the_migration_cannot_be_rolled_back_while_customers_are_soft_deleted(): void
    {
        $migration = require database_path('migrations/2024_01_01_000040_add_soft_deletes_to_customers.php');
        $this->delete(self::A . "/customers/{$this->asha->id}")->assertRedirect();

        // (captured, not asserted inside the catch: PHPUnit's own failure is a RuntimeException too)
        $refused = null;
        try {
            $migration->down();
        } catch (RuntimeException $e) {
            $refused = $e;
        }
        $this->assertNotNull($refused, 'down() must refuse while soft-deleted customers exist');
        $this->assertNotInstanceOf(QueryException::class, $refused, 'refused by the guard, not by a database error');
        $this->assertStringContainsString('Cannot roll back: some customers are soft-deleted', $refused->getMessage());
        $this->assertTrue(Schema::hasColumn('customers', 'deleted_at'), 'nothing was rolled back');
        $this->assertSoftDeleted('customers', ['id' => $this->asha->id]);

        // With no deleted customers it rolls back (the old unique index returns) and forward again
        Customer::onlyTrashed()->restore();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('customers', 'deleted_at'));
        try {
            DB::table('customers')->insert(['store_id' => $this->store->id, 'name' => 'Dup', 'whatsapp' => '+919999999992', 'type' => 'new']);
            $this->fail('the original (store_id, whatsapp) unique index must be back');
        } catch (QueryException) {
            // refused
        }
        $migration->up();
        $this->assertTrue(Schema::hasColumn('customers', 'deleted_at'));
    }

    // ---------------------------------------------------------------- helpers

    private function line(int $qty): array
    {
        return ['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => 250.5];
    }

    private function payload(array $items, array $over = []): array
    {
        return $over + [
            'customer_id' => $this->asha->id,
            'sales_user_id' => $this->owner->id,
            'order_date' => now()->toDateString(),
            'items' => $items,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ];
    }

    private function createOrder(array $items, array $over = []): Order
    {
        $before = Order::max('id') ?? 0;
        $this->post(self::A . '/orders', $this->payload($items, $over))->assertSessionHasNoErrors()->assertRedirect();

        return Order::where('id', '>', $before)->firstOrFail();
    }

    /** An order written straight to the database, bypassing the controller (e.g. a row saved before C1). */
    private function insertOrder(Store $store, Customer $customer, string $status, float $total, array $lines = []): Order
    {
        static $number = 900;
        $order = Order::create([
            'store_id' => $store->id, 'order_number' => 'ORD-' . (++$number), 'customer_id' => $customer->id,
            'order_date' => now()->toDateString(), 'subtotal' => $total, 'total' => $total,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => $status,
        ]);
        foreach ($lines as [$product, $qty]) {
            OrderItem::create([
                'order_id' => $order->id, 'store_id' => $store->id, 'product_id' => $product->id, 'qty' => $qty,
                'unit_price' => $product->selling_price, 'line_total' => $qty * $product->selling_price,
            ]);
        }

        return $order;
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
        return [Order::count(), OrderItem::count(), CouponIssuance::count(), StockMovement::count()];
    }

    private function snapshot(Order $order): array
    {
        return [
            Order::whereKey($order->id)->first()->getAttributes(),
            OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }
}
