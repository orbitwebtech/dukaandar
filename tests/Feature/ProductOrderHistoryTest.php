<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StockLedgerFixtures;
use Tests\TestCase;

/**
 * G4 - Order History on the product page (approved decisions D-G4-1..8): built on the server only for users with
 * orders.read (everyone else gets null and nothing is queried), only the minimal order fields, the customer's name
 * only with customers.read (never any other customer field), only this store's orders (the order line AND its order
 * must belong to the store), the latest 100 orders - order date newest first, then the highest id - plus the total
 * number of orders, built only on a full page load (never on the stock history's partial reloads).
 * Ordering / volume / cross-store cases write orders directly (the history only reads them); the simple cases use
 * the real order flow.
 */
class ProductOrderHistoryTest extends TestCase
{
    use StockLedgerFixtures;

    /** Exact keys of one order row, without / with customers.read (D-G4-2). */
    private const ROW_KEYS = ['id', 'order_number', 'order_date', 'status', 'qty', 'total', 'variants'];
    private const ROW_KEYS_WITH_CUSTOMER = ['id', 'order_number', 'order_date', 'status', 'customer_name', 'qty', 'total', 'variants'];

    /** Customer and order details that must never reach the product page. */
    private const SECRETS = [
        'whatsapp' => '919999999991',
        'address' => '12 MG Road, Pune',
        'birthdate' => '1990-05-17',
        'anniversary' => '2015-12-01',
        'customer notes' => 'PRIVATE-NOTE-XYZ',
        'order notes' => 'ORDER-NOTE-ABC',
        'coupon code' => 'SECRETCOUPON',
    ];

