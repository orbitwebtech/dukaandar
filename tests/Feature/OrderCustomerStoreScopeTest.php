<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponIssuance;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsIsolatedSqliteSchema;
use Tests\TestCase;

/**
 * Orders audit C1: an order may only use a customer of ITS OWN store. Another store's customer (another
 * organization, or a sibling store of the same organization) is refused with the same message as an id
 * that does not exist, and nothing of the other store is read or written: its customer row (stats, type),
 * its coupons (auto-issue) and its customer page stay untouched. Orders saved before the fix that point
 * at another store's customer ("legacy" rows, inserted directly below) can't leak into stats, coupons,
 * the customer page or a duplicate either.
 * Runs on a fresh in-memory SQLite database per test (see BuildsIsolatedSqliteSchema).
 */
class OrderCustomerStoreScopeTest extends TestCase
{
    use BuildsIsolatedSqliteSchema;

    private const A = '/store/store-a';
    private const MSG = 'The selected customer is not available in this store.';
    private const DUPLICATE_MSG = "This order can't be duplicated: its customer is not available in this store.";

    private User $owner;               // owner of org A (stores A and A2)
    private Store $store;              // store A - the acting store
    private Store $sibling;            // store A2 - same organization as A
    private Store $victimStore;        // store B - another organization
    private Customer $customer;        // store A
    private Customer $customer2;       // store A
    private Customer $siblingCustomer; // store A2
    private Customer $victim;          // store B, 1 delivered order of 700.50 in store B
    private Coupon $victimCoupon;      // store B auto-coupon, threshold 1: the victim already qualifies
    private Product $shirt;            // store A, simple, active, stock 10, 250.50

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildIsolatedSqliteSchema();
        $this->withoutVite();