    private const CUSTOMER_NAME = 'Asha Kulkarni';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLedgerFixtures();
        $this->customer->update(['name' => self::CUSTOMER_NAME, 'address' => '12 MG Road, Pune', 'birthdate' => '1990-05-17',
            'anniversary' => '2015-12-01', 'notes' => 'PRIVATE-NOTE-XYZ', 'city' => 'Pune']);
        $this->order = $this->createOrder([$this->line($this->shirt, 2)], ['notes' => 'ORDER-NOTE-ABC']);
        DB::table('orders')->where('id', $this->order->id)->update(['coupon_code' => 'SECRETCOUPON']);
    }

    // ------------------------------------------------------------------ helpers

    private function member(?array $permissions, string $email, string $role = 'employee'): User
    {
        $user = User::create(['organization_id' => $this->owner->organization_id, 'system_role' => 'member', 'email_verified_at' => now(),
            'name' => 'Member ' . $email, 'email' => $email, 'password' => 'password']);
        StoreUser::create(['store_id' => $this->store->id, 'user_id' => $user->id, 'role' => $role, 'permissions' => $permissions]);

        return $user;
    }

    private function page(Product $product, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->get($this->s() . "/products/{$product->id}")->assertOk();
    }

    private function props(TestResponse $response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    private function historyOf(Product $product, ?User $as = null): ?array
    {
        $props = $this->props($this->page($product, $as));
        $this->assertArrayHasKey('orderHistory', $props, 'the page always sends the orderHistory prop (null without orders.read)');

        return $props['orderHistory'];
    }

    private function assertNoSecrets(string $html, bool $nameAllowed): void
    {
        foreach (self::SECRETS as $what => $secret) {
            $this->assertStringNotContainsString($secret, $html, "{$what} must not reach the product page");
        }
        $this->assertStringNotContainsString('unit_cost', $html, 'unit cost is never sent');
        if (!$nameAllowed) {
            $this->assertStringNotContainsString(self::CUSTOMER_NAME, $html, 'customer name only with customers.read');
        }
    }

    /** An order written directly (the history only reads orders). */
    private function rawOrder(string $number, string $date, array $over = [], ?Store $store = null, ?Customer $customer = null): Order
    {
        return Order::create($over + ['store_id' => ($store ?? $this->store)->id, 'order_number' => $number,
            'customer_id' => ($customer ?? $this->customer2)->id, 'order_date' => $date, 'subtotal' => 1, 'total' => 1,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'status' => 'delivered']);
    }

    /** An order line written directly; $storeId defaults to the order's store. */
    private function rawLine(Order $order, Product $product, int $qty = 1, float $lineTotal = 10, ?ProductVariant $variant = null, ?int $storeId = null): void
    {
        DB::table('order_items')->insert(['order_id' => $order->id, 'store_id' => $storeId ?? $order->store_id, 'product_id' => $product->id,
            'variant_id' => $variant?->id, 'qty' => $qty, 'unit_price' => $lineTotal / max($qty, 1), 'line_total' => $lineTotal,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function otherStore(): Store
    {
        return Store::create(['organization_id' => $this->store->organization_id, 'name' => 'Other Store', 'slug' => 'other-store', 'status' => 'active']);
    }

    /** SQL run while $request executes. */
    private function sqlDuring(callable $request): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $request();

        return $sql;
    }

    /** Statements that read orders, order lines or customers. */
    private function orderSql(array $sql): array
    {
        return array_values(array_filter($sql, fn ($s) => preg_match('/"(order_items|orders|customers)"/', $s)));
    }

    // ------------------------------------------------------------------ T1-T5: permissions (D-G4-1, D-G4-2)

    public function test_t1_products_read_only_gets_no_order_history_and_no_order_or_customer_data(): void
    {
        $user = $this->member(['products.read'], 'p-only@test.local');
        $response = $this->page($this->shirt, $user);
        $props = $this->props($response);

        $this->assertArrayHasKey('orderHistory', $props);
        $this->assertNull($props['orderHistory'], 'no orders.read: nothing is sent (D-G4-1)');
        $this->assertArrayNotHasKey('order_items', $props['product'], 'the product no longer carries its order lines');
        $this->assertNoSecrets((string) $response->getContent(), false);
    }

    public function test_t2_customers_read_without_orders_read_still_gets_no_order_history(): void
    {
        $user = $this->member(['products.read', 'customers.read'], 'p-cust@test.local');
        $response = $this->page($this->shirt, $user);

        $this->assertNull($this->props($response)['orderHistory']);
        $this->assertNoSecrets((string) $response->getContent(), false);
    }

    public function test_t3_orders_read_without_customers_read_gets_the_history_without_customer_names(): void
    {
        $user = $this->member(['products.read', 'orders.read'], 'p-orders@test.local');
        $response = $this->page($this->shirt, $user);
        $history = $this->props($response)['orderHistory'];

        $this->assertIsArray($history);
        $this->assertFalse($history['show_customers'], 'D-G4-2: no customers.read, no Customer column');
        $this->assertCount(1, $history['orders']);
        $this->assertSame(self::ROW_KEYS, array_keys($history['orders'][0]), 'no customer_name key at all');
        $this->assertSame($this->order->order_number, $history['orders'][0]['order_number']);
        $this->assertNoSecrets((string) $response->getContent(), false);
    }

    public function test_t4_orders_and_customers_read_get_the_customer_name_and_nothing_else_of_the_customer(): void
    {
        $user = $this->member(['products.read', 'orders.read', 'customers.read'], 'p-both@test.local');
        $response = $this->page($this->shirt, $user);
        $history = $this->props($response)['orderHistory'];

        $this->assertTrue($history['show_customers']);
        $this->assertSame(self::ROW_KEYS_WITH_CUSTOMER, array_keys($history['orders'][0]));
        $this->assertSame(self::CUSTOMER_NAME, $history['orders'][0]['customer_name']);
        $this->assertNoSecrets((string) $response->getContent(), true);
    }

    public function test_t5_default_roles_owner_manager_employee_sales_get_the_history_with_names(): void
    {
        $users = [
            'owner' => $this->owner,
            'manager' => $this->member(null, 'mgr@test.local', 'manager'),
            'employee' => $this->member(null, 'emp@test.local'),
            // the SQLite test schema lacks the 'sales' role value: the sales permission set on an employee row (as elsewhere)
            'sales' => $this->member(Permissions::defaultsFor('sales'), 'sales@test.local'),
        ];
        foreach ($users as $role => $user) {
            $history = $this->historyOf($this->shirt, $user);
            $this->assertIsArray($history, "{$role} has orders.read by default");
            $this->assertTrue($history['show_customers'], "{$role} has customers.read by default");
            $this->assertSame(self::CUSTOMER_NAME, $history['orders'][0]['customer_name'], $role);
        }
    }

    // ------------------------------------------------------------------ T6: exact fields

    public function test_t6_exact_allow_listed_fields_and_values(): void
    {
        $response = $this->page($this->shirt);
        $props = $this->props($response);
        $history = $props['orderHistory'];

        $this->assertSame(['total_orders', 'limit', 'show_customers', 'orders'], array_keys($history));
        $this->assertSame(1, $history['total_orders']);
        $this->assertSame(100, $history['limit']);
        $row = $history['orders'][0];
        $this->assertSame([$this->order->id, $this->order->order_number, now()->toDateString(), 'delivered', self::CUSTOMER_NAME, 2, [] ],
            [$row['id'], $row['order_number'], $row['order_date'], $row['status'], $row['customer_name'], $row['qty'], $row['variants']]);
        $this->assertEquals(199.0, $row['total'], "this product's line total on the order (2 x 99.50)");
        $this->assertArrayNotHasKey('order_items', $props['product']);
        $this->assertNoSecrets((string) $response->getContent(), true);
    }

    // ------------------------------------------------------------------ T7: store filter (D-G4-7)

    public function test_t7_only_lines_of_this_stores_orders_are_listed_and_counted(): void
    {
        $other = $this->otherStore();
        $otherCustomer = Customer::create(['store_id' => $other->id, 'name' => 'Other Store Customer', 'whatsapp' => '919999999966']);

        // (a) this store's order, but the line says another store
        $a = $this->rawOrder('ORD-A', '2026-11-01');
        $this->rawLine($a, $this->shirt, 1, 10, null, $other->id);
        // (b) the line says this store, but the order is another store's
        $b = $this->rawOrder('OTH-B', '2026-11-02', [], $other, $otherCustomer);
        $this->rawLine($b, $this->shirt, 1, 10, null, $this->store->id);
        // (c) another store's order and line, pointing at this product
        $c = $this->rawOrder('OTH-C', '2026-11-03', [], $other, $otherCustomer);
        $this->rawLine($c, $this->shirt);
        // (d) this store's order and line, but its customer is another store's: the order is listed, the name is not
        $d = $this->rawOrder('ORD-D', '2026-11-04', [], null, $otherCustomer);
        $this->rawLine($d, $this->shirt, 3, 30);

        $history = $this->historyOf($this->shirt);
        $numbers = array_column($history['orders'], 'order_number');

        $this->assertSame([$this->order->order_number, 'ORD-D'], $numbers, 'only the real order and (d); newest first');
        $this->assertSame(2, $history['total_orders'], '(a), (b), (c) are not counted either');
        $this->assertNull($history['orders'][1]['customer_name'], "another store's customer is never named");
        $this->assertStringNotContainsString('Other Store Customer', (string) $this->page($this->shirt)->getContent());
    }

    // ------------------------------------------------------------------ T8: latest 100 + total (D-G4-5)

    public function test_t8_latest_100_orders_newest_date_first_then_highest_id_with_the_total_count(): void
    {
        $orders = [];
        for ($i = 1; $i <= 105; $i++) {
            // dates deliberately not in id order, with ties (105 orders over 60 dates)
            $date = now()->subDays(200)->addDays(($i * 37) % 60)->toDateString();
            $order = $this->rawOrder(sprintf('VOL-%03d', $i), $date);
            $this->rawLine($order, $this->cap, 1, 5);
            $orders[] = ['id' => $order->id, 'date' => $date];
        }
        usort($orders, fn ($x, $y) => [$y['date'], $y['id']] <=> [$x['date'], $x['id']]);
        $expected = array_column(array_slice($orders, 0, 100), 'id');

        $history = $this->historyOf($this->cap);

        $this->assertSame(105, $history['total_orders']);
        $this->assertSame(100, $history['limit']);
        $this->assertCount(100, $history['orders']);
        $this->assertSame($expected, array_column($history['orders'], 'id'), 'order date desc, then id desc; the oldest 5 are left out');
        $byDate = [];
        foreach ($history['orders'] as $row) {
            $byDate[$row['order_date']][] = $row['id'];
        }
        $ties = array_filter($byDate, fn ($ids) => count($ids) > 1);
        $this->assertGreaterThan(10, count($ties), 'many dates have several orders (tie-break exercised)');
        foreach ($ties as $date => $ids) {
            $highestFirst = $ids;
            rsort($highestFirst);
            $this->assertSame($highestFirst, $ids, "same date {$date}: highest id first");
        }
    }

    // ------------------------------------------------------------------ T9-T10: grouping and statuses

    public function test_t9_several_lines_of_the_product_on_one_order_make_one_row(): void
    {
        $order = $this->createOrder([$this->line($this->saree, 1, $this->red), $this->line($this->saree, 2, $this->blue)]);
        $history = $this->historyOf($this->saree);

        $this->assertSame(1, $history['total_orders']);
        $this->assertCount(1, $history['orders']);
        $row = $history['orders'][0];
        $this->assertSame([$order->id, 3], [$row['id'], $row['qty']]);
        $this->assertEquals(901.5, $row['total'], '3 x 300.50');
        $this->assertSame([$this->red->fresh()->getAttributeLabel(), $this->blue->fresh()->getAttributeLabel()], $row['variants']);
    }

    public function test_t10_every_status_is_listed_with_its_status(): void
    {
        foreach (['draft' => '2026-10-01', 'confirmed' => '2026-10-02', 'cancelled' => '2026-10-03'] as $status => $date) {
            $this->rawLine($this->rawOrder('ST-' . $status, $date, ['status' => $status]), $this->cap);
        }
        $history = $this->historyOf($this->cap);

        $this->assertSame(['cancelled', 'confirmed', 'draft'], array_column($history['orders'], 'status'), 'D-G4-4: all statuses, newest first');
        $this->assertSame(3, $history['total_orders']);
    }

    // ------------------------------------------------------------------ T11-T13: queries

    public function test_t11_a_stock_history_partial_reload_runs_no_order_queries_and_does_not_send_the_history(): void
    {
        $version = (string) $this->page($this->shirt)->viewData('page')['version'];
        $response = null;
        $sql = $this->sqlDuring(function () use ($version, &$response) {
            $response = $this->actingAs($this->owner)->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version,
                'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Partial-Component' => 'Vendor/Products/Show', 'X-Inertia-Partial-Data' => 'movements'])
                ->get($this->s() . "/products/{$this->shirt->id}?movements_page=1")->assertOk();
        });
        $props = array_keys($response->json('props'));

        $this->assertContains('movements', $props);
        $this->assertNotContains('orderHistory', $props);
        $this->assertNotContains('product', $props);
        $this->assertSame([], $this->orderSql($sql), 'no order, order line or customer query on a stock history page change');
    }

    public function test_t12_without_orders_read_a_full_page_load_reads_no_orders(): void
    {
        $user = $this->member(['products.read', 'customers.read'], 'no-orders@test.local');
        $sql = $this->sqlDuring(fn () => $this->page($this->shirt, $user));

        $this->assertSame([], $this->orderSql($sql), 'the history is not even built without orders.read');
    }

    public function test_t13_the_history_needs_a_constant_small_number_of_queries(): void
    {
        for ($i = 1; $i <= 105; $i++) {
            $this->rawLine($this->rawOrder(sprintf('Q-%03d', $i), now()->subDays($i)->toDateString(), [], null, $i % 2 ? $this->customer : $this->customer2), $this->cap);
        }
        $small = $this->orderSql($this->sqlDuring(fn () => $this->assertCount(1, $this->historyOf($this->shirt)['orders'])));
        $large = $this->orderSql($this->sqlDuring(fn () => $this->assertCount(100, $this->historyOf($this->cap)['orders'])));

        $this->assertCount(count($small), $large, 'same number of queries for 1 order and for 105');
        $this->assertLessThanOrEqual(5, count($large), 'at most 5 order/customer queries');
    }

    // ------------------------------------------------------------------ T14-T15

    public function test_t14_a_deleted_customer_shows_only_the_name(): void
    {
        $this->customer->delete(); // soft delete
        $this->assertSoftDeleted('customers', ['id' => $this->customer->id]);
        $response = $this->page($this->shirt);

        $this->assertSame(self::CUSTOMER_NAME, $this->props($response)['orderHistory']['orders'][0]['customer_name'], 'D-G4-3: name only, no marker');
        $this->assertNoSecrets((string) $response->getContent(), true);
    }

    public function test_t15_an_archived_products_page_still_shows_its_order_history(): void
    {
        $this->delete($this->s() . "/products/{$this->shirt->id}")->assertRedirect(); // archive
        $this->assertSoftDeleted('products', ['id' => $this->shirt->id]);
        $props = $this->props($this->page($this->shirt, $this->member(['products.read', 'orders.read'], 'archived@test.local')));

        $this->assertTrue($props['archived']);
        $this->assertSame([$this->order->order_number], array_column($props['orderHistory']['orders'], 'order_number'));
    }

    // ------------------------------------------------------------------ T16-T18: unchanged behaviour

    public function test_t16_without_products_read_the_page_is_still_403(): void
    {
        $this->actingAs($this->member(['orders.read', 'customers.read'], 'no-products@test.local'))
            ->get($this->s() . "/products/{$this->shirt->id}")->assertForbidden();
    }

    public function test_t17_another_stores_product_is_still_404(): void
    {
        $foreign = $this->product(['name' => 'Foreign', 'sku' => 'FOREIGN'], $this->otherStore());
        $this->actingAs($this->owner)->get($this->s() . "/products/{$foreign->id}")->assertNotFound();
    }

    public function test_t18_stock_history_and_purchase_history_are_unchanged(): void
    {
        $restricted = $this->props($this->page($this->shirt, $this->member(['products.read'], 'restricted@test.local')));
        $owner = $this->props($this->page($this->shirt));

        foreach ([$restricted, $owner] as $props) {
            $sale = collect($props['movements']['data'])->firstWhere('type', 'sale');
            $this->assertNotNull($sale, 'the sale is in the stock history');
            $this->assertSame([$this->order->id, $this->order->order_number], [$sale['order_id'], $sale['reference_label']], 'D-G4-6: the order number stays');
        }
        $this->assertNull($restricted['purchaseHistory']);
        $this->assertIsArray($owner['purchaseHistory']);
    }
}