        $orgA = Organization::create(['name' => 'Org A', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $this->owner = User::create(['organization_id' => $orgA->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'password']);
        $orgA->update(['owner_user_id' => $this->owner->id]);
        $this->store = Store::create(['organization_id' => $orgA->id, 'name' => 'Store A', 'slug' => 'store-a', 'status' => 'active']);
        $this->sibling = Store::create(['organization_id' => $orgA->id, 'name' => 'Store A2', 'slug' => 'store-a2', 'status' => 'active']);

        $orgB = Organization::create(['name' => 'Org B', 'status' => 'active', 'billing_cycle' => 'monthly', 'subscription_ends_at' => now()->addMonth()]);
        $ownerB = User::create(['organization_id' => $orgB->id, 'system_role' => 'member', 'email_verified_at' => now(), 'name' => 'Owner B', 'email' => 'owner-b@test.local', 'password' => 'password']);
        $orgB->update(['owner_user_id' => $ownerB->id]);
        $this->victimStore = Store::create(['organization_id' => $orgB->id, 'name' => 'Store B', 'slug' => 'store-b', 'status' => 'active']);

        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Asha', 'whatsapp' => '+919999999991']);
        $this->customer2 = Customer::create(['store_id' => $this->store->id, 'name' => 'Ravi', 'whatsapp' => '+919999999992']);
        $this->siblingCustomer = Customer::create(['store_id' => $this->sibling->id, 'name' => 'Sibling Store Customer', 'whatsapp' => '+919999999993']);
        $this->victim = Customer::create(['store_id' => $this->victimStore->id, 'name' => 'Victim Customer', 'whatsapp' => '+919999999994', 'city' => 'Surat']);

        // The victim's real history in their own store, and stats computed from it (before any legacy row exists)
        $this->insertOrder($this->victimStore, $this->victim, 'delivered', 700.5, [], now()->subDays(3)->toDateString());
        $this->victim->updateStats();

        $this->victimCoupon = Coupon::create(['store_id' => $this->victimStore->id, 'name' => 'Welcome back', 'code' => 'WELCOME', 'discount_type' => 'flat', 'discount_value' => 50, 'min_order_value' => 0, 'valid_days' => 30, 'auto_send_threshold' => 1, 'active' => true]);

        $this->shirt = Product::create([
            'store_id' => $this->store->id, 'name' => 'Linen Shirt', 'type' => 'simple', 'sku' => 'SKU-SHIRT',
            'selling_price' => 250.5, 'tax_rate' => 0, 'stock_qty' => 10, 'low_stock_threshold' => 5, 'status' => 'active',
        ]);

        $this->actingAs($this->owner);
    }

    // ------------------------------------------------------------------ T1-T7: creating

    /** T1 */
    public function test_an_order_for_this_stores_customer_is_created(): void
    {
        $victimBefore = $this->victimState();

        $order = $this->createOrder([$this->line(2)], ['status' => 'delivered']);

        $this->assertSame($this->customer->id, (int) $order->customer_id);
        $customer = $this->customer->fresh();
        $this->assertSame(1, (int) $customer->total_orders);
        $this->assertSame('501.00', (string) $customer->total_spent);
        $this->assertSame(8, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame($victimBefore, $this->victimState(), 'another store is never touched');
    }

    /** T2 */
    public function test_another_organizations_customer_is_rejected_and_nothing_changes(): void
    {
        $before = $this->counts();
        $victimBefore = $this->victimState();
        $transactions = $this->countTransactions();

        $this->post(self::A . '/orders', $this->payload([$this->line(2)], ['customer_id' => $this->victim->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame(0, $transactions(), 'refused by validation, before any transaction or lock is taken');
        $this->assertSame($before, $this->counts(), 'no order, line, customer or coupon issuance created');
        $this->assertSame($victimBefore, $this->victimState(), 'the other store\'s customer row and coupons are untouched');
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty);
    }

    /** T3 */
    public function test_a_customer_of_another_store_in_the_same_organization_is_rejected(): void
    {
        $before = $this->counts();
        $siblingBefore = $this->siblingCustomer->fresh()->getAttributes();

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => $this->siblingCustomer->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame($before, $this->counts());
        $this->assertSame($siblingBefore, $this->siblingCustomer->fresh()->getAttributes());
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty);
    }

    /** T4 */
    public function test_a_nonexistent_customer_gets_exactly_the_same_error_as_a_foreign_one(): void
    {
        $before = $this->counts();

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => $this->victim->id]))
            ->assertSessionHasErrors('customer_id');
        $foreignErrors = session('errors')->get('customer_id');

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => 999999]))
            ->assertSessionHasErrors('customer_id');
        $missingErrors = session('errors')->get('customer_id');

        $this->assertSame([self::MSG], $foreignErrors);
        $this->assertSame($foreignErrors, $missingErrors, 'nothing reveals whether a customer id exists in another store');
        $this->assertSame($before, $this->counts());

        // A customer that disappears after validation (deleted while the order is being saved) is re-checked
        // inside the transaction: the same error, not a database error, and everything is rolled back.
        $fired = false;
        Event::listen(TransactionBeginning::class, function () use (&$fired) {
            if (!$fired) {
                $fired = true;
                Customer::whereKey($this->customer->id)->delete();
            }
        });

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertTrue($fired);
        $this->assertSame($before, $this->counts(), 'rolled back: no order, and the deleted customer is back');
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty);
    }

    /** T5 */
    public function test_a_cancelled_order_cannot_be_used_to_read_a_foreign_customer(): void
    {
        // A cancelled order skips the stock check and doesn't count in customer stats: before the fix it was a
        // silent way to attach - and then read - another store's customer without changing their row.
        $before = $this->counts();
        $victimBefore = $this->victimState();

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => $this->victim->id, 'status' => 'cancelled']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, Order::where('store_id', $this->store->id)->where('customer_id', $this->victim->id)->count());
        $this->assertSame($victimBefore, $this->victimState());
    }

    /** T6 */
    public function test_a_foreign_customer_id_with_a_new_customer_payload_is_rejected_and_creates_no_customer(): void
    {
        $before = $this->counts();
        $victimBefore = $this->victimState();

        $this->post(self::A . '/orders', $this->payload([$this->line(1)], [
            'customer_id' => $this->victim->id,
            'new_customer' => ['name' => 'Intruder', 'whatsapp' => '9876500000'],
            'status' => 'delivered',
        ]))->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, Customer::where('whatsapp', '+919876500000')->count(), 'no customer created in any store');
        $this->assertSame($victimBefore, $this->victimState());
    }

    /** T7 */
    public function test_quick_add_still_creates_the_customer_in_this_store(): void
    {
        $order = $this->createOrder([$this->line(1)], [
            'customer_id' => null,
            'new_customer' => ['name' => 'Meera', 'whatsapp' => '98765 43210'],
            'status' => 'delivered',
        ]);

        $created = Customer::where('whatsapp', '+919876543210')->firstOrFail();
        $this->assertSame($this->store->id, (int) $created->store_id);
        $this->assertSame('Meera', $created->name);
        $this->assertSame($created->id, (int) $order->customer_id);
        $this->assertSame(1, (int) $created->total_orders);
        $this->assertSame('250.50', (string) $created->total_spent);
        $this->assertSame(9, (int) $this->shirt->fresh()->stock_qty);
    }

    // ------------------------------------------------------------------ T8-T11: editing, coupons

    /** T8 */
    public function test_editing_an_order_with_this_stores_customers_still_works(): void
    {
        $order = $this->createOrder([$this->line(2)], ['status' => 'delivered']);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(3)], ['status' => 'delivered']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, (int) $this->customer->fresh()->total_orders);
        $this->assertSame('751.50', (string) $this->customer->fresh()->total_spent);
        $this->assertSame(7, (int) $this->shirt->fresh()->stock_qty);

        // Switch to another customer of this store: both customers' stats follow
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(3)], ['customer_id' => $this->customer2->id, 'status' => 'delivered']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($this->customer2->id, (int) $order->fresh()->customer_id);
        $old = $this->customer->fresh();
        $this->assertSame(0, (int) $old->total_orders);
        $this->assertSame('0.00', (string) $old->total_spent);
        $this->assertNull($old->last_order_date);
        $new = $this->customer2->fresh();
        $this->assertSame(1, (int) $new->total_orders);
        $this->assertSame('751.50', (string) $new->total_spent);
        $this->assertSame(7, (int) $this->shirt->fresh()->stock_qty);
    }

    /** T9 */
    public function test_editing_an_order_to_a_foreign_customer_is_rejected_and_nothing_changes(): void
    {
        $order = $this->createOrder([$this->line(1)], ['status' => 'delivered']);
        $snapshot = $this->snapshot($order);
        $customerBefore = $this->customer->fresh()->getAttributes();
        $victimBefore = $this->victimState();
        $transactions = $this->countTransactions();

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(3)], ['customer_id' => $this->victim->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame(0, $transactions(), 'refused by validation, before the order row is locked');
        $this->assertSame($snapshot, $this->snapshot($order), 'order and its lines unchanged');
        $this->assertSame(9, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame($customerBefore, $this->customer->fresh()->getAttributes());
        $this->assertSame($victimBefore, $this->victimState());
    }

    /** T10 */
    public function test_editing_with_a_nonexistent_customer_gets_the_same_error(): void
    {
        $order = $this->createOrder([$this->line(1)], ['status' => 'delivered']);
        $snapshot = $this->snapshot($order);

        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(1)], ['customer_id' => 999999, 'status' => 'delivered']))
            ->assertSessionHasErrors('customer_id');

        $this->assertSame([self::MSG], session('errors')->get('customer_id'));
        $this->assertSame($snapshot, $this->snapshot($order));
        $this->assertSame(9, (int) $this->shirt->fresh()->stock_qty);
    }

    /** T11 */
    public function test_a_foreign_customer_never_receives_their_stores_auto_coupons(): void
    {
        // The victim already qualifies for store B's auto-coupon (spent 700.50 >= 1); before the fix a delivered
        // order in store A for them issued it - a real coupon of another business.
        $this->post(self::A . '/orders', $this->payload([$this->line(1)], ['customer_id' => $this->victim->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        // ...and the same through an edit that delivers an existing order
        $order = $this->createOrder([$this->line(1)], ['status' => 'confirmed']);
        $this->put(self::A . "/orders/{$order->id}", $this->payload([$this->line(1)], ['customer_id' => $this->victim->id, 'status' => 'delivered']))
            ->assertSessionHasErrors(['customer_id' => self::MSG]);

        $this->assertSame(0, CouponIssuance::where('coupon_id', $this->victimCoupon->id)->count());
        $this->assertSame(0, (int) $this->victimCoupon->fresh()->times_issued);
    }

    // ------------------------------------------------------------------ T12-T15: legacy cross-store rows

    /** T12 */
    public function test_the_customer_page_lists_only_this_stores_orders(): void
    {
        $real = $this->createOrder([$this->line(1)], ['status' => 'delivered']);
        // An order another store saved before the fix with store A's customer
        $this->insertOrder($this->victimStore, $this->customer, 'delivered', 1234.5);

        $this->get(self::A . "/customers/{$this->customer->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Vendor/Customers/Show')
                ->has('customer.orders', 1)
                ->where('customer.orders.0.id', $real->id));
    }

    /** T13 */
    public function test_customer_stats_ignore_orders_from_another_store(): void
    {
        $this->insertOrder($this->victimStore, $this->customer, 'delivered', 9999.5, [], now()->addDays(5)->toDateString());

        $this->createOrder([$this->line(2)], ['status' => 'delivered']); // recomputes the stats

        $expected = fn (Customer $c) => [(int) $c->total_orders, (string) $c->total_spent, $c->last_order_date?->toDateString(), $c->type];
        $this->assertSame([1, '501.00', now()->toDateString(), 'new'], $expected($this->customer->fresh()));

        $this->customer->fresh()->updateStats(); // the model method itself
        $this->assertSame([1, '501.00', now()->toDateString(), 'new'], $expected($this->customer->fresh()));
    }

    /** T14 */
    public function test_status_changes_edits_and_deletes_of_a_legacy_order_never_touch_the_foreign_customer(): void
    {
        $legacy = $this->insertOrder($this->store, $this->victim, 'confirmed', 250.5, [[$this->shirt, 1]]);
        $legacyToDelete = $this->insertOrder($this->store, $this->victim, 'confirmed', 250.5, [[$this->shirt, 1]]);
        // A value only store B could have written: ANY recompute from store A - even a correct one - would overwrite
        // it, so "unchanged" below means "never written", not just "the same numbers"
        Customer::whereKey($this->victim->id)->update(['total_orders' => 42]);
        $victimBefore = $this->victimState();

        // Quick status changes still move this store's stock, but never the other store's customer or coupons
        $this->patch(self::A . "/orders/{$legacy->id}/quick", ['status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertSessionHas('success');
        $this->assertSame(9, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame($victimBefore, $this->victimState(), 'quick deliver');

        $this->patch(self::A . "/orders/{$legacy->id}/quick", ['status' => 'confirmed', 'payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertSessionHas('success');
        $this->assertSame(10, (int) $this->shirt->fresh()->stock_qty);
        $this->assertSame($victimBefore, $this->victimState(), 'quick undo');

        // Editing it onto a customer of this store works; the previous (foreign) customer is not recomputed
        $this->put(self::A . "/orders/{$legacy->id}", $this->payload([$this->line(1)], ['status' => 'confirmed']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->customer->id, (int) $legacy->fresh()->customer_id);
        $this->assertSame(1, (int) $this->customer->fresh()->total_orders);
        $this->assertSame($victimBefore, $this->victimState(), 'edit');

        $this->delete(self::A . "/orders/{$legacyToDelete->id}")->assertSessionHas('success');
        $this->assertNull(Order::find($legacyToDelete->id));
        $this->assertSame($victimBefore, $this->victimState(), 'delete');
    }

    /** T15 */
    public function test_a_legacy_order_with_a_foreign_customer_cannot_be_duplicated(): void
    {
        $legacy = $this->insertOrder($this->store, $this->victim, 'delivered', 250.5, [[$this->shirt, 1]]);
        $before = $this->counts();

        $this->post(self::A . "/orders/{$legacy->id}/duplicate")
            ->assertSessionHas('error', self::DUPLICATE_MSG);

        $this->assertSame($before, $this->counts(), 'no copy created');
    }

    // ---------------------------------------------------------------- helpers

    private function line(int $qty): array
    {
        return ['product_id' => $this->shirt->id, 'variant_id' => null, 'qty' => $qty, 'unit_price' => 250.5];
    }

    private function payload(array $items, array $over = []): array
    {
        return $over + [
            'customer_id' => $this->customer->id,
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

    /** An order written straight to the database, bypassing the controller (e.g. a row saved before the fix). */
    private function insertOrder(Store $store, Customer $customer, string $status, float $total, array $lines = [], ?string $date = null): Order
    {
        static $number = 900;
        $order = Order::create([
            'store_id' => $store->id, 'order_number' => 'ORD-' . (++$number), 'customer_id' => $customer->id,
            'order_date' => $date ?? now()->toDateString(), 'subtotal' => $total, 'total' => $total,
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

    /** Everything of store B that an order in store A must never change. */
    private function victimState(): array
    {
        return [
            Customer::whereKey($this->victim->id)->first()->getAttributes(),
            CouponIssuance::where('customer_id', $this->victim->id)->count(),
            (int) Coupon::whereKey($this->victimCoupon->id)->value('times_issued'),
        ];
    }

    private function counts(): array
    {
        return [Order::count(), OrderItem::count(), Customer::count(), CouponIssuance::count()];
    }

    private function snapshot(Order $order): array
    {
        return [
            Order::whereKey($order->id)->first()->getAttributes(),
            OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }
}
